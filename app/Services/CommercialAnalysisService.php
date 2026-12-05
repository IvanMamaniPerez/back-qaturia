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
        private CommercialJevInterpreter $jev,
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

    /** @param array<string, mixed> $context
     * @return array<string, mixed> */
    public function evaluate(string $text, ?string $businessId = null, array $context = []): array
    {
        $interpretation = $this->interpret($text, $businessId, $context);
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
            $candidate = CommercialAnalysis::where('business_id', $businessId)->whereKey($analysisId)->first();
            if (! $candidate || $candidate->status === 'completed') {
                return;
            }
            if ($candidate->analyzer_version !== config('commercial.analyzer_version')) {
                throw new \LogicException('ANALYZER_VERSION_MISMATCH');
            }
            $session = LiveSession::where('business_id', $businessId)->whereKey($candidate->live_session_id)->first();
            if (! $session || $this->identities->retired($session)) {
                return;
            }
            $event = LiveEvent::where('business_id', $businessId)->where('live_session_id', $candidate->live_session_id)->findOrFail($candidate->live_event_id);
            if ($event->event_type !== 'live.comment.received.v1') {
                throw new \LogicException('NOT_A_LIVE_COMMENT');
            }
            $context = $this->context->forEvent($event);
            $text = $event->payload['text'];
            $revision = $this->catalog->revision($businessId);
            $cacheKey = $this->cacheKeys->build($businessId, $text, $context, $revision, $session->id);
            $interpretation = null;
            try {
                $interpretation = Cache::get($cacheKey);
            } catch (Throwable $exception) {
                report($exception);
            }
            $hit = is_array($interpretation) && $this->catalog->referencesAreCurrent($businessId, $interpretation['productReferences']);
            // The remote decision must never hold the live-session database lock.
            if (! $hit) {
                $interpretation = $this->interpret($text, $businessId, $context);
            }
            DB::transaction(function () use ($businessId, $analysisId, $start, $event, $context, $revision, $cacheKey, $hit, $interpretation): void {
                $session = LiveSession::where('business_id', $businessId)->whereKey($event->live_session_id)->lockForUpdate()->first();
                if (! $session || $this->identities->retired($session)) {
                    return;
                }
                $analysis = CommercialAnalysis::where('business_id', $businessId)->whereKey($analysisId)->lockForUpdate()->first();
                if (! $analysis || $analysis->status === 'completed') {
                    return;
                }
                if ($revision !== $this->catalog->revision($businessId)) {
                    throw new \RuntimeException('CATALOG_CHANGED_DURING_ANALYSIS');
                }
                $analysis->update(['status' => 'processing', 'failure_code' => null, 'cache_key' => $cacheKey]);
                if (! $hit) {
                    DB::afterCommit(function () use ($session, $cacheKey, $interpretation): void {
                        try {
                            DB::transaction(function () use ($session, $cacheKey, $interpretation): void {
                                $active = LiveSession::whereKey($session->id)->lockForUpdate()->first();
                                if ($active && ! $this->identities->retired($active)) {
                                    Cache::put($cacheKey, $interpretation, config('commercial.cache_ttl_seconds'));
                                }
                            });
                        } catch (Throwable $exception) {
                            report($exception);
                        }
                    });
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
        $interpretation = match (config('commercial.decision_provider')) {
            'jev' => $this->jev->interpret($text, $businessId, $context),
            'rules' => $this->interpreter->interpret($text, $businessId),
            default => throw new \LogicException('UNKNOWN_COMMERCIAL_DECISION_PROVIDER'),
        };
        $reasons = $interpretation['reasonCodes'];
        if ($businessId !== null) {
            $interpretation = $this->catalog->resolve($businessId, $interpretation);
        }

        $interpretation = $context === [] ? $interpretation : $this->context->apply($interpretation, $context);
        if (config('commercial.decision_provider') === 'jev') {
            $interpretation['reasonCodes'] = array_values(array_unique([...$reasons, ...$interpretation['reasonCodes']]));
        }

        return CommercialActionPolicy::apply($interpretation);
    }
}
