<?php

namespace App\Http\Requests\Emf;

class ActivateOfficerRequest extends EmfRequest
{
    /**
     * @return array<string, string>
     */
    public function rules(): array
    {
        return [
            'email' => 'nullable|required_without:serviceNumber|email|max:255',
            'serviceNumber' => 'nullable|required_without:email|string|max:32',
            'token' => 'required|string|max:128',
            'password' => 'required|string|min:8|confirmed',
        ];
    }
}
