<?php

namespace App\Http\Requests;

class StoreCommercialEvidenceResultRequest extends AcknowledgeCommercialEvidenceRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'status' => ['required', 'string', 'in:uploaded,captured_local,not_needed,unavailable,disabled,expired,failed,canceled'],
            'reasonCode' => ['nullable', 'string', 'in:NO_MEDIA_SOURCE,MEDIA_DISABLED,MEDIA_WINDOW_EXPIRED,STREAM_GENERATION_MISMATCH,TIMELINE_UNMAPPED,STORAGE_LIMIT,DECODER_FAILURE,ACCOUNT_SCOPE_CHANGED,RECORDING_UNREADABLE'],
            'evidenceId' => ['required_if:status,captured_local', 'nullable', 'uuid'],
            'sha256' => ['required_if:status,captured_local', 'nullable', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'width' => ['required_if:status,captured_local', 'nullable', 'integer', 'min:1', 'max:8192'],
            'height' => ['required_if:status,captured_local', 'nullable', 'integer', 'min:1', 'max:8192'],
            'offsetMs' => ['nullable', 'integer', 'min:-120000', 'max:120000'],
            'timingQuality' => ['required_if:status,captured_local', 'nullable', 'string', 'in:exact,estimated,unmapped'],
            'localHandle' => ['nullable', 'uuid'],
        ];
    }
}
