<?php

namespace App\Services;

/**
 * Presentation-level grouping. Each row is one canonical completed analysis of
 * a platform comment. A product reference is never inferred from a visible frame.
 *
 * @phpstan-type ProductReference array{productId: string, variationId: ?string, productName: string, variationName: ?string}
 * @phpstan-type EvidenceEvent array{analysisId: string, observedAt: string, authorKey: ?string}
 * @phpstan-type Candidate array{key: string, evidenceVersion: string, action: string, title: string, priority: int, product: ?ProductReference, productAssociation: string, comments: int, authors: int, intentCodes: list<string>, firstObservedAt: string, lastObservedAt: string, events: array<string, EvidenceEvent>}
 * @phpstan-type Recommendation array{key: string, evidenceVersion: string, action: string, title: string, priority: int, product: ?ProductReference, productAssociation: string, comments: int, authors: int, intentCodes: list<string>, firstObservedAt: string, lastObservedAt: string}
 */
class CommercialOpportunityProjector
{
    public const RULES = [
        'EXPLAIN_PURCHASE_PROCESS' => ['priority' => 4, 'targeted' => false, 'intents' => ['PURCHASE_REQUEST', 'RESERVATION_REQUEST', 'PURCHASE_INTEREST', 'PAYMENT_METHOD_INQUIRY']],
        'SHOW_PRODUCT_AGAIN' => ['priority' => 3, 'targeted' => true, 'intents' => ['SHOW_AGAIN', 'SHOW_PRODUCT']],
        'EXPLAIN_AVAILABILITY' => ['priority' => 3, 'targeted' => true, 'intents' => ['VARIANT_INQUIRY', 'AVAILABILITY_INQUIRY']],
        'EXPLAIN_PRICE' => ['priority' => 2, 'targeted' => true, 'intents' => ['PRICE_INQUIRY']],
        'EXPLAIN_DETAILS' => ['priority' => 2, 'targeted' => true, 'intents' => ['PRODUCT_DETAILS', 'PRODUCT_COMPARISON']],
        'EXPLAIN_SHIPPING' => ['priority' => 1, 'targeted' => false, 'intents' => ['SHIPPING_INQUIRY']],
    ];

    /** @return list<string> */
    public function signalKeys(): array
    {
        return array_map(fn (string $code): string => 'intent:'.$code, array_merge(...array_column(self::RULES, 'intents')));
    }

    /** @param array<string, mixed> $interpretation
     * @return array{productId: string, variationId: ?string}|null */
    public function reference(array $interpretation): ?array
    {
        $references = $interpretation['productReferences'] ?? [];
        if (! in_array($interpretation['productStatus'] ?? null, ['EXPLICIT_CONFIRMED', 'CONTEXT_CONFIRMED'], true) || count($references) !== 1) {
            return null;
        }
        $reference = $references[0];
        if (! in_array($reference['status'] ?? null, ['EXPLICIT_CONFIRMED', 'CONTEXT_CONFIRMED'], true)
            || ($reference['polarity'] ?? null) !== 'positive' || ! is_string($reference['productId'] ?? null) || $reference['productId'] === '') {
            return null;
        }

        return ['productId' => $reference['productId'], 'variationId' => $reference['variationId'] ?? null];
    }

    /**
     * @param  list<array{eventId: string, analysisId: string, authorKey: ?string, observedAt: string, intents: list<string>, product: ?array{productId: string, variationId: ?string, productName: string, variationName: ?string}}>  $rows
     * @return list<Candidate>
     */
    public function project(string $sessionId, array $rows, int $minimumAuthors): array
    {
        $groups = [];
        foreach ($rows as $row) {
            foreach (self::RULES as $action => $rule) {
                $matched = array_values(array_intersect($rule['intents'], $row['intents']));
                if ($matched === []) {
                    continue;
                }
                $product = $rule['targeted'] ? $row['product'] : null;
                $key = hash('sha256', json_encode([$sessionId, $action, $product['productId'] ?? null, $product['variationId'] ?? null], JSON_THROW_ON_ERROR));
                $groups[$key] ??= ['key' => $key, 'action' => $action, 'priority' => $rule['priority'], 'product' => $product, 'events' => [], 'authors' => [], 'intents' => []];
                $groups[$key]['events'][$row['eventId']] = ['analysisId' => $row['analysisId'], 'observedAt' => $row['observedAt'], 'authorKey' => $row['authorKey']];
                if ($row['authorKey'] !== null && $row['authorKey'] !== '') {
                    $groups[$key]['authors'][$row['authorKey']] = true;
                }
                foreach ($matched as $intent) {
                    $groups[$key]['intents'][$intent] = true;
                }
            }
        }

        $results = [];
        foreach ($groups as $group) {
            if (count($group['authors']) < $minimumAuthors) {
                continue;
            }
            ksort($group['events']);
            $times = array_column($group['events'], 'observedAt');
            $intents = array_keys($group['intents']);
            sort($intents);
            $results[] = [
                'key' => $group['key'],
                'evidenceVersion' => hash('sha256', json_encode($group['events'], JSON_THROW_ON_ERROR)),
                'action' => $group['action'],
                'title' => $this->title($group['action'], $group['product']),
                'priority' => $group['priority'],
                'product' => $group['product'],
                'productAssociation' => $group['product'] === null ? 'unresolved_or_not_applicable' : 'confirmed_catalog_reference',
                'comments' => count($group['events']),
                'authors' => count($group['authors']),
                'intentCodes' => $intents,
                'firstObservedAt' => min($times),
                'lastObservedAt' => max($times),
                'events' => $group['events'],
            ];
        }
        usort($results, fn (array $a, array $b): int => ($b['priority'] <=> $a['priority'])
            ?: ($b['authors'] <=> $a['authors']) ?: strcmp($b['lastObservedAt'], $a['lastObservedAt']) ?: strcmp($a['key'], $b['key']));

        return $results;
    }

    /** @param ProductReference|null $product */
    private function title(string $action, ?array $product): string
    {
        $target = $product === null ? null : $product['productName'].($product['variationName'] ? ' · '.$product['variationName'] : '');

        return match ($action) {
            'EXPLAIN_PURCHASE_PROCESS' => 'Explica cómo realizar un pedido',
            'SHOW_PRODUCT_AGAIN' => $target ? 'Vuelve a mostrar '.$target : 'Revisa qué productos te piden volver a mostrar',
            'EXPLAIN_AVAILABILITY' => $target ? 'Aclara las variantes disponibles de '.$target : 'Aclara las tallas y variantes disponibles',
            'EXPLAIN_PRICE' => $target ? 'Recuerda el precio de '.$target : 'Recuerda el precio de los productos consultados',
            'EXPLAIN_DETAILS' => $target ? 'Refuerza las características de '.$target : 'Aclara las características de los productos consultados',
            'EXPLAIN_SHIPPING' => 'Explica las opciones de envío',
            default => throw new \LogicException('Unknown commercial recommendation action'),
        };
    }

    /** @param Candidate $candidate */
    public function available(array $candidate, ?string $decision, ?string $decidedAt, ?string $until, string $now, int $minimumNewAuthors): bool
    {
        if ($decision === null) {
            return true;
        }
        if ($until !== null && $now < $until) {
            return false;
        }
        if ($decision === 'snoozed') {
            return true;
        }
        $authors = [];
        foreach ($candidate['events'] as $event) {
            if ($event['authorKey'] !== null && $event['authorKey'] !== '' && $decidedAt !== null && $event['observedAt'] > $decidedAt) {
                $authors[$event['authorKey']] = true;
            }
        }

        return count($authors) >= $minimumNewAuthors;
    }
}
