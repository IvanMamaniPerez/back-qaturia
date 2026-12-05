<?php

namespace App\Services;

use App\Models\LiveSession;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * @phpstan-import-type Recommendation from CommercialOpportunityProjector
 * @phpstan-import-type Candidate from CommercialOpportunityProjector
 */
class CommercialCopilotService
{
    public function __construct(
        private CommercialOpportunityProjector $projector,
        private CommercialCatalogSearch $catalog,
        private LiveSessionIdentityService $identities,
    ) {}

    /** @return array{status: string, generatedAt: string, windowStart: string, windowEnd: string, observedComments: int, opportunityCount: int, recommendations: list<Recommendation>, demand: list<array<string, mixed>>, semantics: string} */
    public function snapshot(LiveSession $session, CarbonImmutable $now): array
    {
        $start = $now->subSeconds((int) config('commercial.copilot.window_seconds'));
        $result = [
            'status' => 'ready', 'generatedAt' => $now->toISOString(),
            'windowStart' => $start->toISOString(), 'windowEnd' => $now->toISOString(),
            'observedComments' => 0, 'opportunityCount' => 0, 'recommendations' => [], 'demand' => [],
            'semantics' => 'comment_signals_not_sales',
        ];
        if (! config('commercial.analysis_enabled')) {
            return [...$result, 'status' => 'disabled'];
        }
        if ($session->source_client_session_id !== null || ! in_array($session->status, ['connected', 'tracking'], true)) {
            return [...$result, 'status' => 'inactive'];
        }
        $maximum = (int) config('commercial.copilot.maximum_observations');
        $signals = DB::table('commercial_demand_signals')
            ->where('business_id', $session->business_id)->where('live_session_id', $session->id)
            ->where('polarity', 'positive')->whereIn('signal_key', $this->projector->signalKeys())
            ->select('analysis_id', 'live_event_id', 'author_key')->distinct();
        $rows = DB::query()->fromSub($signals, 'signals')
            ->join('commercial_analyses as analyses', 'analyses.id', '=', 'signals.analysis_id')
            ->join('live_events as events', 'events.id', '=', 'signals.live_event_id')
            ->where('analyses.business_id', $session->business_id)->where('analyses.live_session_id', $session->id)
            ->when(config('commercial.decision_provider') === 'jev', fn ($query) => $query->where('analyses.analyzer_version', config('commercial.analyzer_version')))
            ->whereColumn('analyses.live_event_id', 'events.id')->where('analyses.active', true)->where('analyses.status', 'completed')
            ->where('events.business_id', $session->business_id)->where('events.live_session_id', $session->id)
            ->where('events.event_type', 'live.comment.received.v1')->where('events.source_kind', 'platform')
            ->whereBetween('events.observed_at', [$this->databaseTime($start), $this->databaseTime($now)])
            ->where('events.received_at', '<=', $this->databaseTime($now))
            ->when(config('commercial.business_overrides.'.$session->business_id.'.bot_author_ids', []) !== [], fn ($query) => $query->whereNotIn('events.payload->authorId', config('commercial.business_overrides.'.$session->business_id.'.bot_author_ids', [])))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('live_comment_states')
                ->whereColumn('live_comment_states.live_event_id', 'events.id')->whereNotNull('deleted_at'))
            ->select('events.id as event_id', 'events.observed_at', 'analyses.id as analysis_id', 'analyses.interpretation', 'signals.author_key')
            ->orderByDesc('events.observed_at')->orderBy('events.id')->limit($maximum + 1)->get();
        if ($rows->count() > $maximum) {
            return [...$result, 'status' => 'insufficient_coverage'];
        }
        $observations = [];
        $references = [];
        foreach ($rows as $row) {
            $interpretation = json_decode($row->interpretation, true, 512, JSON_THROW_ON_ERROR);
            $intents = array_column($interpretation['intents'] ?? [], 'code');
            if (in_array('SPAM', $intents, true)) {
                continue;
            }
            $reference = $this->projector->reference($interpretation);
            if ($reference !== null) {
                $references[] = $reference;
            }
            $observations[] = [
                'eventId' => $row->event_id, 'analysisId' => $row->analysis_id,
                'authorKey' => $row->author_key, 'observedAt' => CarbonImmutable::parse($row->observed_at, 'UTC')->toISOString(),
                'intents' => $intents, 'reference' => $reference, 'attributes' => $this->projector->requestedAttributes($interpretation),
            ];
        }
        $products = $this->catalog->products($session->business_id)->whereIn('external_id', array_unique(array_column($references, 'productId')))->get()->keyBy('external_id');
        $variations = $this->catalog->variations($session->business_id)->whereIn('external_id', array_values(array_unique(array_filter(array_column($references, 'variationId')))))->get()->keyBy('external_id');
        foreach ($observations as &$observation) {
            $reference = $observation['reference'];
            $observation['product'] = null;
            if ($reference !== null) {
                $product = $products->get($reference['productId']);
                $variation = $reference['variationId'] === null ? null : $variations->get($reference['variationId']);
                if ($product && ($reference['variationId'] === null || ($variation && $variation->getAttribute('product_id') === $product->id))) {
                    $observation['product'] = [...$reference, 'productName' => (string) $product->getAttribute('name'), 'variationName' => $variation ? (string) $variation->getAttribute('name') : null];
                }
            }
            unset($observation['reference']);
        }
        unset($observation);

