<?php

namespace App\Http\Requests;

use App\Models\Property;
use App\Services\PropertyMatchingService;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

class BrowsePropertiesRequest extends FormRequest
{
    public const SORTS = ['best_match' => 'Best Match', 'newest' => 'Newest listings', 'rent_asc' => 'Rent: low to high', 'rent_desc' => 'Rent: high to low', 'score_desc' => 'Liveability: high to low'];

    public const PREFERENCES = ['non_smoking' => 'Non-smoking', 'pet_friendly' => 'Pet-friendly', 'student_friendly' => 'Student-friendly', 'working_adult_friendly' => 'Working-adult-friendly', 'quiet_environment' => 'Quiet environment', 'available_only' => 'Available slots only'];

    public const MATCHING_KEYS = ['city', 'location', 'min_rent', 'max_rent', 'preferred_gender', 'non_smoking', 'pet_friendly', 'student_friendly', 'working_adult_friendly', 'quiet_environment'];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $rules = [
            'q' => ['nullable', 'string', 'max:120'], 'city' => ['nullable', 'string', 'max:100'],
            'location' => ['nullable', 'string', 'max:255'],
            'min_rent' => ['nullable', 'numeric', 'min:0', 'max:99999999.99', 'decimal:0,2'],
            'max_rent' => ['nullable', 'numeric', 'min:0', 'max:99999999.99', 'decimal:0,2'],
            'property_type' => ['nullable', Rule::in(Property::TYPES)],
            'preferred_gender' => ['nullable', Rule::in(['female', 'male', 'any'])],
            'sort' => ['nullable', Rule::in(array_keys(self::SORTS))],
            'preference_mode' => ['nullable', Rule::in(['match', 'strict'])],
            'occupants' => ['nullable', 'integer', 'between:1,1000'],
            'page' => ['nullable', 'integer', 'between:1,100000'],
        ];
        foreach (array_keys(self::PREFERENCES) as $preference) {
            $rules[$preference] = ['nullable', 'boolean'];
        }
        foreach (array_keys(PropertyMatchingService::FACILITY_PREFERENCES) as $preference) {
            $rules[$preference] = ['nullable', 'integer', 'between:1,5000'];
        }

        return $rules;
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if (! $validator->errors()->hasAny(['min_rent', 'max_rent']) && $this->filled('min_rent') && $this->filled('max_rent')
                && (float) $this->input('max_rent') < (float) $this->input('min_rent')) {
                $validator->errors()->add('max_rent', 'Maximum rent must be greater than or equal to minimum rent.');
            }
        }];
    }

    public function attributes(): array
    {
        return ['q' => 'keyword', 'min_rent' => 'minimum rent', 'max_rent' => 'maximum rent', 'property_type' => 'property type', 'preferred_gender' => 'preferred gender'];
    }

    /** @return array<string, mixed> */
    public function matchingPreferences(): array
    {
        $preferences = array_filter($this->safe()->only(array_merge(array_merge(self::MATCHING_KEYS, ['occupants']), array_keys(PropertyMatchingService::FACILITY_PREFERENCES))), fn (mixed $value): bool => $value !== null && $value !== '');
        foreach (['non_smoking', 'pet_friendly', 'student_friendly', 'working_adult_friendly', 'quiet_environment'] as $key) {
            unset($preferences[$key]);
            if ($this->boolean($key)) {
                $preferences[$key] = true;
            }
        }

        if (count(array_diff(array_keys($preferences), ['occupants'])) === 0) {
            unset($preferences['occupants']);
        }

        return $preferences;
    }

    protected function failedValidation(ValidatorContract $validator): void
    {
        $input = array_filter($this->only(array_keys($this->rules())), fn (mixed $value): bool => is_scalar($value));
        throw new ValidationException($validator, redirect()->route('properties.index')->withErrors($validator)->withInput(['property_filters' => $input]));
    }
}
