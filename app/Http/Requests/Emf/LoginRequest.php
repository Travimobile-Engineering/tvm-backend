<?php

namespace App\Http\Requests\Emf;

class LoginRequest extends EmfRequest
{
    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'email' => ['nullable', 'required_without:serviceNumber', 'email', 'max:255'],
            'serviceNumber' => ['nullable', 'required_without:email', 'string', 'max:32'],
            'password' => ['required', 'string', 'min:6'],
            'deviceId' => ['sometimes', 'string', 'max:64'],
            'deviceName' => ['sometimes', 'string', 'max:120'],
            'platform' => ['sometimes', 'string', 'max:64'],
        ];
    }
}
