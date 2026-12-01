<?php

namespace App\Http\Requests\Emf;

class DeviceVerifyRequest extends EmfRequest
{
    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'deviceId' => ['required', 'string', 'max:64'],
            'deviceToken' => ['required', 'string', 'max:128'],
        ];
    }
}
