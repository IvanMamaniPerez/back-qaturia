<?php

namespace App\Services;

/**
 * Presentation-level grouping. Each row is one canonical completed analysis of
 * a platform comment. A product reference is never inferred from a visible frame.
 *
 * @phpstan-type ProductReference array{productId: string, variationId: ?string, productName: string, variationName: ?string}
 * @phpstan-type EvidenceEvent array{analysisId: string, observedAt: string, authorKey: ?string}
 * @phpstan-type Candidate array{key: string, evidenceVersion: string, action: string, title: string, reason: string, nextStep: string, priority: int, priorityScore: int, category: string, requestedAttributes: list<array{type: string, value: string}>, objectionCodes: list<string>, intentStages: list<array{stage: string, authors: int}>, advancedAuthors: int, stageTransitions: list<array{from: string, to: string, authors: int}>, product: ?ProductReference, productAssociation: string, comments: int, authors: int, intentCodes: list<string>, firstObservedAt: string, lastObservedAt: string, events: array<string, EvidenceEvent>}
 * @phpstan-type Recommendation array{key: string, evidenceVersion: string, action: string, title: string, reason: string, nextStep: string, priority: int, priorityScore: int, category: string, requestedAttributes: list<array{type: string, value: string}>, objectionCodes: list<string>, intentStages: list<array{stage: string, authors: int}>, advancedAuthors: int, stageTransitions: list<array{from: string, to: string, authors: int}>, product: ?ProductReference, productAssociation: string, comments: int, authors: int, intentCodes: list<string>, firstObservedAt: string, lastObservedAt: string}
 */
class CommercialOpportunityProjector
{
    public const RULES = CommercialActionPolicy::RULES;

