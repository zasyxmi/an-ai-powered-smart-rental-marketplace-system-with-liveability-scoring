<?php

namespace App\Http\Requests\Auth;

use App\Models\User;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => Str::lower(trim($this->input('email')))]);
        }
        if (is_string($this->input('phone'))) {
            $this->merge(['phone' => preg_replace('/[\\s()\\-]/', '', $this->input('phone'))]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')],
            'phone' => ['required', 'string', 'max:20', 'regex:/^\\+?[0-9]{8,15}$/'],
            'role' => ['required', Rule::in(User::MARKETPLACE_ROLES)],
            'password' => [
                'bail', 'required', 'string', 'max:72', 'confirmed', Password::min(8)->mixedCase()->numbers(),
                function (string $attribute, string $value, Closure $fail): void {
                    if (strlen($value) > 72 || str_contains($value, "\0")) {
                        $fail('Please use a shorter password without unsupported characters.');
                    }
                },
            ],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.required' => 'Please enter your full name.',
            'email.required' => 'Please enter your email address.',
            'email.unique' => 'An account with this email address already exists.',
            'phone.required' => 'Please enter your phone number.',
            'phone.regex' => 'Enter a valid phone number with 8 to 15 digits, such as +60123456789.',
            'role.in' => 'Please select Tenant or Landlord. Admin accounts cannot be registered here.',
            'role.required' => 'Please select Tenant or Landlord.',
            'password.confirmed' => 'The password confirmation does not match.',
        ];
    }
}
