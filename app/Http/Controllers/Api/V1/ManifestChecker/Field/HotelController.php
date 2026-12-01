<?php

namespace App\Http\Controllers\Api\V1\ManifestChecker\Field;

use App\Http\Controllers\Api\V1\ManifestChecker\EmfApiController;
use App\Models\Emf\FieldCheck;
use App\Models\Emf\Manifest;
use App\Services\Emf\Field\EmfFieldHotelService;
use App\Services\Emf\Field\EmfFieldPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HotelController extends EmfApiController
{
    public function __construct(
        private readonly EmfFieldHotelService $hotels,
        private readonly EmfFieldPresenter $presenter,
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

    public function manifest(Request $request, Manifest $manifest): JsonResponse
    {
        $officer = $this->officer($request);
        $this->guardState($manifest->state_code, $officer);
        $check = FieldCheck::query()->where('manifest_id', $manifest->id)->latest('started_at')->first();

        return $this->success([
            ...$this->presenter->manifest($manifest, true, true),
            'summary' => $this->hotels->manifestSummary($manifest),
            'latestCheck' => $check ? $this->presenter->check($check) : null,
            'actions' => $manifest->mode === 'hospitality'
                ? ['start_check', 'search_guests', 'report_incident', 'escalate']
                : ['start_check', 'search_passengers', 'report_incident', 'escalate'],
        ], 'Manifest detail.');
    }

    public function passengers(Request $request, Manifest $manifest): JsonResponse
    {
        $this->guardState($manifest->state_code, $this->officer($request));

        return $this->success([
            'manifest' => $this->presenter->manifest($manifest),
            'data' => $this->presenter->passengers($manifest),
            'counts' => [
                'all' => $manifest->passengers()->count(),
                'needAction' => $manifest->passengers()->whereIn('verdict', ['flagged', 'mismatch', 'unverified'])->count(),
            ],
        ], 'Manifest passengers.');
    }

    public function guests(Request $request, Manifest $manifest): JsonResponse
    {
        $filters = $request->validate([
            'tab' => ['sometimes', 'in:all,need_action,verified'],
            'search' => ['sometimes', 'string', 'max:120'],
        ]);

        return $this->success($this->hotels->guests($this->officer($request), $manifest, $filters), 'Guest list.');
    }
}
