<?php

namespace App\Http\Requests;

class StoreCommercialRecommendationDecisionRequest extends CommercialRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'idempotencyKey' => ['required', 'uuid'],
            'evidenceVersion' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'decision' => ['required', 'string', 'in:attended,snoozed,dismissed'],
        ];
    }
}
