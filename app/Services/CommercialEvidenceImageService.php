<?php

namespace App\Services;

use App\Http\Resources\CommercialEvidenceResource;
use App\Models\CommercialDeviceCapability;
use App\Models\CommercialEvidenceFrame;
use App\Models\CommercialEvidenceImage;
use App\Models\CommercialEvidenceRequest;
use App\Models\LiveSession;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class CommercialEvidenceImageService
{
    public function __construct(private CommercialEvidenceService $evidence, private CommercialImageFingerprint $fingerprints, private LiveSessionIdentityService $identities) {}

    /** @param array<string, mixed> $data
     * @return array<string, mixed> */
    public function prepare(User $user, LiveSession $session, string $requestId, array $data): array
    {
        return DB::transaction(function () use ($user, $session, $requestId, $data): array {
            $request = $this->authorizedRequest($user, $session, $requestId, $data);
            $existing = $this->existingFrame($request, $data);
            $image = $existing->image ?? $this->matchingImage($request, $data['sha256'], $data['perceptualHash'] ?? null, $data['visualSignature'] ?? null);
            if ($image) {
                $this->associate($request, $image, $data);

                return ['uploadRequired' => false, 'uploadToken' => null, 'evidence' => $this->resource($request, $data['connectorInstanceId'])];
            }
            $token = Crypt::encryptString(json_encode(['userId' => $user->id, 'requestId' => $request->id, 'expires' => $request->expires_at->getTimestamp(), 'capture' => $data], JSON_THROW_ON_ERROR));

            return ['uploadRequired' => true, 'uploadToken' => $token, 'evidence' => $this->resource($request, $data['connectorInstanceId'])];
        });
    }

    /** @return array<string, mixed> */
    public function store(User $user, LiveSession $session, string $requestId, string $token, UploadedFile $file): array
    {
        try {
            $ticket = json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            abort(422, 'INVALID_UPLOAD_TOKEN');
        }
        abort_unless($ticket['userId'] === $user->id && $ticket['requestId'] === $requestId && $ticket['expires'] > now('UTC')->getTimestamp(), 409, 'INVALID_UPLOAD_TOKEN');
        $data = $ticket['capture'];
        $attributes = $this->fingerprints->inspect($file);
        abort_unless(hash_equals($data['sha256'], $attributes['sha256']), 422, 'IMAGE_HASH_MISMATCH');
        $writtenPath = null;
        try {
            return DB::transaction(function () use ($user, $session, $requestId, $data, $attributes, $file, &$writtenPath): array {
                $request = $this->authorizedRequest($user, $session, $requestId, $data);
                $existing = $this->existingFrame($request, $data);
                $image = $existing->image ?? $this->matchingImage($request, $attributes['sha256'], $attributes['perceptual_hash'], $attributes['visual_signature']);
                $reused = $image !== null;
                if (! $image) {
                    $writtenPath = $request->business_id.'/'.Str::uuid();
                    Storage::disk('commercial_evidence')->put($writtenPath, $file->getContent());
                    $image = CommercialEvidenceImage::create([...$attributes, 'business_id' => $request->business_id, 'path' => $writtenPath, 'captured_at' => $request->anchor_at->addMilliseconds($data['offsetMs']),
                        'expires_at' => now('UTC')->addDays(config('commercial.images.retention_days'))]);
                }
                $this->associate($request, $image, $data);

                return ['reused' => $reused, 'evidence' => $this->resource($request, $data['connectorInstanceId'])];
            });
        } catch (\Throwable $exception) {
            if ($writtenPath !== null) {
                Storage::disk('commercial_evidence')->delete($writtenPath);
            }
            throw $exception;
        }
    }

    /** Session lock serializes uploads, deduplication, consent changes and result completion.
     * @param array<string, mixed> $data */
    private function authorizedRequest(User $user, LiveSession $session, string $requestId, array $data): CommercialEvidenceRequest
    {
        LiveSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
        $this->identities->assertActive($session);
        $connector = $this->evidence->connector($user, $session, $data['connectorInstanceId']);
        $request = CommercialEvidenceRequest::where('business_id', $user->team_id)->where('live_session_id', $session->id)
            ->where('live_connector_id', $connector->id)->lockForUpdate()->findOrFail($requestId);
        abort_unless(config('commercial.analysis_enabled') && config('commercial.evidence_enabled') && $request->capture_plan && $request->status === 'acknowledged' && $request->expires_at->isFuture(), 409, 'EVIDENCE_REQUEST_CLOSED');
        $capability = CommercialDeviceCapability::find($connector->id);
        abort_unless($capability && $capability->expires_at->isFuture() && $capability->consent && $capability->capture_enabled && $capability->media_available, 409, 'MEDIA_DISABLED');
        abort_unless($data['connectionEpoch'] === $request->connection_epoch && $data['streamGeneration'] === $request->stream_generation
            && $capability->connection_epoch === $request->connection_epoch && $capability->stream_generation === $request->stream_generation, 409, 'STREAM_GENERATION_MISMATCH');
        $slot = collect($request->capture_plan)->firstWhere('position', $data['position']);
        abort_unless($slot && $data['offsetMs'] >= $request->relative_start_ms && $data['offsetMs'] <= $request->relative_end_ms
            && abs($data['offsetMs'] - $slot['offsetMs']) <= config('commercial.images.timing_tolerance_ms'), 422, 'CAPTURE_POSITION_MISMATCH');

        return $request;
    }

    /** @param array<string, mixed> $data */
    private function existingFrame(CommercialEvidenceRequest $request, array $data): ?CommercialEvidenceFrame
    {
        $frame = $request->frames()->with('image')->where('position', $data['position'])->first();
        if ($frame) {
            abort_unless($frame->source_sha256 === $data['sha256'] && (int) $frame->offset_ms === $data['offsetMs'] && $frame->timing_quality === $data['timingQuality'], 409, 'IMAGE_IDEMPOTENCY_CONFLICT');
            abort_unless(! $frame->image->purged_at && $frame->image->expires_at->isFuture(), 409, 'IMAGE_EXPIRED');
        }

        return $frame;
    }

    private function matchingImage(CommercialEvidenceRequest $request, string $sha256, ?string $hash, ?string $signature): ?CommercialEvidenceImage
    {
        $start = $request->anchor_at->addMilliseconds($request->relative_start_ms);
        $end = $request->anchor_at->addMilliseconds($request->relative_end_ms);
        $frames = CommercialEvidenceFrame::with(['image', 'evidenceRequest'])->whereHas('evidenceRequest', function ($query) use ($request, $start, $end): void {
            $query->where('business_id', $request->business_id)->where('live_session_id', $request->live_session_id)
                ->where('live_connector_id', $request->live_connector_id)->where('connection_epoch', $request->connection_epoch)
                ->where('stream_generation', $request->stream_generation)
                ->whereBetween('anchor_at', [$start->subMilliseconds(120000), $end->addMilliseconds(120000)]);
        })->whereHas('image', function ($query) use ($request, $sha256, $hash, $signature): void {
            $query->where('business_id', $request->business_id)->whereNull('purged_at')->where('expires_at', '>', now('UTC'));
            if (! $hash || ! $signature) {
                $query->where('sha256', $sha256);
            }
        })->orderBy('id')->get();
        foreach ($frames as $frame) {
            $other = $frame->evidenceRequest;
            $capturedAt = $frame->image->captured_at;
            if ($other->anchor_at->addMilliseconds($other->relative_start_ms)->greaterThan($end)
                || $other->anchor_at->addMilliseconds($other->relative_end_ms)->lessThan($start) || ! $capturedAt->betweenIncluded($start, $end)) {
                continue;
            }
            $image = $frame->image;
            if ($image->sha256 === $sha256 || ($hash && $signature && $this->fingerprints->similar($image->perceptual_hash, $image->visual_signature, $hash, $signature))) {
                return $image;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $data */
    private function associate(CommercialEvidenceRequest $request, CommercialEvidenceImage $image, array $data): void
    {
        $image = CommercialEvidenceImage::lockForUpdate()->findOrFail($image->id);
        abort_unless(! $image->purged_at && $image->expires_at->isFuture(), 409, 'IMAGE_EXPIRED');
        $request->frames()->firstOrCreate(['position' => $data['position']], ['image_id' => $image->id, 'offset_ms' => $data['offsetMs'], 'timing_quality' => $data['timingQuality'], 'source_sha256' => $data['sha256']]);
        $image->update(['expires_at' => now('UTC')->addDays(config('commercial.images.retention_days'))]);
        $request->touch();
    }

    /** @return array<string, mixed> */
    private function resource(CommercialEvidenceRequest $request, string $instance): array
    {
        $request->setAttribute('connector_instance_id', $instance);

        return (new CommercialEvidenceResource($request->load('frames.image')))->resolve();
    }
}
