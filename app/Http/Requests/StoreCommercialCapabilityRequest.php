<?php

namespace App\Http\Requests;

class StoreCommercialCapabilityRequest extends CommercialRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'connectorInstanceId' => ['required', 'uuid'],
            'connectionEpoch' => ['required', 'uuid'],
            'streamGeneration' => ['present', 'nullable', 'uuid'],
            'mediaAvailable' => ['required', 'boolean'],
            'consent' => ['required', 'boolean'],
            'captureEnabled' => ['required', 'boolean'],
            'horizonMs' => ['required', 'integer', 'min:0', 'max:120000'],
            'remainingCaptures' => ['required', 'integer', 'min:0', 'max:1000'],
        ];
    }
}
