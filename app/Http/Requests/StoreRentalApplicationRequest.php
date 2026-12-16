<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreRentalApplicationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === 'tenant' && $this->user()->account_status === 'active' && $this->user()->hasVerifiedEmail();
    }

    public function rules(): array
    {
        return ['move_in_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'], 'duration_months' => ['required', 'integer', 'between:1,120'], 'requested_slots' => ['required', 'integer', 'min:1'], 'message' => ['nullable', 'string', 'max:2000']];
    }
}
