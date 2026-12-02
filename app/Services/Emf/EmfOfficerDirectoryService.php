<?php

namespace App\Services\Emf;

use App\Exceptions\NpisApiException;
use App\Models\Emf\AccessGrant;
use App\Models\Emf\AuditEvent;
use App\Models\Emf\Device;
use App\Models\Emf\EmfRole;
use App\Models\Emf\Lga;
use App\Models\Emf\Officer;
use App\Models\Emf\OfficerSession;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class EmfOfficerDirectoryService
{
    private const STATUS_GROUPS = [
        'active' => ['on_duty', 'off_duty'],
        'invited' => ['pending_activation'],
        'suspended' => ['suspended'],
        'deactivated' => ['deactivated'],
    ];

    public function __construct(private readonly EmfAuditService $audit) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function directory(array $filters, Officer $viewer): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $pageSize = min(100, max(1, (int) ($filters['pageSize'] ?? 25)));
        $stateCode = (string) ($filters['stateCode'] ?? $viewer->state_code);

        $base = Officer::query()->where('state_code', $stateCode);
        $query = (clone $base)
            ->when($filters['status'] ?? null, fn (Builder $q, string $status) => $this->applyStatusFilter($q, $status))
            ->when($filters['role'] ?? null, fn (Builder $q, string $role) => $q->where('role', $role))
            ->when($filters['unit'] ?? null, fn (Builder $q, string $unit) => $q->where('unit', $unit))
            ->when($filters['lgaId'] ?? null, fn (Builder $q, string $lga) => $q->where('lga_id', $lga))
            ->when($filters['search'] ?? null, function (Builder $q, string $search): void {
                $like = '%'.$search.'%';
                $q->where(fn (Builder $inner) => $inner->where('full_name', 'like', $like)
                    ->orWhere('service_number', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('phone', 'like', $like)
                    ->orWhere('nin', 'like', $like));
            });

        $total = (clone $query)->count();
        $items = $query->with(['dutyPoint', 'lga', 'state'])->orderBy('full_name')
            ->offset(($page - 1) * $pageSize)->limit($pageSize)->get()
            ->map(fn (Officer $officer): array => $this->officerRow($officer))->all();

        return [
            'data' => $items,
            'stats' => [
                'total' => (clone $base)->count(),
                'active' => (clone $base)->whereIn('status', self::STATUS_GROUPS['active'])->count(),
                'suspended' => (clone $base)->where('status', 'suspended')->count(),
                'deactivated' => (clone $base)->where('status', 'deactivated')->count(),
                'suspendedOrDeactivated' => (clone $base)->whereIn('status', ['suspended', 'deactivated'])->count(),
                'invited' => (clone $base)->where('status', 'pending_activation')->count(),
                'onDuty' => (clone $base)->where('status', 'on_duty')->count(),
                'offDuty' => (clone $base)->where('status', 'off_duty')->count(),
            ],
            'filters' => [
                'roles' => EmfRole::query()->orderBy('name')->get()->map(fn (EmfRole $role): array => [
                    'key' => $role->role_key,
                    'label' => $role->name,
                    'category' => $role->category,
                ])->all(),
                'units' => (clone $base)->whereNotNull('unit')->distinct()->orderBy('unit')->pluck('unit')->all(),
                'lgas' => Lga::query()->where('state_code', $stateCode)->orderBy('name')->get(['id', 'name'])->toArray(),
                'statuses' => [
                    ['key' => 'active', 'label' => 'Active'],
                    ['key' => 'invited', 'label' => 'Invited'],
                    ['key' => 'suspended', 'label' => 'Suspended'],
                    ['key' => 'deactivated', 'label' => 'Deactivated'],
                    ['key' => 'on_duty', 'label' => 'On duty'],
                    ['key' => 'off_duty', 'label' => 'Off duty'],
                ],
            ],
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
    public function overview(Officer $officer): array
    {
        $officer->loadMissing(['dutyPoint', 'lga', 'state']);
        $activeGrant = $officer->grants()->where('status', 'active')->where('ends_at', '>', now())->latest('ends_at')->first();

        return [
            'officer' => $this->officerRow($officer),
            'personal' => [
                'rank' => $officer->rank,
                'serviceNumber' => $officer->service_number,
                'unit' => $officer->unit,
                'command' => $officer->state?->name,
                'email' => $officer->email,
                'phone' => $officer->phone,
                'addedAt' => $officer->created_at?->toIso8601String(),
            ],
            'account' => [
                'role' => $officer->role,
                'roleLabel' => $officer->roleLabel(),
                'reportsTo' => $officer->reports_to,
                'status' => $officer->status,
                'statusLabel' => $this->statusLabel($officer->status),
                'lastActiveAt' => $officer->last_active_at?->toIso8601String(),
                'activatedAt' => $officer->activated_at?->toIso8601String(),
            ],
            'assignment' => [
                'dutyPoint' => $officer->dutyPoint ? [
                    'dutyPointId' => $officer->dutyPoint->id,
                    'name' => $officer->dutyPoint->name,
                    'type' => $officer->dutyPoint->type,
                ] : null,
                'lgaName' => $officer->lga?->name,
                'stateName' => $officer->state?->name,
                'activeGrant' => $activeGrant ? $this->grantPeriod($activeGrant) : null,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function access(Officer $officer): array
    {
        $officer->loadMissing(['dutyPoint', 'lga', 'state']);
        $grants = $officer->grants()->with('template')->orderByDesc('starts_at')->get();
        $current = $grants->first(fn (AccessGrant $grant): bool => $grant->status === 'active' && $grant->ends_at->isFuture());

        return [
            'officer' => $this->officerRow($officer),
            'currentAssignment' => [
                'dutyPoint' => data_get($officer, 'dutyPoint.name') ?? data_get($current, 'scope'),
                'jurisdiction' => $officer->lga?->name,
                'stateName' => $officer->state?->name,
                'status' => $current ? 'active' : 'no_active_grant',
                'manifestModes' => data_get($current, 'modes') ?? [],
                'permissions' => $officer->permissions(),
                'accessValidity' => $current ? $this->grantPeriod($current) : null,
                'grantNumber' => data_get($current, 'grant_number'),
                'template' => data_get($current, 'template.name'),
            ],
            'accessHistory' => $grants->map(fn (AccessGrant $grant): array => [
                'grantId' => $grant->id,
                'grantNumber' => $grant->grant_number,
                'dutyPoint' => $grant->scope,
                'modes' => $grant->modes ?? [],
                'period' => $this->grantPeriod($grant),
                'status' => $this->grantStatus($grant),
                'template' => $grant->template?->name,
                'revokedReason' => $grant->revoke_reason,
            ])->values()->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function activity(Officer $officer, array $filters): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $pageSize = min(100, max(1, (int) ($filters['pageSize'] ?? 25)));
        $query = AuditEvent::query()
            ->where(fn (Builder $q) => $q->where('actor_id', $officer->id)
                ->orWhere(fn (Builder $inner) => $inner->where('target_type', 'officer')->where('target_id', $officer->id)))
            ->when($filters['type'] ?? null, function (Builder $q, string $type): void {
                $q->where('action', 'like', $type.'%');
            });

        $total = (clone $query)->count();
        $items = $query->orderByDesc('occurred_at')->offset(($page - 1) * $pageSize)->limit($pageSize)->get()
            ->map(fn (AuditEvent $event): array => [
                'activityId' => $event->id,
                'action' => $event->action,
                'type' => $this->activityType($event->action),
                'detail' => $event->detail,
                'result' => $event->result,
                'actor' => $event->actor_name,
                'at' => $event->occurred_at->toIso8601String(),
            ])->values()->all();

        return [
            'officer' => $this->officerRow($officer),
            'data' => $items,
            'recent' => array_slice($items, 0, 5),
            'types' => ['Check', 'Incident', 'Access', 'Account', 'Audit', 'Alert'],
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
    public function account(Officer $officer): array
    {
        $sessions = OfficerSession::query()
            ->where('officer_id', $officer->id)
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (OfficerSession $session): array => $this->sessionRow($session))->values()->all();

        $devices = Device::query()->where('officer_id', $officer->id)->orderByDesc('requested_at')->get()
            ->map(fn (Device $device): array => $this->deviceRow($device))->values()->all();

        return [
            'officer' => $this->officerRow($officer),
            'account' => [
                'status' => $officer->status,
                'statusLabel' => $this->statusLabel($officer->status),
                'accountCreatedAt' => $officer->created_at?->toIso8601String(),
                'lastActiveAt' => $officer->last_active_at?->toIso8601String(),
                'lastPasswordChangeAt' => $officer->password_changed_at?->toIso8601String(),
                'mustChangePassword' => $officer->must_change_password,
                'twoFactorEnabled' => $officer->two_factor_enabled,
                'biometricEnabled' => $officer->biometric_enabled,
            ],
            'devices' => $devices,
            'sessions' => $sessions,
            'actions' => [
                'reset_password',
                ...($officer->status === 'suspended' ? ['reactivate'] : ['suspend']),
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function sessions(Officer $officer): array
    {
        return OfficerSession::query()
            ->where('officer_id', $officer->id)
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->orderByDesc('created_at')->get()
            ->map(fn (OfficerSession $session): array => $this->sessionRow($session))->values()->all();
    }

    public function revokeSession(Officer $officer, string $sessionId, Officer $actor, Request $request): void
    {
        $session = OfficerSession::query()->where('officer_id', $officer->id)->find($sessionId);

        if (! $session) {
            throw NpisApiException::make(404, 'NOT_FOUND', 'Session not found.');
        }

        $session->forceFill(['revoked_at' => now()])->save();
        $this->audit->record($actor, 'officer.session_revoked', 'officer_session', $session->id, 'Signed out a session for '.$officer->full_name, 'done', [], $request);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function devices(Officer $officer): array
    {
        return Device::query()->where('officer_id', $officer->id)->orderByDesc('requested_at')->get()
            ->map(fn (Device $device): array => $this->deviceRow($device))->values()->all();
    }

    public function revokeDevice(Officer $officer, Device $device, Officer $actor, Request $request): void
    {
        if ($device->officer_id !== $officer->id) {
            throw NpisApiException::make(404, 'NOT_FOUND', 'Device not found.');
        }

        $device->forceFill([
            'device_key_hash' => null,
            'device_key_expires_at' => null,
            'status' => 'approved',
        ])->save();

        $this->audit->record($actor, 'officer.device_signed_out', 'device', $device->id, 'Signed out device '.$device->device_name.' for '.$officer->full_name, 'done', [], $request);
    }

    /**
     * @return array<string, mixed>
     */
    public function officerRow(Officer $officer): array
    {
        $officer->loadMissing(['dutyPoint', 'lga', 'state']);

        return [
            'officerId' => $officer->id,
            'photoUrl' => $officer->photo_url,
            'fullName' => $officer->full_name,
            'serviceNumber' => $officer->service_number,
            'rank' => $officer->rank,
            'unit' => $officer->unit,
            'role' => $officer->role,
            'roleLabel' => $officer->roleLabel(),
            'status' => $officer->status,
            'statusLabel' => $this->statusLabel($officer->status),
            'email' => $officer->email,
            'phone' => $officer->phone,
            'jurisdiction' => [
                'lgaId' => $officer->lga_id,
                'lgaName' => $officer->lga?->name,
                'dutyPoint' => $officer->dutyPoint?->name,
            ],
            'dutyPointId' => $officer->duty_point_id,
            'dutyPoint' => $officer->dutyPoint?->name,
            'command' => $officer->state?->name,
            'lastActiveAt' => $officer->last_active_at?->toIso8601String(),
            'checksToday' => $officer->checks_today,
            'addedAt' => $officer->created_at?->toIso8601String(),
            'actions' => $officer->status === 'suspended' ? ['view', 'reactivate', 'reset_password'] : ['view', 'grant_access', 'suspend'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function sessionRow(OfficerSession $session): array
    {
        return [
            'sessionId' => $session->id,
            'ip' => $session->ip,
            'userAgent' => $session->user_agent,
            'deviceName' => $this->deviceFromAgent((string) $session->user_agent),
            'createdAt' => $session->created_at?->toIso8601String(),
            'expiresAt' => $session->expires_at->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function deviceRow(Device $device): array
    {
        return [
            'deviceId' => $device->id,
            'deviceName' => $device->device_name,
            'platform' => $device->platform,
            'status' => $device->status,
            'requestedAt' => $device->requested_at->toIso8601String(),
            'approvedAt' => $device->approved_at?->toIso8601String(),
            'lastSeenAt' => $device->last_seen_at?->toIso8601String(),
            'active' => $device->device_key_hash !== null && $device->device_key_expires_at?->isFuture(),
        ];
    }

    /**
     * @param  Builder<Officer>  $query
     */
    private function applyStatusFilter(Builder $query, string $status): void
    {
        $statuses = self::STATUS_GROUPS[$status] ?? [$status];

        $query->whereIn('status', $statuses);
    }

    private function statusLabel(string $status): string
    {
        return match ($status) {
            'on_duty', 'off_duty' => 'Active',
            'pending_activation' => 'Invited',
            'deactivated' => 'Deactivated',
            'suspended' => 'Suspended',
            default => Str::headline($status),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function grantPeriod(AccessGrant $grant): array
    {
        return [
            'startsAt' => $grant->starts_at->toIso8601String(),
            'endsAt' => $grant->ends_at->toIso8601String(),
            'label' => $grant->starts_at->format('j M').' - '.$grant->ends_at->format('j M Y'),
            'daysRemaining' => max(0, (int) now()->diffInDays($grant->ends_at, false)),
        ];
    }

    private function grantStatus(AccessGrant $grant): string
    {
        if ($grant->status === 'revoked') {
            return 'revoked';
        }

        if ($grant->ends_at->isPast()) {
            return 'ended';
        }

        return 'active';
    }

    private function activityType(string $action): string
    {
        return match (true) {
            str_starts_with($action, 'field.check'), str_starts_with($action, 'manifest.') => 'Check',
            str_starts_with($action, 'field.report'), str_starts_with($action, 'incident.') => 'Incident',
            str_starts_with($action, 'grant.'), str_starts_with($action, 'access_') => 'Access',
            str_starts_with($action, 'officer.'), str_starts_with($action, 'field.session') => 'Account',
            str_starts_with($action, 'alert.') => 'Alert',
            default => 'Audit',
        };
    }

    private function deviceFromAgent(string $agent): string
    {
        if ($agent === '') {
            return 'Unknown device';
        }

        return Str::limit($agent, 60);
    }
}
