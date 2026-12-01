<?php

namespace App\Http\Requests\Emf\Field;

use App\Http\Requests\Emf\EmfRequest;

class PhoneUpdateRequest extends EmfRequest
{
    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', 'min:10', 'max:20', 'regex:/^\+?[0-9 ()-]{10,20}$/'],
            'currentPassword' => ['sometimes', 'string', 'min:6'],
        ];
    }
}
