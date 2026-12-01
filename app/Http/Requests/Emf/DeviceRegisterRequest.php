<?php

namespace App\Http\Requests\Emf;

class DeviceRegisterRequest extends EmfRequest
{
    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'deviceId' => ['sometimes', 'string', 'max:64'],
            'deviceName' => ['required', 'string', 'max:120'],
            'platform' => ['nullable', 'string', 'max:64'],
            'appVersion' => ['nullable', 'string', 'max:32'],
        ];
    }
}
