<?php

namespace App\Services;

use App\Jobs\InterpretLiveComment;
use App\Models\CommercialAnalysis;
use App\Models\LiveEvent;
use App\Models\LiveSession;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class CommercialAnalysisService
{
    public function __construct(
        private CommercialInterpreter $interpreter,
        private CommercialCatalogSearch $catalog,
        private CommercialContextService $context,
        private CommercialEvidenceService $evidence,
        private CommercialDemandProjector $demand,
        private CommercialCacheKeyBuilder $cacheKeys,
        private CommercialEscalationPolicy $escalation,
        private CommercialEvidencePolicy $evidencePolicy,
        private LiveSessionIdentityService $identities,
    ) {}

    public function enqueue(LiveEvent $event): ?CommercialAnalysis
    {
        if (! config('commercial.analysis_enabled') || $event->event_type !== 'live.comment.received.v1') {
            return null;
        }

        return DB::transaction(function () use ($event): ?CommercialAnalysis {
            $session = LiveSession::where('business_id', $event->business_id)->whereKey($event->live_session_id)->lockForUpdate()->first();
            if (! $session || $this->identities->retired($session) || ! LiveEvent::whereKey($event->id)->exists()) {
                return null;
            }
            $analysis = CommercialAnalysis::firstOrCreate([
                'business_id' => $event->business_id, 'live_event_id' => $event->id,
                'analyzer_version' => config('commercial.analyzer_version'), 'revision' => 1,
            ], ['live_session_id' => $event->live_session_id, 'status' => 'queued']);
            if ($analysis->status !== 'completed') {
                DB::afterCommit(function () use ($analysis): void {
                    try {
                        InterpretLiveComment::dispatch($analysis->business_id, $analysis->id);
                    } catch (Throwable $exception) {
                        report($exception);
                    }
                });
            }

            return $analysis;
        }, 3);
    }

    /** @return array<string, mixed> */
    public function evaluate(string $text, ?string $businessId = null): array
    {
        $interpretation = $this->interpret($text, $businessId);
        $interpretation['llm'] = $this->escalation->decide($interpretation);
        $interpretation['evidence'] = $this->evidencePolicy->decide($interpretation);

        return $interpretation;
    }

    public function process(string $businessId, string $analysisId): void
    {
        if (! config('commercial.analysis_enabled')) {
            return;
        }
        $start = hrtime(true);
        try {
            DB::transaction(function () use ($businessId, $analysisId, $start): void {
                $candidate = CommercialAnalysis::where('business_id', $businessId)->whereKey($analysisId)->first();
                if (! $candidate) {
                    return;
                }
                $session = LiveSession::where('business_id', $businessId)->whereKey($candidate->live_session_id)->lockForUpdate()->first();
                if (! $session || $this->identities->retired($session)) {
                    return;
                }
                $analysis = CommercialAnalysis::where('business_id', $businessId)->whereKey($analysisId)->lockForUpdate()->first();
                if (! $analysis) {
                    return;
                }
                if ($analysis->status === 'completed') {
                    return;
                }
                $event = LiveEvent::where('business_id', $businessId)->where('live_session_id', $analysis->live_session_id)->findOrFail($analysis->live_event_id);
                if ($event->event_type !== 'live.comment.received.v1') {
                    throw new \LogicException('NOT_A_LIVE_COMMENT');
                }
                $analysis->update(['status' => 'processing', 'failure_code' => null]);
                $context = $this->context->forEvent($event);
                $text = $event->payload['text'];
                $revision = $this->catalog->revision($businessId);
                $cacheKey = $this->cacheKeys->build($businessId, $text, $context, $revision, $session->id);
                $analysis->update(['cache_key' => $cacheKey]);
                $compute = fn (): array => $this->interpret($text, $businessId, $context);
                $hit = false;
                try {
                    $interpretation = Cache::get($cacheKey);
                    $hit = is_array($interpretation);
                    if ($hit && ! $this->catalog->referencesAreCurrent($businessId, $interpretation['productReferences'])) {
                        $hit = false;
                    }
                    if (! $hit) {
                        $interpretation = $compute();
                        $cached = $interpretation;
                        DB::afterCommit(function () use ($session, $cacheKey, $cached): void {
                            try {
                                DB::transaction(function () use ($session, $cacheKey, $cached): void {
                                    $active = LiveSession::whereKey($session->id)->lockForUpdate()->first();
                                    if ($active && ! $this->identities->retired($active)) {
                                        Cache::put($cacheKey, $cached, config('commercial.cache_ttl_seconds'));
                                    }
                                });
                            } catch (Throwable $exception) {
                                report($exception);
                            }
                        });
                    }
                } catch (Throwable $exception) {
                    report($exception);
                    $interpretation = $compute();
                }
                $interpretation['catalogRevision'] = $revision;
                $interpretation['cacheStatus'] = $hit ? 'cache_hit_exact' : 'cache_miss';
                $interpretation['llm'] = $this->escalation->decide($interpretation);
                $interpretation['evidence'] = $this->evidence->create($analysis, $event, $interpretation, $analysis->revision === 1 && ! CommercialAnalysis::where('live_event_id', $event->id)->where('status', 'completed')->exists());
                $analysis->complete($interpretation, (int) ((hrtime(true) - $start) / 1000000));
                if ($analysis->active) {
                    $this->demand->project($analysis, $event, $interpretation, $context['authorKey']);
                }
            }, 3);
        } catch (Throwable $exception) {
            CommercialAnalysis::where('business_id', $businessId)->whereKey($analysisId)->where('status', '!=', 'completed')->update(['status' => 'failed', 'failure_code' => 'INTERPRETATION_FAILED']);
            throw $exception;
        }
    }

    public function reprocess(LiveEvent $event): CommercialAnalysis
    {
        return DB::transaction(function () use ($event): CommercialAnalysis {
            $session = LiveSession::where('business_id', $event->business_id)->whereKey($event->live_session_id)->lockForUpdate()->firstOrFail();
            $this->identities->assertActive($session);
            $analysis = CommercialAnalysis::createRevision($event, config('commercial.analyzer_version'));
            DB::afterCommit(fn () => InterpretLiveComment::dispatch($analysis->business_id, $analysis->id));

            return $analysis;
        });
    }

    /** @param array<string, mixed> $context
     * @return array<string, mixed> */
    private function interpret(string $text, ?string $businessId, array $context = []): array
    {
        $interpretation = $this->interpreter->interpret($text, $businessId);
        if ($businessId !== null) {
            $interpretation = $this->catalog->resolve($businessId, $interpretation);
        }

        return $context === [] ? $interpretation : $this->context->apply($interpretation, $context);
    }
}
