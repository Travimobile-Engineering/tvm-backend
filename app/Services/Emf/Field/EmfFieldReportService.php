<?php

namespace App\Services\Emf\Field;

use App\Exceptions\NpisApiException;
use App\Models\Emf\Alert;
use App\Models\Emf\FieldCheck;
use App\Models\Emf\FieldCheckSeat;
use App\Models\Emf\Incident;
use App\Models\Emf\IncidentAttachment;
use App\Models\Emf\IncidentEvent;
use App\Models\Emf\Manifest;
use App\Models\Emf\Officer;
use App\Models\Manifest as RoadManifest;
use App\Services\Emf\EmfAuditService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

class EmfFieldReportService
{
    public function __construct(
        private readonly EmfAuditService $audit,
        private readonly EmfFieldManifestResolver $manifests,
        private readonly EmfFieldHotelManifestClient $hotelManifests,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function paginate(Officer $officer, array $filters): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $pageSize = min(100, max(1, (int) ($filters['pageSize'] ?? 25)));
        $tab = (string) ($filters['tab'] ?? 'open');
        $query = Incident::query()
            ->where('reported_by', $officer->id)
            ->when($filters['search'] ?? null, function (Builder $builder, string $search): void {
                $like = '%'.$search.'%';
                $builder->where(fn (Builder $inner) => $inner->where('incident_number', 'like', $like)
                    ->orWhere('title', 'like', $like)->orWhere('linked_vehicle', 'like', $like));
            })
            ->when($filters['severity'] ?? null, fn (Builder $builder, string $severity) => $builder->where('severity', $severity));

        if ($tab === 'closed') {
            $query->where(fn (Builder $builder) => $builder->where('report_state', 'closed')->orWhere('status', 'resolved'));
        } else {
            $query->where('report_state', '!=', 'closed')->where('status', '!=', 'resolved');
        }

        $total = (clone $query)->count();
        $items = $query->with(['manifest.passengers', 'attachments', 'events', 'alert'])->orderByDesc('reported_at')
            ->offset(($page - 1) * $pageSize)->limit($pageSize)->get()
            ->map(fn (Incident $incident): array => $this->contract($incident))->all();

        return [
            'tab' => $tab,
            'counts' => [
                'open' => Incident::query()->where('reported_by', $officer->id)->where('report_state', '!=', 'closed')->where('status', '!=', 'resolved')->count(),
                'closed' => Incident::query()->where('reported_by', $officer->id)->where(fn (Builder $builder) => $builder->where('report_state', 'closed')->orWhere('status', 'resolved'))->count(),
            ],
            'data' => $items,
            'pagination' => [
                'page' => $page,
                'pageSize' => $pageSize,
                'totalItems' => $total,
                'totalPages' => max(1, (int) ceil($total / $pageSize)),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function show(Incident $incident): array
    {
        $incident->load(['manifest.passengers', 'attachments', 'events', 'responder', 'alert']);

        return $this->contract($incident, true);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function create(array $payload, Officer $officer, Request $request): Incident
    {
        return DB::transaction(function () use ($payload, $officer, $request): Incident {
            if (! empty($payload['clientReportId'])) {
                $existing = Incident::query()->where('client_report_id', $payload['clientReportId'])->first();

                if ($existing) {
                    return $existing->load(['manifest.passengers', 'attachments', 'events', 'alert']);
                }
            }

            $context = $this->buildReportContext($payload, $officer);
            $incident = $this->storeIncident($payload, $officer, $context);

            $this->recordCreatedEvent($incident, $officer);
            $this->storeEvidence($incident, $payload, $officer);

            if ($context['vehicleLevel'] && ! $context['offline']) {
                $this->escalateReport($incident, $context);
            }

            $this->audit->record($officer, 'field.report_filed', 'incident', $incident->id, 'Filed report '.$incident->incident_number, $context['offline'] ? 'warning' : 'done', ['offline' => $context['offline']], $request);

            return $incident->fresh(['manifest.passengers', 'attachments', 'events', 'alert']);
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function buildReportContext(array $payload, Officer $officer): array
    {
        $manifestContext = $this->resolveManifestContext($payload);
        $category = (string) ($payload['category'] ?? $payload['type'] ?? 'other');
        $severity = (string) ($payload['severity'] ?? 'medium');
        $offline = (bool) ($payload['saveOffline'] ?? false);
        $vehicleLevel = $this->isVehicleLevel($payload, $category, $severity);
        $manifestSnapshot = $this->manifestSnapshot(
            $manifestContext['manifest'],
            $manifestContext['roadManifest'],
            $manifestContext['hotelManifest'],
            $manifestContext['fieldCheck'],
        );
        $propertyName = $this->propertyNameFor($payload, $manifestContext, $manifestSnapshot);
        $room = $this->roomFor($payload, $manifestContext['fieldCheck']);
        $checkpoint = $this->checkpointFor($payload, $officer);
        $route = $this->routeFor($manifestContext['manifest'], $manifestContext['roadManifest']);
        $metadata = $this->buildReportMetadata($payload, $manifestContext, $checkpoint, $propertyName, $room, $vehicleLevel, $manifestSnapshot);

        return [
            ...$manifestContext,
            'category' => $category,
            'severity' => $severity,
            'offline' => $offline,
            'vehicleLevel' => $vehicleLevel,
            'reportState' => $this->reportStateFor($offline, $vehicleLevel),
            'status' => $this->initialReportStatus($offline, $vehicleLevel),
            'checkpoint' => $checkpoint,
            'route' => $route,
            'metadata' => $metadata,
            'propertyName' => $propertyName,
            'room' => $room,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function resolveManifestContext(array $payload): array
    {
        $manifestKey = isset($payload['manifestId']) ? (string) $payload['manifestId'] : null;
        $hotelPayload = $manifestKey !== null && str_starts_with($manifestKey, 'htl_')
            ? $this->hotelManifests->findById((int) substr($manifestKey, 4))
            : null;
        $hotelManifest = data_get($hotelPayload, 'manifest');
        $hotelManifest = is_array($hotelManifest) ? $hotelManifest : null;
        $resolved = $manifestKey !== null && $hotelManifest === null
            ? $this->manifests->resolve($manifestKey)
            : null;
        $manifest = $resolved instanceof Manifest ? $resolved : null;
        $roadManifest = $resolved instanceof RoadManifest ? $resolved : null;
        $vehicle = $roadManifest?->trip->vehicle;

        return [
            'manifest' => $manifest,
            'roadManifest' => $roadManifest,
            'hotelManifest' => $hotelManifest,
            'fieldCheck' => isset($payload['fieldCheckId']) ? FieldCheck::query()->find((string) $payload['fieldCheckId']) : null,
            'hasManifest' => $manifest !== null || $roadManifest !== null,
            'manifestId' => $manifest?->id,
            'manifestMode' => $manifest?->mode,
            'vehicleRegistration' => $manifest?->vehicle_registration,
            'vehicleName' => $vehicle?->name,
            'vehicleTypeName' => $vehicle?->type,
            'vehiclePlate' => $vehicle?->plate_no,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function isVehicleLevel(array $payload, string $category, string $severity): bool
    {
        if ((bool) ($payload['escalateToOps'] ?? false)) {
            return true;
        }

        if ($severity === 'critical') {
            return true;
        }

        return in_array($category, ['overloading_unmanifested', 'vehicle_evaded_stop', 'security_threat_distress'], true);
    }

    private function reportStateFor(bool $offline, bool $vehicleLevel): string
    {
        if ($offline) {
            return 'queued';
        }

        return $vehicleLevel ? 'escalated' : 'open';
    }

    private function initialReportStatus(bool $offline, bool $vehicleLevel): string
    {
        if ($offline) {
            return 'unsig';
        }

        return $vehicleLevel ? 'in_progress' : 'acknowledged';
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $manifestContext
     * @param  array<string, mixed>|null  $manifestSnapshot
     */
    private function propertyNameFor(array $payload, array $manifestContext, ?array $manifestSnapshot): ?string
    {
        if (! empty($payload['propertyName'])) {
            return (string) $payload['propertyName'];
        }

        $manifest = $manifestContext['manifest'];

        if ($manifest instanceof Manifest && $manifest->mode === 'hospitality') {
            return $manifest->operator;
        }

        $hotelName = data_get($manifestContext['hotelManifest'], 'hotelName');

        if (is_string($hotelName) && $hotelName !== '') {
            return $hotelName;
        }

        $operator = data_get($manifestSnapshot, 'operator');

        return is_string($operator) ? $operator : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function roomFor(array $payload, ?FieldCheck $fieldCheck): ?string
    {
        $room = $payload['room'] ?? $payload['seat'] ?? $this->roomFromCheck($fieldCheck, $payload);

        return is_scalar($room) ? (string) $room : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function checkpointFor(array $payload, Officer $officer): string
    {
        return (string) ($payload['checkpoint'] ?? $payload['place'] ?? $payload['location'] ?? data_get($officer, 'dutyPoint.name') ?? 'Checkpoint');
    }

    private function routeFor(?Manifest $manifest, ?RoadManifest $roadManifest): ?string
    {
        if ($manifest !== null) {
            return $manifest->route_origin.' → '.$manifest->route_destination;
        }

        if ($roadManifest === null) {
            return null;
        }

        $origin = data_get($roadManifest, 'trip.from') ?? data_get($roadManifest, 'trip.departureRegion.name');
        $destination = data_get($roadManifest, 'trip.to') ?? data_get($roadManifest, 'trip.destinationRegion.name');
        $route = trim(($origin ?? '').' → '.($destination ?? ''), ' →');

        return $route === '' ? null : $route;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $manifestContext
     * @param  array<string, mixed>|null  $manifestSnapshot
     * @return array<string, mixed>
     */
    private function buildReportMetadata(array $payload, array $manifestContext, string $checkpoint, ?string $propertyName, ?string $room, bool $vehicleLevel, ?array $manifestSnapshot): array
    {
        $metadata = [
            'seat' => $payload['seat'] ?? null,
            'seatId' => $payload['seatId'] ?? null,
            'room' => $room,
            'fieldCheckId' => $payload['fieldCheckId'] ?? null,
            'localId' => $payload['localId'] ?? null,
            'offline' => (bool) ($payload['saveOffline'] ?? false),
            'actionTaken' => $payload['actionTaken'] ?? null,
            'vehicleType' => $payload['vehicleType'] ?? $this->reportVehicleType($manifestContext),
            'subjectName' => $payload['subjectName'] ?? null,
            'checkpoint' => $checkpoint,
            'propertyName' => $propertyName,
            'scope' => $vehicleLevel && $manifestContext['hasManifest'] ? 'vehicle' : 'incident',
        ];

        if ($manifestSnapshot !== null) {
            $metadata['manifest'] = $manifestSnapshot;
        }

        return $metadata;
    }

    /**
     * @param  array<string, mixed>  $manifestContext
     */
    private function reportVehicleType(array $manifestContext): ?string
    {
        $manifest = $manifestContext['manifest'];

        if ($manifest instanceof Manifest) {
            return $manifest->mode === 'hospitality' ? null : ($manifest->vehicle_type ?? $manifest->operator);
        }

        if ($manifestContext['roadManifest'] instanceof RoadManifest) {
            return $manifestContext['vehicleName'] ?? $manifestContext['vehicleTypeName'];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $context
     */
    private function storeIncident(array $payload, Officer $officer, array $context): Incident
    {
        return Incident::create([
            'id' => 'inc_'.Str::lower((string) Str::ulid()),
            'incident_number' => $this->nextIncidentNumber(),
            'title' => $payload['title'] ?? Str::headline((string) $context['category']).' report',
            'type' => $context['category'],
            'category' => $context['category'],
            'severity' => $context['severity'],
            'status' => $context['status'],
            'report_state' => $context['reportState'],
            'summary' => $payload['note'] ?? $payload['summary'] ?? null,
            'manifest_id' => $context['manifestId'],
            'alert_id' => null,
            'watchlist_entry_id' => $payload['watchlistEntryId'] ?? null,
            'location' => $context['checkpoint'],
            'duty_point_id' => $payload['dutyPointId'] ?? $officer->duty_point_id,
            'state_code' => $officer->state_code,
            'lga_id' => $officer->lga_id,
            'reporter_name' => $officer->full_name,
            'reported_by' => $officer->id,
            'responder_officer_id' => $payload['assigneeId'] ?? null,
            'reported_at' => now(),
            'occurred_at' => isset($payload['occurredAt']) ? Carbon::parse($payload['occurredAt']) : now(),
            'gps_latitude' => $payload['gpsLatitude'] ?? null,
            'gps_longitude' => $payload['gpsLongitude'] ?? null,
            'linked_vehicle' => $payload['linkedVehicle'] ?? $context['vehicleRegistration'] ?? $context['vehiclePlate'],
            'client_report_id' => $payload['clientReportId'] ?? null,
            'signed_at' => $context['offline'] ? null : now(),
            'signed_by' => $context['offline'] ? null : $officer->id,
            'metadata' => $context['metadata'],
        ]);
    }

    private function recordCreatedEvent(Incident $incident, Officer $officer): void
    {
        IncidentEvent::create([
            'incident_id' => $incident->id,
            'event_type' => 'created',
            'description' => 'Report filed by '.$officer->full_name.'.',
            'actor_name' => $officer->full_name,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function storeEvidence(Incident $incident, array $payload, Officer $officer): void
    {
        foreach ((array) ($payload['evidence'] ?? []) as $evidence) {
            if (! is_array($evidence) || empty($evidence['fileUrl'])) {
                continue;
            }

            $this->createAttachment($incident, [
                'type' => $evidence['type'] ?? 'photo',
                'fileUrl' => $evidence['fileUrl'],
                'fileSize' => $evidence['fileSize'] ?? null,
                'durationSeconds' => $evidence['durationSeconds'] ?? null,
            ], $officer);
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function escalateReport(Incident $incident, array $context): void
    {
        $subjectId = $context['manifestId'];
        $mode = $context['manifestMode'];

        if ($context['roadManifest'] !== null) {
            $subjectId ??= 'road_'.$context['roadManifest']->id;
            $mode ??= 'road';
        }

        $subjectId ??= $incident->id;

        $alert = Alert::create([
            'id' => 'al_'.Str::lower((string) Str::ulid()),
            'alert_number' => $this->nextAlertNumber(),
            'type' => 'critical',
            'title' => $incident->title,
            'summary' => $incident->summary,
            'subject_type' => $context['hasManifest'] ? 'vehicle' : 'incident',
            'subject_id' => $subjectId,
            'manifest_id' => $context['manifestId'],
            'confidence' => null,
            'mode' => $mode,
            'route' => $context['route'],
            'duty_point_id' => $incident->duty_point_id,
            'state_code' => $incident->state_code,
            'lga_id' => $incident->lga_id,
            'status' => 'escalated',
            'sla_seconds' => 120,
            'detected_at' => now(),
            'verified_at' => now(),
            'match_rule' => $context['hasManifest'] ? 'Field vehicle report' : 'Field incident report',
            'metadata' => [
                'incidentId' => $incident->id,
                'source' => 'field_report',
                'scope' => $context['hasManifest'] ? 'vehicle' : 'incident',
                'category' => $context['category'],
            ],
        ]);

        $hold = $this->holdActiveCheck($incident, $context, $alert);

        $incident->forceFill([
            'alert_id' => $alert->id,
            'metadata' => array_merge($incident->metadata ?? [], [
                'alertId' => $alert->id,
                'alertNumber' => $alert->alert_number,
                'hold' => $hold,
            ]),
        ])->save();
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>|null
     */
    private function holdActiveCheck(Incident $incident, array $context, Alert $alert): ?array
    {
        $manifest = $context['manifest'];

        if (! $manifest instanceof Manifest) {
            return null;
        }

        $activeCheck = FieldCheck::query()
            ->where('manifest_id', $manifest->id)
            ->whereIn('status', ['in_progress', 'ready', 'on_hold'])
            ->latest('started_at')
            ->first();

        if ($activeCheck === null) {
            return null;
        }

        $activeCheck->forceFill([
            'status' => 'on_hold',
            'hold_at' => $activeCheck->hold_at ?? now(),
            'hold_reason' => $context['category'],
            'ops_alert_reference' => $alert->alert_number,
            'incident_id' => $incident->id,
        ])->save();

        return [
            'held' => true,
            'checkId' => $activeCheck->id,
            'heldAt' => $activeCheck->hold_at?->toIso8601String(),
            'reason' => $context['category'],
            'opsAlertReference' => $alert->alert_number,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $reports
     * @return array<string, mixed>
     */
    public function sync(array $reports, Officer $officer, Request $request): array
    {
        $synced = [];

        foreach ($reports as $report) {
            if (! is_array($report)) {
                continue;
            }

            $localId = $report['localId'] ?? $report['clientReportId'] ?? null;
            $payload = $report['payload'] ?? $report;
            $payload['clientReportId'] ??= $localId;
            $payload['saveOffline'] = false;
            $incident = $this->create($payload, $officer, $request);
            $synced[] = [
                'localId' => $localId,
                'incidentId' => $incident->id,
                'incidentNumber' => $incident->incident_number,
                'reportState' => $incident->report_state,
            ];
        }

        return ['synced' => $synced, 'count' => count($synced)];
    }

    /**
     * @return array<string, mixed>
     */
    public function addNote(Incident $incident, string $note, Officer $officer, Request $request): array
    {
        IncidentEvent::create([
            'incident_id' => $incident->id,
            'event_type' => 'note',
            'description' => $note,
            'actor_name' => $officer->full_name,
        ]);
        $this->audit->record($officer, 'field.report_note', 'incident', $incident->id, 'Added note to report '.$incident->incident_number, 'done', [], $request);

        return $this->show($incident->fresh());
    }

    /**
     * @return array<string, mixed>
     */
    public function sign(Incident $incident, Officer $officer, Request $request): array
    {
        $incident->forceFill([
            'signed_at' => now(),
            'signed_by' => $officer->id,
            'status' => $incident->status === 'unsig' ? 'acknowledged' : $incident->status,
            'report_state' => $incident->report_state === 'queued' ? 'open' : $incident->report_state,
        ])->save();

        IncidentEvent::create([
            'incident_id' => $incident->id,
            'event_type' => 'signed',
            'description' => 'Report signed and locked by '.$officer->full_name,
            'actor_name' => $officer->full_name,
        ]);
        $this->audit->record($officer, 'field.report_signed', 'incident', $incident->id, 'Signed report '.$incident->incident_number, 'done', [], $request);

        return $this->show($incident->fresh());
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function addAttachment(Incident $incident, array $payload, Officer $officer, Request $request): IncidentAttachment
    {
        $attachment = $this->createAttachment($incident, $payload, $officer);
        IncidentEvent::create([
            'incident_id' => $incident->id,
            'event_type' => 'evidence_added',
            'description' => 'Evidence added: '.$attachment->attachment_type,
            'actor_name' => $officer->full_name,
        ]);
        $this->audit->record($officer, 'field.report_evidence', 'incident', $incident->id, 'Added evidence to '.$incident->incident_number, 'done', [], $request);

        return $attachment;
    }

    /**
     * @return array<string, mixed>
     */
    public function meta(): array
    {
        $incidentTypes = [
            ['key' => 'unregistered_manifest', 'label' => 'Unregistered manifest', 'description' => 'A commercial vehicle is carrying passengers without a manifest.', 'appliesTo' => ['road']],
            ['key' => 'suspicious_person', 'label' => 'Suspicious person', 'description' => 'A person at the checkpoint needs further investigation.', 'appliesTo' => ['road', 'hospitality']],
            ['key' => 'document_nin_fraud', 'label' => 'Document / NIN fraud', 'description' => 'A document, ID or NIN appears fraudulent or mismatched.', 'appliesTo' => ['road', 'hospitality']],
            ['key' => 'watchlist_hit', 'label' => 'Watchlist hit', 'description' => 'A passenger or guest matches a watchlist entry.', 'appliesTo' => ['road', 'hospitality']],
            ['key' => 'overloading_unmanifested', 'label' => 'Overloading / unmanifested', 'description' => 'The vehicle is overloaded or carries unmanifested passengers.', 'appliesTo' => ['road']],
            ['key' => 'vehicle_evaded_stop', 'label' => 'Vehicle evaded stop', 'description' => 'A vehicle bypassed or fled a checkpoint without inspection.', 'appliesTo' => ['road']],
            ['key' => 'security_threat_distress', 'label' => 'Security threat / distress', 'description' => 'A security threat, distress call or immediate danger at the post.', 'appliesTo' => ['road', 'hospitality']],
        ];

        return [
            'incidentTypes' => $incidentTypes,
            'incidentCategories' => $incidentTypes,
            'severities' => [
                ['key' => 'low', 'label' => 'Low'],
                ['key' => 'medium', 'label' => 'Medium'],
                ['key' => 'high', 'label' => 'High'],
                ['key' => 'critical', 'label' => 'Critical'],
            ],
            'evidenceTypes' => [
                ['key' => 'photo', 'label' => 'Photo'],
                ['key' => 'id_image', 'label' => 'ID image'],
                ['key' => 'document', 'label' => 'Document'],
                ['key' => 'audio', 'label' => 'Audio recording'],
                ['key' => 'voice_note', 'label' => 'Voice note'],
            ],
            'subjectTypes' => [
                ['key' => 'passenger', 'label' => 'Passenger'],
                ['key' => 'guest', 'label' => 'Guest'],
                ['key' => 'vehicle', 'label' => 'Vehicle'],
                ['key' => 'property', 'label' => 'Property'],
                ['key' => 'other', 'label' => 'Other'],
            ],
            'flagReasons' => $this->keyedOptions((array) config('emf.field.flag_reasons', [])),
            'escalationCategories' => $this->keyedOptions((array) config('emf.field.escalation_categories', [])),
            'escalationTypes' => $this->keyedOptions((array) config('emf.field.escalation_categories', [])),
            'escalationActions' => $this->keyedOptions((array) config('emf.field.escalation_actions', [])),
            'escalationInstructions' => [
                'road' => 'Keep the vehicle at the checkpoint and the seat in sight until the ops room takes over.',
                'hospitality' => 'Keep the guest at the front desk where you can see them until the ops room takes over. Do not let the guest leave the property or return to the room alone.',
            ],
            'clearOutcomes' => [
                ['key' => 'cleared', 'label' => 'Resolved / cleared'],
                ['key' => 'guest_not_found', 'label' => 'Guest not found'],
                ['key' => 'interrupted', 'label' => 'Interrupted'],
                ['key' => 'withdrawn', 'label' => 'Withdrawn'],
            ],
            'reportFields' => [
                'required' => ['category', 'severity', 'occurredAt', 'note', 'checkpoint'],
                'optional' => ['title', 'manifestId', 'linkedVehicle', 'vehicleType', 'subjectName', 'checkpoint', 'place', 'seat', 'room', 'propertyName', 'gpsLatitude', 'gpsLongitude', 'evidence', 'escalateToOps'],
            ],
        ];
    }

    /**
     * @param  array<string, string>  $options
     * @return list<array{key: string, label: string}>
     */
    private function keyedOptions(array $options): array
    {
        $result = [];

        foreach ($options as $key => $label) {
            $result[] = ['key' => (string) $key, 'label' => (string) $label];
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function createAttachment(Incident $incident, array $payload, Officer $officer): IncidentAttachment
    {
        $url = (string) ($payload['fileUrl'] ?? '');

        if ($url === '') {
            throw NpisApiException::validation('Provide evidence fileUrl or upload a file.', ['file' => 'Required']);
        }

        $type = (string) ($payload['type'] ?? 'photo');
        if (! in_array($type, ['photo', 'id_image', 'document', 'audio', 'voice_note'], true)) {
            $type = 'photo';
        }

        return IncidentAttachment::create([
            'id' => 'att_'.Str::lower((string) Str::ulid()),
            'incident_id' => $incident->id,
            'attachment_type' => $type,
            'file_url' => $url,
            'file_size' => $payload['fileSize'] ?? null,
            'duration_seconds' => $payload['durationSeconds'] ?? null,
            'uploaded_by' => $officer->id,
            'metadata' => $payload['metadata'] ?? [],
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $hotelManifest
     * @return array<string, mixed>|null
     */
    private function manifestSnapshot(?Manifest $manifest, ?RoadManifest $roadManifest, ?array $hotelManifest, ?FieldCheck $fieldCheck): ?array
    {
        if ($manifest !== null) {
            return [
                'manifestId' => $manifest->id,
                'manifestNumber' => $manifest->manifest_number,
                'vehicleRegistration' => $manifest->vehicle_registration,
                'mode' => $manifest->mode,
                'operator' => $manifest->operator,
                'vehicleType' => $manifest->vehicle_type,
                'propertyType' => $manifest->property_type,
            ];
        }

        if ($roadManifest !== null) {
            $roadManifest->loadMissing(['trip.vehicle', 'trip.transitCompany']);
            $vehicle = data_get($roadManifest, 'trip.vehicle');

            return [
                'manifestId' => 'road_'.$roadManifest->id,
                'manifestNumber' => data_get($roadManifest, 'trip.uuid'),
                'vehicleRegistration' => data_get($vehicle, 'plate_no'),
                'mode' => 'road',
                'operator' => data_get($roadManifest, 'trip.transitCompany.name') ?? data_get($vehicle, 'company.name'),
                'vehicleType' => data_get($vehicle, 'name') ?? data_get($vehicle, 'type'),
                'propertyType' => null,
            ];
        }

        if ($hotelManifest !== null) {
            return [
                'manifestId' => 'htl_'.($hotelManifest['id'] ?? ''),
                'manifestNumber' => $hotelManifest['manifestNumber'] ?? null,
                'vehicleRegistration' => null,
                'mode' => 'hospitality',
                'operator' => $hotelManifest['hotelName'] ?? null,
                'vehicleType' => null,
                'propertyType' => $hotelManifest['category'] ?? null,
            ];
        }

        $checkManifest = data_get($fieldCheck, 'metadata.manifest');

        if (! is_array($checkManifest)) {
            return null;
        }

        return [
            'manifestId' => $checkManifest['manifestId'] ?? null,
            'manifestNumber' => $checkManifest['manifestNumber'] ?? null,
            'vehicleRegistration' => $checkManifest['vehicleRegistration'] ?? null,
            'mode' => $checkManifest['mode'] ?? null,
            'operator' => $checkManifest['operator'] ?? null,
            'vehicleType' => $checkManifest['vehicleType'] ?? null,
            'propertyType' => $checkManifest['propertyType'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function roomFromCheck(?FieldCheck $fieldCheck, array $payload): ?string
    {
        if ($fieldCheck === null || empty($payload['seatId'])) {
            return null;
        }

        $room = FieldCheckSeat::query()
            ->where('field_check_id', $fieldCheck->id)
            ->whereKey((string) $payload['seatId'])
            ->value('seat');

        return is_string($room) ? $room : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function contract(Incident $incident, bool $detail = false): array
    {
        $metadata = $incident->metadata ?? [];
        $manifest = $incident->manifest;
        $manifestPayload = $this->contractManifest($incident, $metadata, $detail);
        $propertyName = $this->contractPropertyName($metadata, $manifest, $manifestPayload);

        $data = [
            'reportId' => $incident->id,
            'reportNumber' => $incident->incident_number,
            'incidentNumber' => $incident->incident_number,
            'title' => $incident->title,
            'category' => $incident->category,
            'type' => $incident->type,
            'severity' => $incident->severity,
            'status' => $this->contractStatus($incident),
            'reportState' => $incident->report_state,
            'statusLabel' => $this->statusLabelFor((string) $incident->report_state),
            'summary' => $incident->summary,
            'reportSummary' => $incident->summary ?? $incident->title,
            'location' => $incident->location,
            'checkpoint' => $metadata['checkpoint'] ?? $incident->location,
            'place' => $metadata['checkpoint'] ?? $incident->location,
            'vehicle' => $incident->linked_vehicle,
            'vehicleType' => $this->contractVehicleType($metadata, $manifest, $manifestPayload),
            'propertyType' => data_get($manifest, 'property_type') ?? data_get($manifestPayload, 'propertyType'),
            'subjectName' => $this->contractSubjectName($metadata, $manifest),
            'propertyName' => $propertyName,
            'hotelName' => $propertyName,
            'hotel' => $propertyName !== null ? [
                'hotelId' => EmfFieldHotelService::hotelId($propertyName),
                'name' => $propertyName,
                'address' => data_get($manifestPayload, 'property.address') ?? $incident->location,
            ] : null,
            'seat' => $metadata['seat'] ?? null,
            'room' => $this->contractRoom($metadata, $detail),
            'scope' => $metadata['scope'] ?? 'incident',
            'alertId' => $incident->alert_id,
            'alertNumber' => $incident->alert?->alert_number,
            'hold' => $metadata['hold'] ?? null,
            'signedAt' => $incident->signed_at?->toIso8601String(),
            'signedBy' => $incident->signed_by,
            'reportedAt' => $incident->reported_at->toIso8601String(),
            'occurredAt' => $incident->occurred_at?->toIso8601String(),
            'savedOffline' => $incident->report_state === 'queued',
            'manifest' => $manifestPayload,
            'evidenceCount' => $incident->attachments->count(),
            'locked' => $incident->signed_at !== null,
            'actions' => $incident->signed_at === null ? ['sign', 'add_note', 'add_evidence'] : ['add_note', 'add_evidence'],
        ];

        if ($detail) {
            $this->attachDetail($incident, $data);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>|null
     */
    private function contractManifest(Incident $incident, array $metadata, bool $detail): ?array
    {
        $manifest = $incident->manifest;

        if ($manifest !== null) {
            return [
                'manifestId' => $manifest->id,
                'manifestNumber' => $manifest->manifest_number,
                'vehicleRegistration' => $manifest->vehicle_registration,
                'mode' => $manifest->mode,
                'operator' => $manifest->operator,
                'vehicleType' => $manifest->vehicle_type,
                'propertyType' => $manifest->property_type,
            ];
        }

        $snapshot = is_array($metadata['manifest'] ?? null) ? $metadata['manifest'] : null;

        if ($snapshot !== null) {
            return $snapshot;
        }

        if (! $detail || empty($metadata['fieldCheckId'])) {
            return null;
        }

        $checkManifest = data_get(FieldCheck::query()->find((string) $metadata['fieldCheckId']), 'metadata.manifest');

        if (! is_array($checkManifest)) {
            return null;
        }

        return [
            'manifestId' => $checkManifest['manifestId'] ?? null,
            'manifestNumber' => $checkManifest['manifestNumber'] ?? null,
            'vehicleRegistration' => $checkManifest['vehicleRegistration'] ?? null,
            'mode' => $checkManifest['mode'] ?? null,
            'operator' => $checkManifest['operator'] ?? null,
            'vehicleType' => $checkManifest['vehicleType'] ?? null,
            'propertyType' => $checkManifest['propertyType'] ?? null,
        ];
    }

    private function contractStatus(Incident $incident): string
    {
        if ($incident->signed_at !== null && $incident->status === 'unsig') {
            return 'acknowledged';
        }

        return $incident->status;
    }

    private function statusLabelFor(string $reportState): string
    {
        return match ($reportState) {
            'queued', 'saved_offline' => 'Saved offline',
            'escalated' => 'Escalated to Ops',
            'under_investigation' => 'Under investigation',
            'signing' => 'Signing',
            'closed' => 'Closed',
            default => 'Open',
        };
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @param  array<string, mixed>|null  $manifestPayload
     */
    private function contractVehicleType(array $metadata, ?Manifest $manifest, ?array $manifestPayload): ?string
    {
        if (! empty($metadata['vehicleType'])) {
            return (string) $metadata['vehicleType'];
        }

        if (data_get($manifestPayload, 'mode') === 'hospitality') {
            return null;
        }

        $type = data_get($manifest, 'vehicle_type') ?? data_get($manifest, 'operator') ?? data_get($manifestPayload, 'vehicleType');

        return is_string($type) && $type !== '' ? $type : null;
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function contractSubjectName(array $metadata, ?Manifest $manifest): ?string
    {
        if (! empty($metadata['subjectName'])) {
            return (string) $metadata['subjectName'];
        }

        if ($manifest === null || empty($metadata['seat'])) {
            return null;
        }

        $name = data_get($manifest->passengers->firstWhere('seat', $metadata['seat']), 'full_name');

        return is_string($name) ? $name : null;
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @param  array<string, mixed>|null  $manifestPayload
     */
    private function contractPropertyName(array $metadata, ?Manifest $manifest, ?array $manifestPayload): ?string
    {
        if (! empty($metadata['propertyName'])) {
            return (string) $metadata['propertyName'];
        }

        $operator = data_get($manifestPayload, 'operator');

        if (is_string($operator) && $operator !== '') {
            return $operator;
        }

        if ($manifest !== null && $manifest->mode === 'hospitality') {
            return $manifest->operator;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function contractRoom(array $metadata, bool $detail): ?string
    {
        $room = $metadata['room'] ?? $metadata['seat'] ?? null;

        if ($room !== null) {
            return (string) $room;
        }

        if (! $detail || empty($metadata['fieldCheckId']) || empty($metadata['seatId'])) {
            return null;
        }

        $check = FieldCheck::query()->find((string) $metadata['fieldCheckId']);

        if ($check === null) {
            return null;
        }

        $seatRoom = FieldCheckSeat::query()
            ->where('field_check_id', $check->id)
            ->whereKey((string) $metadata['seatId'])
            ->value('seat');

        return is_string($seatRoom) ? $seatRoom : null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function attachDetail(Incident $incident, array &$data): void
    {
        $data['whatHappened'] = $incident->summary;
        $data['evidence'] = $incident->attachments->map(function (IncidentAttachment $attachment): array {
            $url = URL::temporarySignedRoute('emf.field.media.attachment', now()->addMinutes(30), ['attachment' => $attachment->id]);

            return [
                'attachmentId' => $attachment->id,
                'type' => $attachment->attachment_type,
                'name' => Str::headline($attachment->attachment_type).' '.$attachment->id,
                'fileName' => $attachment->id,
                'fileUrl' => $url,
                'url' => $url,
                'downloadUrl' => $url,
                'signedDownloadUrl' => $url,
                'fileSize' => $attachment->file_size,
                'durationSeconds' => $attachment->duration_seconds,
                'createdAt' => $attachment->created_at?->toIso8601String(),
            ];
        })->values()->all();
        $data['attachments'] = $data['evidence'];
        $data['timeline'] = $incident->events->sortBy('created_at')->map(fn (IncidentEvent $event): array => [
            'type' => $event->event_type,
            'label' => Str::headline($event->event_type),
            'description' => $event->description,
            'status' => null,
            'actor' => $event->actor_name,
            'at' => $event->created_at->toIso8601String(),
        ])->values()->all();
        $data['reportLink'] = $incident->incident_number;
        $data['vehicleAlert'] = $incident->alert ? [
            'alertId' => $incident->alert->id,
            'alertNumber' => $incident->alert->alert_number,
            'type' => $incident->alert->type,
            'status' => $incident->alert->status,
            'scope' => $incident->alert->subject_type,
            'detectedAt' => $incident->alert->detected_at?->toIso8601String(),
        ] : null;
    }

    private function nextIncidentNumber(): string
    {
        do {
            $number = 'INC-'.now()->format('Y').'-'.str_pad((string) (Incident::query()->count() + 1), 4, '0', STR_PAD_LEFT);
        } while (Incident::query()->where('incident_number', $number)->exists());

        return $number;
    }

    private function nextAlertNumber(): string
    {
        do {
            $number = 'AL-'.now()->format('y').'-'.str_pad((string) (Alert::query()->count() + 1), 5, '0', STR_PAD_LEFT);
        } while (Alert::query()->where('alert_number', $number)->exists());

        return $number;
    }
}
