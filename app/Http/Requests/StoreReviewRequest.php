<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreReviewRequest extends FormRequest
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
            'provider_id' => ['required', 'integer', 'exists:provider_profiles,id'],
            'contact_reference_id' => ['required', 'integer', 'exists:contact_references,id'],
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'text' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }
}
