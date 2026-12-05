<?php

use App\Services\CommercialActionPolicy;
use App\Services\CommercialIntentJourney;
use App\Services\CommercialOpportunityProjector;

function phaseOneRow(string $id, ?string $author, array $codes, int $seconds, ?array $product = null, array $attributes = []): array
{
    return [
        'eventId' => $id, 'analysisId' => 'analysis-'.$id, 'authorKey' => $author,
        'observedAt' => sprintf('2026-12-04T12:00:%02d.000000Z', $seconds),
        'intents' => $codes, 'product' => $product, 'attributes' => $attributes,
    ];
}

test('a commercial intent yields a specific action and only an observed stage', function (array $codes, string $action, ?string $category, ?string $stage) {
    $result = CommercialActionPolicy::apply(['intents' => array_map(fn ($code) => ['code' => $code], $codes)]);
    expect($result['action'])->toBe($action)
        ->and($result['actionCategory'])->toBe($category)
        ->and($result['intentStage'])->toBe($stage);
})->with([
    'purchase' => [['PURCHASE_REQUEST'], 'CLOSE_SALES', 'CLOSE_SALES', 'READY_TO_BUY'],
    'reservation' => [['RESERVATION_REQUEST'], 'EXPLAIN_RESERVATION', 'CLOSE_SALES', 'READY_TO_BUY'],
    'payment' => [['PAYMENT_METHOD_INQUIRY'], 'EXPLAIN_PAYMENT_PROCESS', 'CLOSE_SALES', 'PAYMENT_INQUIRY'],
    'price inquiry' => [['PRICE_INQUIRY'], 'EXPLAIN_PRICE', 'DETECT_DEMAND', 'EXPLORING'],
    'price objection' => [['PRICE_OBJECTION', 'PURCHASE_REQUEST'], 'RECOVER_PURCHASE_INTEREST', 'RESOLVE_OBJECTIONS', 'BLOCKED'],
    'variant objection' => [['AVAILABILITY_OBJECTION'], 'OFFER_ALTERNATIVES', 'RESOLVE_OBJECTIONS', 'BLOCKED'],
    'interest' => [['PURCHASE_INTEREST'], 'PROMOTE_INTERESTED_PRODUCT', 'DETECT_DEMAND', 'INTERESTED'],
    'variant' => [['VARIANT_INQUIRY'], 'SHOW_REQUESTED_VARIANT', 'GUIDE_PRESENTATION', 'EXPLORING'],
    'show' => [['SHOW_PRODUCT'], 'DEMONSTRATE_PRODUCT', 'GUIDE_PRESENTATION', 'EXPLORING'],
    'compare' => [['PRODUCT_COMPARISON'], 'COMPARE_PRODUCTS', 'GUIDE_PRESENTATION', 'EXPLORING'],
    'details' => [['PRODUCT_DETAILS'], 'SHOW_PRODUCT_DETAILS', 'GUIDE_PRESENTATION', 'EXPLORING'],
    'complaint' => [['COMPLAINT'], 'ADDRESS_COMPLAINT', 'ASSIST_BUYERS', null],
    'payment claim' => [['PAYMENT_CLAIM'], 'VERIFY_PAYMENT_CLAIM', 'ASSIST_BUYERS', 'PAYMENT_REPORTED'],
    'support' => [['HUMAN_ASSISTANCE'], 'REVIEW_UNANSWERED_QUESTIONS', 'ASSIST_BUYERS', null],
    'shipping inquiry' => [['SHIPPING_INQUIRY'], 'EXPLAIN_SHIPPING', 'DETECT_DEMAND', 'EXPLORING'],
    'declined with complaint' => [['PRODUCT_REJECTION', 'COMPLAINT'], 'ADDRESS_COMPLAINT', 'ASSIST_BUYERS', 'DECLINED'],
    'declined' => [['PRODUCT_REJECTION', 'PURCHASE_REQUEST'], 'OBSERVE', null, 'DECLINED'],
    'unknown' => [['UNKNOWN'], 'ABSTAIN', null, null],
    'spam' => [['SPAM', 'PRICE_OBJECTION'], 'OBSERVE', null, null],
]);

