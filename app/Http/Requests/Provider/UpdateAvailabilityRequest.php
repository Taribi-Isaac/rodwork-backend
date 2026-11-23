<?php

namespace App\Http\Requests\Provider;

use App\Models\ProviderAvailability;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateAvailabilityRequest extends FormRequest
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
            'is_available' => ['required', 'boolean'],
            'unavailable_reason' => ['sometimes', 'nullable', 'string', Rule::in(ProviderAvailability::REASONS)],
        ];
    }
}
