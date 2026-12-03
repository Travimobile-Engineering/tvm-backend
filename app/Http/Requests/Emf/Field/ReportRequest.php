<?php

namespace App\Http\Requests\Emf\Field;

use App\Http\Requests\Emf\EmfRequest;
use App\Models\Emf\Manifest as EmfManifest;
use App\Models\Manifest as RoadManifest;
use Closure;

class ReportRequest extends EmfRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'category' => ['required', 'in:unregistered_manifest,suspicious_person,document_nin_fraud,watchlist_hit,overloading_unmanifested,vehicle_evaded_stop,security_threat_distress'],
            'severity' => ['required', 'in:low,medium,high,critical'],
            'title' => ['nullable', 'string', 'max:200'],
            'note' => ['nullable', 'string', 'max:4000'],
            'manifestId' => ['nullable', 'string', $this->manifestRule()],
            'location' => ['nullable', 'string', 'max:200'],
            'checkpoint' => ['nullable', 'string', 'max:200'],
            'place' => ['nullable', 'string', 'max:200'],
            'linkedVehicle' => ['nullable', 'string', 'max:32'],
            'vehicleType' => ['nullable', 'string', 'max:64'],
            'subjectName' => ['nullable', 'string', 'max:200'],
            'propertyName' => ['nullable', 'string', 'max:200'],
            'room' => ['nullable', 'string', 'max:16'],
            'actionTaken' => ['nullable', 'string', 'max:64'],
            'seat' => ['nullable', 'string', 'max:16'],
            'seatId' => ['nullable', 'string', 'max:64'],
            'fieldCheckId' => ['nullable', 'string', 'exists:emf_field_checks,id'],
            'gpsLatitude' => ['nullable', 'numeric', 'between:-90,90'],
            'gpsLongitude' => ['nullable', 'numeric', 'between:-180,180'],
            'occurredAt' => ['nullable', 'date'],
            'saveOffline' => ['sometimes', 'boolean'],
            'escalateToOps' => ['sometimes', 'boolean'],
            'clientReportId' => ['nullable', 'string', 'max:80'],
            'localId' => ['nullable', 'string', 'max:80'],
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

    /**
     * Accept EMF manifest ids, `road_<id>` transport manifest ids and
     * `htl_<id>` hotel manifests resolved from hotel-management.
     */
    private function manifestRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $id = (string) $value;
            $key = substr($id, 5);

            if (str_starts_with($id, 'htl_')) {
                if (ctype_digit($key) && (int) $key > 0) {
                    return;
                }
            } else {
                $exists = str_starts_with($id, 'road_')
                    ? ctype_digit($key) && RoadManifest::query()->whereKey((int) $key)->exists()
                    : EmfManifest::query()->whereKey($id)->exists();

                if ($exists) {
                    return;
                }
            }

            $fail('The selected '.$attribute.' is invalid.');
        };
    }
}
