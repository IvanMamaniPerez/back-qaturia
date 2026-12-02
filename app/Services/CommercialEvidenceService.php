<?php

namespace App\Services;

use App\Models\CommercialAnalysis;
use App\Models\CommercialDeviceCapability;
use App\Models\CommercialEvidenceRequest;
use App\Models\LiveConnector;
use App\Models\LiveEvent;
use App\Models\LiveEventReceipt;
use App\Models\LiveSession;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class CommercialEvidenceService
{
    public const OPEN_STATUSES = ['pending', 'delivered', 'acknowledged'];

    public function __construct(private CommercialEvidencePolicy $policy, private LiveAccessService $access, private CommercialContextService $context, private LiveSessionIdentityService $identities) {}

    public function connector(User $user, LiveSession $session, string $instance): LiveConnector
    {
        $connector = LiveConnector::where('business_id', $user->team_id)->where('live_session_id', $session->id)
            ->where('connector_instance_id', $instance)->where('user_id', $user->id)->whereNull('revoked_at')->firstOrFail();
        abort_unless(DB::table('devices')->where('id', $connector->device_id)->where('user_id', $user->id)->exists(), 403, 'DEVICE_NOT_AUTHORIZED');

        return $connector;
    }

    /** Called inside the analysis transaction, under the session lock.
     * @param array<string, mixed> $interpretation
     * @return array<string, mixed> */
    public function create(CommercialAnalysis $analysis, LiveEvent $event, array $interpretation, bool $allowCapture): array
    {
        if (! $this->context->isAudienceComment($event)) {
            return ['decision' => 'evidence_not_needed', 'status' => 'not_needed', 'reasonCode' => 'NON_SPONTANEOUS_COMMENT', 'policyVersion' => config('commercial.policy_version')];
        }
        $connector = LiveConnector::where('business_id', $event->business_id)->where('live_session_id', $event->live_session_id)->findOrFail($event->live_connector_id);
        $user = User::find($connector->user_id);
        $capability = CommercialDeviceCapability::where('live_connector_id', $connector->id)->where('expires_at', '>', now('UTC'))->lockForUpdate()->first();
        $receipt = LiveEventReceipt::where('live_event_id', $event->id)->where('live_connector_id', $connector->id)->first();
        $allowed = $user && $user->team_id === $event->business_id && $this->access->allows($user, 'live.ingest') && ! $connector->revoked_at
            && DB::table('devices')->where('id', $connector->device_id)->where('user_id', $user->id)->exists();
        $decision = $this->policy->decide($interpretation, $allowed && $capability ? $capability->toArray() : null);
        if ($decision['decision'] !== 'evidence_requested') {
            return $decision;
        }
        if (! $allowCapture || CommercialEvidenceRequest::where('live_event_id', $event->id)->exists()) {
            return [...$decision, 'decision' => 'evidence_not_needed', 'status' => 'not_needed', 'reasonCode' => 'REPROCESS_NO_CAPTURE'];
        }
        if (! $receipt || $receipt->connection_epoch !== $capability->connection_epoch || ! $capability->stream_generation) {
            return [...$decision, 'decision' => 'media_unavailable', 'status' => 'unavailable', 'reasonCode' => 'STREAM_GENERATION_MISMATCH'];
        }
        $expiresAt = $event->received_at->addSeconds(config('commercial.request_ttl_seconds'));
        if ($expiresAt->isPast() || $event->observed_at->addMilliseconds($capability->horizon_ms)->isPast()) {
            return [...$decision, 'decision' => 'media_unavailable', 'status' => 'expired', 'reasonCode' => 'MEDIA_WINDOW_EXPIRED'];
        }
        if (CommercialEvidenceRequest::where('live_session_id', $event->live_session_id)->count() >= config('commercial.max_requests_per_session')) {
            return [...$decision, 'decision' => 'media_unavailable', 'status' => 'unavailable', 'reasonCode' => 'SESSION_CAPTURE_LIMIT'];
        }
        $request = CommercialEvidenceRequest::firstOrCreate(['analysis_id' => $analysis->id], [
            'business_id' => $event->business_id, 'live_session_id' => $event->live_session_id,
            'live_event_id' => $event->id, 'live_connector_id' => $connector->id,
            'connection_epoch' => $capability->connection_epoch, 'stream_generation' => $capability->stream_generation,
            'policy_version' => $decision['policyVersion'], 'reason_code' => $decision['reasonCode'],
            'capture_plan' => $this->capturePlan(),
            'status' => 'pending', 'anchor_at' => $event->observed_at, 'expires_at' => $expiresAt,
            'relative_start_ms' => config('commercial.relative_start_ms'), 'relative_end_ms' => config('commercial.relative_end_ms'),
        ]);
        if ($request->wasRecentlyCreated) {
            $capability->decrement('remaining_captures');
        }

        return [...$decision, 'requestId' => $request->id];
    }

    /** @return list<array{position: string, offsetMs: int}> */
    private function capturePlan(): array
    {
        $start = (int) config('commercial.relative_start_ms');
        $end = (int) config('commercial.relative_end_ms');
        abort_unless($end >= $start, 500, 'INVALID_EVIDENCE_WINDOW');
        $middle = ['position' => 'middle', 'offsetMs' => (int) floor(($start + $end) / 2)];

        return $end - $start < config('commercial.short_window_threshold_ms') ? [$middle] : [
            ['position' => 'start', 'offsetMs' => $start], $middle, ['position' => 'end', 'offsetMs' => $end],
        ];
    }

    /** @param array<string, mixed> $data */
    public function capability(LiveConnector $connector, array $data): CommercialDeviceCapability
    {
        return DB::transaction(function () use ($connector, $data): CommercialDeviceCapability {
            $activeSession = LiveSession::whereKey($connector->live_session_id)->lockForUpdate()->firstOrFail();
            $this->identities->assertActive($activeSession);
            $old = CommercialDeviceCapability::find($connector->id);
            if ($old && ($old->connection_epoch !== $data['connectionEpoch'] || $old->stream_generation !== ($data['streamGeneration'] ?? null) || ! $data['consent'] || ! $data['captureEnabled'])) {
                CommercialEvidenceRequest::where('live_connector_id', $connector->id)->whereIn('status', self::OPEN_STATUSES)->update(['status' => 'canceled', 'updated_at' => now('UTC')]);
            }

            return CommercialDeviceCapability::updateOrCreate(['live_connector_id' => $connector->id], [
                'connection_epoch' => $data['connectionEpoch'], 'stream_generation' => $data['streamGeneration'] ?? null,
                'media_available' => $data['mediaAvailable'], 'consent' => $data['consent'], 'capture_enabled' => $data['captureEnabled'],
                'horizon_ms' => $data['horizonMs'], 'remaining_captures' => $data['remainingCaptures'],
                'expires_at' => now('UTC')->addSeconds(config('commercial.capability_ttl_seconds')),
            ]);
        });
    }

    public function reconcile(): int
    {
        $count = CommercialEvidenceRequest::whereIn('status', self::OPEN_STATUSES)->where('expires_at', '<=', now('UTC'))
            ->update(['status' => 'expired', 'updated_at' => now('UTC')]);
        CommercialEvidenceRequest::whereIn('status', self::OPEN_STATUSES)->whereIn('live_connector_id', LiveConnector::whereNotNull('revoked_at')->select('id'))
            ->update(['status' => 'canceled', 'updated_at' => now('UTC')]);
        if (! config('commercial.evidence_enabled') || ! config('commercial.analysis_enabled')) {
            CommercialEvidenceRequest::whereIn('status', self::OPEN_STATUSES)->update(['status' => 'canceled', 'updated_at' => now('UTC')]);
        }

        return $count;
    }

    /** @param array<string, mixed> $data */
    public function transition(User $user, LiveSession $session, string $requestId, array $data, bool $result): CommercialEvidenceRequest
    {
        return DB::transaction(function () use ($user, $session, $requestId, $data, $result): CommercialEvidenceRequest {
            LiveSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
            $this->identities->assertActive($session);
            $connector = $this->connector($user, $session, $data['connectorInstanceId']);
            $request = CommercialEvidenceRequest::where('business_id', $user->team_id)->where('live_session_id', $session->id)->where('live_connector_id', $connector->id)->whereKey($requestId)->lockForUpdate()->firstOrFail();
            abort_unless($data['connectionEpoch'] === $request->connection_epoch && $data['streamGeneration'] === $request->stream_generation, 409, 'STREAM_GENERATION_MISMATCH');
            $capability = CommercialDeviceCapability::find($connector->id);
            abort_unless($capability && $capability->connection_epoch === $request->connection_epoch && $capability->stream_generation === $request->stream_generation, 409, 'STREAM_GENERATION_MISMATCH');
            $hash = hash('sha256', json_encode(collect($data)->sortKeys()->all(), JSON_THROW_ON_ERROR));
            if ($result && $request->result_hash !== null) {
                abort_unless(hash_equals($request->result_hash, $hash), 409, 'RESULT_IDEMPOTENCY_CONFLICT');

                return $request;
            }
            if (! $result && ! in_array($request->status, self::OPEN_STATUSES, true)) {
                return $request;
            }
            if ($request->expires_at->isPast()) {
                $request->update(['status' => 'expired']);

                return $request;
            }
            abort_unless(config('commercial.analysis_enabled') && config('commercial.evidence_enabled') && in_array($request->status, self::OPEN_STATUSES, true), 409, 'EVIDENCE_REQUEST_CLOSED');
            if ($result) {
                abort_unless($request->status === 'acknowledged', 409, 'EVIDENCE_ACK_REQUIRED');
                if ($data['status'] === 'uploaded' || ($request->capture_plan && $data['status'] === 'captured_local')) {
                    abort_unless($request->capture_plan && $request->frames()->whereHas('image', fn ($query) => $query->whereNull('purged_at')->where('expires_at', '>', now('UTC')))->count() === count($request->capture_plan), 409, 'EVIDENCE_IMAGES_REQUIRED');
                    abort_unless($data['status'] === 'uploaded', 409, 'EVIDENCE_UPLOAD_REQUIRED');
                }
                $request->update(['status' => $data['status'], 'result' => $data, 'result_hash' => $hash]);
            } elseif ($request->status !== 'acknowledged') {
                $request->update(['status' => 'acknowledged']);
            }

            return $request;
        }, 3);
    }
}
