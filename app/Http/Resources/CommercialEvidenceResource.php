<?php

namespace App\Http\Resources;

use App\Models\CommercialEvidenceRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CommercialEvidenceRequest */
class CommercialEvidenceResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'requestId' => $this->id, 'liveSessionId' => $this->live_session_id, 'sourceEventId' => $this->live_event_id,
            'connectorInstanceId' => $this->getAttribute('connector_instance_id'),
            'connectionEpoch' => $this->connection_epoch, 'streamGeneration' => $this->stream_generation,
            'capturePolicyVersion' => $this->policy_version, 'reasonCode' => $this->reason_code, 'status' => $this->status,
            'target' => ['anchorType' => 'comment_observed_at', 'anchorAt' => $this->anchor_at->toISOString(),
                'relativeStartMs' => (int) $this->relative_start_ms, 'relativeEndMs' => (int) $this->relative_end_ms, 'alignmentQuality' => 'estimated'],
            'capture' => $this->capture_plan,
            'images' => $this->frames->map(fn ($frame): array => [
                'position' => $frame->position, 'offsetMs' => (int) $frame->offset_ms, 'timingQuality' => $frame->timing_quality,
                'imageId' => $frame->image_id, 'sourceSha256' => $frame->source_sha256, 'sha256' => $frame->image->sha256,
                'mimeType' => $frame->image->mime_type, 'width' => (int) $frame->image->width, 'height' => (int) $frame->image->height,
                'capturedAt' => $frame->image->captured_at->toISOString(), 'bytes' => (int) $frame->image->bytes, 'available' => ! $frame->image->purged_at && $frame->image->expires_at->isFuture(),
                'expiresAt' => $frame->image->expires_at->toISOString(),
                'contentPath' => route('live.v1.commercial.images.show', ['session' => $this->live_session_id, 'image' => $frame->image_id], false),
            ])->values()->all(),
            'storagePolicy' => $this->capture_plan ? 'private_upload' : 'local_only', 'expiresAt' => $this->expires_at->toISOString(), 'result' => $this->result,
        ];
    }
}
