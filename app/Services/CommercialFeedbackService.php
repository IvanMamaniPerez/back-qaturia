<?php

namespace App\Services;

use App\Models\CommercialAnalysis;
use App\Models\CommercialEvidenceRequest;
use App\Models\LiveEvent;
use App\Models\LiveSession;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CommercialFeedbackService
{
    public function __construct(private CommercialDemandProjector $demand, private CommercialContextService $context, private CommercialCatalogSearch $catalog, private LiveSessionIdentityService $identities) {}

    /** @param array<string, mixed> $data */
    public function correct(User $user, LiveSession $session, string $analysisId, array $data): CommercialAnalysis
    {
        return DB::transaction(function () use ($user, $session, $analysisId, $data): CommercialAnalysis {
            LiveSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
            $this->identities->assertActive($session);
            $source = CommercialAnalysis::where('business_id', $user->team_id)->where('live_session_id', $session->id)->findOrFail($analysisId);
            abort_unless($source->status === 'completed', 409, 'ANALYSIS_NOT_COMPLETED');
            $hash = hash('sha256', json_encode(collect($data)->sortKeys()->all(), JSON_THROW_ON_ERROR));
            $existing = DB::table('commercial_analysis_feedback')->where('analysis_id', $source->id)->where('idempotency_key', $data['idempotencyKey'])->first();
            if ($existing) {
                abort_unless(hash_equals($existing->input_hash, $hash), 409, 'FEEDBACK_IDEMPOTENCY_CONFLICT');

                return CommercialAnalysis::where('business_id', $user->team_id)->whereKey(json_decode($existing->changes, true, 512, JSON_THROW_ON_ERROR)['resultAnalysisId'])->firstOrFail();
            }
            abort_unless($source->active, 409, 'ANALYSIS_SUPERSEDED');
            $event = LiveEvent::where('business_id', $user->team_id)->findOrFail($source->live_event_id);
            $interpretation = $source->interpretation;
            if (! is_array($interpretation)) {
                throw new \LogicException('ANALYSIS_RESULT_MISSING');
            }
            if (isset($data['intentCodes'])) {
                $interpretation['intents'] = array_map(fn (string $code): array => ['code' => $code, 'origin' => 'human', 'score' => null, 'evidenceSpans' => []], $data['intentCodes']);
            }
            if (isset($data['entities'])) {
                $entities = [];
                foreach ($data['entities'] as $entity) {
                    [$start, $end] = $entity['sourceSpan'];
                    if ($end <= $start || $end > mb_strlen($event->payload['text'])) {
                        throw ValidationException::withMessages(['entities' => 'SOURCE_SPAN_OUT_OF_RANGE']);
                    }
                    $entities[] = [...$entity, 'sourceText' => mb_substr($event->payload['text'], $start, $end - $start), 'origin' => 'human'];
                }
                $interpretation['entities'] = $entities;
            }
            if (array_key_exists('productId', $data)) {
                $references = [];
                if ($data['productId'] !== null) {
                    $product = $this->catalog->products($user->team_id)->where('external_id', $data['productId'])->firstOrFail();
                    $variation = isset($data['variationId']) ? $this->catalog->variations($user->team_id)->where('product_id', $product->id)->where('external_id', $data['variationId'])->firstOrFail() : null;
                    $references[] = ['productId' => $product->getAttribute('external_id'), 'variationId' => $variation?->getAttribute('external_id'), 'status' => 'CONTEXT_CONFIRMED', 'origin' => 'human', 'match' => 'human_review', 'polarity' => 'positive'];
                }
                $interpretation['productReferences'] = $references;
                $interpretation['productStatus'] = $references === [] ? 'UNRESOLVED' : 'CONTEXT_CONFIRMED';
            }
            $interpretation['reasonCodes'] = ['HUMAN_CORRECTION'];
            $interpretation['uncertainty'] = in_array($interpretation['productStatus'], ['UNRESOLVED', 'SUGGESTED'], true) ? 'unresolved' : null;
            $interpretation['evidence'] = ['decision' => 'evidence_not_needed', 'status' => 'not_needed', 'reasonCode' => 'HUMAN_CORRECTION_NO_CAPTURE', 'policyVersion' => config('commercial.policy_version')];
            $interpretation = CommercialActionPolicy::apply($interpretation);
            $analysis = CommercialAnalysis::createRevision($event, $source->analyzer_version);
            $analysis->complete($interpretation);
            DB::table('commercial_analysis_feedback')->insert([
                'id' => (string) Str::uuid(), 'analysis_id' => $source->id, 'actor_id' => $user->id,
                'supersedes' => DB::table('commercial_analysis_feedback')->whereIn('analysis_id', CommercialAnalysis::where('live_event_id', $event->id)->select('id'))->latest('created_at')->value('id'),
                'idempotency_key' => $data['idempotencyKey'], 'input_hash' => $hash,
                'changes' => json_encode(['input' => $data, 'resultAnalysisId' => $analysis->id], JSON_THROW_ON_ERROR),
                'reason' => $data['reason'], 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            CommercialEvidenceRequest::where('live_event_id', $event->id)->whereIn('status', CommercialEvidenceService::OPEN_STATUSES)->update(['status' => 'canceled', 'updated_at' => now('UTC')]);
            $this->demand->project($analysis, $event, $interpretation, $this->context->authorKey($event));

            return $analysis->fresh();
        }, 3);
    }
}
