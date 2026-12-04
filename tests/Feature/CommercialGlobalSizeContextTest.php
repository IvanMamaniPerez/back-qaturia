<?php

use App\Models\LiveConnector;
use App\Models\LiveEvent;
use App\Models\LiveSession;

require_once __DIR__.'/../Support/commercial.php';

beforeEach(function () {
    config(['commercial.analysis_enabled' => true, 'commercial.evidence_enabled' => false, 'commercial.business_overrides' => []]);
    $this->freezeTime();
});

function sizeContextComment(LiveConnector $connector, string $text, int $secondsAgo, string $author = 'context-viewer'): LiveEvent
{
    return LiveEvent::factory()->create([
        'business_id' => $connector->business_id, 'live_session_id' => $connector->live_session_id, 'live_connector_id' => $connector->id,
        'observed_at' => now()->subSeconds($secondsAgo),
        'payload' => ['text' => $text, 'authorId' => $author, 'authorName' => 'Fixture'],
    ]);
}

it('infers numeric sizes from recent garment and size cues without any session configuration', function (string $text, string $size) {
    $connector = LiveConnector::factory()->create();
    sizeContextComment($connector, 'vestidos de fiesta', 40, 'viewer-a');
    sizeContextComment($connector, 'qué tallas tienen', 20, 'viewer-b');
    $event = sizeContextComment($connector, $text, 0, 'viewer-c');

    $result = completeCommercial($event)->interpretation;
    $sizes = array_values(array_filter($result['entities'], fn (array $entity): bool => $entity['type'] === 'SIZE'));

    expect(array_column($result['intents'], 'code'))->toBe(['VARIANT_INQUIRY']);
    expect(array_column($sizes, 'normalizedValue'))->toBe([$size]);
    expect($sizes[0]['origin'])->toBe('inferred');
    [$start, $end] = $sizes[0]['sourceSpan'];
    expect(mb_substr($text, $start, $end - $start))->toBe($sizes[0]['sourceText']);
    expect($result['reasonCodes'])->toContain('SESSION_APPAREL_SIZE_CONTEXT');
    expect($result['productStatus'])->toBe('UNRESOLVED');
    expect($result['productReferences'])->toBe([]);
    expect(array_column($result['entities'], 'type'))->not->toContain('QUANTITY', 'CURRENCY_AMOUNT', 'PRODUCT_CODE');
})->with(['32' => ['yo32', '32'], 'different size' => ['yo 36', '36'], 'another size' => ['38', '38'], 'preposition' => ['en 28', '28'], 'half size' => ['yo 37,5', '37.5']]);

it('uses the same rule independently for new businesses without importing their data', function () {
    $one = LiveConnector::factory()->create();
    $two = LiveConnector::factory()->create();
    foreach ([$one, $two] as $connector) {
        sizeContextComment($connector, 'faldas y vestidos', 30);
        sizeContextComment($connector, 'talla M', 15);
        expect(array_column(completeCommercial(sizeContextComment($connector, 'yo34', 0))->interpretation['entities'], 'normalizedValue'))->toContain('34');
    }
    expect($one->business_id)->not->toBe($two->business_id);
});

it('does not use future, simultaneous or stale context', function (int $age) {
    $connector = LiveConnector::factory()->create();
    sizeContextComment($connector, 'vestidos de fiesta', $age);
    sizeContextComment($connector, 'talla M', $age);

    expect(array_column(completeCommercial(sizeContextComment($connector, 'yo32', 0))->interpretation['intents'], 'code'))->toBe(['UNKNOWN']);
})->with(['future' => -5, 'same observation time' => 0, 'expired' => 301]);

it('does not import numeric size cues from another business', function () {
    $connector = LiveConnector::factory()->create();
    $foreign = LiveConnector::factory()->create();
    sizeContextComment($foreign, 'vestidos', 30);
    sizeContextComment($foreign, 'talla M', 20);

    expect(array_column(completeCommercial(sizeContextComment($connector, 'yo32', 0))->interpretation['intents'], 'code'))->toBe(['UNKNOWN']);
});

