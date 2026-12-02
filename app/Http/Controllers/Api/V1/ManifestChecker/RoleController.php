<?php

namespace App\Http\Controllers\Api\V1\ManifestChecker;

use App\Models\Emf\EmfRole;
use App\Services\Emf\EmfRoleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RoleController extends EmfApiController
{
    public function __construct(private readonly EmfRoleService $roles) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['sometimes', 'string', 'max:120'],
            'category' => ['sometimes', 'string', 'max:64'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'pageSize' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->success($this->roles->roles($filters), 'Roles and permissions.');
    }

    public function catalog(): JsonResponse
    {
        return $this->success([
            'modules' => $this->roles->moduleCatalog(),
            'actions' => EmfRoleService::ACTIONS,
        ], 'Role permission catalog.');
    }

    public function show(EmfRole $role): JsonResponse
    {
        return $this->success($this->roles->show($role), 'Role detail.');
    }

    public function store(Request $request): JsonResponse
    {
        $payload = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'roleKey' => ['sometimes', 'string', 'max:64'],
            'description' => ['nullable', 'string', 'max:2000'],
            'category' => ['nullable', 'string', 'max:64'],
            'permissions' => ['sometimes', 'array'],
            'permissions.*' => ['string', 'max:64'],
            'matrix' => ['sometimes', 'array'],
        ]);

        return $this->success($this->roles->create($payload, $this->officer($request), $request), 'Role created.', 201);
    }

    public function update(Request $request, EmfRole $role): JsonResponse
    {
        $payload = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'category' => ['nullable', 'string', 'max:64'],
            'permissions' => ['sometimes', 'array'],
            'permissions.*' => ['string', 'max:64'],
            'matrix' => ['sometimes', 'array'],
        ]);

        return $this->success($this->roles->update($role, $payload, $this->officer($request), $request), 'Role updated.');
    }

    public function destroy(Request $request, EmfRole $role): JsonResponse
    {
        $this->roles->delete($role, $this->officer($request), $request);

        return $this->success(null, 'Role deleted.');
    }
}
