<?php

namespace App\Http\Requests\Emf\Field;

use App\Http\Requests\Emf\EmfRequest;

class VehicleAlertRequest extends EmfRequest
{
    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'category' => ['required', 'in:watchlist_hit,suspected_impersonation,trafficking,refusal,kidnapping,contraband,overloading_unmanifested,vehicle_evaded_stop,security_threat_distress,other'],
            'severity' => ['sometimes', 'in:low,medium,high,critical'],
            'actionTaken' => ['sometimes', 'in:vehicle_detained,subject_isolated,vehicle_fled,held_at_front_desk,guest_isolated,guest_left_hotel'],
            'note' => ['nullable', 'string', 'max:2000'],
            'occurredAt' => ['nullable', 'date'],
            'checkpoint' => ['nullable', 'string', 'max:200'],
            'vehicleType' => ['nullable', 'string', 'max:64'],
            'subjectName' => ['nullable', 'string', 'max:200'],
            'assigneeId' => ['nullable', 'string', 'exists:emf_officers,id'],
            'evidence' => ['sometimes', 'array'],
            'evidence.*.type' => ['required_with:evidence', 'in:photo,id_image,document,audio,voice_note'],
            'evidence.*.fileUrl' => ['required_with:evidence', 'url', 'max:2048'],
            'evidence.*.fileSize' => ['nullable', 'integer', 'min:1'],
            'evidence.*.durationSeconds' => ['nullable', 'integer', 'min:1'],
            'evidenceFiles' => ['sometimes', 'array'],
            'evidenceFiles.*' => ['file', 'max:10240'],
        ];
    }
}
