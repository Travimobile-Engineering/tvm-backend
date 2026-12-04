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
        $baseUrl = $this->baseUrl();

        if ($baseUrl === null) {
            $this->log('warning', 'Hotel manifest lookup skipped: HOTEL_MANAGEMENT_URL is not configured', [
                'query' => $query,
            ]);

            return null;
        }

        $stateName = State::query()->where('code', $officer->state_code)->value('name');

        $response = $this->request($baseUrl, '/hotel/internal/manifests/search', [
            'manifestNo' => $query,
            'state' => $stateName,
        ]);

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

            $response = $this->request($baseUrl, '/hotel/internal/manifests/search', [
                'manifestNo' => $query,
            ]);

            if ($response === null) {
                return null;
            }
        }

        return $this->payload($response, ['query' => $query, 'state' => $stateName]);
    }

    /**
     * @return array{manifest: array<string, mixed>, guests: list<array<string, mixed>>}|null
     */
    public function findById(string|int $id): ?array
    {
        $baseUrl = $this->baseUrl();
        $manifestId = (int) $id;

        if ($baseUrl === null) {
            $this->log('warning', 'Hotel manifest lookup skipped: HOTEL_MANAGEMENT_URL is not configured', [
                'manifestId' => $manifestId,
            ]);

            return null;
        }

        if ($manifestId <= 0) {
            return null;
        }

        $response = $this->request($baseUrl, '/hotel/internal/manifests/'.$manifestId);

        if ($response === null) {
            return null;
        }

        return $this->payload($response, ['manifestId' => $manifestId]);
    }

    /**
     * Hotels registered with the hotel service, scoped to the officer's state.
     *
     * @return list<array<string, mixed>>
     */
    public function hotels(Officer $officer, string $search = ''): array
    {
        $baseUrl = $this->baseUrl();

        if ($baseUrl === null) {
            $this->log('warning', 'Hotel list skipped: HOTEL_MANAGEMENT_URL is not configured', [
                'state' => $officer->state_code,
            ]);

            return [];
        }

        $stateName = State::query()->where('code', $officer->state_code)->value('name');

        $response = $this->request($baseUrl, '/hotel/internal/hotels', [
            'state' => $stateName,
            'search' => $search !== '' ? $search : null,
        ]);

        if ($response === null) {
            return [];
        }

        if ($response->failed()) {
            $this->log('warning', 'Hotel list lookup failed', [
                'state' => $stateName,
                'status' => $response->status(),
                'message' => $response->json('message'),
            ]);

            return [];
        }

        $payload = $response->json('data');

        if (! is_array($payload) || ! is_array($payload['data'] ?? null)) {
            $this->log('warning', 'Hotel list lookup returned an unexpected payload', [
                'state' => $stateName,
                'status' => $response->status(),
            ]);

            return [];
        }

        return array_values(array_filter($payload['data'], static fn (mixed $hotel): bool => is_array($hotel)));
    }

    private function baseUrl(): ?string
    {
        $baseUrl = config('services.hotel_management.url');

        return is_string($baseUrl) && $baseUrl !== '' ? $baseUrl : null;
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function request(string $baseUrl, string $path, array $query = []): ?Response
    {
        $url = rtrim($baseUrl, '/').'/'.ltrim($path, '/');

        try {
            return Http::withHeaders([
                (string) config('security.header_key', 'X-SECURE-AUTH') => (string) config('security.header_value'),
            ])
                ->acceptJson()
                ->timeout((int) config('services.hotel_management.timeout', 5))
                ->get($url, array_filter($query, static fn (?string $value): bool => $value !== null));
        } catch (ConnectionException $exception) {
            $this->log('warning', 'Hotel manifest lookup failed', [
                'url' => $url,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{manifest: array<string, mixed>, guests: list<array<string, mixed>>}|null
     */
    private function payload(Response $response, array $context): ?array
    {
        if ($response->failed()) {
            $this->log('warning', 'Hotel manifest lookup failed', [
                ...$context,
                'status' => $response->status(),
                'message' => $response->json('message'),
            ]);

            return null;
        }

        $payload = $response->json('data');

        if (! is_array($payload) || ! is_array($payload['manifest'] ?? null)) {
            $this->log('warning', 'Hotel manifest lookup returned an unexpected payload', [
                ...$context,
                'status' => $response->status(),
            ]);

            return null;
        }

        return [
            'manifest' => $payload['manifest'],
            'guests' => is_array($payload['guests'] ?? null) ? array_values($payload['guests']) : [],
        ];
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
