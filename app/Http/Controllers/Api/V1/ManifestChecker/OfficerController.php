<?php

namespace App\Http\Controllers\Api\V1\ManifestChecker;

use App\Http\Requests\Emf\CreateOfficerRequest;
use App\Models\Emf\Device;
use App\Models\Emf\Officer;
use App\Services\Emf\EmfAccessService;
use App\Services\Emf\EmfOfficerDirectoryService;
use App\Services\Emf\EmfOfficerProvisioningService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OfficerController extends EmfApiController
{
    public function __construct(
        private readonly EmfAccessService $access,
        private readonly EmfOfficerProvisioningService $provisioning,
        private readonly EmfOfficerDirectoryService $directory,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', 'in:active,invited,suspended,deactivated,on_duty,off_duty,pending_activation'],
            'role' => ['sometimes', 'string', 'max:64'],
            'unit' => ['sometimes', 'string', 'max:160'],
            'lgaId' => ['sometimes', 'string', 'max:64'],
            'grant' => ['sometimes', 'in:free,active'],
            'search' => ['sometimes', 'string', 'max:120'],
            'stateCode' => ['sometimes', 'string', 'max:8'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'pageSize' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        if (isset($filters['grant'])) {
            $result = $this->access->officers($filters, $this->officer($request));

            return $this->success($result, 'Officers and access.');
        }

        return $this->success($this->directory->directory($filters, $this->officer($request)), 'Officers and access.');
    }

    public function show(Request $request, Officer $officer): JsonResponse
    {
        $this->guardOfficerScope($officer, $request);

        return $this->success($this->directory->overview($officer), 'Officer profile.');
    }

    public function access(Request $request, Officer $officer): JsonResponse
    {
        $this->guardOfficerScope($officer, $request);

        return $this->success($this->directory->access($officer), 'Officer access and assignments.');
    }

    public function activity(Request $request, Officer $officer): JsonResponse
    {
        $this->guardOfficerScope($officer, $request);
        $filters = $request->validate([
            'type' => ['sometimes', 'string', 'max:64'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'pageSize' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->success($this->directory->activity($officer, $filters), 'Officer activity and history.');
    }

    public function account(Request $request, Officer $officer): JsonResponse
    {
        $this->guardOfficerScope($officer, $request);

        return $this->success($this->directory->account($officer), 'Officer account and security.');
    }

    public function sessions(Request $request, Officer $officer): JsonResponse
    {
        $this->guardOfficerScope($officer, $request);

        return $this->success(['data' => $this->directory->sessions($officer)], 'Officer sessions.');
    }

    public function revokeSession(Request $request, Officer $officer, string $session): JsonResponse
    {
        $this->guardOfficerScope($officer, $request);
        $this->directory->revokeSession($officer, $session, $this->officer($request), $request);

        return $this->success(null, 'Session signed out.');
    }

    public function officerDevices(Request $request, Officer $officer): JsonResponse
    {
        $this->guardOfficerScope($officer, $request);

        return $this->success(['data' => $this->directory->devices($officer)], 'Officer devices.');
    }

    public function revokeDevice(Request $request, Officer $officer, Device $device): JsonResponse
    {
        $this->guardOfficerScope($officer, $request);
        $this->directory->revokeDevice($officer, $device, $this->officer($request), $request);

        return $this->success(null, 'Device signed out.');
    }

    private function guardOfficerScope(Officer $officer, Request $request): void
    {
        $this->guardState($officer->state_code, $this->officer($request));
    }

    public function store(CreateOfficerRequest $request): JsonResponse
    {
        $result = $this->provisioning->create($request->validated(), $this->officer($request), $request);

        return $this->success($result, 'Officer account created.', 201);
    }

    public function resendInvite(Request $request, Officer $officer): JsonResponse
    {
        return $this->success($this->provisioning->resendInvite($officer, $this->officer($request), $request), 'Activation invite resent.');
    }

    public function resetPassword(Request $request, Officer $officer): JsonResponse
    {
        return $this->success($this->provisioning->resetPassword($officer, $this->officer($request), $request), 'Temporary password generated.');
    }

    public function performance(Officer $officer): JsonResponse
    {
        return $this->success($this->access->performance($officer), 'Officer performance.');
    }

    public function suspend(Request $request, Officer $officer): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        $this->access->setOfficerStatus($officer, 'suspended', $this->officer($request), (string) $validated['reason'], $request);

        return $this->success($this->access->performance($officer->fresh()), 'Officer account suspended.');
    }

    public function reactivate(Request $request, Officer $officer): JsonResponse
    {
        $this->access->setOfficerStatus($officer, 'off_duty', $this->officer($request), null, $request);

        return $this->success($this->access->performance($officer->fresh()), 'Officer account reactivated.');
    }

    public function devices(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', 'in:pending,approved,blocked'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'pageSize' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $result = $this->access->devices($filters);

        return $this->success([
            'data' => $result['data'],
            'pagination' => $result['pagination'],
        ], 'Device approvals.');
    }

    public function approveDevice(Request $request, Device $device): JsonResponse
    {
        $this->access->decideDevice($device, 'approved', $this->officer($request), $request);

        return $this->success(['deviceId' => $device->id, 'status' => 'approved'], 'Device approved.');
    }

    public function blockDevice(Request $request, Device $device): JsonResponse
    {
        $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        $this->access->decideDevice($device, 'blocked', $this->officer($request), $request);

        return $this->success(['deviceId' => $device->id, 'status' => 'blocked'], 'Device blocked.');
    }
}
