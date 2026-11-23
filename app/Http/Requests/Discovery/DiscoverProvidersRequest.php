<?php

namespace App\Http\Requests\Discovery;

use Illuminate\Foundation\Http\FormRequest;

class DiscoverProvidersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'service_category_id' => ['sometimes', 'nullable', 'integer', 'exists:service_categories,id'],
            'q' => ['sometimes', 'nullable', 'string', 'min:1', 'max:100'],
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
            'radius_km' => ['sometimes', 'numeric', 'min:0.1', 'max:50'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'named_area' => ['sometimes', 'nullable', 'string', 'max:128'],
            'cursor' => ['sometimes', 'nullable', 'integer', 'min:0'],
        ];
    }
}