    /** @return list<string> */
    public function signalKeys(): array
    {
        return array_values(array_map(fn (string $code): string => 'intent:'.$code, array_unique([...array_merge(...array_column(self::RULES, 'intents')), 'PRODUCT_REJECTION'])));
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

    /** @param array<string, mixed> $interpretation
     * @return list<array{type: string, value: string}> */
    public function requestedAttributes(array $interpretation): array
    {
        $attributes = [];
        foreach ($interpretation['entities'] ?? [] as $entity) {
            if (in_array($entity['type'], ['PRODUCT_CATEGORY', 'COLOR', 'SIZE'], true) && $entity['polarity'] === 'positive' && is_string($entity['normalizedValue'])) {
                $attributes[$entity['type'].':'.$entity['normalizedValue']] = ['type' => $entity['type'], 'value' => $entity['normalizedValue']];
            }
        }
        ksort($attributes);

        return array_values($attributes);
    }

    /** @param list<array<string, mixed>> $rows
     * @return list<Candidate> */
    public function project(string $sessionId, array $rows, int $minimumAuthors, ?string $now = null): array
    {
        $journey = (new CommercialIntentJourney)->transitions($rows);
        $groups = [];
        $seen = [];
        // Latest actionable state first; a later explicit rejection, block or payment report
        // supersedes a prior close signal for the same confirmed buyer/product.
        usort($rows, fn (array $a, array $b): int => strcmp($b['observedAt'], $a['observedAt']) ?: strcmp($a['eventId'], $b['eventId']));
        foreach ($rows as $row) {
            $action = CommercialActionPolicy::action($row['intents']);
            $stage = CommercialIntentJourney::stage($row['intents']);
            $identity = $row['product'] !== null && ! empty($row['authorKey'])
                ? json_encode([$row['authorKey'], $row['product']['productId'], $row['product']['variationId'], $this->targetAttributes($row['product'], $row['attributes'] ?? [])], JSON_THROW_ON_ERROR) : null;
            if ($identity !== null && isset($seen[$identity]) && $seen[$identity]['time'] > $row['observedAt']
                && in_array($seen[$identity]['stage'], ['BLOCKED', 'DECLINED', 'PAYMENT_REPORTED'], true)
                && in_array($action, ['CLOSE_SALES', 'EXPLAIN_RESERVATION', 'EXPLAIN_PAYMENT_PROCESS', 'PROMOTE_INTERESTED_PRODUCT'], true)) {
                continue;
            }
            if ($identity !== null && $stage !== null && ! isset($seen[$identity])) {
                $seen[$identity] = ['stage' => $stage, 'time' => $row['observedAt']];
            }
            if (! isset(self::RULES[$action])) {
                continue;
            }
            $rule = self::RULES[$action];
            $product = $rule['targeted'] ? $row['product'] : null;
            $attributes = $rule['targeted'] ? ($row['attributes'] ?? []) : [];
            // Do not group an unconfirmed description with a catalog item or claim that
            // all observations of an unspecified product refer to the same article.
            $targetAttributes = $this->targetAttributes($product, $attributes);
            $keyParts = [$sessionId, $action, $product['productId'] ?? null, $product['variationId'] ?? null];
            if ($targetAttributes !== []) {
                $keyParts[] = $targetAttributes;
            }
            $key = hash('sha256', json_encode($keyParts, JSON_THROW_ON_ERROR));
            $groups[$key] ??= ['key' => $key, 'action' => $action, 'product' => $product, 'attributes' => $targetAttributes, 'events' => [], 'authors' => [], 'intents' => [], 'advancedAuthors' => [], 'stages' => [], 'transitions' => []];
            $group = $groups[$key];
            $group['events'][$row['eventId']] = ['analysisId' => $row['analysisId'], 'observedAt' => $row['observedAt'], 'authorKey' => $row['authorKey']];
            if (! empty($row['authorKey'])) {
                $group['authors'][$row['authorKey']] = true;
                $transition = $journey[$row['eventId']] ?? null;
                if ($transition !== null && $transition['previousStage'] !== null && $transition['stage'] !== $transition['previousStage']) {
                    $transitionKey = $transition['previousStage'].':'.$transition['stage'];
                    $group['transitions'][$transitionKey] ??= ['from' => $transition['previousStage'], 'to' => $transition['stage'], 'authors' => []];
                    $group['transitions'][$transitionKey]['authors'][$row['authorKey']] = true;
                }
                if ($transition['advanced'] ?? false) {
                    $group['advancedAuthors'][$row['authorKey']] = true;
                }
                if ($stage !== null && ! isset($group['stages'][$row['authorKey']])) {
                    $group['stages'][$row['authorKey']] = $stage;
                }
            }
            foreach ($row['intents'] as $intent) {
                $group['intents'][$intent] = true;
            }
            $groups[$key] = $group;
        }

        $results = [];
        foreach ($groups as $group) {
            $rule = self::RULES[$group['action']];
            $authors = count($group['authors']);
            if ($authors < ($rule['immediate'] ? 1 : $minimumAuthors)) {
                continue;
            }
            ksort($group['events']);
            $times = array_column($group['events'], 'observedAt');
            $last = max($times);
            $intents = array_keys($group['intents']);
            sort($intents);
            $advancedAuthors = count($group['advancedAuthors']);
            $age = $now === null ? 0 : max(0, strtotime($now) - strtotime($last));
            $score = min(100, max(0, $rule['priority'] + min(10, ($authors - 1) * 3) + min(8, $advancedAuthors * 4) - min(20, intdiv($age, 10))));
            $stages = array_count_values($group['stages']);
            ksort($stages);
            ksort($group['transitions']);
            $transitions = array_values(array_map(fn (array $transition): array => [
                'from' => $transition['from'], 'to' => $transition['to'], 'authors' => count($transition['authors']),
            ], $group['transitions']));
            $results[] = [
                'key' => $group['key'],
                'evidenceVersion' => hash('sha256', json_encode([$group['events'], $intents, $stages, $advancedAuthors, $transitions], JSON_THROW_ON_ERROR)),
                'action' => $group['action'],
                'category' => $rule['category'],
                'title' => $this->title($group['action'], $group['product'], $group['attributes']),
                'reason' => $authors.' '.($authors === 1 ? 'autor distinto' : 'autores distintos').' en '.count($group['events']).' comentarios observados'.($advancedAuthors > 0 ? '; '.$advancedAuthors.($advancedAuthors === 1 ? ' avanzó' : ' avanzaron').' de etapa en el mismo producto confirmado' : '').'.',
                'nextStep' => $this->nextStep($group['action'], $intents),
                'priority' => match (true) {
                    $score >= 85 => 4, $score >= 65 => 3, $score >= 45 => 2, default => 1
                },
                'priorityScore' => $score,
                'product' => $group['product'],
                'requestedAttributes' => $group['attributes'],
                'productAssociation' => $group['product'] === null ? 'unresolved_or_not_applicable' : 'confirmed_catalog_reference',
                'comments' => count($group['events']),
                'authors' => $authors,
                'intentCodes' => $intents,
                'objectionCodes' => array_values(array_intersect(CommercialActionPolicy::OBJECTIONS, $intents)),
                'intentStages' => array_map(fn (string $stage, int $count): array => ['stage' => $stage, 'authors' => $count], array_keys($stages), array_values($stages)),
                'advancedAuthors' => $advancedAuthors,
                'stageTransitions' => $transitions,
                'firstObservedAt' => min($times),
                'lastObservedAt' => $last,
                'events' => $group['events'],
            ];
        }
        usort($results, fn (array $a, array $b): int => ($b['priorityScore'] <=> $a['priorityScore'])
            ?: ($b['authors'] <=> $a['authors']) ?: strcmp($b['lastObservedAt'], $a['lastObservedAt']) ?: strcmp($a['key'], $b['key']));

        return $results;
    }

    /** @param ProductReference|null $product
     * @param list<array{type: string, value: string}> $attributes
     * @return list<array{type: string, value: string}> */
    private function targetAttributes(?array $product, array $attributes): array
    {
        if ($product === null) {
            return $attributes;
        }
        if ($product['variationId'] !== null) {
            return [];
        }

        return array_values(array_filter($attributes, fn (array $attribute): bool => $attribute['type'] !== 'PRODUCT_CATEGORY'));
    }

    /** @param list<array<string, mixed>> $rows
     * @return list<array{product: ?ProductReference, requestedAttributes: list<array{type: string, value: string}>, productAssociation: string, comments: int, authors: int, purchaseIntentAuthors: int, intentCodes: list<string>}> */
    public function demand(array $rows): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $stage = CommercialIntentJourney::stage($row['intents']);
            if (! in_array($stage, ['EXPLORING', 'INTERESTED', 'READY_TO_BUY'], true)) {
                continue;
            }
            $product = $row['product'];
            $attributes = $this->targetAttributes($product, $row['attributes'] ?? []);
            if ($product === null && $attributes === []) {
                continue;
            }
            $key = json_encode([$product['productId'] ?? null, $product['variationId'] ?? null, $attributes], JSON_THROW_ON_ERROR);
            $groups[$key] ??= ['product' => $product, 'attributes' => $attributes, 'comments' => [], 'authors' => [], 'purchaseAuthors' => [], 'intents' => []];
            $group = $groups[$key];
            $group['comments'][$row['eventId']] = true;
            if (! empty($row['authorKey'])) {
                $group['authors'][$row['authorKey']] = true;
                if ($stage === 'READY_TO_BUY') {
                    $group['purchaseAuthors'][$row['authorKey']] = true;
                }
            }
            foreach ($row['intents'] as $intent) {
                $group['intents'][$intent] = true;
            }
            $groups[$key] = $group;
        }
        $result = [];
        foreach ($groups as $group) {
            $codes = array_keys($group['intents']);
            sort($codes);
            $result[] = [
                'product' => $group['product'],
                'requestedAttributes' => $group['attributes'],
                'productAssociation' => $group['product'] === null ? 'unresolved_or_not_applicable' : 'confirmed_catalog_reference',
                'comments' => count($group['comments']),
                'authors' => count($group['authors']),
                'purchaseIntentAuthors' => count($group['purchaseAuthors']),
                'intentCodes' => $codes,
            ];
        }
        usort($result, fn (array $a, array $b): int => ($b['purchaseIntentAuthors'] <=> $a['purchaseIntentAuthors'])
            ?: ($b['authors'] <=> $a['authors']) ?: ($b['comments'] <=> $a['comments'])
            ?: strcmp(json_encode([$a['product'], $a['requestedAttributes']], JSON_THROW_ON_ERROR), json_encode([$b['product'], $b['requestedAttributes']], JSON_THROW_ON_ERROR)));

