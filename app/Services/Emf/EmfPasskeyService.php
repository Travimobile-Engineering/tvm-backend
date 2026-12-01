<?php

namespace App\Services\Emf;

use App\Exceptions\NpisApiException;
use App\Models\Emf\Officer;
use App\Models\Emf\Passkey;
use App\Support\Emf\Base64Url;
use App\Support\Emf\CborDecoder;
use App\Support\Emf\WebAuthnVerifier;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class EmfPasskeyService
{
    public function __construct(
        private readonly EmfAuthService $auth,
        private readonly EmfAuthChallengeService $challenges,
        private readonly EmfAuditService $audit,
        private readonly WebAuthnVerifier $verifier,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function registrationOptions(Officer $officer, Request $request): array
    {
        $challenge = Base64Url::encode(random_bytes(32));
        $created = $this->challenges->create(
            'passkey_register',
            $officer,
            [],
            (int) config('emf.webauthn.challenge_ttl', 300),
            $challenge,
            $request,
        );

        $exclude = $officer->passkeys()->get()->map(fn (Passkey $passkey): array => [
            'type' => 'public-key',
            'id' => $passkey->credential_id,
            'transports' => $passkey->transports ?? [],
        ])->values()->all();

        return [
            'challengeToken' => $challenge,
            'challenge' => $challenge,
            'expiresAt' => $created['model']->expires_at->toIso8601String(),
            'publicKey' => [
                'challenge' => $challenge,
                'rp' => [
                    'id' => $this->verifier->rpId($request),
                    'name' => (string) config('emf.webauthn.rp_name', 'NTEM Field'),
                ],
                'user' => [
                    'id' => Base64Url::encode($officer->id),
                    'name' => $officer->email ?: $officer->service_number,
                    'displayName' => $officer->full_name,
                ],
                'pubKeyCredParams' => [
                    ['type' => 'public-key', 'alg' => -7],
                ],
                'timeout' => 60000,
                'attestation' => 'none',
                'authenticatorSelection' => [
                    'residentKey' => 'preferred',
                    'userVerification' => 'preferred',
                ],
                'excludeCredentials' => $exclude,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function register(Officer $officer, array $payload, Request $request): array
    {
        $response = (array) ($payload['response'] ?? []);
        $clientData = $this->verifier->clientData((string) ($response['clientDataJSON'] ?? ''));
        $challenge = (string) ($clientData['challenge'] ?? '');
        $challengeModel = $this->challenges->find($challenge, 'passkey_register', $officer);
        $this->verifier->assertClientData($clientData, 'webauthn.create', $challenge, $request);

        $attestation = Base64Url::decode((string) ($response['attestationObject'] ?? ''));
        $attestationObject = CborDecoder::decode($attestation);

        if (! is_array($attestationObject) || ! isset($attestationObject['authData']) || ! is_string($attestationObject['authData'])) {
            throw NpisApiException::make(422, 'INVALID_PASSKEY', 'The passkey attestation could not be read.');
        }

        $authData = $attestationObject['authData'];
        $this->verifier->verifyRpIdHash($authData, $request);
        $parsed = $this->verifier->parseAuthenticatorData($authData);

        if (! $parsed['userPresent'] || ! $parsed['attestedCredentialData'] || ! is_array($parsed['credentialPublicKey'])) {
            throw NpisApiException::make(422, 'INVALID_PASSKEY', 'The authenticator did not return a usable passkey.');
        }

        $credentialRaw = (string) $parsed['credentialId'];
        $rawId = Base64Url::decode((string) ($payload['rawId'] ?? $payload['id'] ?? ''));

        if ($credentialRaw === '' || ! hash_equals($credentialRaw, $rawId)) {
            throw NpisApiException::make(422, 'INVALID_PASSKEY', 'The passkey identifier does not match the credential.');
        }

        $credentialId = Base64Url::encode($credentialRaw);

        if (Passkey::query()->where('credential_id', $credentialId)->exists()) {
            throw NpisApiException::make(409, 'PASSKEY_EXISTS', 'This passkey is already registered.');
        }

        $passkey = Passkey::create([
            'id' => 'pkey_'.Str::lower((string) Str::ulid()),
            'officer_id' => $officer->id,
            'credential_id' => $credentialId,
            'public_key' => $this->verifier->coseToPem($parsed['credentialPublicKey']),
            'algorithm' => 'ES256',
            'sign_count' => (int) $parsed['signCount'],
            'transports' => array_values(array_filter((array) ($response['transports'] ?? []), 'is_string')),
            'aaguid' => $parsed['aaguid'],
            'device_name' => $payload['deviceName'] ?? null,
            'backed_up' => (bool) ($parsed['backupState'] ?? false),
            'last_used_at' => null,
        ]);

        $this->challenges->consume($challengeModel);
        $this->audit->record($officer, 'officer.passkey_registered', 'passkey', $passkey->id, 'Registered a browser passkey', 'done', [], $request);

        return $this->contract($passkey);
    }

    /**
     * @return array<string, mixed>
     */
    public function authenticationOptions(?string $email, Request $request): array
    {
        $officer = null;
        if ($email !== null && trim($email) !== '') {
            $officer = Officer::query()->whereRaw('LOWER(email) = ?', [Str::lower(trim($email))])->first();

            if (! $officer || (string) $officer->status === 'deactivated') {
                throw NpisApiException::make(404, 'NOT_FOUND', 'No passkey account was found for this email.');
            }
        }

        $challenge = Base64Url::encode(random_bytes(32));
        $created = $this->challenges->create(
            'passkey_authenticate',
            $officer,
            [],
            (int) config('emf.webauthn.challenge_ttl', 300),
            $challenge,
            $request,
        );

        $allow = $officer
            ? $officer->passkeys()->get()->map(fn (Passkey $passkey): array => [
                'type' => 'public-key',
                'id' => $passkey->credential_id,
                'transports' => $passkey->transports ?? [],
            ])->values()->all()
            : [];

        return [
            'challengeToken' => $challenge,
            'challenge' => $challenge,
            'expiresAt' => $created['model']->expires_at->toIso8601String(),
            'publicKey' => [
                'challenge' => $challenge,
                'rpId' => $this->verifier->rpId($request),
                'timeout' => 60000,
                'userVerification' => 'preferred',
                'allowCredentials' => $allow,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function authenticate(array $payload, Request $request): array
    {
        $response = (array) ($payload['response'] ?? []);
        $clientData = $this->verifier->clientData((string) ($response['clientDataJSON'] ?? ''));
        $challenge = (string) ($clientData['challenge'] ?? '');

        $rawId = Base64Url::decode((string) ($payload['rawId'] ?? $payload['id'] ?? ''));
        $credentialId = Base64Url::encode($rawId);
        $passkey = Passkey::query()->with('officer')->where('credential_id', $credentialId)->first();

        if (! $passkey || ! $passkey->officer) {
            throw NpisApiException::make(401, 'PASSKEY_NOT_RECOGNISED', 'This passkey is not registered. Sign in with your email and password.');
        }

        $challengeModel = $this->challenges->find($challenge, 'passkey_authenticate', null);

        if ($challengeModel->officer_id !== null && $challengeModel->officer_id !== $passkey->officer_id) {
            throw NpisApiException::make(422, 'INVALID_CHALLENGE', 'This passkey challenge belongs to a different account.');
        }

        $this->verifier->assertClientData($clientData, 'webauthn.get', $challenge, $request);

        $authenticatorData = Base64Url::decode((string) ($response['authenticatorData'] ?? ''));
        $this->verifier->verifyRpIdHash($authenticatorData, $request);
        $parsed = $this->verifier->parseAuthenticatorData($authenticatorData);

        if (! $parsed['userPresent']) {
            throw NpisApiException::make(422, 'INVALID_PASSKEY', 'The device did not confirm the user was present.');
        }

        $signCount = (int) $parsed['signCount'];
        if ($passkey->sign_count > 0 && $signCount > 0 && $signCount <= $passkey->sign_count) {
            throw NpisApiException::make(422, 'PASSKEY_REPLAY', 'This passkey response was already used. Try again.');
        }

        $signedData = $authenticatorData.hash('sha256', Base64Url::decode((string) ($response['clientDataJSON'] ?? '')), true);

        if (! $this->verifier->verifySignature($passkey->public_key, $signedData, Base64Url::decode((string) ($response['signature'] ?? '')))) {
            throw NpisApiException::make(422, 'INVALID_PASSKEY', 'The passkey signature could not be verified.');
        }

        $passkey->forceFill([
            'sign_count' => max($signCount, $passkey->sign_count),
            'last_used_at' => now(),
        ])->save();

        $this->challenges->consume($challengeModel);
        $this->audit->record($passkey->officer, 'officer.passkey_signed_in', 'passkey', $passkey->id, 'Signed in with a browser passkey', 'done', [], $request);

        return [
            ...$this->auth->issueSession($passkey->officer, $request),
            'passkey' => $this->contract($passkey->fresh()),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listPasskeys(Officer $officer): array
    {
        return $officer->passkeys()->orderByDesc('created_at')->get()
            ->map(fn (Passkey $passkey): array => $this->contract($passkey))->all();
    }

    public function deletePasskey(Officer $officer, Passkey $passkey, Request $request): void
    {
        if ($passkey->officer_id !== $officer->id) {
            throw NpisApiException::make(404, 'NOT_FOUND', 'Passkey not found.');
        }

        $this->audit->record($officer, 'officer.passkey_removed', 'passkey', $passkey->id, 'Removed a browser passkey', 'warning', [], $request);
        $passkey->delete();
    }

    /**
     * @return array<string, mixed>
     */
    private function contract(Passkey $passkey): array
    {
        return [
            'passkeyId' => $passkey->id,
            'credentialId' => $passkey->credential_id,
            'deviceName' => $passkey->device_name,
            'algorithm' => $passkey->algorithm,
            'transports' => $passkey->transports ?? [],
            'backedUp' => $passkey->backed_up,
            'createdAt' => $passkey->created_at?->toIso8601String(),
            'lastUsedAt' => $passkey->last_used_at?->toIso8601String(),
        ];
    }
}
