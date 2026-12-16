<?php

namespace App\Http\Requests;

use App\Http\Requests\Auth\RegisterRequest;
use App\Models\User;

class UpdateProfileRequest extends RegisterRequest
{
    public function authorize(): bool
    {
        return in_array($this->user()?->role, User::MARKETPLACE_ROLES, true) && $this->user()->account_status === 'active' && $this->user()->hasVerifiedEmail();
    }

    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();
        if (is_string($this->input('name'))) {
            $this->merge(['name' => trim($this->input('name'))]);
        }
    }

    public function rules(): array
    {
        $registration = parent::rules();

        return ['name' => [...$registration['name'], 'not_regex:/[\x00-\x1F\x7F]/u'], 'phone' => $registration['phone']];
    }
}