        return array_slice($result, 0, 20);
    }

    /** @param ProductReference|null $product
     * @param list<array{type: string, value: string}> $attributes */
    private function title(string $action, ?array $product, array $attributes): string
    {
        $target = $product === null ? null : $product['productName'].($product['variationName'] ? ' · '.$product['variationName'] : '');
        if ($attributes !== []) {
            $description = implode(' · ', array_map(fn (array $attribute): string => ($attribute['type'] === 'SIZE' ? 'talla ' : '').$attribute['value'], $attributes));
            $target = $target === null ? 'referencia solicitada ('.$description.')' : $target.' · '.$description;
        }

        return match ($action) {
            'CLOSE_SALES' => $target ? 'Guía el cierre de compra de '.$target : 'Indica cómo concretar los pedidos solicitados',
            'EXPLAIN_RESERVATION' => 'Explica cómo solicitar una reserva'.($target ? ' de '.$target : ''),
            'EXPLAIN_PAYMENT_PROCESS' => 'Explica los medios y pasos de pago vigentes',
            'RECOVER_PURCHASE_INTEREST' => 'Aclara el obstáculo de compra'.($target ? ' de '.$target : ''),
            'OFFER_ALTERNATIVES' => 'Revisa alternativas disponibles sin prometer stock'.($target ? ' para '.$target : ''),
            'PROMOTE_INTERESTED_PRODUCT' => $target ? 'Refuerza la presentación de '.$target : 'Revisa los productos que despiertan interés',
            'SHOW_PRODUCT_AGAIN' => $target ? 'Vuelve a mostrar '.$target : 'Revisa qué productos te piden volver a mostrar',
            'SHOW_REQUESTED_VARIANT' => $target ? 'Muestra la variante solicitada de '.$target.' si está disponible' : 'Confirma y muestra las variantes solicitadas',
            'DEMONSTRATE_PRODUCT' => $target ? 'Demuestra '.$target : 'Revisa qué producto solicitan ver',
            'EXPLAIN_AVAILABILITY' => $target ? 'Confirma la disponibilidad de '.$target : 'Aclara las tallas y variantes disponibles',
            'EXPLAIN_PRICE' => $target ? 'Recuerda el precio de '.$target : 'Recuerda el precio de los productos consultados',
            'EXPLAIN_PROMOTION' => 'Aclara las promociones vigentes sin prometer descuentos',
            'SHOW_PRODUCT_DETAILS' => $target ? 'Refuerza las características de '.$target : 'Aclara las características de los productos consultados',
            'COMPARE_PRODUCTS' => 'Aclara las diferencias entre los productos consultados',
            'EXPLAIN_SHIPPING' => 'Explica las opciones de envío',
            'ADDRESS_COMPLAINT' => 'Revisa el reclamo y deriva a atención comercial',
            'VERIFY_PAYMENT_CLAIM' => 'Verifica el pago reportado antes de confirmar el pedido',
            'REVIEW_UNANSWERED_QUESTIONS' => 'Revisa las solicitudes de atención o estado de pedido',
            default => throw new \LogicException('Unknown commercial recommendation action'),
        };
    }

    /** @param list<string> $intents */
    private function nextStep(string $action, array $intents): string
    {
        if ($action === 'RECOVER_PURCHASE_INTEREST') {
            $steps = [
                'PRICE_OBJECTION' => 'Aclara el precio y el valor del producto; confirma cualquier promoción vigente.',
                'SHIPPING_OBJECTION' => 'Explica el costo, plazo y las opciones de entrega que puedas confirmar.',
                'PAYMENT_OBJECTION' => 'Aclara los medios de pago autorizados sin pedir datos sensibles.',
                'TRUST_OBJECTION' => 'Explica las garantías y los canales oficiales de compra que estén vigentes.',
                'PRODUCT_OBJECTION' => 'Demuestra la característica cuestionada y aclara las condiciones reales del producto.',
            ];

            return implode(' ', array_intersect_key($steps, array_flip($intents)));
        }

        return match ($action) {
            'CLOSE_SALES' => 'Confirma producto, variante, precio y disponibilidad; indica el paso para crear el pedido.',
            'EXPLAIN_RESERVATION' => 'Explica la política real de reservas y verifica disponibilidad antes de comprometer unidades.',
            'EXPLAIN_PAYMENT_PROCESS' => 'Indica los medios de pago autorizados y cómo continuar el pedido.',
            'OFFER_ALTERNATIVES' => 'Consulta catálogo y disponibilidad antes de sugerir otra talla, color o producto.',
            'VERIFY_PAYMENT_CLAIM' => 'Deriva a un operador para revisar el comprobante; no marques el pago como confirmado.',
            'ADDRESS_COMPLAINT' => 'Atiende el caso con un operador sin divulgar información personal en el LIVE.',
            'REVIEW_UNANSWERED_QUESTIONS' => 'Revisa las solicitudes de asistencia; confirma si ya fueron atendidas.',
            'EXPLAIN_PRICE', 'EXPLAIN_PROMOTION' => 'Consulta el precio o promoción vigente antes de comunicarlo.',
            'EXPLAIN_AVAILABILITY', 'SHOW_REQUESTED_VARIANT' => 'Verifica la variante y disponibilidad reales antes de mostrarlas.',
            'EXPLAIN_SHIPPING' => 'Explica únicamente opciones y condiciones de envío verificadas.',
            default => 'Identifica el producto solicitado y muestra o explica sus características verificadas.',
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

        return count($authors) >= ((self::RULES[$candidate['action']]['immediate'] ?? false) ? 1 : $minimumNewAuthors);
    }
}
