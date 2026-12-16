<?php

namespace App\Http\Requests;

use App\Http\Requests\Auth\RegisterRequest;

class UpdateProfilePasswordRequest extends UpdateProfileRequest
{
    public function rules(): array
    {
        $registration = (new RegisterRequest)->rules();

        return ['current_password' => ['required', 'string', 'max:72', 'current_password:web'],
            'password' => [...$registration['password'], 'different:current_password']];
    }

    public function messages(): array
    {
        return [...parent::messages(), 'current_password.current_password' => 'Current password is incorrect.',
            'password.different' => 'Choose a password different from your current password.'];
    }
}
