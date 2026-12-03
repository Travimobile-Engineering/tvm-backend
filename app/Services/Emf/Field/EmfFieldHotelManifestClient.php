<?php

namespace App\Services\Emf\Field;

use App\Models\Emf\Officer;
use App\Models\Emf\State;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Reads hotel manifests from the hotel-management service so field searches
 * cover both transport and hospitality records.
 */
class EmfFieldHotelManifestClient
{
    /**
     * @return array{manifest: array<string, mixed>, guests: list<array<string, mixed>>}|null
     */
    public function find(string $query, Officer $officer): ?array
    {
        $baseUrl = config('services.hotel_management.url');

        if (! is_string($baseUrl) || $baseUrl === '') {
            $this->log('warning', 'Hotel manifest lookup skipped: HOTEL_MANAGEMENT_URL is not configured', [
                'query' => $query,
            ]);

            return null;
        }

        $stateName = State::query()->where('code', $officer->state_code)->value('name');

        $response = $this->request($baseUrl, $query, $stateName);

        if ($response === null) {
            return null;
        }

        // The manifest number is an exact lookup, so fall back to a national
        // search when the hotel is registered outside the officer's state.
        if ($response->status() === 404 && $stateName !== null) {
            $this->log('info', 'Hotel manifest not in officer state, retrying nationally', [
                'query' => $query,
                'state' => $stateName,
            ]);

            $response = $this->request($baseUrl, $query, null);

            if ($response === null) {
                return null;
            }
        }

        if ($response->failed()) {
            $this->log('warning', 'Hotel manifest lookup failed', [
                'query' => $query,
                'state' => $stateName,
                'status' => $response->status(),
                'message' => $response->json('message'),
            ]);

            return null;
        }

        $payload = $response->json('data');

        if (! is_array($payload) || ! is_array($payload['manifest'] ?? null)) {
            $this->log('warning', 'Hotel manifest lookup returned an unexpected payload', [
                'query' => $query,
                'status' => $response->status(),
            ]);

            return null;
        }

        return [
            'manifest' => $payload['manifest'],
            'guests' => is_array($payload['guests'] ?? null) ? array_values($payload['guests']) : [],
        ];
    }

    private function request(string $baseUrl, string $query, ?string $stateName): ?Response
    {
        try {
            return Http::withHeaders([
                (string) config('security.header_key', 'X-SECURE-AUTH') => (string) config('security.header_value'),
            ])
                ->acceptJson()
                ->timeout((int) config('services.hotel_management.timeout', 5))
                ->get(rtrim($baseUrl, '/').'/hotel/internal/manifests/search', array_filter([
                    'manifestNo' => $query,
                    'state' => $stateName,
                ], static fn (?string $value): bool => $value !== null));
        } catch (ConnectionException $exception) {
            $this->log('warning', 'Hotel manifest lookup failed', [
                'query' => $query,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Write to the application log and mirror to Slack when a webhook is set.
     *
     * @param  array<string, mixed>  $context
     */
    private function log(string $level, string $message, array $context = []): void
    {
        Log::log($level, $message, $context);

        $webhook = config('logging.channels.hotel_manifest_lookup.url');

        if (! is_string($webhook) || $webhook === '') {
            return;
        }

        try {
            Log::channel('hotel_manifest_lookup')->log($level, $message, $context);
        } catch (\Throwable $exception) {
            Log::warning('Hotel manifest Slack log failed', ['error' => $exception->getMessage()]);
        }
    }
}
