<?php

namespace App\Http\Requests;

class PrepareCommercialEvidenceImageRequest extends AcknowledgeCommercialEvidenceRequest
{
    public function rules(): array
    {
        return [...parent::rules(),
            'position' => ['required', 'string', 'in:start,middle,end'],
            'offsetMs' => ['required', 'integer', 'min:-120000', 'max:120000'],
            'timingQuality' => ['required', 'string', 'in:exact,estimated'],
            'sha256' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'perceptualHash' => ['required_with:visualSignature', 'nullable', 'string', 'regex:/^[a-f0-9]{16}$/'],
            'visualSignature' => ['required_with:perceptualHash', 'nullable', 'string', 'regex:/^[A-Za-z0-9+\/]{256}$/'],
        ];
    }
}
