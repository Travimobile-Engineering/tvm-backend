<?php

namespace App\Services\Emf;

use App\Exceptions\NpisApiException;
use App\Models\Emf\AccessGrant;
use App\Models\Emf\Device;
use App\Models\Emf\Officer;
use App\Models\Emf\OfficerSession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class EmfAuthService
{
    public function __construct(
        private readonly EmfAuditService $audit,
        private readonly EmfAuthChallengeService $challenges,
        private readonly TotpService $totp,
    ) {}

    /**
     * Sign in with an email address (preferred) or a legacy service number.
     *
     * @return array<string, mixed>
     */
    public function login(?string $email, ?string $serviceNumber, string $password, Request $request): array
    {
        $email = $email !== null ? trim(Str::lower($email)) : null;
        $serviceNumber = $serviceNumber !== null ? trim($serviceNumber) : null;
        $identifier = $email ?: $serviceNumber;

        $officer = $email
            ? Officer::query()->whereRaw('LOWER(email) = ?', [$email])->first()
            : Officer::query()->where('service_number', $serviceNumber)->first();

        if (! $officer || ! Hash::check($password, $officer->password_hash)) {
            $this->audit->record(null, 'officer.login_failed', 'officer', null, 'Failed sign-in', 'blocked', [
                'identifier' => $identifier,
                'identifierType' => $email ? 'email' : 'service_number',
            ], $request);

            throw NpisApiException::make(
                401,
                'UNAUTHENTICATED',
                $email ? 'Invalid email or password.' : 'Invalid service number or password.',
            );
        }

        $this->guardAccountStatus($officer);

        if ($officer->must_change_password && $officer->temporary_password_expires_at?->isPast()) {
            throw NpisApiException::make(403, 'TEMPORARY_PASSWORD_EXPIRED', 'This temporary password has expired. Ask your commander to reset it.');
        }

        if ($officer->two_factor_enabled && ($officer->two_factor_secret || ! empty($officer->backup_codes))) {
            $created = $this->challenges->create(
                'two_factor',
                $officer,
                ['method' => 'authenticator'],
                (int) config('emf.two_factor.challenge_ttl', 300),
                null,
                $request,
            );

            $this->audit->record($officer, 'officer.two_factor_challenged', 'officer', $officer->id, 'Two-factor challenge issued', 'done', [], $request);

            return [
                'twoFactorRequired' => true,
                'challengeToken' => $created['challenge'],
                'expiresAt' => $created['model']->expires_at->toIso8601String(),
                'methods' => ['authenticator', 'backup_code'],
                'officer' => $this->loginOfficerPreview($officer),
            ];
        }

        $session = $this->issueSession($officer, $request);

        if ($officer->two_factor_enabled) {
            $session['twoFactorSetupRequired'] = true;
        }

        return $session;
    }

    /**
     * Complete a two-factor challenge with an authenticator or backup code.
     *
     * @return array<string, mixed>
     */
    public function verifyTwoFactor(string $challengeToken, string $code, Request $request): array
    {
        $challenge = $this->challenges->find($challengeToken, 'two_factor');
        $officer = $challenge->officer_id ? Officer::query()->find($challenge->officer_id) : null;

        if (! $officer) {
            throw NpisApiException::make(422, 'INVALID_CHALLENGE', 'This sign-in challenge is no longer valid.');
        }

        $this->guardAccountStatus($officer);

        $normalized = strtoupper(preg_replace('/\s+/', '', $code) ?? '');
        $valid = ($officer->two_factor_secret && $this->totp->verify($officer->two_factor_secret, $normalized))
            || $this->consumeBackupCode($officer, $normalized);

        if (! $valid) {
            $this->challenges->recordFailedAttempt($challenge);
            $this->audit->record($officer, 'officer.two_factor_failed', 'officer', $officer->id, 'Invalid two-factor code', 'blocked', [], $request);

            throw NpisApiException::make(422, 'INVALID_CODE', 'That authentication code is not valid. Try again.');
        }

        $this->challenges->consume($challenge);
        $this->audit->record($officer, 'officer.two_factor_verified', 'officer', $officer->id, 'Two-factor sign-in verified', 'done', [], $request);

        return $this->issueSession($officer, $request);
    }

    /**
     * Register (or refresh) this device for biometric / quick sign-in.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function registerDevice(Officer $officer, array $payload, Request $request): array
    {
        if (! $officer->biometric_enabled) {
            throw NpisApiException::make(409, 'BIOMETRIC_NOT_ENABLED', 'Turn on biometric sign-in in Profile → Security before registering this device.');
        }

        $device = null;

        if (! empty($payload['deviceId'])) {
            $device = Device::query()->where('officer_id', $officer->id)->find($payload['deviceId']);
        }

        if (! $device) {
            $device = Device::create([
                'id' => 'dev_'.Str::lower((string) Str::ulid()),
                'officer_id' => $officer->id,
                'device_name' => $payload['deviceName'] ?? 'Field device',
                'platform' => $payload['platform'] ?? null,
                'status' => 'approved',
                'requested_at' => now(),
                'approved_by' => $officer->id,
                'approved_at' => now(),
            ]);
        }

        $rawToken = Str::random(64);
        $device->forceFill([
            'device_name' => $payload['deviceName'] ?? $device->device_name,
            'platform' => $payload['platform'] ?? $device->platform,
            'status' => 'approved',
            'approved_at' => $device->approved_at ?? now(),
            'device_key_hash' => hash('sha256', $rawToken),
            'device_key_expires_at' => now()->addSeconds((int) config('emf.biometric.device_ttl', 2_592_000)),
            'last_seen_at' => now(),
            'last_seen_ip' => $request->ip(),
            'metadata' => array_merge($device->metadata ?? [], [
                'appVersion' => $payload['appVersion'] ?? null,
                'registeredAt' => now()->toIso8601String(),
            ]),
        ])->save();

        $this->audit->record($officer, 'officer.biometric_device_registered', 'device', $device->id, 'Registered device for biometric sign-in', 'done', [], $request);

        return [
            'device' => $this->deviceContract($device->fresh()),
            'deviceToken' => $rawToken,
            'expiresAt' => $device->device_key_expires_at?->toIso8601String(),
        ];
    }

    /**
     * Verify a stored device credential without issuing a new session.
     *
     * @return array<string, mixed>
     */
    public function verifyDevice(string $deviceId, string $deviceToken, Request $request): array
    {
        $device = $this->validDevice($deviceId, $deviceToken, $request);
        $officer = $device->officer;

        if (! $officer) {
            throw NpisApiException::make(401, 'DEVICE_NOT_VERIFIED', 'This device is no longer linked to an account.');
        }

        $this->guardAccountStatus($officer);

        return [
            'verified' => true,
            'verifiedAt' => now()->toIso8601String(),
            'device' => $this->deviceContract($device),
            'officer' => $this->loginOfficerPreview($officer),
        ];
    }

    /**
     * Renew an expired session using the device credential stored by the app.
     *
     * @return array<string, mixed>
     */
    public function renewSession(string $deviceId, string $deviceToken, Request $request): array
    {
        $device = $this->validDevice($deviceId, $deviceToken, $request);
        $officer = $device->officer;

        if (! $officer) {
            throw NpisApiException::make(401, 'DEVICE_NOT_VERIFIED', 'This device is no longer linked to an account.');
        }

        if (! $officer->biometric_enabled) {
            throw NpisApiException::make(403, 'BIOMETRIC_DISABLED', 'Biometric sign-in is turned off. Sign in with your email and password.');
        }

        $this->guardAccountStatus($officer);

        $rawToken = Str::random(64);
        $device->forceFill([
            'device_key_hash' => hash('sha256', $rawToken),
            'device_key_expires_at' => now()->addSeconds((int) config('emf.biometric.device_ttl', 2_592_000)),
            'last_seen_at' => now(),
            'last_seen_ip' => $request->ip(),
        ])->save();

        $session = $this->issueSession($officer, $request);
        $this->audit->record($officer, 'officer.session_renewed', 'device', $device->id, 'Renewed session with biometric sign-in', 'done', [], $request);

        return [
            ...$session,
            'device' => $this->deviceContract($device->fresh()),
            'deviceToken' => $rawToken,
            'deviceTokenExpiresAt' => $device->device_key_expires_at?->toIso8601String(),
            'renewedAt' => now()->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function issueSession(Officer $officer, Request $request): array
    {
        $this->guardAccountStatus($officer);

        $rawToken = Str::random(64);
        $expiresAt = now()->addSeconds((int) config('emf.session_ttl', 28800));

        OfficerSession::create([
            'id' => 'ems_'.Str::lower((string) Str::ulid()),
            'officer_id' => $officer->id,
            'token_hash' => hash('sha256', $rawToken),
            'expires_at' => $expiresAt,
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        $officer->forceFill([
            'last_active_at' => now(),
            'status' => (string) $officer->status === 'suspended' ? 'suspended' : 'on_duty',
        ])->save();

        $this->audit->record($officer, 'officer.signed_in', 'officer', $officer->id, 'Officer signed in', 'done', [], $request);

        return [
            'token' => $rawToken,
            'expiresAt' => $expiresAt->toIso8601String(),
            'officer' => $this->officerContract($officer),
        ];
    }

    public function logout(Officer $officer, Request $request): void
    {
        $token = (string) $request->bearerToken();

        OfficerSession::query()
            ->where('officer_id', $officer->id)
            ->where('token_hash', hash('sha256', $token))
            ->update(['revoked_at' => now()]);

        $this->audit->record($officer, 'officer.signed_out', 'officer', $officer->id, 'Officer signed out', 'done', [], $request);
    }

    public function revokeDeviceKeys(Officer $officer): int
    {
        return Device::query()
            ->where('officer_id', $officer->id)
            ->whereNotNull('device_key_hash')
            ->update([
                'device_key_hash' => null,
                'device_key_expires_at' => null,
                'updated_at' => now(),
            ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function officerContract(Officer $officer): array
    {
        $officer->loadMissing(['dutyPoint', 'state', 'lga']);

        return [
            'officerId' => $officer->id,
            'serviceNumber' => $officer->service_number,
            'rank' => $officer->rank,
            'fullName' => $officer->full_name,
            'email' => $officer->email,
            'phone' => $officer->phone,
            'unit' => $officer->unit,
            'role' => $officer->role,
            'roleLabel' => (string) config("emf.roles.{$officer->role}.label", $officer->role),
            'status' => $officer->status,
            'language' => $officer->language,
            'photoUrl' => $officer->photo_url,
            'division' => $officer->division,
            'opsRoom' => $officer->ops_room,
            'reportsTo' => $officer->reports_to,
            'twoFactorEnabled' => $officer->two_factor_enabled,
            'biometricEnabled' => $officer->biometric_enabled,
            'theme' => $officer->theme,
            'stateCode' => $officer->state_code,
            'stateName' => $officer->state?->name,
            'accountType' => $this->accountType($officer),
            'lgaId' => $officer->lga_id,
            'lgaName' => $officer->lga?->name,
            'dutyPoint' => $officer->dutyPoint ? [
                'dutyPointId' => $officer->dutyPoint->id,
                'name' => $officer->dutyPoint->name,
                'type' => $officer->dutyPoint->type,
            ] : null,
            'checksToday' => $officer->checks_today,
            'activeGrants' => AccessGrant::query()
                ->where('officer_id', $officer->id)
                ->where('status', 'active')
                ->where('ends_at', '>', now())
                ->count(),
            'permissions' => $officer->permissions(),
            'mustChangePassword' => $officer->must_change_password,
            'activatedAt' => $officer->activated_at?->toIso8601String(),
            'invitedAt' => $officer->invited_at?->toIso8601String(),
            'lastActiveAt' => $officer->last_active_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function deviceContract(Device $device): array
    {
        return [
            'deviceId' => $device->id,
            'deviceName' => $device->device_name,
            'platform' => $device->platform,
            'status' => $device->status,
            'approvedAt' => $device->approved_at?->toIso8601String(),
            'lastSeenAt' => $device->last_seen_at?->toIso8601String(),
            'deviceTokenExpiresAt' => $device->device_key_expires_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function loginOfficerPreview(Officer $officer): array
    {
        return [
            'officerId' => $officer->id,
            'serviceNumber' => $officer->service_number,
            'fullName' => $officer->full_name,
            'email' => $officer->email,
            'photoUrl' => $officer->photo_url,
            'status' => $officer->status,
            'accountType' => $this->accountType($officer),
            'twoFactorEnabled' => $officer->two_factor_enabled,
            'biometricEnabled' => $officer->biometric_enabled,
        ];
    }

    /**
     * The operational domain this account signs into: hotel or road.
     */
    private function accountType(Officer $officer): string
    {
        if ($officer->dutyPoint?->type === 'hotel') {
            return 'hotel';
        }

        $unit = Str::lower($officer->unit.' '.($officer->division ?? ''));

        return Str::contains($unit, 'hotel') ? 'hotel' : 'road';
    }

    private function guardAccountStatus(Officer $officer): void
    {
        if ((string) $officer->status === 'pending_activation') {
            throw NpisApiException::make(403, 'ACCOUNT_NOT_ACTIVATED', 'This account has not been activated. Use the activation link sent by your commander.');
        }

        if ((string) $officer->status === 'suspended') {
            throw NpisApiException::make(403, 'FORBIDDEN', 'This account is suspended. Contact the state commander.');
        }

        if ((string) $officer->status === 'deactivated') {
            throw NpisApiException::make(403, 'ACCOUNT_DEACTIVATED', 'This account has been deactivated. Contact your command admin.');
        }
    }

    private function consumeBackupCode(Officer $officer, string $code): bool
    {
        $codes = $officer->backup_codes ?? [];

        if ($codes === [] || $code === '') {
            return false;
        }

        $hash = hash('sha256', $code);
        $remaining = [];
        $matched = false;

        foreach ($codes as $stored) {
            if (! $matched && hash_equals((string) $stored, $hash)) {
                $matched = true;

                continue;
            }

            $remaining[] = $stored;
        }

        if ($matched) {
            $officer->forceFill(['backup_codes' => $remaining])->save();
        }

        return $matched;
    }

    private function validDevice(string $deviceId, string $deviceToken, ?Request $request = null): Device
    {
        $device = Device::query()->with('officer')->find($deviceId);

        if (! $device
            || $device->status !== 'approved'
            || ! $device->device_key_hash
            || ! $device->device_key_expires_at
            || $device->device_key_expires_at->isPast()
            || ! hash_equals($device->device_key_hash, hash('sha256', $deviceToken))
        ) {
            throw NpisApiException::make(401, 'DEVICE_NOT_VERIFIED', 'This device could not be verified. Sign in with your email and password.');
        }

        $device->forceFill(['last_seen_at' => now(), 'last_seen_ip' => $request?->ip()])->save();

        return $device;
    }
}
