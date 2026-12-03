<?php

namespace App\Http\Controllers\Api\V1\ManifestChecker;

use App\Services\Emf\EmfConsoleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ConsoleController extends EmfApiController
{
    public function __construct(private readonly EmfConsoleService $console) {}

    public function bootstrap(Request $request): JsonResponse
    {
        return $this->success($this->console->bootstrap($this->officer($request)), 'Console bootstrap.');
    }

    public function mapFeatures(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'bbox' => ['sometimes', 'string', 'regex:/^-?\d{1,3}(\.\d+)?,-?\d{1,3}(\.\d+)?,-?\d{1,3}(\.\d+)?,-?\d{1,3}(\.\d+)?$/'],
            'layers' => ['sometimes', 'string', 'max:200'],
            'modes' => ['sometimes', 'string', 'max:120'],
            'q' => ['sometimes', 'string', 'max:120'],
        ]);

        return $this->success(
            $this->console->mapFeatures($this->officer($request), $filters),
            'Map features.'
        );
    }

    public function search(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['required', 'string', 'min:2', 'max:120'],
        ]);

        return $this->success(
            $this->console->search($this->officer($request), (string) $validated['q']),
            'Search results.'
        );
    }
}
