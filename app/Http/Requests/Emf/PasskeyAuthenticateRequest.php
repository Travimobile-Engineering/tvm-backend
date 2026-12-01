<?php

namespace App\Http\Requests\Emf;

class PasskeyAuthenticateRequest extends EmfRequest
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
            'response.authenticatorData' => ['required', 'string'],
            'response.signature' => ['required', 'string'],
            'response.userHandle' => ['sometimes', 'nullable', 'string'],
        ];
    }
}
