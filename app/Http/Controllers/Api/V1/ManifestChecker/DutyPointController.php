<?php

namespace App\Http\Controllers\Api\V1\ManifestChecker;

use App\Http\Requests\Emf\RosterAssignRequest;
use App\Http\Requests\Emf\RosterWeekRequest;
use App\Models\Emf\DutyPoint;
use App\Models\Emf\DutyRoster;
use App\Services\Emf\EmfDutyPointService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DutyPointController extends EmfApiController
{
    public function __construct(private readonly EmfDutyPointService $dutyPoints) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'stateCode' => ['sometimes', 'string', 'max:8'],
            'mode' => ['sometimes', 'in:road,sea,air,rail,hospitality'],
            'type' => ['sometimes', 'in:motor_park,jetty,airport,rail,hotel,other'],
            'search' => ['sometimes', 'string', 'max:160'],
            'lgaId' => ['sometimes', 'string', 'max:64'],
            'division' => ['sometimes', 'string', 'max:160'],
            'status' => ['sometimes', 'in:active,inactive'],
            'sort' => ['sometimes', 'in:name,updated'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'pageSize' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->success($this->dutyPoints->directory($filters, $this->officer($request)), 'Duty points.');
    }

    public function show(Request $request, DutyPoint $dutyPoint): JsonResponse
    {
        $this->guardState($dutyPoint->state_code, $this->officer($request));

        return $this->success($this->dutyPoints->show($dutyPoint), 'Duty point detail.');
    }

    public function summary(Request $request, DutyPoint $dutyPoint): JsonResponse
    {
        $officer = $this->officer($request);
        $this->guardState($dutyPoint->state_code, $officer);

        return $this->success(
            $this->dutyPoints->summary($dutyPoint, $officer),
            'Duty point summary.'
        );
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'stateCode' => ['sometimes', 'string', 'exists:emf_states,code'],
            'lgaId' => ['sometimes', 'nullable', 'string', 'exists:emf_lgas,id'],
            'name' => ['required', 'string', 'max:160'],
            'type' => ['required', 'in:motor_park,jetty,airport,rail,hotel,other'],
            'division' => ['nullable', 'string', 'max:160'],
            'locationDetail' => ['nullable', 'string', 'max:160'],
            'address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'landmark' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
            'shiftStart' => ['sometimes', 'date_format:H:i'],
            'shiftEnd' => ['sometimes', 'date_format:H:i'],
            'facilities' => ['sometimes', 'array'],
            'facilities.*.name' => ['required_with:facilities', 'string', 'max:160'],
            'facilities.*.address' => ['nullable', 'string', 'max:255'],
            'facilities.*.latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'facilities.*.longitude' => ['nullable', 'numeric', 'between:-180,180'],
        ]);

        $result = $this->dutyPoints->create($validated, $this->officer($request), $request);

        return $this->success([
            ...$result,
            'dutyPointId' => $result['dutyPoint']['dutyPointId'],
            'name' => $result['dutyPoint']['name'],
        ], 'Duty point created.', 201);
    }

    public function update(Request $request, DutyPoint $dutyPoint): JsonResponse
    {
        $this->guardState($dutyPoint->state_code, $this->officer($request));
        $validated = $request->validate([
            'lgaId' => ['sometimes', 'nullable', 'string', 'exists:emf_lgas,id'],
            'name' => ['sometimes', 'string', 'max:160'],
            'type' => ['sometimes', 'in:motor_park,jetty,airport,rail,hotel,other'],
            'division' => ['sometimes', 'nullable', 'string', 'max:160'],
            'locationDetail' => ['sometimes', 'nullable', 'string', 'max:160'],
            'address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'landmark' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
            'shiftStart' => ['sometimes', 'date_format:H:i'],
            'shiftEnd' => ['sometimes', 'date_format:H:i'],
            'status' => ['sometimes', 'in:active,inactive'],
            'facilities' => ['sometimes', 'array'],
            'facilities.*.name' => ['required_with:facilities', 'string', 'max:160'],
            'facilities.*.address' => ['nullable', 'string', 'max:255'],
            'facilities.*.latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'facilities.*.longitude' => ['nullable', 'numeric', 'between:-180,180'],
        ]);

        $result = $this->dutyPoints->update($dutyPoint, $validated, $this->officer($request), $request);

        return $this->success([
            ...$result,
            'dutyPointId' => $result['dutyPoint']['dutyPointId'],
            'name' => $result['dutyPoint']['name'],
            'status' => $result['dutyPoint']['status'],
        ], 'Duty point updated.');
    }

    public function deactivate(Request $request, DutyPoint $dutyPoint): JsonResponse
    {
        $this->guardState($dutyPoint->state_code, $this->officer($request));
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);

        return $this->success($this->dutyPoints->setStatus($dutyPoint, 'inactive', $this->officer($request), $validated['reason'] ?? null, $request), 'Duty point deactivated.');
    }

    public function reactivate(Request $request, DutyPoint $dutyPoint): JsonResponse
    {
        $this->guardState($dutyPoint->state_code, $this->officer($request));

        return $this->success($this->dutyPoints->setStatus($dutyPoint, 'active', $this->officer($request), null, $request), 'Duty point reactivated.');
    }

    public function roster(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'weekStart' => ['sometimes', 'date'],
            'stateCode' => ['sometimes', 'string', 'max:8'],
            'mode' => ['sometimes', 'in:road,sea,air,rail,hospitality'],
            'type' => ['sometimes', 'in:motor_park,jetty,airport,rail,hotel,other'],
            'dutyPointId' => ['sometimes', 'string', 'exists:emf_duty_points,id'],
        ]);

        return $this->success($this->dutyPoints->roster($filters, $this->officer($request)), 'Duty roster.');
    }

    public function assign(RosterAssignRequest $request): JsonResponse
    {
        return $this->success($this->dutyPoints->assign($request->validated(), $this->officer($request), $request), 'Roster slot assigned.');
    }

    public function showAssignment(Request $request, DutyRoster $roster): JsonResponse
    {
        $this->guardState($roster->dutyPoint?->state_code, $this->officer($request));

        return $this->success($this->dutyPoints->showAssignment($roster), 'Roster assignment.');
    }

    public function updateAssignment(Request $request, DutyRoster $roster): JsonResponse
    {
        $this->guardState($roster->dutyPoint?->state_code, $this->officer($request));
        $validated = $request->validate([
            'supervisorId' => ['sometimes', 'nullable', 'string', 'exists:emf_officers,id'],
            'officerIds' => ['sometimes', 'array'],
            'officerIds.*' => ['string', 'exists:emf_officers,id'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'assignmentType' => ['sometimes', 'in:team,individual'],
            'regularShift' => ['sometimes', 'boolean'],
        ]);

        return $this->success($this->dutyPoints->updateAssignment($roster, $validated, $this->officer($request), $request), 'Roster assignment updated.');
    }

    public function removeAssignment(Request $request, DutyRoster $roster): JsonResponse
    {
        $this->guardState($roster->dutyPoint?->state_code, $this->officer($request));
        $this->dutyPoints->removeAssignment($roster, $this->officer($request), $request);

        return $this->success(null, 'Roster assignment removed.');
    }

    public function setSupervisor(Request $request, DutyRoster $roster): JsonResponse
    {
        $this->guardState($roster->dutyPoint?->state_code, $this->officer($request));
        $validated = $request->validate(['supervisorId' => ['required', 'string', 'exists:emf_officers,id']]);

        return $this->success($this->dutyPoints->setSupervisor($roster, $validated, $this->officer($request), $request), 'Supervisor set.');
    }

    public function setOfficers(Request $request, DutyRoster $roster): JsonResponse
    {
        $this->guardState($roster->dutyPoint?->state_code, $this->officer($request));
        $validated = $request->validate([
            'officerIds' => ['required', 'array', 'min:1'],
            'officerIds.*' => ['string', 'exists:emf_officers,id'],
        ]);

        return $this->success($this->dutyPoints->setOfficers($roster, $validated, $this->officer($request), $request), 'Officers assigned.');
    }

    public function setRegularShift(Request $request, DutyRoster $roster): JsonResponse
    {
        $this->guardState($roster->dutyPoint?->state_code, $this->officer($request));
        $validated = $request->validate(['shiftLabel' => ['sometimes', 'string', 'max:64']]);

        return $this->success($this->dutyPoints->setRegularShift($roster, $validated, $this->officer($request), $request), 'Regular shift set.');
    }

    public function publish(RosterWeekRequest $request): JsonResponse
    {
        $count = $this->dutyPoints->publish((string) $request->string('weekStart'), $this->officer($request), $request);

        return $this->success(['publishedSlots' => $count], 'Roster published.');
    }

    public function autoFill(RosterWeekRequest $request): JsonResponse
    {
        return $this->success(
            $this->dutyPoints->autoFill((string) $request->string('weekStart'), $this->officer($request), $request),
            'Roster vacancies filled.'
        );
    }
}
