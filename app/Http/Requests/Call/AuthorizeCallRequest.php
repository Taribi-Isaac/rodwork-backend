<?php

namespace App\Http\Requests\Call;

use App\Exceptions\ApiException;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class AuthorizeCallRequest extends FormRequest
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
            'client_idempotency_key' => ['required', 'string', 'min:8', 'max:128'],
            // Customer location is authoritative for /authorize; never substitute provider centroid.
            'customer_lat' => ['required', 'numeric', 'between:-90,90'],
            'customer_lng' => ['required', 'numeric', 'between:-180,180'],
            // Optional: null = "any service" (Recent Contacts / old clients).
            'service_category_id' => [
                'sometimes',
                'nullable',
                'integer',
                'exists:service_categories,id,is_active,1',
            ],
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        if ($validator->errors()->hasAny(['customer_lat', 'customer_lng'])) {
            throw new ApiException(
                'location_required',
                'We need your location to check which providers serve your area.',
                422,
            );
        }

        parent::failedValidation($validator);
    }
}
