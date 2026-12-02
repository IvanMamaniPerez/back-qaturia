<?php

use App\Services\CommercialInterpreter;
use Illuminate\Support\Facades\Http;

it('recognizes retail questions with spelling variants without a catalog', function (string $text, array $expected) {
    $result = app(CommercialInterpreter::class)->interpret($text);

    expect(array_column($result['intents'], 'code'))->toContain(...$expected);
    expect($result['productReferences'])->toBe([]);
    foreach ($result['intents'] as $intent) {
        foreach ($intent['evidenceSpans'] as [$start, $end]) {
            expect(mb_substr($text, $start, $end - $start))->not->toBe('');
        }
    }
})->with([
    'price typo' => ['Presio de botines', ['PRICE_INQUIRY']],
    'transposed price' => ['perscio', ['PRICE_INQUIRY']],
    'price abbreviation' => ['prec de la media', ['PRICE_INQUIRY']],
    'formal show and plural price' => ['Muéstreme los tacones y precios', ['SHOW_PRODUCT', 'PRICE_INQUIRY']],
    'show with distinct enye' => ['Enseña los de hombres', ['SHOW_PRODUCT']],
    'conditional availability' => ['¿Tendrán pantuflas?', ['AVAILABILITY_INQUIRY']],
    'assortment question' => ['qué más venden', ['PRODUCT_DETAILS']],
    'mixed styles' => ['se puede por tres de cada estilo', ['PRODUCT_DETAILS']],
    'unit spelling' => ['por onidad', ['PRODUCT_DETAILS']],
    'payment on delivery' => ['Pago contra entrega?', ['PAYMENT_METHOD_INQUIRY', 'SHIPPING_INQUIRY']],
]);

it('keeps shoe ranges and half sizes separate from requested quantities with original Unicode spans', function (string $text, array $sizes, array $quantities) {
    $result = app(CommercialInterpreter::class)->interpret($text);
    $sizeEntities = array_values(array_filter($result['entities'], fn (array $entity): bool => $entity['type'] === 'SIZE'));
    $quantityEntities = array_values(array_filter($result['entities'], fn (array $entity): bool => $entity['type'] === 'QUANTITY'));

    expect(array_column($sizeEntities, 'normalizedValue'))->toBe($sizes);
    expect(array_column($quantityEntities, 'normalizedValue'))->toBe($quantities);
    expect(array_column($result['intents'], 'code'))->toContain('VARIANT_INQUIRY');
    foreach ($result['entities'] as $entity) {
        [$start, $end] = $entity['sourceSpan'];
        expect(mb_substr($text, $start, $end - $start))->toBe($entity['sourceText']);
    }
})->with([
    'shoe range after emoji' => ['👟 Muestre tennis del 34 al 38', ['34', '38'], []],
    'half shoe size' => ['tendrá 37 y medio azul', ['37.5'], []],
    'two shoes in explicit size' => ['quiero dos botines talla 38', ['38'], [2]],
]);

it('extracts explicit unit and dozen quantities without guessing a standalone half', function (string $text, array $quantities) {
    $result = app(CommercialInterpreter::class)->interpret($text);
    $entities = array_values(array_filter($result['entities'], fn (array $entity): bool => $entity['type'] === 'QUANTITY'));

    expect(array_column($entities, 'normalizedValue'))->toBe($quantities);
})->with([
    'half dozen' => ['cuánto vale la media docena', [6]],
    'dozen' => ['precio por docena', [12]],
    'unit' => ['por unidad', [1]],
    'ambiguous half' => ['precio de la media', []],
    'unit price without currency' => ['88 cada par', []],
]);

it('keeps a product mention unresolved and does not turn delivery payment into a completed payment', function () {
    Http::preventStrayRequests();
    $product = app(CommercialInterpreter::class)->interpret('botines de plataforma');
    $sports = app(CommercialInterpreter::class)->interpret('deportivos para dama');
    $payment = app(CommercialInterpreter::class)->interpret('Pago contra entrega?');
    $negative = app(CommercialInterpreter::class)->interpret('No quiero zapatos negros');
    $sku = app(CommercialInterpreter::class)->interpret('PRECIOS-12');

    expect($product['productStatus'])->toBe('UNRESOLVED');
    expect($product['action'])->toBe('RECOMMEND');
    expect($product['productReferences'])->toBe([]);
    expect($sports['productStatus'])->toBe('UNRESOLVED');
    expect(array_column($sports['entities'], 'normalizedValue'))->toContain('deportivo');
    expect(array_column($payment['intents'], 'code'))->not->toContain('PAYMENT_CLAIM');
    expect(array_column($payment['entities'], 'normalizedValue'))->toContain('contra_entrega');
    expect(array_column($negative['intents'], 'code'))->not->toContain('PURCHASE_REQUEST');
    expect($sku['tokens'][0]['source'])->toBe('PRECIOS-12');
    expect($sku['tokens'][0]['value'])->toBe('precios-12');
    Http::assertNothingSent();
});
