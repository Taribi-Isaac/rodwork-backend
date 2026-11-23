<?php

namespace App\Http\Requests\Provider;

use Illuminate\Foundation\Http\FormRequest;

class UpdateCoverageRequest extends FormRequest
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
            'service_category_id' => ['sometimes', 'nullable', 'integer', 'exists:service_categories,id'],
            'area_type' => ['sometimes', 'in:radius,polygon,named_area'],
            'centroid_lat' => ['sometimes', 'nullable', 'numeric'],
            'centroid_lng' => ['sometimes', 'nullable', 'numeric'],
            'radius_meters' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'polygon_json' => ['sometimes', 'nullable', 'array'],
            'named_area' => ['sometimes', 'nullable', 'string', 'max:128'],
        ];
    }
}
