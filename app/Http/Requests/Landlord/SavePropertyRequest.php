<?php

namespace App\Http\Requests\Landlord;

use App\Models\Property;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class SavePropertyRequest extends FormRequest
{
    public const TYPES = Property::TYPES;

    public function authorize(): bool
    {
        $property = $this->route('property');
        Gate::authorize($property ? 'update' : 'create', $property ?? Property::class);

        return true;
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:10000'],
            'property_type' => ['required', Rule::in(self::TYPES)],
            'address' => ['required', 'string', 'max:255'],
            'city' => ['required', 'string', 'max:100'],
            'state' => ['required', 'string', 'max:100'],
            'postcode' => ['nullable', 'regex:/^[0-9]{5}$/'],
            'latitude' => ['nullable', 'required_with:longitude', 'numeric', 'between:-90,90', 'decimal:0,7'],
            'longitude' => ['nullable', 'required_with:latitude', 'numeric', 'between:-180,180', 'decimal:0,7'],
            'pricing_type' => ['sometimes', 'required', Rule::in(['fixed', 'per_pax'])],
            'monthly_rent' => ['required', 'numeric', 'min:0.01', 'max:99999999.99', 'decimal:0,2'],
            'platform_fee' => ['required', 'numeric', 'min:0', 'max:99999999.99', 'decimal:0,2'],
            'total_slots' => ['required', 'integer', 'between:1,1000'],
            'rules' => ['required', 'array:preferred_gender,preferred_occupation,smoking_allowed,pets_allowed,visitors_allowed,cooking_allowed,minimum_stay_months,additional_rules,quiet_environment'],
            'rules.preferred_gender' => ['nullable', Rule::in(['male', 'female', 'any'])],
            'rules.preferred_occupation' => ['nullable', 'string', 'max:100'],
            'rules.smoking_allowed' => ['required', 'boolean'],
            'rules.pets_allowed' => ['required', 'boolean'],
            'rules.visitors_allowed' => ['required', 'boolean'],
            'rules.cooking_allowed' => ['required', 'boolean'],
            'rules.minimum_stay_months' => ['required', 'integer', 'between:1,120'],
            'rules.additional_rules' => ['nullable', 'string', 'max:5000'],
            'rules.quiet_environment' => ['nullable', 'boolean'],
            'images' => ['nullable', 'array', 'max:10'],
            'images.*' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ];
    }

    public function messages(): array
    {
        return [
            'postcode.regex' => 'Enter a five-digit Malaysian postcode.',
            'images.max' => 'Upload at most 10 images at a time.',
            'images.*.mimes' => 'Images must be JPEG, PNG or WebP files.',
            'images.*.image' => 'Upload a valid JPEG, PNG or WebP image.',
            'images.*.max' => 'Each image must be no larger than 5 MB.',
            'total_slots.between' => 'Total rental slots must be between 1 and 1,000.',
        ];
    }

    public function attributes(): array
    {
        return [
            'monthly_rent' => 'monthly rental price', 'platform_fee' => 'platform service fee',
            'total_slots' => 'total rental slots', 'images.*' => 'property image',
            'rules.preferred_gender' => 'preferred gender', 'rules.preferred_occupation' => 'preferred occupation',
            'rules.minimum_stay_months' => 'minimum rental duration', 'rules.additional_rules' => 'additional house rules',
            'rules.smoking_allowed' => 'smoking permission', 'rules.pets_allowed' => 'pets permission',
            'rules.visitors_allowed' => 'visitors permission', 'rules.cooking_allowed' => 'cooking permission',
            'rules.quiet_environment' => 'quiet-environment preference',
        ];
    }
}
