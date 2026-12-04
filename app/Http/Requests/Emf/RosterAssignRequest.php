<?php

namespace App\Http\Requests\Emf;

class RosterAssignRequest extends EmfRequest
{
    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'dutyPointId' => ['required', 'string', 'exists:emf_duty_points,id'],
            'officerId' => ['nullable', 'string', 'exists:emf_officers,id'],
            'supervisorId' => ['nullable', 'string', 'exists:emf_officers,id'],
            'officerIds' => ['sometimes', 'array'],
            'officerIds.*' => ['string', 'exists:emf_officers,id'],
            'date' => ['required', 'date'],
            'shift' => ['required_without:shiftRotation', 'string', 'max:64'],
            'shiftRotation' => ['required_without:shift', 'string', 'max:64'],
            'shiftLabel' => ['nullable', 'string', 'max:64'],
            'assignmentType' => ['sometimes', 'in:team,individual'],
            'repeatWeekly' => ['sometimes', 'boolean'],
            'repeatWeeks' => ['sometimes', 'integer', 'min:1', 'max:12'],
            'regularShift' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
