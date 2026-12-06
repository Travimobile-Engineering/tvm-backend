<?php

namespace App\Services\Emf;

use App\Exceptions\NpisApiException;
use App\Models\Emf\Alert;
use App\Models\Emf\AlertAction;
use App\Models\Emf\AlertRead;
use App\Models\Emf\Incident;
use App\Models\Emf\IncidentEvent;
use App\Models\Emf\Officer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class EmfAlertService
{
    public function __construct(private readonly EmfAuditService $audit) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array{data: list<array<string, mixed>>, pagination: array<string, int|string|null>, counts: array<string, int>, tabs: array{alerts: int, incidents: int}}
     */
    public function paginate(array $filters, Officer $officer): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $pageSize = min(100, max(1, (int) ($filters['pageSize'] ?? 25)));
        $cursor = $this->decodeCursor($filters['cursor'] ?? null);

        $base = $this->query($filters, $officer);

        if (! isset($filters['status'])) {
            $base->whereIn('status', (array) config('emf.console.alert_active_statuses', []));
        }

        $total = (clone $base)->count();

        $query = $base;

        if ($cursor !== null) {
            $query->where(function (Builder $builder) use ($cursor): void {
                $builder->where('detected_at', '<', $cursor['detectedAt'])
                    ->orWhere(function (Builder $inner) use ($cursor): void {
                        $inner->where('detected_at', '=', $cursor['detectedAt'])->where('id', '<', $cursor['id']);
                    });
            });
            $page = 1;
        }

        $items = $query->with([
            'manifest',
            'watchlistEntry',
            'assignee',
            'dutyPoint',
            'reads' => fn ($builder) => $builder->where('officer_id', $officer->id),
        ])
            ->orderByDesc('detected_at')
            ->orderByDesc('id')
            ->when($cursor === null, fn (Builder $builder) => $builder->offset(($page - 1) * $pageSize))
            ->limit($pageSize + 1)
            ->get();

        $hasMore = $items->count() > $pageSize;
        $items = $items->take($pageSize);

        $nextCursor = null;

        if ($hasMore && $items->isNotEmpty()) {
            $last = $items->last();
            $nextCursor = $this->encodeCursor($last->detected_at->toIso8601String(), $last->id);
        }

        return [
            'data' => $items->map(fn (Alert $alert): array => $this->contract($alert, false, $officer))->values()->all(),
            'pagination' => [
                ...$this->pagination($page, $pageSize, $total),
                'nextCursor' => $nextCursor,
            ],
            'counts' => [
                ...$this->severityCounts($filters, $officer),
                'unread' => (clone $base)->whereDoesntHave('reads', fn (Builder $q) => $q->where('officer_id', $officer->id))->count(),
            ],
            'tabs' => $this->tabCounts($filters, $officer),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function show(Alert $alert, ?Officer $officer = null): array
    {
        $alert->load(['manifest.passengers', 'manifest.checks', 'watchlistEntry.documents', 'assignee', 'actions.actor', 'incident', 'dutyPoint']);
        $alert->loadMissing(['reads' => fn ($builder) => $builder->where('officer_id', $officer?->id)]);
        $data = $this->contract($alert, true, $officer);
        $data['checks'] = $alert->manifest?->checks->map(fn ($check): array => [
            'checkId' => $check->id,
            'type' => $check->type,
            'status' => $check->status,
            'result' => $check->result,
            'performedAt' => $check->performed_at->toIso8601String(),
        ])->values()->all() ?? [];
        $data['actions'] = $alert->actions->sortByDesc('created_at')->map(fn (AlertAction $action): array => [
            'action' => $action->action,
            'note' => $action->note,
            'reason' => $action->reason,
            'actor' => $action->actor->full_name ?? 'System',
            'createdAt' => $action->created_at->toIso8601String(),
        ])->values()->all();
        $data['manifestDetail'] = $alert->manifest ? [
            'manifestId' => $alert->manifest->id,
            'manifestNumber' => $alert->manifest->manifest_number,
            'mode' => $alert->manifest->mode,
            'operator' => $alert->manifest->operator,
            'route' => $alert->manifest->route_origin.' → '.$alert->manifest->route_destination,
            'vehicleRegistration' => $alert->manifest->vehicle_registration,
            'departedAt' => $alert->manifest->departed_at?->toIso8601String(),
            'expectedArrivalAt' => $alert->manifest->expected_arrival_at?->toIso8601String(),
            'passengers' => $alert->manifest->passengers->take(8)->map(fn ($passenger): array => [
                'fullName' => $passenger->full_name,
                'nin' => $passenger->nin,
                'seat' => $passenger->seat,
                'verdict' => $passenger->verdict,
            ])->values()->all(),
        ] : null;
        $data['incident'] = $alert->incident ? [
            'incidentId' => $alert->incident->id,
            'incidentNumber' => $alert->incident->incident_number,
            'status' => $alert->incident->status,
        ] : null;

        return $data;
    }

    public function acknowledge(Alert $alert, Officer $officer, Request $request): Alert
    {
        if (in_array($alert->status, ['dismissed', 'closed'], true)) {
            throw NpisApiException::make(409, 'INVALID_STATE', 'This alert is already closed.');
        }

        $alert->forceFill([
            'status' => 'acknowledged',
            'acknowledged_at' => $alert->acknowledged_at ?? now(),
            'assigned_officer_id' => $alert->assigned_officer_id ?? $officer->id,
            'responder_name' => $alert->responder_name ?? $officer->full_name,
        ])->save();

        $this->logAction($alert, $officer, 'acknowledged', null, null);

        return $alert->fresh();
    }

    public function dismiss(Alert $alert, Officer $officer, string $reason, ?string $note, Request $request): Alert
    {
        if (in_array($alert->status, ['dismissed', 'closed'], true)) {
            throw NpisApiException::make(409, 'INVALID_STATE', 'This alert is already closed.');
        }

        $alert->forceFill([
            'status' => 'dismissed',
            'resolution' => $note,
            'metadata' => array_merge($alert->metadata ?? [], ['dismissReason' => $reason]),
        ])->save();

        $this->logAction($alert, $officer, 'dismissed', $reason, $note);
        $this->audit->record($officer, 'alert.dismissed', 'alert', $alert->id, 'Dismissed '.$alert->alert_number.' as false positive', 'done', ['reason' => $reason], $request);

        return $alert->fresh();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function escalate(Alert $alert, Officer $officer, array $payload, Request $request): Alert
    {
        if ($alert->incident) {
            throw NpisApiException::make(409, 'INVALID_STATE', 'This alert has already been escalated.');
        }

        $incident = Incident::create([
            'id' => 'inc_'.Str::lower((string) Str::ulid()),
            'incident_number' => $this->nextIncidentNumber(),
            'title' => $alert->title,
            'type' => $alert->type,
            'severity' => $payload['severity'],
            'status' => empty($payload['assigneeId']) ? 'unsig' : 'assigned',
            'summary' => $payload['notes'] ?? $alert->summary,
            'manifest_id' => $alert->manifest_id,
            'alert_id' => $alert->id,
            'watchlist_entry_id' => $alert->watchlist_entry_id,
            'location' => $alert->route ?? 'Unknown location',
            'duty_point_id' => $alert->duty_point_id,
            'state_code' => $alert->state_code,
            'lga_id' => $alert->lga_id,
            'reporter_name' => $officer->full_name,
            'reported_by' => $officer->id,
            'responder_officer_id' => $payload['assigneeId'] ?? null,
            'reported_at' => now(),
            'metadata' => ['sourceAlert' => $alert->alert_number],
        ]);

        IncidentEvent::create([
            'incident_id' => $incident->id,
            'event_type' => 'created',
            'description' => 'Incident created from alert '.$alert->alert_number,
            'actor_name' => $officer->full_name,
        ]);

        $alert->forceFill([
            'status' => 'escalated',
            'acknowledged_at' => $alert->acknowledged_at ?? now(),
            'assigned_officer_id' => $payload['assigneeId'] ?? $alert->assigned_officer_id,
            'responder_name' => isset($payload['assigneeId']) ? Officer::query()->find($payload['assigneeId'])?->full_name : $alert->responder_name,
        ])->save();

        $this->logAction($alert, $officer, 'escalated', null, $payload['notes'] ?? null, ['incidentId' => $incident->id, 'severity' => $payload['severity']]);
        $this->audit->record($officer, 'alert.escalated', 'incident', $incident->id, 'Escalated '.$alert->alert_number.' to '.$incident->incident_number, 'done', [], $request);

        return $alert->fresh(['incident']);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function assign(Alert $alert, Officer $officer, array $payload, Request $request): Alert
    {
        $assignee = Officer::query()->find($payload['officerId']);

        if (! $assignee) {
            throw NpisApiException::make(404, 'NOT_FOUND', 'Officer not found.');
        }

        $alert->forceFill([
            'status' => 'assigned',
            'assigned_officer_id' => $assignee->id,
            'responder_name' => $assignee->full_name,
            'acknowledged_at' => $alert->acknowledged_at ?? now(),
        ])->save();

        if ($alert->incident) {
            $alert->incident->forceFill(['responder_officer_id' => $assignee->id, 'status' => 'assigned'])->save();
        }

        $this->logAction($alert, $officer, 'assigned', $payload['actionType'] ?? null, $payload['note'] ?? null, [
            'assigneeId' => $assignee->id,
            'assigneeName' => $assignee->full_name,
        ]);
        $this->audit->record($officer, 'alert.assigned', 'alert', $alert->id, 'Assigned '.$alert->alert_number.' to '.$assignee->full_name, 'done', [], $request);

        return $alert->fresh();
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function markAllRead(array $filters, Officer $officer): int
    {
        $query = $this->query($filters, $officer, false);

        if (! isset($filters['status'])) {
            $query->whereIn('status', (array) config('emf.console.alert_active_statuses', []));
        }

        $ids = (clone $query)->pluck('id')->all();
        $now = now();
        $count = 0;

        foreach (array_chunk($ids, 200) as $chunk) {
            foreach ($chunk as $id) {
                AlertRead::query()->updateOrCreate(
                    ['alert_id' => $id, 'officer_id' => $officer->id],
                    ['read_at' => $now],
                );
                $count++;
            }
        }

        return $count;
    }

    public function markRead(Alert $alert, Officer $officer): AlertRead
    {
        return AlertRead::query()->updateOrCreate(
            ['alert_id' => $alert->id, 'officer_id' => $officer->id],
            ['read_at' => now()],
        );
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{alerts: int, incidents: int}
     */
    private function tabCounts(array $filters, Officer $officer): array
    {
        $alertQuery = $this->query($filters, $officer, false);

        if (! isset($filters['status'])) {
            $alertQuery->whereIn('status', (array) config('emf.console.alert_active_statuses', []));
        }

        $from = match ($filters['period'] ?? '24h') {
            '7d' => now()->subDays(7),
            '30d' => now()->subDays(30),
            default => now()->subDay(),
        };

        return [
            'alerts' => (clone $alertQuery)->count(),
            'incidents' => Incident::query()
                ->where('state_code', $filters['stateCode'] ?? $officer->state_code)
                ->where('reported_at', '>=', $from)
                ->whereNotIn('status', ['resolved'])
                ->count(),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<Alert>
     */
    private function query(array $filters, Officer $officer, bool $applySeverity = true): Builder
    {
        $from = match ($filters['period'] ?? '24h') {
            '7d' => now()->subDays(7),
            '30d' => now()->subDays(30),
            default => now()->subDay(),
        };

        return Alert::query()
            ->where('state_code', $filters['stateCode'] ?? $officer->state_code)
            ->when($filters['lgaId'] ?? null, fn (Builder $q, string $lga) => $q->where('lga_id', $lga))
            ->when($filters['type'] ?? null, fn (Builder $q, string $type) => $q->where('type', $type))
            ->when($applySeverity && isset($filters['severity']), function (Builder $q) use ($filters): void {
                $severity = (string) $filters['severity'];
                $types = $this->typesForSeverity($severity);

                $q->where(function (Builder $inner) use ($types, $severity): void {
                    $inner->whereIn('type', $types)->orWhere('severity', $severity);
                });
            })
            ->when($filters['status'] ?? null, fn (Builder $q, string $status) => $q->where('status', $status))
            ->when($filters['mode'] ?? null, fn (Builder $q, string $mode) => $q->where('mode', $mode))
            ->when($filters['updatedSince'] ?? null, fn (Builder $q, string $since) => $q->where('updated_at', '>=', Carbon::parse($since)))
            ->where('detected_at', '>=', $from);
    }

    public function severity(Alert $alert): string
    {
        if (is_string($alert->severity) && $alert->severity !== '') {
            return $alert->severity;
        }

        return (string) config("emf.alert_severity_by_type.{$alert->type}", 'normal');
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, int>
     */
    private function severityCounts(array $filters, Officer $officer): array
    {
        $base = $this->query($filters, $officer, false);

        if (! isset($filters['status'])) {
            $base->whereIn('status', (array) config('emf.console.alert_active_statuses', []));
        }

        $counts = [];

        foreach (array_keys((array) config('emf.alert_severities', [])) as $severity) {
            $types = $this->typesForSeverity($severity);

            $counts[$severity] = (clone $base)->where(function (Builder $builder) use ($types, $severity): void {
                $builder->whereIn('type', $types)->orWhere('severity', $severity);
            })->count();
        }

        $counts['total'] = array_sum($counts);

        return $counts;
    }

    /**
     * @return list<string>
     */
    private function typesForSeverity(string $severity): array
    {
        return collect((array) config('emf.alert_severity_by_type', []))
            ->filter(fn (string $mapped): bool => $mapped === $severity)
            ->keys()
            ->values()
            ->all();
    }

    private function encodeCursor(string $detectedAt, string $id): string
    {
        return rtrim(strtr(base64_encode($detectedAt.'|'.$id), '+/', '-_'), '=');
    }

    /**
     * @return array{detectedAt: Carbon, id: string}|null
     */
    private function decodeCursor(?string $cursor): ?array
    {
        if ($cursor === null || trim($cursor) === '') {
            return null;
        }

        $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);

        if ($decoded === false || ! str_contains($decoded, '|')) {
            $normalized = strtr($cursor, '-_', '+/');
            $normalized .= str_repeat('=', (4 - strlen($normalized) % 4) % 4);
            $decoded = base64_decode($normalized, true);
        }

        if ($decoded === false || ! str_contains($decoded, '|')) {
            throw NpisApiException::validation('The alert cursor is invalid.', ['cursor' => $cursor]);
        }

        [$detectedAt, $id] = explode('|', $decoded, 2);

        try {
            $time = Carbon::parse($detectedAt);
        } catch (\Throwable) {
            throw NpisApiException::validation('The alert cursor is invalid.', ['cursor' => $cursor]);
        }

        return ['detectedAt' => $time, 'id' => $id];
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function logAction(Alert $alert, Officer $officer, string $action, ?string $reason, ?string $note, array $extra = []): void
    {
        AlertAction::create([
            'alert_id' => $alert->id,
            'action' => $action,
            'reason' => $reason,
            'note' => $note,
            'actor_id' => $officer->id,
            'metadata' => $extra,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function contract(Alert $alert, bool $detail = false, ?Officer $officer = null): array
    {
        $slaRemaining = max(0, $alert->sla_seconds - (int) $alert->detected_at->diffInSeconds($alert->acknowledged_at ?? now()));
        $subject = $alert->watchlistEntry;
        $latitude = $alert->latitude ?? data_get($alert, 'dutyPoint.latitude');
        $longitude = $alert->longitude ?? data_get($alert, 'dutyPoint.longitude');
        $read = $alert->relationLoaded('reads') && $alert->reads->isNotEmpty();

        $data = [
            'alertId' => $alert->id,
            'alertNumber' => $alert->alert_number,
            'type' => $alert->type,
            'severity' => $this->severity($alert),
            'title' => $alert->title,
            'summary' => $alert->summary,
            'confidence' => $alert->confidence,
            'mode' => $alert->mode,
            'route' => $alert->route,
            'location' => data_get($alert, 'dutyPoint.name') ?? $alert->route,
            'latitude' => $latitude !== null ? (float) $latitude : null,
            'longitude' => $longitude !== null ? (float) $longitude : null,
            'dutyPoint' => $alert->dutyPoint ? [
                'dutyPointId' => $alert->dutyPoint->id,
                'name' => $alert->dutyPoint->name,
                'type' => $alert->dutyPoint->type,
            ] : null,
            'status' => $alert->status,
            'read' => $read,
            'readAt' => $read ? $alert->reads->first()?->read_at?->toIso8601String() : null,
            'detectedAt' => $alert->detected_at->toIso8601String(),
            'ageSeconds' => max(0, (int) $alert->detected_at->diffInSeconds(now())),
            'verifiedAt' => $alert->verified_at?->toIso8601String(),
            'acknowledgedAt' => $alert->acknowledged_at?->toIso8601String(),
            'slaSeconds' => $alert->sla_seconds,
            'slaRemainingSeconds' => $slaRemaining,
            'slaLabel' => $alert->status === 'open' ? 'SLA '.sprintf('%02d:%02d', intdiv($slaRemaining, 60), $slaRemaining % 60) : null,
            'subject' => $subject ? [
                'watchlistEntryId' => $subject->id,
                'entryNumber' => $subject->entry_number,
                'fullName' => $subject->full_name,
                'nin' => $subject->nin,
                'phone' => $subject->phone,
                'risk' => $subject->risk,
                'reason' => $subject->reason,
                'source' => $subject->source,
                'expiresAt' => $subject->expires_at?->toIso8601String(),
            ] : null,
            'manifest' => $alert->manifest ? [
                'manifestId' => $alert->manifest->id,
                'manifestNumber' => $alert->manifest->manifest_number,
                'operator' => $alert->manifest->operator,
                'route' => $alert->manifest->route_origin.' → '.$alert->manifest->route_destination,
            ] : null,
            'responder' => $alert->assignee ? [
                'officerId' => $alert->assignee->id,
                'fullName' => $alert->assignee->full_name,
                'serviceNumber' => $alert->assignee->service_number,
            ] : null,
            'resolution' => $alert->resolution,
        ];

        if ($detail) {
            $data['enforcementActions'] = [
                ['action' => 'dismiss', 'label' => 'Dismiss as false positive'],
                ['action' => 'escalate', 'label' => 'Escalate to incident'],
                ['action' => 'assign', 'label' => 'Assign responder'],
            ];
        }

        return $data;
    }

    private function nextIncidentNumber(): string
    {
        $sequence = Incident::query()->count() + 1;

        do {
            $number = 'INC-26-'.str_pad((string) $sequence, 5, '0', STR_PAD_LEFT);
            $sequence++;
        } while (Incident::query()->where('incident_number', $number)->exists());

        return $number;
    }

    /**
     * @return array<string, int>
     */
    private function pagination(int $page, int $pageSize, int $total): array
    {
        return [
            'page' => $page,
            'pageSize' => $pageSize,
            'totalItems' => $total,
            'totalPages' => max(1, (int) ceil($total / $pageSize)),
        ];
    }
}
