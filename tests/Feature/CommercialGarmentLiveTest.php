<?php

use App\Services\CommercialInterpreter;
use Illuminate\Support\Facades\Http;

it('recognizes actionable garment live inquiries without catalog resolution', function (string $text, array $expected) {
    $result = app(CommercialInterpreter::class)->interpret($text);

    expect(array_column($result['intents'], 'code'))->toContain(...$expected);
    expect($result['productReferences'])->toBe([]);
    expect($result['llm']['called'])->toBeFalse();
    foreach ($result['entities'] as $entity) {
        [$start, $end] = $entity['sourceSpan'];
        expect(mb_substr($text, $start, $end - $start))->toBe($entity['sourceText']);
    }
    foreach ($result['intents'] as $intent) {
        foreach ($intent['evidenceSpans'] as [$start, $end]) {
            expect(mb_substr($text, $start, $end - $start))->not->toBe('');
        }
    }
})->with([
    'pickup location' => ['¿Dónde entregan la prenda?', ['SHIPPING_INQUIRY']],
    'store location' => ['Dónde se ubican', ['SHIPPING_INQUIRY']],
    'pickup typo' => ['Dónde puedo recoget mi pedido', ['SHIPPING_INQUIRY', 'ORDER_STATUS_INQUIRY']],
    'contact' => ['Cuál es el WhatsApp de atención', ['HUMAN_ASSISTANCE']],
    'unanswered contact' => ['No responden el WhatsApp', ['COMPLAINT', 'HUMAN_ASSISTANCE']],
    'unshipped purchase' => ['Todavía no me envían mi compra', ['COMPLAINT', 'ORDER_STATUS_INQUIRY']],
    'payment destination' => ['Dónde yapeo', ['PAYMENT_METHOD_INQUIRY']],
    'explicit purchase' => ['Véndame ese vestido floral', ['PURCHASE_REQUEST']],
    'show without order' => ['Quiero ver los vestidos', ['SHOW_PRODUCT']],
    'fabric details' => ['¿Es seda y tiene forro?', ['PRODUCT_DETAILS']],
    'stretch spelling' => ['¿Es strech?', ['PRODUCT_DETAILS']],
    'measure prior garment' => ['Puedes medir la cintura de la anterior', ['PRODUCT_DETAILS']],
    'lowercase size' => ['xxl', ['VARIANT_INQUIRY']],
    'preposition and size' => ['en m', ['VARIANT_INQUIRY']],
    'context size' => ['Tendrás maxivestidos xl', ['AVAILABILITY_INQUIRY', 'VARIANT_INQUIRY']],
    'social laughter' => ['jajajajaja 🤣', ['SOCIAL_INTERACTION']],
    'provider emoji' => ['[laughcry]', ['SOCIAL_INTERACTION']],
]);

it('preserves numeric replies as ambiguous rather than inferring SKU, quantity, size or currency', function (string $text) {
    $result = app(CommercialInterpreter::class)->interpret($text);

    expect(array_column($result['intents'], 'code'))->toBe(['UNKNOWN']);
    expect(array_column($result['entities'], 'type'))->not->toContain('QUANTITY', 'CURRENCY_AMOUNT', 'PRODUCT_CODE', 'SIZE');
    expect($result['productReferences'])->toBe([]);
})->with(['self number' => 'Yo 34', 'joined self number' => 'yo32', 'bare number' => '28?', 'ambiguous preposition' => 'en 32']);

it('extracts garment variants while keeping their quantities separate', function (string $text, string $size) {
    $result = app(CommercialInterpreter::class)->interpret($text);
    $sizes = array_values(array_filter($result['entities'], fn (array $entity): bool => $entity['type'] === 'SIZE'));

    expect(array_column($sizes, 'normalizedValue'))->toBe([$size]);
    expect(array_column($result['entities'], 'type'))->not->toContain('QUANTITY');
    expect($result['productStatus'])->toBe('UNRESOLVED');
})->with(['garment number' => ['vestido 34', '34'], 'length and size' => ['largas en 28', '28'], 'lowercase letter' => ['en l', 'L']]);

it('requires explicit currency for monetary values and preserves original Unicode spans', function (string $text, string $amount, string $currency) {
    $result = app(CommercialInterpreter::class)->interpret($text);
    $money = array_values(array_filter($result['entities'], fn (array $entity): bool => $entity['type'] === 'CURRENCY_AMOUNT'));

    expect(array_column($money, 'normalizedValue'))->toBe([['amount' => $amount, 'currency' => $currency]]);
    expect(array_column($result['entities'], 'type'))->not->toContain('QUANTITY');
    foreach ($money as $entity) {
        [$start, $end] = $entity['sourceSpan'];
        expect(mb_substr($text, $start, $end - $start))->toBe($entity['sourceText']);
    }
})->with(['soles' => ['👗 35 soles?', '35', 'PEN'], 'singular sol' => ['1 sol', '1', 'PEN'], 'dollars' => ['18 dólares?', '18', 'USD'], 'prefix money' => ['S/ 39.50 por prenda', '39.50', 'PEN']]);

it('does not confuse opinions, third person purchases or mannequins with transactional claims', function (string $text, string $excluded) {
    Http::preventStrayRequests();
    $result = app(CommercialInterpreter::class)->interpret($text);

    expect(array_column($result['intents'], 'code'))->not->toContain($excluded);
    expect($result['llm']['called'])->toBeFalse();
    Http::assertNothingSent();
})->with([
    'value opinion' => ['Diez bien pagado por esa tela', 'PAYMENT_CLAIM'],
    'negative paid status' => ['No he pagado', 'PAYMENT_CLAIM'],
    'negative item paid' => ['No está pagado', 'PAYMENT_CLAIM'],
    'third person question' => ['¿Alguien ya compró?', 'PURCHASE_REQUEST'],
    'information request' => ['Quiero saber el precio', 'PURCHASE_REQUEST'],
    'visual request' => ['Quiero ver las faldas', 'PURCHASE_REQUEST'],
    'mannequin reference' => ['El maniquí parece humano', 'HUMAN_ASSISTANCE'],
]);

it('keeps explicit payment claims, quantities and protected catalog codes working', function () {
    $interpreter = app(CommercialInterpreter::class);
    $payment = $interpreter->interpret('Ya pagué con Yape');
    $quantity = $interpreter->interpret('quiero dos vestidos negros');
    $code = $interpreter->interpret('precio AB-42');

    expect(array_column($payment['intents'], 'code'))->toContain('PAYMENT_CLAIM');
    expect(array_column(array_filter($quantity['entities'], fn (array $entity): bool => $entity['type'] === 'QUANTITY'), 'normalizedValue'))->toBe([2]);
    expect(array_column(array_filter($code['entities'], fn (array $entity): bool => $entity['type'] === 'PRODUCT_CODE'), 'normalizedValue'))->toBe(['AB-42']);
});
