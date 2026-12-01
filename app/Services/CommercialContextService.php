<?php

namespace App\Services;

use App\Models\CommercialAnalysis;
use App\Models\LiveEvent;

class CommercialContextService
{
    public function __construct(private CommercialCatalogSearch $catalog) {}

    public function isAudienceComment(LiveEvent $event): bool
    {
        return $event->source_kind === 'platform'
            && ! in_array($event->payload['authorId'] ?? '', config('commercial.business_overrides.'.$event->business_id.'.bot_author_ids', []), true);
    }

    public function authorKey(LiveEvent $event): ?string
    {
        $author = $event->payload['authorId'] ?? null;

        return is_string($author) && $author !== '' ? hash('sha256', $event->business_id.':'.$event->live_session_id.':'.$author) : null;
    }

    /** @return array<string, mixed> */
    public function forEvent(LiveEvent $event): array
    {
        $author = $event->payload['authorId'] ?? null;
        $authorKey = $this->authorKey($event);
        if ($authorKey === null) {
            return ['authorKey' => null, 'previous' => null];
        }
        $previous = LiveEvent::where('business_id', $event->business_id)->where('live_session_id', $event->live_session_id)
            ->where('event_type', 'live.comment.received.v1')->where('payload->authorId', $author)
            ->where('observed_at', '<', $event->observed_at)->where('observed_at', '>=', $event->observed_at->subSeconds(config('commercial.context_window_seconds')))
            ->orderByDesc('observed_at')->orderByDesc('id')->first();
        $analysis = $previous ? CommercialAnalysis::where('business_id', $event->business_id)->where('live_event_id', $previous->id)->where('active', true)->where('status', 'completed')->first() : null;

        return ['authorKey' => $authorKey, 'previous' => $analysis ? array_intersect_key($analysis->interpretation ?? [], array_flip(['productStatus', 'productReferences'])) : null, 'previousEventId' => $previous?->id, 'businessId' => $event->business_id];
    }

    /** @param array<string, mixed> $interpretation
     * @param array<string, mixed> $context
     * @return array<string, mixed> */
    public function apply(array $interpretation, array $context): array
    {
        if ($interpretation['productStatus'] !== 'UNRESOLVED' || ! in_array('ANAPHORIC_REFERENCE', array_column($interpretation['entities'], 'type'), true)) {
            return $interpretation;
        }
        $previous = $context['previous'] ?? null;
        if (is_array($previous) && in_array($previous['productStatus'], ['EXPLICIT_CONFIRMED', 'CONTEXT_CONFIRMED'], true)
            && count($previous['productReferences']) === 1 && $previous['productReferences'][0]['polarity'] === 'positive'
            && $this->catalog->referencesAreCurrent($context['businessId'], $previous['productReferences'])) {
            $interpretation['productReferences'] = array_map(fn (array $reference): array => [...$reference, 'status' => 'CONTEXT_CONFIRMED', 'origin' => 'inferred', 'match' => 'same_author_prior_event', 'contextEventId' => $context['previousEventId']], $previous['productReferences']);
            $interpretation['productStatus'] = 'CONTEXT_CONFIRMED';
            $interpretation['reasonCodes'] = ['SAME_AUTHOR_PRIOR_REFERENCE'];
            $interpretation['uncertainty'] = null;
        }

        return $interpretation;
    }
}
