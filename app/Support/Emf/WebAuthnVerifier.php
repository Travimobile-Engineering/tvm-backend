<?php

namespace App\Support\Emf;

use App\Exceptions\NpisApiException;
use Illuminate\Http\Request;
use RuntimeException;

final class WebAuthnVerifier
{
    /**
     * @return array<string, mixed>
     */
    public function clientData(string $encoded): array
    {
        $decoded = Base64Url::decode($encoded);

        if ($decoded === '') {
            throw NpisApiException::make(422, 'INVALID_PASSKEY', 'The passkey response is missing client data.');
        }

        $data = json_decode($decoded, true);

        if (! is_array($data)) {
            throw NpisApiException::make(422, 'INVALID_PASSKEY', 'The passkey client data could not be read.');
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $clientData
     */
    public function assertClientData(array $clientData, string $expectedType, string $expectedChallenge, Request $request): void
    {
        if (($clientData['type'] ?? null) !== $expectedType) {
            throw NpisApiException::make(422, 'INVALID_PASSKEY', 'Unexpected passkey ceremony type.');
        }

        if (! hash_equals($expectedChallenge, (string) ($clientData['challenge'] ?? ''))) {
            throw NpisApiException::make(422, 'INVALID_CHALLENGE', 'The passkey challenge does not match. Start again.');
        }

        $origin = rtrim((string) ($clientData['origin'] ?? ''), '/');
        if (! in_array($origin, $this->allowedOrigins($request), true)) {
            throw NpisApiException::make(422, 'INVALID_PASSKEY', 'This browser origin is not allowed to use passkeys.');
        }
    }

    public function verifyRpIdHash(string $authData, Request $request): void
    {
        if (strlen($authData) < 37) {
            throw NpisApiException::make(422, 'INVALID_PASSKEY', 'The passkey response is truncated.');
        }

        if (! hash_equals(hash('sha256', $this->rpId($request), true), substr($authData, 0, 32))) {
            throw NpisApiException::make(422, 'INVALID_PASSKEY', 'The passkey was created for a different site.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function parseAuthenticatorData(string $authData): array
    {
        if (strlen($authData) < 37) {
            throw NpisApiException::make(422, 'INVALID_PASSKEY', 'The authenticator data is truncated.');
        }

        $flags = ord($authData[32]);
        $offset = 37;
        $result = [
            'flags' => $flags,
            'userPresent' => (bool) ($flags & 0x01),
            'userVerified' => (bool) ($flags & 0x04),
            'backupEligible' => (bool) ($flags & 0x08),
            'backupState' => (bool) ($flags & 0x10),
            'attestedCredentialData' => (bool) ($flags & 0x40),
            'signCount' => (int) unpack('N', substr($authData, 33, 4))[1],
            'aaguid' => null,
            'credentialId' => null,
            'credentialPublicKey' => null,
        ];

        if ($result['attestedCredentialData']) {
            if (strlen($authData) < $offset + 18) {
                throw NpisApiException::make(422, 'INVALID_PASSKEY', 'The authenticator credential data is incomplete.');
            }

            $aaguid = substr($authData, $offset, 16);
            $offset += 16;
            $credentialLength = (int) unpack('n', substr($authData, $offset, 2))[1];
            $offset += 2;

            if ($credentialLength <= 0 || strlen($authData) < $offset + $credentialLength) {
                throw NpisApiException::make(422, 'INVALID_PASSKEY', 'The passkey credential identifier is invalid.');
            }

            $result['aaguid'] = $this->uuidFromBytes($aaguid);
            $result['credentialId'] = substr($authData, $offset, $credentialLength);
            $offset += $credentialLength;

            try {
                $result['credentialPublicKey'] = CborDecoder::decodeAt($authData, $offset);
            } catch (RuntimeException $exception) {
                throw NpisApiException::make(422, 'INVALID_PASSKEY', 'The passkey public key could not be parsed.');
            }
        }

        return $result;
    }

    /**
     * @param  array<int|string, mixed>  $cose
     */
    public function coseToPem(array $cose): string
    {
        $kty = $cose[1] ?? null;
        $crv = $cose[-1] ?? null;

        if ($kty !== 2 || $crv !== 1) {
            throw NpisApiException::make(422, 'UNSUPPORTED_PASSKEY', 'Only P-256 passkeys are supported. Add the passkey with a device that supports ES256.');
        }

        $x = $cose[-2] ?? null;
        $y = $cose[-3] ?? null;

        if (! is_string($x) || ! is_string($y) || strlen($x) !== 32 || strlen($y) !== 32) {
            throw NpisApiException::make(422, 'INVALID_PASSKEY', 'The passkey public key is invalid.');
        }

        $algorithm = $this->derSequence(
            $this->derOid('2a8648ce3d0201').
            $this->derOid('2a8648ce3d030107')
        );
        $point = "\x04".$x.$y;
        $publicKey = $this->derSequence($algorithm.$this->derTag(0x03, "\x00".$point));

        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($publicKey), 64, "\n")."-----END PUBLIC KEY-----\n";
    }

    public function verifySignature(string $pem, string $data, string $signature): bool
    {
        $key = openssl_pkey_get_public($pem);

        if ($key === false) {
            return false;
        }

        return openssl_verify($data, $signature, $key, OPENSSL_ALGO_SHA256) === 1;
    }

    public function rpId(Request $request): string
    {
        $configured = config('emf.webauthn.rp_id');

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        $appUrl = (string) config('app.url');
        $host = parse_url($appUrl, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : $request->getHost();
    }

    /**
     * @return list<string>
     */
    public function allowedOrigins(Request $request): array
    {
        $configured = (array) config('emf.webauthn.allowed_origins', []);

        if ($configured !== []) {
            return array_values(array_map(static fn (string $origin): string => rtrim($origin, '/'), $configured));
        }

        return array_values(array_unique([
            rtrim((string) config('app.url'), '/'),
            $request->getSchemeAndHttpHost(),
        ]));
    }

    private function derSequence(string $contents): string
    {
        return $this->derTag(0x30, $contents);
    }

    private function derOid(string $hex): string
    {
        return $this->derTag(0x06, (string) hex2bin($hex));
    }

    private function derTag(int $tag, string $contents): string
    {
        return chr($tag).$this->derLength(strlen($contents)).$contents;
    }

    private function derLength(int $length): string
    {
        if ($length < 128) {
            return chr($length);
        }

        $bytes = ltrim(pack('N', $length), "\x00");

        return chr(0x80 | strlen($bytes)).$bytes;
    }

    private function uuidFromBytes(string $bytes): string
    {
        $hex = bin2hex($bytes);

        return implode('-', [
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12),
        ]);
    }
}
