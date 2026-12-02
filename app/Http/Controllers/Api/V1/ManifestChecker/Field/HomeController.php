<?php

namespace App\Http\Controllers\Api\V1\ManifestChecker\Field;

use App\Exceptions\NpisApiException;
use App\Http\Controllers\Api\V1\ManifestChecker\EmfApiController;
use App\Models\Emf\Manifest as EmfManifest;
use App\Services\Emf\Field\EmfFieldHomeService;
use App\Services\Emf\Field\EmfFieldManifestResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HomeController extends EmfApiController
{
    public function __construct(
        private readonly EmfFieldHomeService $home,
        private readonly EmfFieldManifestResolver $manifests,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return $this->success($this->home->home($this->officer($request)), 'Field home.');
    }

    public function search(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['required', 'string', 'min:2', 'max:120'],
            'type' => ['required', 'string', 'in:transport,hotel'],
        ]);

        return $this->success(
            $this->home->search((string) $validated['q'], $this->officer($request), (string) $validated['type']),
            'Manifest search.',
        );
    }

    public function upcoming(Request $request): JsonResponse
    {
        return $this->success($this->home->upcoming($this->officer($request)), 'Upcoming manifests.');
    }

    public function upcomingManifest(Request $request, string $manifest): JsonResponse
    {
        $resolved = $this->manifests->resolve($manifest);

        if (! $resolved) {
            throw NpisApiException::make(404, 'NOT_FOUND', 'Manifest not found.');
        }

        if ($resolved instanceof EmfManifest) {
            $this->guardState($resolved->state_code, $this->officer($request));
        }

        return $this->success($this->home->upcoming($this->officer($request), $manifest), 'Upcoming manifest.');
    }

    public function recent(Request $request): JsonResponse
    {
        $limit = min(50, max(1, (int) $request->integer('limit', 10)));

        return $this->success($this->home->recentChecks($this->officer($request), $limit), 'Recently checked manifests.');
    }
}
