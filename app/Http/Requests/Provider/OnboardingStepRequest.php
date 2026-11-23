<?php

namespace App\Http\Requests\Provider;

use Illuminate\Foundation\Http\FormRequest;

class OnboardingStepRequest extends FormRequest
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
        return [
            'step' => ['required', 'string', 'max:64'],
            'provider_id' => ['sometimes', 'integer', 'exists:provider_profiles,id'],
            'payload' => ['sometimes', 'array'],
            'payload.display_name' => ['sometimes', 'string', 'max:255'],
            'payload.profile_type' => ['sometimes', 'in:individual,business'],
            'payload.is_mobile' => ['sometimes', 'boolean'],
            'payload.reason' => ['sometimes', 'string', 'max:500'],
        ];
    }
}
