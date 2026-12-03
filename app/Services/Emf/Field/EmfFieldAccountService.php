<?php

namespace App\Services\Emf\Field;

use App\Exceptions\NpisApiException;
use App\Models\Emf\AuditEvent;
use App\Models\Emf\Officer;
use App\Models\Emf\OfficerRequest;
use App\Models\Emf\OfficerSession;
use App\Models\Emf\SupportRequest;
use App\Services\Emf\EmfAuditService;
use App\Services\Emf\EmfAuthService;
use App\Services\Emf\TotpService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class EmfFieldAccountService
{
    public function __construct(
        private readonly EmfAuditService $audit,
        private readonly EmfAuthService $auth,
        private readonly TotpService $totp,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function profile(Officer $officer): array
    {
        $officer->loadMissing(['dutyPoint', 'state', 'lga']);
        $activeSessions = OfficerSession::query()
            ->where('officer_id', $officer->id)
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->count();
        $shiftEnd = $this->shiftEnd($officer);

        return [
            'officer' => [
                'officerId' => $officer->id,
                'fullName' => $officer->full_name,
                'rank' => $officer->rank,
                'serviceNumber' => $officer->service_number,
                'email' => $officer->email,
                'phoneMasked' => $this->mask($officer->phone),
                'ninMasked' => $this->mask($officer->nin),
                'photoUrl' => $officer->photo_url,
                'status' => $officer->status,
                'stateCommand' => $officer->state?->name,
                'division' => $officer->division,
                'dutyPoint' => $officer->dutyPoint?->name,
                'lga' => $officer->lga?->name,
                'reportsTo' => $officer->reports_to,
                'opsRoom' => $officer->ops_room ?? 'State command operations room',
                'opsRoomPhone' => $officer->ops_room ?? config('emf.field.ops_room_phone'),
                'mustChangePassword' => $officer->must_change_password,
                'activatedAt' => $officer->activated_at?->toIso8601String(),
                'shiftStart' => $officer->dutyPoint?->shift_start,
                'shiftEnd' => $officer->dutyPoint?->shift_end,
                'shiftEndsAt' => $shiftEnd?->toIso8601String(),
                'shiftRemainingSeconds' => $shiftEnd instanceof Carbon ? max(0, (int) now()->diffInSeconds($shiftEnd, false)) : null,
            ],
            'security' => [
                'passwordChangedAt' => $officer->password_changed_at?->toIso8601String(),
                'twoFactorEnabled' => $officer->two_factor_enabled,
                'biometricEnabled' => $officer->biometric_enabled,
                'activeSessions' => $activeSessions,
                'backupCodesRemaining' => count($officer->backup_codes ?? []),
            ],
            'preferences' => $officer->field_notification_preferences ?? $this->defaultPreferences(),
            'appearance' => ['theme' => $officer->theme],
            'recentActivity' => $this->activityPreview($officer),
            'requests' => [
                'pendingDeactivation' => $this->pendingRequest($officer, 'deactivation')?->id,
                'pendingIdPhoto' => $this->pendingRequest($officer, 'id_photo')?->id,
                'latest' => $this->requests($officer, [])['data'],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function updateSecurity(Officer $officer, array $payload, Request $request): array
    {
        $twoFactor = array_key_exists('twoFactorEnabled', $payload) ? (bool) $payload['twoFactorEnabled'] : $officer->two_factor_enabled;
        $biometric = array_key_exists('biometricEnabled', $payload) ? (bool) $payload['biometricEnabled'] : $officer->biometric_enabled;
        $setup = null;
        $plainCodes = null;

        if ($twoFactor && ! $officer->two_factor_secret) {
            $secret = $this->totp->generateSecret();
            $setup = [
                'secret' => $secret,
                'otpauthUrl' => $this->totp->otpauthUrl(
                    $secret,
                    $officer->email ?: $officer->service_number,
                    (string) config('emf.two_factor.issuer', 'Nigeria Police Force'),
                ),
            ];
            $officer->two_factor_secret = $secret;
        }

        if (! $twoFactor) {
            $officer->two_factor_secret = null;
            $officer->backup_codes = null;
        }

        if ($twoFactor && (($payload['generateBackupCodes'] ?? false) || empty($officer->backup_codes))) {
            $plainCodes = collect(range(1, 8))->map(fn (): string => Str::upper(Str::random(10)))->all();
            $officer->backup_codes = array_map(fn (string $code): string => hash('sha256', $code), $plainCodes);
        }

        $officer->forceFill([
            'two_factor_enabled' => $twoFactor,
            'biometric_enabled' => $biometric,
            'two_factor_secret' => $officer->two_factor_secret,
            'backup_codes' => $officer->backup_codes,
        ])->save();

        $this->audit->record($officer, 'field.security_updated', 'officer', $officer->id, 'Updated security settings', 'done', [], $request);

        return [
            'security' => $this->profile($officer->fresh())['security'],
            'twoFactorSetup' => $setup,
            'backupCodes' => $plainCodes,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function twoFactorStatus(Officer $officer): array
    {
        return [
            'enabled' => $officer->two_factor_enabled,
            'hasAuthenticator' => $officer->two_factor_secret !== null,
            'backupCodesRemaining' => count($officer->backup_codes ?? []),
            'methods' => array_values(array_filter([
                $officer->two_factor_secret ? 'authenticator' : null,
                ! empty($officer->backup_codes) ? 'backup_code' : null,
            ])),
            'recommendedSetup' => [
                'POST /api/v1/manifest-checker/field/profile/security/two-factor/setup',
                'POST /api/v1/manifest-checker/field/profile/security/two-factor/confirm',
            ],
        ];
    }

    /**
     * Creates a pending authenticator secret and backup codes without enabling 2FA yet.
     *
     * @return array<string, mixed>
     */
    public function setupTwoFactor(Officer $officer, Request $request): array
    {
        if ($officer->two_factor_enabled) {
            throw NpisApiException::make(409, 'TWO_FACTOR_ALREADY_ENABLED', 'Two-factor authentication is already enabled. Regenerate backup codes instead.');
        }

        $secret = $this->totp->generateSecret();
        $plainCodes = collect(range(1, 8))->map(fn (): string => Str::upper(Str::random(10)))->all();

        $officer->forceFill([
            'two_factor_secret' => $secret,
            'backup_codes' => array_map(fn (string $code): string => hash('sha256', $code), $plainCodes),
        ])->save();

        $this->audit->record($officer, 'field.two_factor_setup_started', 'officer', $officer->id, 'Started two-factor setup', 'done', [], $request);

        return [
            'secret' => $secret,
            'otpauthUrl' => $this->totp->otpauthUrl(
                $secret,
                $officer->email ?: $officer->service_number,
                (string) config('emf.two_factor.issuer', 'Nigeria Police Force'),
            ),
            'backupCodes' => $plainCodes,
            'enabled' => false,
            'nextStep' => 'Scan the QR/secret in an authenticator app, then POST a 6-digit code to /field/profile/security/two-factor/confirm.',
        ];
    }

    /**
     * Verifies the first authenticator code and enables 2FA.
     *
     * @return array<string, mixed>
     */
    public function confirmTwoFactor(Officer $officer, string $code, Request $request): array
    {
        if (! $officer->two_factor_secret) {
            throw NpisApiException::make(409, 'TWO_FACTOR_SETUP_REQUIRED', 'Start two-factor setup first.');
        }

        if (! $this->totp->verify($officer->two_factor_secret, $code)) {
            throw NpisApiException::make(422, 'INVALID_CODE', 'That authentication code is not valid. Try again.');
        }

        $officer->forceFill(['two_factor_enabled' => true])->save();
        $this->audit->record($officer, 'field.two_factor_enabled', 'officer', $officer->id, 'Enabled two-factor authentication', 'done', [], $request);

        return $this->twoFactorStatus($officer->fresh());
    }

    /**
     * @return array<string, mixed>
     */
    public function regenerateBackupCodes(Officer $officer, Request $request): array
    {
        if (! $officer->two_factor_secret) {
            throw NpisApiException::make(409, 'TWO_FACTOR_SETUP_REQUIRED', 'Enable two-factor authentication before generating backup codes.');
        }

        $plainCodes = collect(range(1, 8))->map(fn (): string => Str::upper(Str::random(10)))->all();
        $officer->forceFill([
            'backup_codes' => array_map(fn (string $code): string => hash('sha256', $code), $plainCodes),
        ])->save();

        $this->audit->record($officer, 'field.two_factor_backup_codes', 'officer', $officer->id, 'Regenerated backup codes', 'warning', [], $request);

        return [
            'backupCodes' => $plainCodes,
            'backupCodesRemaining' => count($plainCodes),
            'generatedAt' => now()->toIso8601String(),
        ];
    }

    public function disableTwoFactor(Officer $officer, Request $request): void
    {
        $officer->forceFill([
            'two_factor_enabled' => false,
            'two_factor_secret' => null,
            'backup_codes' => null,
        ])->save();

        $this->audit->record($officer, 'field.two_factor_disabled', 'officer', $officer->id, 'Disabled two-factor authentication', 'warning', [], $request);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function updateAppearance(Officer $officer, array $payload, Request $request): array
    {
        $theme = (string) $payload['theme'];
        if (! in_array($theme, ['light', 'dark', 'system'], true)) {
            throw NpisApiException::validation('Choose a valid theme.', ['theme' => 'light, dark or system']);
        }

        $officer->forceFill(['theme' => $theme])->save();
        $this->audit->record($officer, 'field.appearance_updated', 'officer', $officer->id, 'Changed appearance to '.$theme, 'done', [], $request);

        return ['theme' => $theme];
    }

    /**
     * @param  array<string, bool>  $preferences
     * @return array<string, bool>
     */
    public function updateNotifications(Officer $officer, array $preferences, Request $request): array
    {
        $merged = array_merge($this->defaultPreferences(), $preferences);
        $officer->forceFill(['field_notification_preferences' => $merged])->save();
        $this->audit->record($officer, 'field.notifications_updated', 'officer', $officer->id, 'Updated field notification preferences', 'done', [], $request);

        return $merged;
    }

    public function changePassword(Officer $officer, string $currentPassword, string $newPassword, ?string $currentSessionId, Request $request): void
    {
        if (! Hash::check($currentPassword, $officer->password_hash)) {
            throw NpisApiException::make(422, 'VALIDATION_FAILED', 'The current password is incorrect.', [
                'fields' => ['currentPassword' => 'Incorrect password'],
            ]);
        }

        if (Hash::check($newPassword, $officer->password_hash)) {
            throw NpisApiException::validation('Choose a password you have not used before.', ['newPassword' => 'Must be different']);
        }

        $officer->forceFill([
            'password_hash' => Hash::make($newPassword),
            'password_changed_at' => now(),
            'must_change_password' => false,
            'temporary_password_expires_at' => null,
        ])->save();

        OfficerSession::query()
            ->where('officer_id', $officer->id)
            ->when($currentSessionId, fn ($query, string $id) => $query->where('id', '!=', $id))
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);

        $this->auth->revokeDeviceKeys($officer);

        $this->audit->record($officer, 'field.password_changed', 'officer', $officer->id, 'Changed password', 'done', [], $request);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function sessions(Officer $officer, ?string $currentSessionId = null): array
    {
        return OfficerSession::query()
            ->where('officer_id', $officer->id)
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (OfficerSession $session): array => [
                'sessionId' => $session->id,
                'ip' => $session->ip,
                'userAgent' => $session->user_agent,
                'createdAt' => $session->created_at?->toIso8601String(),
                'expiresAt' => $session->expires_at->toIso8601String(),
                'current' => $currentSessionId !== null && $session->id === $currentSessionId,
            ])->values()->all();
    }

    public function revokeSession(Officer $officer, string $sessionId, Request $request): void
    {
        $session = OfficerSession::query()->where('officer_id', $officer->id)->find($sessionId);
        if (! $session) {
            throw NpisApiException::make(404, 'NOT_FOUND', 'Session not found.');
        }

        $session->forceFill(['revoked_at' => now()])->save();
        $this->audit->record($officer, 'field.session_revoked', 'officer_session', $session->id, 'Signed out a device', 'done', [], $request);
    }

    public function revokeOtherSessions(Officer $officer, ?string $currentSessionId, Request $request): int
    {
        $count = OfficerSession::query()
            ->where('officer_id', $officer->id)
            ->when($currentSessionId, fn ($query, string $id) => $query->where('id', '!=', $id))
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);

        $this->audit->record($officer, 'field.sessions_revoked', 'officer', $officer->id, 'Signed out other devices', 'done', ['count' => $count], $request);

        return $count;
    }

    public function revokeAllSessions(Officer $officer, Request $request): int
    {
        $count = OfficerSession::query()
            ->where('officer_id', $officer->id)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);

        $this->auth->revokeDeviceKeys($officer);

        $this->audit->record($officer, 'field.all_sessions_revoked', 'officer', $officer->id, 'Signed out all devices', 'done', ['count' => $count], $request);

        return $count;
    }

    /**
     * @return array<string, mixed>
     */
    public function activity(Officer $officer, string $filter, int $page, int $pageSize): array
    {
        $query = AuditEvent::query()->where('actor_id', $officer->id);
        $this->applyActivityFilter($query, $filter);
        $total = (clone $query)->count();

        return [
            'data' => $query->orderByDesc('occurred_at')->offset(($page - 1) * $pageSize)->limit($pageSize)->get()
                ->map(fn (AuditEvent $event): array => [
                    'activityId' => $event->id,
                    'action' => $event->action,
                    'detail' => $event->detail,
                    'result' => $event->result,
                    'at' => $event->occurred_at->toIso8601String(),
                ])->values()->all(),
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
    public function support(): array
    {
        return [
            'opsRoom' => [
                'label' => 'Call the ops room',
                'phone' => config('emf.field.ops_room_phone', '+234 803 000 0000'),
                'available' => '24/7',
            ],
            'topics' => [
                ['key' => 'no_signal', 'title' => 'Reporting when there’s no signal', 'summary' => 'Reports are saved on your phone and send automatically when signal returns.'],
                ['key' => 'no_id', 'title' => 'A passenger won’t show their ID', 'summary' => 'Flag the seat, record the reason and keep the passenger in sight. Do not release the bus.'],
                ['key' => 'grant_ended', 'title' => 'My grant ended mid-shift', 'summary' => 'Call the ops room. They can extend the grant without restarting your session.'],
                ['key' => 'when_reveal', 'title' => 'When can I reveal a NIN?', 'summary' => 'Reveal only when needed for an active check. Every reveal is logged with your reason.'],
                ['key' => 'app_problem', 'title' => 'Report an app problem', 'summary' => 'Send app logs to NTEM support. Include what you were doing when it happened.'],
            ],
            'appVersion' => '1.0',
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function createSupportRequest(Officer $officer, array $payload, Request $request): SupportRequest
    {
        $type = (string) ($payload['type'] ?? 'app_problem');
        if (! in_array($type, ['app_problem', 'correction', 'help'], true)) {
            $type = 'app_problem';
        }

        $support = SupportRequest::create([
            'id' => 'sup_'.Str::lower((string) Str::ulid()),
            'officer_id' => $officer->id,
            'request_type' => $type,
            'subject' => $payload['subject'] ?? Str::headline($type),
            'message' => $payload['message'] ?? 'No details provided.',
            'app_version' => $payload['appVersion'] ?? null,
            'device_info' => $payload['deviceInfo'] ?? [],
            'status' => 'open',
        ]);

        $this->audit->record($officer, 'field.support_requested', 'support_request', $support->id, 'Raised '.$type.' request', 'done', [], $request);

        return $support;
    }

    /**
     * Update the officer's phone number directly.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function updatePhone(Officer $officer, array $payload, Request $request): array
    {
        if (! empty($payload['currentPassword']) && ! Hash::check((string) $payload['currentPassword'], $officer->password_hash)) {
            throw NpisApiException::make(422, 'VALIDATION_FAILED', 'The current password is incorrect.', [
                'fields' => ['currentPassword' => 'Incorrect password'],
            ]);
        }

        $phone = trim((string) $payload['phone']);
        $officer->forceFill(['phone' => $phone])->save();

        $this->audit->record($officer, 'field.phone_updated', 'officer', $officer->id, 'Updated phone number to '.$this->mask($phone), 'done', [], $request);

        return [
            'phone' => $officer->phone,
            'phoneMasked' => $this->mask($officer->phone),
            'updatedAt' => now()->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function requestDeactivation(Officer $officer, string $reason, Request $request): array
    {
        $existing = $this->pendingRequest($officer, 'deactivation');

        if ($existing) {
            return $this->requestContract($existing, true);
        }

        $model = $this->createOfficerRequest($officer, 'deactivation', [
            'subject' => 'Account deactivation request',
            'message' => $reason,
            'payload' => ['reason' => $reason, 'requestedFrom' => 'field_app'],
        ], $request);

        $this->audit->record($officer, 'field.deactivation_requested', 'officer_request', $model->id, 'Requested account deactivation', 'warning', [], $request);

        return $this->requestContract($model, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function requestIdPhoto(Officer $officer, string $reason, ?string $proposedPhotoUrl, Request $request): array
    {
        $existing = $this->pendingRequest($officer, 'id_photo');

        if ($existing) {
            return $this->requestContract($existing, true);
        }

        $model = $this->createOfficerRequest($officer, 'id_photo', [
            'subject' => 'Replacement officer ID photo request',
            'message' => $reason,
            'payload' => [
                'reason' => $reason,
                'currentPhotoUrl' => $officer->photo_url,
                'proposedPhotoUrl' => $proposedPhotoUrl,
                'requestedFrom' => 'field_app',
            ],
        ], $request);

        $this->audit->record($officer, 'field.id_photo_requested', 'officer_request', $model->id, 'Requested a replacement ID photo', 'warning', [], $request);

        return $this->requestContract($model, true);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function requests(Officer $officer, array $filters): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $pageSize = min(100, max(1, (int) ($filters['pageSize'] ?? 25)));
        $query = OfficerRequest::query()
            ->where('officer_id', $officer->id)
            ->when($filters['type'] ?? null, fn (Builder $builder, string $type) => $builder->where('request_type', $type))
            ->when($filters['status'] ?? null, fn (Builder $builder, string $status) => $builder->where('status', $status));

        $total = (clone $query)->count();

        return [
            'data' => $query->orderByDesc('created_at')->offset(($page - 1) * $pageSize)->limit($pageSize)->get()
                ->map(fn (OfficerRequest $model): array => $this->requestContract($model))->all(),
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
    public function requestDetail(Officer $officer, OfficerRequest $model): array
    {
        if ($model->officer_id !== $officer->id) {
            throw NpisApiException::make(404, 'NOT_FOUND', 'Request not found.');
        }

        return $this->requestContract($model, true);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function latestRequest(Officer $officer, string $type): ?array
    {
        $model = OfficerRequest::query()
            ->where('officer_id', $officer->id)
            ->where('request_type', $type)
            ->latest('created_at')
            ->first();

        return $model ? $this->requestContract($model, true) : null;
    }

    /**
     * Command-side approval of an officer request.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function approveRequest(OfficerRequest $model, Officer $actor, array $payload, Request $request): array
    {
        if ($model->status !== 'pending') {
            throw NpisApiException::make(409, 'INVALID_STATE', 'This request has already been reviewed.');
        }

        $model->forceFill([
            'status' => 'approved',
            'reviewed_by' => $actor->id,
            'reviewed_at' => now(),
            'decision_note' => $payload['note'] ?? null,
        ])->save();

        $officer = $model->officer;

        if ($officer && $model->request_type === 'deactivation') {
            $officer->forceFill(['status' => 'deactivated'])->save();
            OfficerSession::query()->where('officer_id', $officer->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
            $this->auth->revokeDeviceKeys($officer);
        }

        if ($officer && $model->request_type === 'id_photo') {
            $photoUrl = $payload['photoUrl'] ?? ($model->payload['proposedPhotoUrl'] ?? null);

            if (! empty($photoUrl)) {
                $officer->forceFill(['photo_url' => (string) $photoUrl])->save();
            }
        }

        $this->audit->record($actor, 'officer.request_approved', 'officer_request', $model->id, 'Approved '.$model->request_type.' request', 'done', ['officerId' => $model->officer_id], $request);

        return $this->requestContract($model->fresh(['officer']), true);
    }

    /**
     * Command-side rejection of an officer request.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function rejectRequest(OfficerRequest $model, Officer $actor, array $payload, Request $request): array
    {
        if ($model->status !== 'pending') {
            throw NpisApiException::make(409, 'INVALID_STATE', 'This request has already been reviewed.');
        }

        $model->forceFill([
            'status' => 'rejected',
            'reviewed_by' => $actor->id,
            'reviewed_at' => now(),
            'decision_note' => $payload['note'] ?? null,
        ])->save();

        $this->audit->record($actor, 'officer.request_rejected', 'officer_request', $model->id, 'Rejected '.$model->request_type.' request', 'warning', ['officerId' => $model->officer_id], $request);

        return $this->requestContract($model->fresh(['officer']), true);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function createOfficerRequest(Officer $officer, string $type, array $payload, Request $request): OfficerRequest
    {
        return DB::transaction(fn (): OfficerRequest => OfficerRequest::create([
            'id' => 'oreq_'.Str::lower((string) Str::ulid()),
            'officer_id' => $officer->id,
            'request_type' => $type,
            'status' => 'pending',
            'subject' => $payload['subject'],
            'message' => $payload['message'] ?? null,
            'payload' => $payload['payload'] ?? [],
        ]));
    }

    private function pendingRequest(Officer $officer, string $type): ?OfficerRequest
    {
        return OfficerRequest::query()
            ->where('officer_id', $officer->id)
            ->where('request_type', $type)
            ->where('status', 'pending')
            ->latest('created_at')
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function requestContract(OfficerRequest $model, bool $detail = false): array
    {
        $data = [
            'requestId' => $model->id,
            'type' => $model->request_type,
            'status' => $model->status,
            'statusLabel' => match ($model->status) {
                'approved' => 'Approved',
                'rejected' => 'Rejected',
                default => 'Pending approval',
            },
            'subject' => $model->subject,
            'message' => $model->message,
            'createdAt' => $model->created_at?->toIso8601String(),
            'reviewedAt' => $model->reviewed_at?->toIso8601String(),
            'decisionNote' => $model->decision_note,
        ];

        if ($detail) {
            $data['payload'] = $model->payload ?? [];
            $data['officer'] = $model->officer ? [
                'officerId' => $model->officer->id,
                'serviceNumber' => $model->officer->service_number,
                'fullName' => $model->officer->full_name,
                'email' => $model->officer->email,
                'photoUrl' => $model->officer->photo_url,
                'status' => $model->officer->status,
            ] : null;
        }

        return $data;
    }

    /**
     * @return array<string, bool>
     */
    private function defaultPreferences(): array
    {
        return [
            'watchlistHitsOnRoute' => true,
            'busApproachingMyPost' => true,
            'corridorAPBs' => true,
            'reportStatusChanges' => true,
            'approvals' => true,
            'shiftEndingReminder' => true,
            'appUpdates' => false,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function activityPreview(Officer $officer): array
    {
        return AuditEvent::query()->where('actor_id', $officer->id)->orderByDesc('occurred_at')->limit(3)->get()
            ->map(fn (AuditEvent $event): array => [
                'action' => $event->action,
                'detail' => $event->detail,
                'at' => $event->occurred_at->toIso8601String(),
            ])->values()->all();
    }

    /**
     * @param  Builder<AuditEvent>  $query
     */
    private function applyActivityFilter(Builder $query, string $filter): void
    {
        match ($filter) {
            'checks' => $query->where(fn ($builder) => $builder->where('action', 'like', 'field.%')->orWhere('action', 'like', 'manifest.%')),
            'reports' => $query->where(fn ($builder) => $builder->where('action', 'like', 'field.report%')->orWhere('action', 'like', 'incident.%')),
            'account' => $query->where(fn ($builder) => $builder->where('action', 'like', 'officer.%')->orWhere('action', 'like', 'field.%session%')->orWhere('action', 'like', 'field.%password%')),
            default => null,
        };
    }

    private function shiftEnd(Officer $officer): ?Carbon
    {
        $end = $officer->dutyPoint?->shift_end;

        return $end ? Carbon::parse(now()->toDateString().' '.$end) : null;
    }

    private function mask(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return str_repeat('•', max(0, strlen($value) - (str_contains($value, '@') ? 0 : 4))).substr($value, -4);
    }
}
