<?php

use App\Services\CommercialAnalysisService;

test('the configured local Jev checkpoint handles clear commercial and noncommercial comments without persistence', function () {
    $url = getenv('COMMERCIAL_JEV_LIVE_URL');
    expect(parse_url($url, PHP_URL_HOST))->toBeIn(['localhost', '127.0.0.1']);
    config(['commercial.decision_provider' => 'jev', 'commercial.analyzer_version' => 'jev-v3', 'commercial.jev.url' => $url, 'commercial.jev.unix_socket' => null]);
    $analyses = app(CommercialAnalysisService::class);
    $price = $analyses->evaluate('cuanto cuesta la casaca');
    expect(array_column($price['intents'], 'code'))->toContain('PRICE_INQUIRY');
    foreach (['quiero que me saludes', 'ya compré ayer', 'no quiero comprar nada', 'cuánto tiempo llevas haciendo lives'] as $text) {
        $result = $analyses->evaluate($text);
        expect(array_column($result['intents'], 'code'))->not->toContain('PURCHASE_REQUEST', 'RESERVATION_REQUEST');
    }
    $this->assertDatabaseCount('commercial_analyses', 0);
    $this->assertDatabaseCount('commercial_demand_signals', 0);
})->skip(fn () => ! getenv('COMMERCIAL_JEV_LIVE_URL'), 'Opt in explicitly to tests against a running local Jev service.');

test('the real Jev checkpoint distinguishes concrete objections from neutral questions', function (string $text, string $expectedCode, string $expectedAction) {
    $url = getenv('COMMERCIAL_JEV_LIVE_URL');
    expect(parse_url($url, PHP_URL_HOST))->toBeIn(['localhost', '127.0.0.1']);
    config(['commercial.decision_provider' => 'jev', 'commercial.analyzer_version' => 'jev-v3', 'commercial.jev.url' => $url, 'commercial.jev.unix_socket' => null]);
    $result = app(CommercialAnalysisService::class)->evaluate($text);
    expect(array_column($result['intents'], 'code'))->toContain($expectedCode)
        ->and($result['action'])->toBe($expectedAction);
})->with([
    ['¿Cuánto cuesta la casaca?', 'PRICE_INQUIRY', 'EXPLAIN_PRICE'],
    ['Está muy cara, no me alcanza el presupuesto', 'PRICE_OBJECTION', 'RECOVER_PURCHASE_INTEREST'],
    ['No puedo comprar si no tienen talla M', 'AVAILABILITY_OBJECTION', 'OFFER_ALTERNATIVES'],
    ['No tengo cómo pagar con Yape ni tarjeta', 'PAYMENT_OBJECTION', 'RECOVER_PURCHASE_INTEREST'],
    ['Ya hice la transferencia', 'PAYMENT_CLAIM', 'VERIFY_PAYMENT_CLAIM'],
])->skip(fn () => ! getenv('COMMERCIAL_JEV_LIVE_URL'), 'Opt in explicitly to test Phase 1 against a running local Jev service.');
