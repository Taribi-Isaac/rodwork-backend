<?php

namespace App\Http\Requests\Call;

use App\Services\CallHandoffService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class HandoffOutcomeRequest extends FormRequest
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
            'handoff_token' => ['required', 'string', 'min:16', 'max:128'],
            'outcome' => ['required', 'string', Rule::in(CallHandoffService::OUTCOMES)],
        ];
    }
}
