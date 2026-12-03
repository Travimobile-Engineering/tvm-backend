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
            $check = FieldCheck::query()
                ->where('manifest_id', $manifest)
                ->whereNull('manifest_type')
                ->latest('started_at')
                ->first();
            $seats = $check ? $check->seats->keyBy('manifest_passenger_id') : collect();

            $guests = array_map(function (array $guest) use ($seats): array {
                $seat = $seats->get($guest['passengerId'] ?? '');

                if ($seat === null) {
                    return $guest;
                }

                $status = match ($seat->status) {
                    'pending' => 'unverified',
                    'present', 'cleared_with_note' => 'verified',
                    default => $seat->status,
                };

                return [
                    ...$guest,
                    'status' => $status,
                    'verificationState' => $status,
                    'verification' => $status,
                    'seatStatus' => $seat->status,
                    'reason' => $seat->reason,
                ];
            }, $external['passengers']);

            $needsAction = static fn (array $guest): bool => in_array($guest['status'] ?? 'unverified', ['flagged', 'mismatch', 'unverified', 'escalated', 'watchlist_hit', 'failed'], true);
            $tab = (string) ($filters['tab'] ?? 'all');
            $search = trim((string) ($filters['search'] ?? ''));
            $listed = count($guests);
            $filtered = array_values(array_filter($guests, function (array $guest) use ($tab, $search, $needsAction): bool {
                if ($tab === 'need_action' && ! $needsAction($guest)) {
                    return false;
                }

                if ($tab === 'verified' && ($guest['status'] ?? null) !== 'verified') {
                    return false;
                }

                if ($search === '') {
                    return true;
                }

                $needle = strtolower($search);

                return str_contains(strtolower((string) ($guest['fullName'] ?? '')), $needle)
                    || str_contains(strtolower((string) ($guest['room'] ?? '')), $needle)
                    || str_contains((string) ($guest['ninMasked'] ?? ''), $search);
            }));

            return $this->success([
                'manifest' => $external,
                'tab' => $tab,
                'counts' => [
                    'all' => $listed,
                    'guests' => $listed,
                    'listed' => $listed,
                    'needAction' => count(array_filter($guests, $needsAction)),
                    'verified' => count(array_filter($guests, static fn (array $guest): bool => ($guest['status'] ?? null) === 'verified')),
                    'pending' => count(array_filter($guests, static fn (array $guest): bool => ($guest['status'] ?? 'unverified') === 'unverified')),
                ],
                'latestCheck' => $check ? $this->presenter->check($check) : null,
                'data' => $filtered,
                'passengers' => $filtered,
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
