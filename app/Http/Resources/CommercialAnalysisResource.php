<?php

namespace App\Http\Resources;

use App\Models\CommercialAnalysis;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CommercialAnalysis */
class CommercialAnalysisResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id, 'liveSessionId' => $this->live_session_id, 'sourceEventId' => $this->live_event_id,
            'analyzerVersion' => $this->analyzer_version, 'revision' => $this->revision, 'active' => $this->active,
            'status' => $this->status, 'interpretation' => $this->interpretation,
            'failureCode' => $this->failure_code, 'durationMs' => $this->duration_ms,
            'createdAt' => $this->created_at?->toISOString(), 'updatedAt' => $this->updated_at?->toISOString(),
        ];
    }
}
