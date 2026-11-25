<?php

namespace App\Http\Requests\Voice;

use Illuminate\Foundation\Http\FormRequest;

class VoiceSearchRequest extends FormRequest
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
            'transcript' => ['required', 'string', 'min:1', 'max:500'],
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
            'city_lookup' => ['required', 'array', 'min:1'],
            'city_lookup.*' => ['required', 'array'],
            'city_lookup.*.lat' => ['required', 'numeric', 'between:-90,90'],
            'city_lookup.*.lng' => ['required', 'numeric', 'between:-180,180'],
            'city_lookup.*.display_name' => ['sometimes', 'nullable', 'string', 'max:128'],
            'city_lookup.*.displayName' => ['sometimes', 'nullable', 'string', 'max:128'],
            'area_label' => ['sometimes', 'nullable', 'string', 'max:128'],
            'radius_km' => ['sometimes', 'numeric', 'min:0.1', 'max:50'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ];
    }
}
