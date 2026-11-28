<?php

namespace App\Http\Requests\Provider;

use Illuminate\Foundation\Http\FormRequest;

class UploadPortfolioRequest extends FormRequest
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
            'image' => [
                'required',
                'file',
                'max:2048',
                'mimes:jpeg,jpg,png',
                'mimetypes:image/jpeg,image/png',
            ],
            'index' => ['sometimes', 'integer', 'min:0', 'max:3'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'image.max' => 'Photo must be 2MB or smaller.',
            'image.mimes' => 'Please upload a JPG or PNG image.',
            'image.mimetypes' => 'Please upload a JPG or PNG image.',
            'image.required' => 'Please choose a photo to upload.',
        ];
    }
}
