<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

class VerifyEmailOtpRequest extends FormRequest
{
    public function authorize(): bool
    {
        return in_array($this->user()?->role, ['tenant', 'landlord'], true);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['otp' => ['bail', 'required', 'string', 'regex:/^[0-9]{6}$/']];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'otp.required' => 'Please enter the six-digit code from your email.',
            'otp.string' => 'Please enter a six-digit numeric code.',
            'otp.regex' => 'Please enter a six-digit numeric code.',
        ];
    }
}
