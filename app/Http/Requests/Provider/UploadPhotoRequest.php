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
}
