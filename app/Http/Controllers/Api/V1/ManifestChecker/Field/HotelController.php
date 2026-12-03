<?php

namespace App\Http\Controllers\Api\V1\ManifestChecker\Field;

use App\Exceptions\NpisApiException;
use App\Http\Controllers\Api\V1\ManifestChecker\EmfApiController;
use App\Models\Emf\FieldCheck;
use App\Models\Emf\Manifest as EmfManifest;
use App\Models\Manifest as RoadManifest;
use App\Services\Emf\Field\EmfFieldHotelManifestClient;
use App\Services\Emf\Field\EmfFieldHotelService;
use App\Services\Emf\Field\EmfFieldManifestResolver;
use App\Services\Emf\Field\EmfFieldPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HotelController extends EmfApiController
{
    public function __construct(
        private readonly EmfFieldHotelService $hotels,
        private readonly EmfFieldPresenter $presenter,
        private readonly EmfFieldManifestResolver $manifests,
        private readonly EmfFieldHotelManifestClient $hotelManifests,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate(['search' => ['sometimes', 'string', 'max:120']]);

        return $this->success($this->hotels->hotels($this->officer($request), $filters), 'My hotels.');
    }

    public function show(Request $request, string $hotel): JsonResponse
    {
        return $this->success($this->hotels->hotel($this->officer($request), $hotel), 'Hotel detail.');
    }

    public function manifests(Request $request, string $hotel): JsonResponse
    {
        $filters = $request->validate([
            'range' => ['sometimes', 'in:7d,30d,all'],
            'date' => ['sometimes', 'date'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'search' => ['sometimes', 'string', 'max:120'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'pageSize' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->success($this->hotels->manifests($this->officer($request), $hotel, $filters), 'Hotel manifest history.');
    }

    public function calendar(Request $request, string $hotel): JsonResponse
    {
        $filters = $request->validate([
            'month' => ['sometimes', 'date_format:Y-m'],
            'date' => ['sometimes', 'date'],
        ]);

        return $this->success($this->hotels->calendar(
            $this->officer($request),
            $hotel,
            $filters['month'] ?? null,
            $filters['date'] ?? null,
        ), 'Hotel manifest calendar.');
    }

    public function manifest(Request $request, string $manifest): JsonResponse
    {
        $officer = $this->officer($request);

        if (str_starts_with($manifest, 'htl_')) {
            $check = FieldCheck::query()
                ->where('manifest_id', $manifest)
                ->whereNull('manifest_type')
                ->latest('started_at')
                ->first();

            return $this->success([
                ...$this->hotels->externalManifest($this->hotelManifestPayload($manifest)),
                'summary' => null,
                'latestCheck' => $check ? $this->presenter->check($check) : null,
                'actions' => ['start_check', 'search_guests', 'report_incident', 'escalate'],
            ], 'Manifest detail.');
        }

        $resolved = $this->manifests->resolve($manifest);

        if (! $resolved) {
            throw NpisApiException::make(404, 'NOT_FOUND', 'Manifest not found.');
        }

        if ($resolved instanceof RoadManifest) {
            $check = FieldCheck::query()
                ->where('manifest_id', (string) $resolved->id)
                ->where('manifest_type', $resolved::class)
                ->latest('started_at')
                ->first();

            return $this->success([
                ...$this->presenter->manifest($resolved, true, true),
                'summary' => null,
                'latestCheck' => $check ? $this->presenter->check($check) : null,
                'actions' => ['start_check', 'search_passengers', 'report_incident', 'escalate'],
            ], 'Manifest detail.');
        }

        $this->guardState($resolved->state_code, $officer);
        $check = FieldCheck::query()->where('manifest_id', $resolved->id)->latest('started_at')->first();

        return $this->success([
            ...$this->presenter->manifest($resolved, true, true),
            'summary' => $this->hotels->manifestSummary($resolved),
            'latestCheck' => $check ? $this->presenter->check($check) : null,
            'actions' => $resolved->mode === 'hospitality'
                ? ['start_check', 'search_guests', 'report_incident', 'escalate']
                : ['start_check', 'search_passengers', 'report_incident', 'escalate'],
        ], 'Manifest detail.');
    }

    public function passengers(Request $request, string $manifest): JsonResponse
    {
        if (str_starts_with($manifest, 'htl_')) {
            $external = $this->hotels->externalManifest($this->hotelManifestPayload($manifest));
            $passengers = $external['passengers'];

            return $this->success([
                'manifest' => $external,
                'data' => $passengers,
                'counts' => [
                    'all' => count($passengers),
                    'needAction' => 0,
                ],
            ], 'Manifest passengers.');
        }

        $resolved = $this->manifests->resolve($manifest);

        if (! $resolved) {
            throw NpisApiException::make(404, 'NOT_FOUND', 'Manifest not found.');
        }

        if ($resolved instanceof RoadManifest) {
            $passengers = $this->presenter->passengers($resolved);

            return $this->success([
                'manifest' => $this->presenter->manifest($resolved),
                'data' => $passengers,
                'counts' => [
                    'all' => count($passengers),
                    'needAction' => 0,
                ],
            ], 'Manifest passengers.');
        }

        $this->guardState($resolved->state_code, $this->officer($request));

        return $this->success([
            'manifest' => $this->presenter->manifest($resolved),
            'data' => $this->presenter->passengers($resolved),
            'counts' => [
                'all' => $resolved->passengers()->count(),
                'needAction' => $resolved->passengers()->whereIn('verdict', ['flagged', 'mismatch', 'unverified'])->count(),
            ],
        ], 'Manifest passengers.');
    }

    public function guests(Request $request, string $manifest): JsonResponse
    {
        $filters = $request->validate([
            'tab' => ['sometimes', 'in:all,need_action,verified'],
            'search' => ['sometimes', 'string', 'max:120'],
        ]);

        if (str_starts_with($manifest, 'htl_')) {
            $external = $this->hotels->externalManifest($this->hotelManifestPayload($manifest));
            $guests = $external['passengers'];
            $check = FieldCheck::query()
                ->where('manifest_id', $manifest)
                ->whereNull('manifest_type')
                ->latest('started_at')
                ->first();

            return $this->success([
                'manifest' => $external,
                'tab' => (string) ($filters['tab'] ?? 'all'),
                'counts' => [
                    'all' => count($guests),
                    'needAction' => 0,
                    'verified' => 0,
                    'pending' => count($guests),
                ],
                'latestCheck' => $check ? $this->presenter->check($check) : null,
                'data' => $guests,
            ], 'Guest list.');
        }

        $resolved = $this->manifests->resolve($manifest);

        if (! $resolved instanceof EmfManifest) {
            throw NpisApiException::make(404, 'NOT_FOUND', 'Guest lists are only available for hotel manifests.');
        }

        return $this->success($this->hotels->guests($this->officer($request), $resolved, $filters), 'Guest list.');
    }

    /**
     * @return array{manifest: array<string, mixed>, guests: list<array<string, mixed>>}
     */
    private function hotelManifestPayload(string $manifest): array
    {
        if (preg_match('/^htl_(\d+)$/', $manifest, $matches) !== 1) {
            throw NpisApiException::make(404, 'NOT_FOUND', 'Manifest not found.');
        }

        $payload = $this->hotelManifests->findById($matches[1]);

        if ($payload === null) {
            throw NpisApiException::make(404, 'NOT_FOUND', 'Manifest not found.');
        }

        return $payload;
    }
}
