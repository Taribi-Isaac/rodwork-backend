<?php

namespace App\Http\Requests\Provider;

use App\Services\ProviderPhotoService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DeletePhotoRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        if ($user === null) {
            return false;
        }

        // Soft-delete of photos is admin-only and requires ?force=true.
        return $this->boolean('force') && $user->can('admin-access');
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
            'force' => ['required', 'accepted'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'force.required' => 'Photo deletion requires force=true.',
            'force.accepted' => 'Photo deletion requires force=true.',
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'type' => $this->route('type'),
            'force' => $this->query('force', $this->input('force')),
        ]);
    }
}