it('does not import numeric size cues from another live of the same business', function () {
    $connector = LiveConnector::factory()->create();
    $other = LiveConnector::factory()->create(['business_id' => $connector->business_id, 'user_id' => $connector->user_id, 'live_session_id' => LiveSession::factory()->create(['business_id' => $connector->business_id, 'created_by' => $connector->user_id])->id]);
    sizeContextComment($other, 'vestidos', 30);
    sizeContextComment($other, 'talla M', 20);

    expect(array_column(completeCommercial(sizeContextComment($connector, 'yo32', 0))->interpretation['intents'], 'code'))->toBe(['UNKNOWN']);
});

it('requires both garment and sizing cues', function (string $onlyCue) {
    $connector = LiveConnector::factory()->create();
    sizeContextComment($connector, $onlyCue, 20);

    expect(array_column(completeCommercial(sizeContextComment($connector, 'yo32', 0))->interpretation['intents'], 'code'))->toBe(['UNKNOWN']);
})->with(['only garment' => 'vestidos de fiesta', 'only size' => 'talla M']);

it('keeps replies ambiguous when the same number is also a price or explicit quantity', function (string $conflict) {
    $connector = LiveConnector::factory()->create();
    sizeContextComment($connector, 'vestidos de fiesta', 40);
    sizeContextComment($connector, 'talla M', 30);
    sizeContextComment($connector, $conflict, 10);

    expect(array_column(completeCommercial(sizeContextComment($connector, 'yo32', 0))->interpretation['intents'], 'code'))->toBe(['UNKNOWN']);
})->with(['currency' => '32 soles', 'price without currency' => 'precio 32', 'explicit quantity' => 'quiero 32 unidades']);

it('does not treat a price for another number or a price inquiry about a size as a conflict', function (string $text) {
    $connector = LiveConnector::factory()->create();
    sizeContextComment($connector, 'vestidos', 40);
    sizeContextComment($connector, 'talla M', 30);
    sizeContextComment($connector, $text, 10);

    expect(array_column(completeCommercial(sizeContextComment($connector, 'yo32', 0))->interpretation['intents'], 'code'))->toBe(['VARIANT_INQUIRY']);
})->with(['different price' => '20 soles', 'price of a size' => 'precio de la talla 32']);

it('does not propagate inferred size replies or bot statements as explicit unit evidence', function (string $text, array $bots) {
    $connector = LiveConnector::factory()->create();
    sizeContextComment($connector, 'vestidos', 30);
    sizeContextComment($connector, $text, 10, 'source-viewer');
    config(['commercial.business_overrides.'.$connector->business_id.'.bot_author_ids' => $bots]);

    expect(array_column(completeCommercial(sizeContextComment($connector, 'yo34', 0, 'new-viewer'))->interpretation['intents'], 'code'))->toBe(['UNKNOWN']);
})->with(['prior numeric reply' => ['yo32', []], 'bot cue' => ['talla M', ['source-viewer']]]);

it('does not infer numeric variants from one-size or explicitly unsized context', function (string $text) {
    $connector = LiveConnector::factory()->create();
    sizeContextComment($connector, 'vestidos de fiesta', 40);
    sizeContextComment($connector, 'talla M', 30);
    sizeContextComment($connector, $text, 10);

    expect(array_column(completeCommercial(sizeContextComment($connector, 'yo32', 0))->interpretation['intents'], 'code'))->toBe(['UNKNOWN']);
})->with(['one size' => 'talla única', 'no sizing' => 'sin talla']);

it('does not use negated garments as a positive category cue', function () {
    $connector = LiveConnector::factory()->create();
    sizeContextComment($connector, 'no quiero vestidos', 30);
    sizeContextComment($connector, 'talla M', 20);

    expect(array_column(completeCommercial(sizeContextComment($connector, 'yo32', 0))->interpretation['intents'], 'code'))->toBe(['UNKNOWN']);
});

it('bounds observed context to recent comments instead of scanning the whole archive', function () {
    $connector = LiveConnector::factory()->create();
    sizeContextComment($connector, 'vestidos', 80);
    sizeContextComment($connector, 'talla M', 60);
    for ($age = 1; $age <= 30; $age++) {
        sizeContextComment($connector, 'hola', $age);
    }

    expect(array_column(completeCommercial(sizeContextComment($connector, 'yo32', 0))->interpretation['intents'], 'code'))->toBe(['UNKNOWN']);
});