        $candidates = $this->projector->project($session->id, $observations, (int) config('commercial.copilot.minimum_authors'), $now->toISOString());
        // Filter current candidates before the limit; decisions stay durable across devices.
        $latestDecisions = DB::table('commercial_recommendation_decisions')
            ->where('business_id', $session->business_id)->where('live_session_id', $session->id)
            ->whereIn('recommendation_key', array_column($candidates, 'key'))
            ->orderByDesc('decided_at')->orderByDesc('id')->get()->unique('recommendation_key')->keyBy('recommendation_key');
        $available = array_values(array_filter($candidates, function (array $candidate) use ($latestDecisions, $now): bool {
            $decision = $latestDecisions->get($candidate['key']);

            return $this->projector->available($candidate, $decision?->decision,
                $decision ? CarbonImmutable::parse($decision->decided_at, 'UTC')->toISOString() : null,
                $decision ? CarbonImmutable::parse($decision->until_at, 'UTC')->toISOString() : null,
                $now->toISOString(), (int) config('commercial.copilot.minimum_renewed_authors'));
        }));

        return [...$result, 'observedComments' => count($observations), 'opportunityCount' => count($candidates), 'demand' => $this->projector->demand($observations),
            'recommendations' => array_map(static function (array $candidate): array {
                unset($candidate['events']); // Never expose author keys or individual comment contents.

                return $candidate;
            }, array_slice($available, 0, 3)),
        ];
    }

    /** @param array{decision: string, evidenceVersion: string, idempotencyKey: string} $data
     * @return array<string, mixed> */
    public function decide(User $user, LiveSession $session, string $key, array $data): array
    {
        return DB::transaction(function () use ($user, $session, $key, $data): array {
            $session = LiveSession::where('business_id', $user->team_id)->whereKey($session->id)->lockForUpdate()->firstOrFail();
            $this->identities->assertActive($session);
            $existing = DB::table('commercial_recommendation_decisions')
                ->where('business_id', $session->business_id)->where('live_session_id', $session->id)
                ->where('idempotency_key', $data['idempotencyKey'])->first();
            if ($existing) {
                abort_unless($existing->recommendation_key === $key && $existing->evidence_version === $data['evidenceVersion']
                    && $existing->decision === $data['decision'] && (string) $existing->actor_id === (string) $user->id, 409, 'COPILOT_IDEMPOTENCY_CONFLICT');

                return $this->receipt($existing);
            }
            $now = CarbonImmutable::now('UTC');
            $snapshot = $this->snapshot($session, $now);
            $candidate = collect($snapshot['recommendations'])->firstWhere('key', $key);
            abort_unless($candidate && hash_equals($candidate['evidenceVersion'], $data['evidenceVersion']), 409, 'COPILOT_RECOMMENDATION_STALE');
            $until = $now->addSeconds((int) config('commercial.copilot.'.($data['decision'] === 'snoozed' ? 'snooze_seconds' : 'cooldown_seconds')));
            $record = [
                'id' => (string) Str::uuid(), 'business_id' => $session->business_id, 'live_session_id' => $session->id, 'actor_id' => $user->id,
                'recommendation_key' => $key, 'evidence_version' => $data['evidenceVersion'], 'idempotency_key' => $data['idempotencyKey'],
                'decision' => $data['decision'], 'decided_at' => $this->databaseTime($now), 'until_at' => $this->databaseTime($until),
            ];
            DB::table('commercial_recommendation_decisions')->insert($record);

            return $this->receipt((object) $record);
        }, 3);
    }

    private function databaseTime(CarbonImmutable $time): string
    {
        return $time->utc()->format('Y-m-d H:i:s.u');
    }

    /** @return array<string, mixed> */
    private function receipt(\stdClass $record): array
    {
        return [
            'id' => $record->id, 'key' => $record->recommendation_key,
            'evidenceVersion' => $record->evidence_version, 'decision' => $record->decision,
            'decidedAt' => CarbonImmutable::parse($record->decided_at, 'UTC')->toISOString(),
            'untilAt' => CarbonImmutable::parse($record->until_at, 'UTC')->toISOString(),
        ];
    }
}
