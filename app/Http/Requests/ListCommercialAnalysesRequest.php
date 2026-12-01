<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ListCommercialAnalysesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'cursor' => ['sometimes', 'string', 'max:512'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'status' => ['sometimes', 'string', 'in:queued,processing,completed,failed'],
        ];
    }
}
