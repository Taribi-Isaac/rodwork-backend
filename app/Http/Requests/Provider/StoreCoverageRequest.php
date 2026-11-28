<?php

namespace App\Http\Requests\Provider;

use Illuminate\Foundation\Http\FormRequest;

class StoreCoverageRequest extends FormRequest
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
            'area_type' => ['required', 'in:radius,polygon,named_area'],
            'centroid_lat' => ['required_if:area_type,radius', 'nullable', 'numeric', 'between:-90,90'],
            'centroid_lng' => ['required_if:area_type,radius', 'nullable', 'numeric', 'between:-180,180'],
            'radius_meters' => ['required_if:area_type,radius', 'nullable', 'integer', 'min:1'],
            'polygon_json' => ['required_if:area_type,polygon', 'nullable', 'array'],
            'named_area' => ['required_if:area_type,named_area', 'nullable', 'string', 'max:128'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'area_type.required' => 'Choose a coverage area type.',
            'area_type.in' => 'Coverage area type must be radius, polygon, or named area.',
            'centroid_lat.required_if' => 'Your location is required to set a service radius.',
            'centroid_lng.required_if' => 'Your location is required to set a service radius.',
            'radius_meters.required_if' => 'Choose how far you travel to serve customers.',
            'polygon_json.required_if' => 'Draw a coverage polygon before saving.',
            'named_area.required_if' => 'Enter the area name you serve.',
        ];
    }
}
