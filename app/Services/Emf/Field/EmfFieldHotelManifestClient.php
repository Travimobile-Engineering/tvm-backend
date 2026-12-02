<?php

namespace App\Services\Emf\Field;

use App\Models\Emf\Officer;
use App\Models\Emf\State;
use Illuminate\Http\Client\ConnectionException;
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
            return null;
        }

        $stateName = State::query()->where('code', $officer->state_code)->value('name');

        try {
            $response = Http::withHeaders([
                (string) config('security.header_key', 'X-SECURE-AUTH') => (string) config('security.header_value'),
            ])
                ->acceptJson()
                ->timeout((int) config('services.hotel_management.timeout', 5))
                ->get(rtrim($baseUrl, '/').'/hotel/internal/manifests/search', [
                    'manifestNo' => $query,
                    'state' => $stateName,
                ]);
        } catch (ConnectionException $exception) {
            Log::warning('Hotel manifest lookup failed', [
                'query' => $query,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }

        if ($response->failed()) {
            if ($response->serverError()) {
                Log::warning('Hotel manifest lookup errored', [
                    'query' => $query,
                    'status' => $response->status(),
                ]);
            }

            return null;
        }

        $payload = $response->json('data');

        if (! is_array($payload) || ! is_array($payload['manifest'] ?? null)) {
            return null;
        }

        return [
            'manifest' => $payload['manifest'],
            'guests' => is_array($payload['guests'] ?? null) ? array_values($payload['guests']) : [],
        ];
    }
}
