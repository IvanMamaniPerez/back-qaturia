<?php

namespace App\Http\Requests;

use App\Services\CommercialInterpreter;
use Illuminate\Validation\Rule;

class UpdateCommercialFeedbackRequest extends CommercialRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'idempotencyKey' => ['required', 'uuid'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'intentCodes' => ['sometimes', 'array', 'list', 'min:1', 'max:'.count(CommercialInterpreter::INTENTS)],
            'intentCodes.*' => ['required', 'string', 'distinct', Rule::in(CommercialInterpreter::INTENTS)],
            'productId' => ['sometimes', 'nullable', 'string', 'max:255'],
            'variationId' => ['sometimes', 'nullable', 'string', 'max:255'],
            'entities' => ['sometimes', 'array', 'list', 'max:100'],
            'entities.*' => ['array:type,sourceSpan,normalizedValue,polarity'],
            'entities.*.type' => ['required', 'string', Rule::in(CommercialInterpreter::ENTITY_TYPES)],
            'entities.*.sourceSpan' => ['required', 'array', 'list', 'size:2'],
            'entities.*.sourceSpan.*' => ['required', 'integer', 'min:0', 'max:4000'],
            'entities.*.normalizedValue' => ['present', 'nullable', 'string', 'max:255'],
            'entities.*.polarity' => ['required', 'string', 'in:positive,negative,neutral'],
        ];
    }
}
