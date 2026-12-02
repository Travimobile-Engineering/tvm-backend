<?php

namespace App\Services\Emf\Field;

use App\Exceptions\NpisApiException;
use App\Models\Emf\Alert;
use App\Models\Emf\AlertAction;
use App\Models\Emf\FieldCheckSeat;
use App\Models\Emf\Manifest as EmfManifest;
use App\Models\Emf\ManifestPassenger;
use App\Models\Emf\Officer;
use App\Models\Manifest as RoadManifest;
use App\Models\TripBookingPassenger;
use App\Services\Emf\EmfAuditService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class EmfFieldAlertService
{
    public function __construct(
        private readonly EmfAuditService $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function paginate(Officer $officer, array $filters): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $pageSize = min(100, max(1, (int) ($filters['pageSize'] ?? 25)));
        $tab = (string) ($filters['tab'] ?? 'active');
        $query = $this->query($officer, $filters, $tab);

        $total = (clone $query)->count();
        $items = $query->with(['manifest', 'watchlistEntry', 'assignee', 'actions', 'fieldCheckSeat.passenger', 'fieldCheckSeat.fieldCheck.manifest'])
            ->orderByDesc('detected_at')->offset(($page - 1) * $pageSize)->limit($pageSize)->get()
            ->map(fn (Alert $alert): array => $this->contract($alert))->all();

        return [
            'tab' => $tab,
            'counts' => [
                'active' => (clone $this->query($officer, $filters, 'active'))->count(),
                'resolved' => (clone $this->query($officer, $filters, 'resolved'))->count(),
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
    public function show(Alert $alert): array
    {
        $alert->load(['manifest.passengers', 'watchlistEntry', 'assignee', 'actions.actor', 'fieldCheckSeat.passenger', 'fieldCheckSeat.fieldCheck.manifest', 'incident']);

        return $this->contract($alert, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function acknowledge(Alert $alert, Officer $officer, bool $notifyPost, Request $request): array
    {
        if (in_array($alert->status, ['closed', 'dismissed'], true)) {
            throw NpisApiException::make(409, 'INVALID_STATE', 'This alert is already resolved.');
        }

        $alert->forceFill([
            'status' => 'acknowledged',
            'acknowledged_at' => $alert->acknowledged_at ?? now(),
            'assigned_officer_id' => $alert->assigned_officer_id ?? $officer->id,
            'responder_name' => $alert->responder_name ?? $officer->full_name,
            'alert_post' => $notifyPost ? ($officer->dutyPoint->name ?? 'Duty post') : $alert->alert_post,
        ])->save();

        AlertAction::create([
            'alert_id' => $alert->id,
            'action' => $notifyPost ? 'acknowledged_and_post_alerted' : 'acknowledged',
            'note' => $notifyPost ? 'Acknowledged and duty post alerted.' : 'Acknowledged by field officer.',
            'actor_id' => $officer->id,
            'metadata' => ['notifyPost' => $notifyPost],
        ]);
        $this->audit->record($officer, 'field.alert_acknowledged', 'alert', $alert->id, 'Acknowledged '.$alert->alert_number, 'done', [], $request);

        return $this->show($alert->fresh());
    }

    /**
     * @return array<string, mixed>
     */
    public function clear(Alert $alert, Officer $officer, string $outcome, ?string $note, Request $request): array
    {
        if (! in_array($outcome, ['cleared', 'interrupted', 'withdrawn'], true)) {
            throw NpisApiException::make(422, 'VALIDATION_FAILED', 'Choose a valid resolution outcome.', [
                'fields' => ['outcome' => 'Allowed: cleared, interrupted, withdrawn'],
            ]);
        }

        $alert->forceFill([
            'status' => 'closed',
            'field_outcome' => $outcome,
            'resolution' => $note ?? 'Resolved in the field app.',
            'acknowledged_at' => $alert->acknowledged_at ?? now(),
        ])->save();

        AlertAction::create([
            'alert_id' => $alert->id,
            'action' => 'cleared',
            'reason' => $outcome,
            'note' => $note,
            'actor_id' => $officer->id,
            'metadata' => ['outcome' => $outcome],
        ]);
        $this->audit->record($officer, 'field.alert_cleared', 'alert', $alert->id, 'Resolved '.$alert->alert_number.' as '.$outcome, 'done', [], $request);

        return $this->show($alert->fresh());
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<Alert>
     */
    private function query(Officer $officer, array $filters, string $tab): Builder
    {
        $query = Alert::query()
            ->where('state_code', $officer->state_code)
            ->when($filters['dutyPointId'] ?? $officer->duty_point_id, fn (Builder $builder, string $point) => $builder->where('duty_point_id', $point))
            ->when($filters['type'] ?? null, fn (Builder $builder, string $type) => $builder->where('type', $type))
            ->when($filters['search'] ?? null, function (Builder $builder, string $search): void {
                $like = '%'.$search.'%';
                $builder->where(fn (Builder $inner) => $inner->where('title', 'like', $like)->orWhere('alert_number', 'like', $like));
            });

        return $tab === 'resolved'
            ? $query->where(fn (Builder $builder) => $builder->whereIn('status', ['closed', 'dismissed'])->orWhereNotNull('field_outcome'))
            : $query->whereIn('status', ['open', 'acknowledged', 'assigned', 'escalated']);
    }

    /**
     * @return array<string, mixed>
     */
    private function contract(Alert $alert, bool $detail = false): array
    {
        $seat = $alert->fieldCheckSeat;
        $passenger = $seat?->passenger;
        $manifest = $alert->manifest ?? $seat?->fieldCheck?->manifest;
        $slaRemaining = max(0, $alert->sla_seconds - (int) $alert->detected_at->diffInSeconds($alert->acknowledged_at ?? now()));

        $data = [
            'alertId' => $alert->id,
            'alertNumber' => $alert->alert_number,
            'type' => $alert->type,
            'title' => $alert->title,
            'summary' => $alert->summary,
            'status' => $alert->status,
            'confidence' => $alert->confidence,
            'matchRule' => $alert->match_rule,
            'route' => $alert->route,
            'boardingPoint' => $alert->boarding_point,
            'mode' => $alert->mode,
            'alertPost' => $alert->alert_post,
            'fieldOutcome' => $alert->field_outcome,
            'detectedAt' => $alert->detected_at->toIso8601String(),
            'acknowledgedAt' => $alert->acknowledged_at?->toIso8601String(),
            'slaRemainingSeconds' => $slaRemaining,
            'slaLabel' => $alert->status === 'open' ? 'SLA '.sprintf('%02d:%02d', intdiv($slaRemaining, 60), $slaRemaining % 60) : null,
            'manifest' => $manifest ? $this->manifestContract($manifest) : null,
            'passenger' => $seat && $passenger ? $this->passengerContract($seat, $passenger) : null,
            'responder' => $alert->assignee ? [
                'officerId' => $alert->assignee->id,
                'fullName' => $alert->assignee->full_name,
            ] : null,
            'resolution' => $alert->resolution,
        ];

        if ($detail) {
            $data['timeline'] = $alert->actions->sortBy('created_at')->map(fn (AlertAction $action): array => [
                'action' => $action->action,
                'note' => $action->note,
                'reason' => $action->reason,
                'actor' => $action->actor->full_name ?? 'System',
                'at' => $action->created_at->toIso8601String(),
            ])->values()->all();
            $data['actions'] = $alert->status === 'open'
                ? ['acknowledge', 'clear', 'open_manifest']
                : ($alert->status === 'acknowledged' ? ['clear', 'open_manifest'] : ['open_manifest']);
            $data['incident'] = $alert->incident ? [
                'incidentId' => $alert->incident->id,
                'incidentNumber' => $alert->incident->incident_number,
                'status' => $alert->incident->status,
            ] : null;
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function manifestContract(EmfManifest|RoadManifest $manifest): array
    {
        if ($manifest instanceof RoadManifest) {
            $manifest->loadMissing(['trip.vehicle', 'trip.transitCompany', 'trip.departureRegion', 'trip.destinationRegion']);
            $trip = $manifest->trip;
            $origin = data_get($trip, 'from') ?? data_get($trip, 'departureRegion.name');
            $destination = data_get($trip, 'to') ?? data_get($trip, 'destinationRegion.name');

            return [
                'manifestId' => 'road_'.$manifest->id,
                'manifestNumber' => $trip?->uuid,
                'vehicleRegistration' => $trip?->vehicle?->plate_no,
                'operator' => data_get($trip, 'transitCompany.name') ?? data_get($trip, 'vehicle.name'),
                'mode' => 'road',
                'route' => trim(($origin ?? '').' → '.($destination ?? ''), ' →') ?: null,
            ];
        }

        return [
            'manifestId' => $manifest->id,
            'manifestNumber' => $manifest->manifest_number,
            'vehicleRegistration' => $manifest->vehicle_registration,
            'operator' => $manifest->operator,
            'mode' => $manifest->mode,
            'route' => $manifest->route_origin.' → '.$manifest->route_destination,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function passengerContract(FieldCheckSeat $seat, ManifestPassenger|TripBookingPassenger $passenger): array
    {
        $isEmfPassenger = $passenger instanceof ManifestPassenger;
        $snapshot = (array) ($seat->identity_snapshot ?? []);
        $name = $isEmfPassenger ? $passenger->full_name : ($snapshot['name'] ?? $passenger->name);
        $nin = $isEmfPassenger ? $passenger->nin : ($snapshot['nin'] ?? null);
        $phone = $isEmfPassenger ? $passenger->phone : ($snapshot['phone'] ?? $passenger->phone_number);
        $photoUrl = $isEmfPassenger ? $passenger->photo_url : ($snapshot['photoUrl'] ?? null);

        return [
            'passengerId' => $isEmfPassenger ? $passenger->id : 'pax_road_'.$seat->manifest_passenger_id,
            'seat' => $seat->seat,
            'fullName' => $name,
            'ninMasked' => $this->mask($nin),
            'phoneMasked' => $this->mask($phone),
            'boardingPoint' => $isEmfPassenger ? $passenger->boarding_point : null,
            'photoUrl' => $photoUrl,
            'risk' => $isEmfPassenger ? $passenger->watchlistEntry?->risk : null,
        ];
    }

    private function mask(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return str_repeat('•', max(0, strlen($value) - 4)).substr($value, -4);
    }
}
