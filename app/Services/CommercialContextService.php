<?php

namespace App\Services;

use App\Models\CommercialAnalysis;
use App\Models\LiveEvent;
use App\Models\LiveSession;

class CommercialContextService
{
    public function __construct(private CommercialCatalogSearch $catalog, private CommercialInterpreter $interpreter) {}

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
        if (config('commercial.decision_provider') === 'jev') {
            return $this->jevContext($event, $authorKey);
        }
        if ($authorKey === null) {
            return ['authorKey' => null, 'previous' => null];
        }
        $previous = LiveEvent::where('business_id', $event->business_id)->where('live_session_id', $event->live_session_id)
            ->where('event_type', 'live.comment.received.v1')->where('payload->authorId', $author)
            ->where('observed_at', '<', $event->observed_at)->where('observed_at', '>=', $event->observed_at->subSeconds(config('commercial.context_window_seconds')))
            ->orderByDesc('observed_at')->orderByDesc('id')->first();
        $analysis = $previous ? CommercialAnalysis::where('business_id', $event->business_id)->where('live_event_id', $previous->id)->where('active', true)->where('status', 'completed')->first() : null;

        return ['authorKey' => $authorKey, 'previous' => $analysis ? array_intersect_key($analysis->interpretation ?? [], array_flip(['productStatus', 'productReferences'])) : null, 'previousEventId' => $previous?->id, 'businessId' => $event->business_id, 'numericSize' => $this->inferSize($event) ?? $this->reviewedSize($event)];
    }

    /** @return array<string, mixed> */
    private function jevContext(LiveEvent $event, ?string $authorKey): array
    {
        $author = $event->payload['authorId'] ?? null;
        $base = LiveEvent::where('business_id', $event->business_id)->where('live_session_id', $event->live_session_id)
            ->where('event_type', 'live.comment.received.v1')->where('source_kind', 'platform')
            ->where('observed_at', '<', $event->observed_at->format('Y-m-d H:i:s.u'))
            ->where('observed_at', '>=', $event->observed_at->subSeconds(config('commercial.jev.context_seconds'))->format('Y-m-d H:i:s.u'))
            ->where('received_at', '<=', $event->received_at->format('Y-m-d H:i:s.u'))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('live_comment_states')
                ->whereColumn('live_comment_states.live_event_id', 'live_events.id')->whereNotNull('deleted_at'))
            ->orderByDesc('observed_at')->orderByDesc('id');
        $bots = config('commercial.business_overrides.'.$event->business_id.'.bot_author_ids', []);
        if ($bots !== []) {
            $base->whereNotIn('payload->authorId', $bots);
        }
        $same = $authorKey === null ? collect() : (clone $base)->where('payload->authorId', $author)->limit(config('commercial.jev.same_author_limit'))->get();
        $nearby = (clone $base)->when($authorKey !== null, fn ($query) => $query->where('payload->authorId', '!=', $author))
            ->limit(config('commercial.jev.nearby_limit'))->get();
        $format = fn ($events) => $events->reverse()->map(fn (LiveEvent $prior): array => [
            'text' => mb_substr((string) ($prior->payload['text'] ?? ''), 0, config('commercial.jev.context_comment_chars')),
            'seconds_before_target' => $prior->observed_at->diffInSeconds($event->observed_at, true),
        ])->values()->all();
        $previous = $same->first();
        $analysis = $previous ? CommercialAnalysis::where('business_id', $event->business_id)->where('live_event_id', $previous->id)
            ->where('analyzer_version', config('commercial.analyzer_version'))->where('active', true)->where('status', 'completed')->first() : null;

        return [
            'authorKey' => $authorKey, 'businessId' => $event->business_id,
            'sameAuthorComments' => $format($same), 'nearbyComments' => $format($nearby),
            'previous' => $analysis ? array_intersect_key($analysis->interpretation ?? [], array_flip(['productStatus', 'productReferences'])) : null,
            'previousEventId' => $previous?->id,
        ];
    }

    /** @return array{value: string, sourceText: string, span: array{int, int}}|null */
    private function sizeReply(LiveEvent $event): ?array
    {
        $text = $event->payload['text'] ?? '';
        if (! $this->isAudienceComment($event) || ! is_string($text)
            || ! preg_match('/^\s*(?:(?:yo|en)\s*)?(\d{1,2}(?:[.,]5)?)\s*[!?.,]*\s*$/iu', $text, $match, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $start = mb_strlen(substr($text, 0, $match[1][1]));

        return ['value' => str_replace(',', '.', $match[1][0]), 'sourceText' => $match[1][0], 'span' => [$start, $start + mb_strlen($match[1][0])]];
    }

    /** @return array<string, mixed>|null */
    private function inferSize(LiveEvent $event): ?array
    {
        $reply = $this->sizeReply($event);
        if ($reply === null) {
            return null;
        }
        $recent = LiveEvent::where('business_id', $event->business_id)->where('live_session_id', $event->live_session_id)
            ->where('event_type', 'live.comment.received.v1')->where('source_kind', 'platform')
            ->where('observed_at', '<', $event->observed_at)->where('observed_at', '>=', $event->observed_at->subSeconds(config('commercial.context_window_seconds')))
            ->orderByDesc('observed_at')->orderByDesc('id')->limit(30)->get(['id', 'business_id', 'payload', 'source_kind']);
        $garment = false;
        $sizes = false;
        $evidence = [];
        foreach ($recent as $prior) {
            if (! $this->isAudienceComment($prior)) {
                continue;
            }
            $text = $prior->payload['text'] ?? '';
            if (! is_string($text)) {
                continue;
            }
            $result = $this->interpreter->interpret($text, $event->business_id);
            if (preg_match('/\b(?:talla unica|sin talla)\b/u', $result['searchText'])) {
                return null;
            }
            $sizeCue = preg_match('/\btallas?\b/u', $result['searchText']) === 1;
            $garmentCue = false;
            $priceCue = array_intersect(['PRICE_INQUIRY', 'PROMOTION_INQUIRY'], array_column($result['intents'], 'code')) !== [];
            $quantityCue = preg_match('/\b(unidad|unidades|docena|piezas|cantidad)\b/u', $result['searchText']) === 1;
            foreach ($result['entities'] as $entity) {
                if ($entity['type'] === 'CURRENCY_AMOUNT' && (float) $entity['normalizedValue']['amount'] === (float) $reply['value']
                    || $entity['type'] === 'QUANTITY' && ($priceCue || $quantityCue) && (float) $entity['normalizedValue'] === (float) $reply['value']) {
                    return null;
                }
                if ($entity['polarity'] !== 'positive') {
                    continue;
                }
                $sizeCue = $sizeCue || $entity['type'] === 'SIZE';
                $garmentCue = $garmentCue || $entity['type'] === 'PRODUCT_CATEGORY' && in_array($entity['normalizedValue'], ['casaca', 'polo', 'pantalon', 'vestido', 'falda', 'blusa', 'camisa', 'zapatillas', 'zapato', 'botin', 'tacon', 'pantufla'], true);
            }
            if ($sizeCue || $garmentCue) {
                $evidence[] = $prior->id;
            }
            $garment = $garment || $garmentCue;
            $sizes = $sizes || $sizeCue;
        }

        return $garment && $sizes ? [...$reply, 'reasonCode' => 'SESSION_APPAREL_SIZE_CONTEXT', 'evidenceEventIds' => $evidence] : null;
    }

    /** @return array{value: string, sourceText: string, span: array{int, int}, reasonCode: string}|null */
    private function reviewedSize(LiveEvent $event): ?array
    {
        $sessions = config('commercial.business_overrides.'.$event->business_id.'.session_contexts', []);
        $text = $event->payload['text'] ?? '';
        if (! is_array($sessions) || $sessions === [] || ! $this->isAudienceComment($event) || ! is_string($text)
            || ! preg_match('/^\s*(?:yo\s*)?(\d{1,2})\s*[!?.,]*\s*$/iu', $text, $match, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $client = LiveSession::where('business_id', $event->business_id)->whereKey($event->live_session_id)->value('client_session_id');
        $sizes = $sessions[$client]['numeric_sizes'] ?? [];
        if (! is_array($sizes) || ! in_array($match[1][0], array_map('strval', $sizes), true)) {
            return null;
        }
        $start = mb_strlen(substr($text, 0, $match[1][1]));

        return ['value' => $match[1][0], 'sourceText' => $match[1][0], 'span' => [$start, $start + mb_strlen($match[1][0])], 'reasonCode' => 'REVIEWED_SESSION_SIZE'];
    }

    /** @param array<string, mixed> $interpretation
     * @param array<string, mixed> $context
     * @return array<string, mixed> */
    public function apply(array $interpretation, array $context): array
    {
        $size = $context['numericSize'] ?? null;
        if (config('commercial.decision_provider') !== 'jev' && is_array($size)) {
            $interpretation['entities'] = array_values(array_filter($interpretation['entities'], fn (array $entity): bool => ! in_array($entity['type'], ['QUANTITY', 'PRODUCT_CODE'], true)));
            $interpretation['entities'][] = ['type' => 'SIZE', 'sourceText' => $size['sourceText'], 'sourceSpan' => $size['span'], 'normalizedValue' => $size['value'], 'polarity' => 'positive', 'origin' => 'inferred'];
            $interpretation['intents'] = array_values(array_filter($interpretation['intents'], fn (array $intent): bool => $intent['code'] !== 'UNKNOWN'));
            $interpretation['intents'][] = ['code' => 'VARIANT_INQUIRY', 'score' => null, 'origin' => 'rules', 'evidenceSpans' => [$size['span']]];
            $interpretation['productStatus'] = 'UNRESOLVED';
            $interpretation['uncertainty'] = 'unresolved';
            $interpretation['reasonCodes'] = array_values(array_unique([...$interpretation['reasonCodes'], $size['reasonCode']]));
            $interpretation['action'] = 'RECOMMEND';
        }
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
