<?php

namespace App\Http\Requests\Provider;

use App\Services\ProviderPhotoService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UploadPhotoRequest extends FormRequest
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
            'type' => ['required', 'string', Rule::in([
                ProviderPhotoService::TYPE_PROFILE,
                ProviderPhotoService::TYPE_BUSINESS,
            ])],
            'photo' => [
                'required',
                'file',
                'max:2048',
                'mimes:jpeg,jpg,png',
                'mimetypes:image/jpeg,image/png',
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'photo.max' => 'Photo must be 2MB or smaller.',
            'photo.mimes' => 'Please upload a JPG or PNG image.',
            'photo.mimetypes' => 'Please upload a JPG or PNG image.',
            'photo.required' => 'Please choose a photo to upload.',
            'type.required' => 'Please choose a photo type.',
            'type.in' => 'Photo type must be profile or business.',
        ];
    }
}
