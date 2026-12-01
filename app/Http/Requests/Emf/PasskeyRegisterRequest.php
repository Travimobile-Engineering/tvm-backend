<?php

namespace App\Http\Requests\Emf;

class PasskeyRegisterRequest extends EmfRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'id' => ['required', 'string', 'max:512'],
            'rawId' => ['required', 'string', 'max:512'],
            'type' => ['required', 'in:public-key'],
            'response.clientDataJSON' => ['required', 'string'],
            'response.attestationObject' => ['required', 'string'],
            'response.transports' => ['sometimes', 'array'],
            'response.transports.*' => ['string', 'max:32'],
            'deviceName' => ['nullable', 'string', 'max:120'],
        ];
    }
}
