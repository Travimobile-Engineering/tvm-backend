<?php

namespace App\Http\Requests\Npis;

use Illuminate\Foundation\Http\FormRequest;

class UpdateRegistrationProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'profile' => ['sometimes', 'array'],
            'profile.fullName' => ['sometimes', 'string', 'max:100'],
            'profile.sector' => ['sometimes', 'nullable', 'string', 'in:police,security_agency,government,transport,hospitality,private_sector,media,other'],
            'profile.rankCode' => ['sometimes', 'nullable', 'string', 'max:16'],
            'profile.stateCode' => ['sometimes', 'nullable', 'string', 'max:8'],
            'profile.commandId' => ['sometimes', 'nullable', 'string', 'max:64'],
            'profile.unitId' => ['sometimes', 'nullable', 'string', 'max:64'],
            'profile.unitOtherName' => ['sometimes', 'nullable', 'string', 'max:120'],
            'profile.organization' => ['sometimes', 'nullable', 'string', 'max:120'],
            'profile.designation' => ['sometimes', 'nullable', 'string', 'max:120'],
            'profile.vendorService' => ['sometimes', 'nullable', 'string', 'in:usher,caterer,cleaner,security,photographer,videographer,journalist,driver,decorator,other'],
            'profile.vendorServiceOther' => ['sometimes', 'nullable', 'string', 'max:80'],
            'photo' => ['sometimes', 'nullable', 'string'],
        ];
    }
}
