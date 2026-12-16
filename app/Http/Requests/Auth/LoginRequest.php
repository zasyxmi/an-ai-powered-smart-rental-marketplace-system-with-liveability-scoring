<?php

namespace App\Http\Requests\Auth;

use App\Models\User;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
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
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => [
                'bail', 'required', 'string', 'max:72',
                function (string $attribute, string $value, Closure $fail): void {
                    if (strlen($value) > 72 || str_contains($value, "\0")) {
                        $fail('Please use a shorter password without unsupported characters.');
                    }
                },
            ],
            'remember' => ['sometimes', 'boolean'],
        ];
    }

    public function authenticate(bool $admin = false): void
    {
        $key = 'login:'.hash('sha256', $this->input('email').'|'.$this->ip());
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages([
                'email' => 'Too many sign-in attempts. Please try again in '.RateLimiter::availableIn($key).' seconds.',
            ]);
        }

        if (! Auth::attemptWhen(
            $this->safe()->only(['email', 'password']),
            fn (User $user): bool => $user->account_status === 'active'
                && in_array($user->role, $admin ? [User::ROLE_ADMIN] : User::MARKETPLACE_ROLES, true),
            $this->boolean('remember'),
        )) {
            RateLimiter::hit($key, 60);
            throw ValidationException::withMessages([
                'email' => 'The email or password is incorrect, or this account cannot sign in here.',
            ]);
        }

        RateLimiter::clear($key);
    }
}
