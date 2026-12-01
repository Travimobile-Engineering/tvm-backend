<?php

namespace App\Http\Requests\Emf;

class TwoFactorVerifyRequest extends EmfRequest
{
    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'challengeToken' => ['required', 'string', 'max:128'],
            'code' => ['required', 'string', 'max:32'],
        ];
    }
}
