<?php

namespace App\Http\Requests;

class AcknowledgeCommercialEvidenceRequest extends CommercialRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'connectorInstanceId' => ['required', 'uuid'],
            'connectionEpoch' => ['required', 'uuid'],
            'streamGeneration' => ['required', 'uuid'],
        ];
    }
}
