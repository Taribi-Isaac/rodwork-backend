<?php

namespace App\Http\Requests\Provider;

use App\Models\ProviderProfile;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $profile = ProviderProfile::query()
            ->where('user_id', $this->user()?->id)
            ->first();

        return [
            'phone' => ['prohibited'],
            'display_name' => ['required', 'string', 'min:1', 'max:100'],
            'business_name' => [
                Rule::requiredIf(fn () => $profile?->profile_type === 'business'),
                'nullable',
                'string',
                'max:255',
            ],
            'recovery_email' => ['nullable', 'email', 'max:255'],
            'bio' => ['nullable', 'string', 'max:200'],
            'service_category_ids' => ['sometimes', 'array', 'min:1', 'max:5'],
            'service_category_ids.*' => ['integer', 'distinct', 'exists:service_categories,id'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'phone.prohibited' => 'Phone number cannot be changed here. Contact support to change it.',
            'display_name.required' => 'Display name is required.',
            'display_name.max' => 'Display name must be 100 characters or fewer.',
            'business_name.required' => 'Business name is required for business profiles.',
            'recovery_email.email' => 'Enter a valid email address.',
            'bio.max' => 'Bio must be 200 characters or fewer.',
            'service_category_ids.min' => 'Select at least one service you offer.',
            'service_category_ids.max' => 'You can offer at most 5 services.',
            'service_category_ids.*.exists' => 'One or more selected services are invalid.',
        ];
    }
}
