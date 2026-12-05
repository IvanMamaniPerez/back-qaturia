<?php

use App\Services\CommercialOpportunityProjector;

function copilotRow(string $event, ?string $author, array $intents, string $time = '2026-12-04T12:00:00.000000Z', ?array $product = null): array
{
    return ['eventId' => $event, 'analysisId' => 'analysis-'.$event, 'authorKey' => $author, 'observedAt' => $time, 'intents' => $intents, 'product' => $product];
}

test('separates close, payment and reservation actions without counting anonymous authors', function () {
    $projector = new CommercialOpportunityProjector;
    $result = $projector->project('session', [
        copilotRow('1', 'alice', ['PURCHASE_INTEREST', 'PURCHASE_REQUEST']),
        copilotRow('2', 'alice', ['PAYMENT_METHOD_INQUIRY']),
        copilotRow('3', 'bob', ['RESERVATION_REQUEST']),
        copilotRow('4', null, ['PURCHASE_INTEREST']),
        copilotRow('5', 'alice', ['PRICE_INQUIRY']),
    ], 2);

    expect($result)->toHaveCount(3);
    expect(array_column($result, 'action'))->toBe(['CLOSE_SALES', 'EXPLAIN_RESERVATION', 'EXPLAIN_PAYMENT_PROCESS']);
    expect(array_column($result, 'authors'))->toBe([1, 1, 1]);
    expect(array_column($result, 'comments'))->toBe([1, 1, 1]);
});

test('does not merge different or ambiguous products into a confirmed group', function () {
    $projector = new CommercialOpportunityProjector;
    $a = ['productId' => 'one', 'variationId' => null, 'productName' => 'Casaca', 'variationName' => null];
    $b = [...$a, 'productId' => 'two', 'productName' => 'Pantalón'];
    $result = $projector->project('session', [
        copilotRow('1', 'alice', ['PRICE_INQUIRY'], product: $a),
        copilotRow('2', 'bob', ['PRICE_INQUIRY'], product: $a),
        copilotRow('3', 'bob', ['PRICE_INQUIRY'], product: $b),
        copilotRow('4', 'charlie', ['PRICE_INQUIRY']),
    ], 2);

    expect($result)->toHaveCount(1);
    expect($result[0]['product'])->toBe($a);
    expect($result[0]['title'])->toBe('Recuerda el precio de Casaca');
    expect($projector->reference(['productStatus' => 'SUGGESTED', 'productReferences' => [['productId' => 'one']]]))->toBeNull();
    expect($projector->reference(['productStatus' => 'EXPLICIT_CONFIRMED', 'productReferences' => [['productId' => 'one'], ['productId' => 'two']]]))->toBeNull();
});

test('cooldown only reopens a recommendation with two authors expressing renewed demand', function () {
    $projector = new CommercialOpportunityProjector;
    $candidate = $projector->project('session', [
        copilotRow('1', 'alice', ['PRICE_INQUIRY'], '2026-12-04T12:02:01.000000Z'),
        copilotRow('2', 'alice', ['PRICE_INQUIRY'], '2026-12-04T12:02:02.000000Z'),
        copilotRow('3', 'bob', ['PRICE_INQUIRY'], '2026-12-04T12:02:03.000000Z'),
    ], 2)[0];
    $decidedAt = '2026-12-04T12:01:00.000000Z';
    $until = '2026-12-04T12:03:00.000000Z';
    expect($projector->available($candidate, 'attended', $decidedAt, $until, '2026-12-04T12:02:59.000000Z', 2))->toBeFalse();
    expect($projector->available($candidate, 'attended', $decidedAt, $until, $until, 2))->toBeTrue();
    unset($candidate['events']['3']);
    expect($projector->available($candidate, 'attended', $decidedAt, $until, $until, 2))->toBeFalse();
    expect($projector->available($candidate, 'snoozed', $decidedAt, $until, $until, 2))->toBeTrue();
});
