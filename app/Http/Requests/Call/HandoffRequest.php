<?php

namespace App\Http\Requests\Call;

use Illuminate\Foundation\Http\FormRequest;

class HandoffRequest extends FormRequest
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
            'dialler_handoff_state' => ['sometimes', 'in:attempted'],
        ];
    }
}
