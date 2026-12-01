<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ListCommercialEvidenceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'connectorInstanceId' => ['required', 'uuid'],
            'connectionEpoch' => ['required', 'uuid'],
            'streamGeneration' => ['required', 'uuid'],
            'cursor' => ['sometimes', 'string', 'max:512'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
