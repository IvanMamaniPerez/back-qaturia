<?php

namespace App\Services;

use App\Models\CommercialAnalysis;
use App\Models\LiveEvent;
use Illuminate\Support\Facades\DB;

class CommercialDemandProjector
{
    public function __construct(private CommercialContextService $context) {}

    /** @param array<string, mixed> $interpretation */
    public function project(CommercialAnalysis $analysis, LiveEvent $event, array $interpretation, ?string $authorKey): void
    {
        DB::table('commercial_demand_signals')->where('live_event_id', $event->id)->delete();
        if (! $this->context->isAudienceComment($event)
            || DB::table('live_comment_states')->where('live_event_id', $event->id)->whereNotNull('deleted_at')->exists()
            || in_array('SPAM', array_column($interpretation['intents'], 'code'), true)) {
            return;
        }
        $signals = [];
        foreach ($interpretation['intents'] as $intent) {
            if (! in_array($intent['code'], ['UNKNOWN', 'GREETING', 'SOCIAL_INTERACTION', 'SPAM'], true)) {
                $signals['intent:'.$intent['code']] = 'positive';
            }
        }
        foreach ($interpretation['entities'] as $entity) {
            if (in_array($entity['type'], ['COLOR', 'SIZE', 'PRODUCT_CATEGORY'], true)) {
                $signals['entity:'.$entity['type'].':'.$entity['normalizedValue'].':'.$entity['polarity']] = $entity['polarity'];
            }
        }
        foreach ($signals as $key => $signal) {
            DB::table('commercial_demand_signals')->insert([
                'business_id' => $event->business_id, 'live_session_id' => $event->live_session_id,
                'live_event_id' => $event->id, 'analysis_id' => $analysis->id, 'author_key' => $authorKey,
                'signal_key' => $key, 'polarity' => $signal,
            ]);
        }
    }
}