test('separates different buyers products variants and ambiguous references in journey', function () {
    $product = ['productId' => 'p', 'variationId' => 'v', 'productName' => 'Casaca', 'variationName' => 'M'];
    $journey = (new CommercialIntentJourney)->transitions([
        phaseOneRow('1', 'a', ['PRICE_INQUIRY'], 1, $product),
        phaseOneRow('2', 'b', ['PURCHASE_REQUEST'], 2, $product),
        phaseOneRow('3', 'a', ['PURCHASE_REQUEST'], 3, [...$product, 'variationId' => 'other']),
        phaseOneRow('4', 'a', ['PURCHASE_INTEREST'], 4, $product),
        phaseOneRow('5', 'a', ['PURCHASE_REQUEST'], 5, $product),
        phaseOneRow('6', 'a', ['PAYMENT_METHOD_INQUIRY'], 6),
    ]);
    expect($journey['2']['advanced'])->toBeFalse()
        ->and($journey['3']['advanced'])->toBeFalse()
        ->and($journey['4'])->toBe(['stage' => 'INTERESTED', 'previousStage' => 'EXPLORING', 'advanced' => true])
        ->and($journey['5']['advanced'])->toBeTrue()
        ->and($journey)->not->toHaveKey('6');
});

test('ranks an immediate close above repeating price and suppresses stale close after objection', function () {
    $projector = new CommercialOpportunityProjector;
    $product = ['productId' => 'p', 'variationId' => null, 'productName' => 'Casaca', 'variationName' => null];
    $rows = [
        phaseOneRow('1', 'a', ['PRICE_INQUIRY'], 1, $product),
        phaseOneRow('2', 'b', ['PRICE_INQUIRY'], 2, $product),
        phaseOneRow('3', 'a', ['PURCHASE_REQUEST'], 3, $product),
    ];
    $results = $projector->project('session', $rows, 2, '2026-12-04T12:00:04.000000Z');
    expect($results[0]['action'])->toBe('CLOSE_SALES')
        ->and($results[0]['advancedAuthors'])->toBe(1)
        ->and($results[0]['priorityScore'])->toBeGreaterThan($results[1]['priorityScore']);
    $rows[] = phaseOneRow('4', 'a', ['PRICE_OBJECTION'], 4, $product);
    $results = $projector->project('session', $rows, 2);
    expect(array_column($results, 'action'))->not->toContain('CLOSE_SALES')
        ->and($results[0]['action'])->toBe('RECOVER_PURCHASE_INTEREST')
        ->and($results[0]['objectionCodes'])->toBe(['PRICE_OBJECTION'])
        ->and($results[0]['nextStep'])->toContain('precio');
});

test('only same requested descriptions group and do not invent catalog or variants', function () {
    $projector = new CommercialOpportunityProjector;
    $m = [['type' => 'SIZE', 'value' => 'm']];
    $l = [['type' => 'SIZE', 'value' => 'l']];
    $rows = [
        phaseOneRow('1', 'a', ['VARIANT_INQUIRY'], 1, attributes: $m),
        phaseOneRow('2', 'a', ['VARIANT_INQUIRY'], 2, attributes: $m),
        phaseOneRow('3', 'b', ['VARIANT_INQUIRY'], 3, attributes: $m),
        phaseOneRow('4', 'b', ['VARIANT_INQUIRY'], 4, attributes: $l),
        phaseOneRow('5', 'c', ['PRODUCT_REJECTION'], 5, attributes: $l),
    ];
    $results = $projector->project('session', $rows, 2);
    expect($results)->toHaveCount(1)
        ->and($results[0]['requestedAttributes'])->toBe($m)
        ->and($results[0]['product'])->toBeNull()
        ->and($results[0]['authors'])->toBe(2)
        ->and($results[0]['comments'])->toBe(3)
        ->and($projector->demand($rows))->toHaveCount(2)
        ->and($projector->demand($rows)[1]['comments'])->toBe(1);
});
