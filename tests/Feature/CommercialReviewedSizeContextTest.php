<?php

use App\Jobs\InterpretLiveComment;
use App\Models\CommercialAnalysis;
use App\Models\LiveConnector;
use App\Models\LiveEvent;
use App\Models\LiveSession;
use App\Services\CommercialAnalysisService;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/../Support/commercial.php';

beforeEach(function () {
    config(['commercial.analysis_enabled' => true, 'commercial.evidence_enabled' => false]);
});

it('uses a reviewed size only in the approved business and client session', function (string $text) {
    $event = commercialEvent($text);
    $client = LiveSession::findOrFail($event->live_session_id)->client_session_id;
    config(['commercial.business_overrides.'.$event->business_id.'.session_contexts.'.$client => ['numeric_sizes' => ['32']]]);

    $result = completeCommercial($event)->interpretation;
    $sizes = array_values(array_filter($result['entities'], fn (array $entity): bool => $entity['type'] === 'SIZE'));

    expect(array_column($result['intents'], 'code'))->toBe(['VARIANT_INQUIRY']);
    expect($sizes)->toHaveCount(1);
    expect($sizes[0]['normalizedValue'])->toBe('32');
    expect($sizes[0]['origin'])->toBe('inferred');
    [$start, $end] = $sizes[0]['sourceSpan'];
    expect(mb_substr($text, $start, $end - $start))->toBe('32');
    expect($result['reasonCodes'])->toContain('REVIEWED_SESSION_SIZE');
    expect($result['productStatus'])->toBe('UNRESOLVED');
    expect($result['productReferences'])->toBe([]);
    expect(array_column($result['entities'], 'type'))->not->toContain('QUANTITY', 'CURRENCY_AMOUNT', 'PRODUCT_CODE');
    expect($event->fresh()->payload['text'])->toBe($text);
})->with(['spaced' => 'yo 32', 'joined' => 'Yo32', 'numeric' => '32', 'punctuation' => '  YO 32!  ']);

it('does not turn other numbers, negations or explicit units into reviewed sizes', function (string $text) {
    $event = commercialEvent($text);
    $client = LiveSession::findOrFail($event->live_session_id)->client_session_id;
    config(['commercial.business_overrides.'.$event->business_id.'.session_contexts.'.$client => ['numeric_sizes' => ['32']]]);

    $result = completeCommercial($event)->interpretation;

    expect($result['reasonCodes'])->not->toContain('REVIEWED_SESSION_SIZE');
    expect(array_column(array_filter($result['entities'], fn (array $entity): bool => $entity['type'] === 'SIZE'), 'origin'))->not->toContain('inferred');
})->with(['unreviewed number' => 'yo 36', 'price' => '32 soles?', 'quantity' => 'quiero 32 unidades', 'negative' => 'no 32', 'SKU' => 'AB-32']);

it('does not reuse a size review in another session or business', function () {
    $reviewed = commercialEvent('yo 32');
    $session = LiveSession::findOrFail($reviewed->live_session_id);
    config(['commercial.business_overrides.'.$reviewed->business_id.'.session_contexts.'.$session->client_session_id => ['numeric_sizes' => ['32']]]);
    $otherSession = LiveSession::factory()->create(['business_id' => $reviewed->business_id, 'created_by' => $session->created_by]);
    $connector = LiveConnector::factory()->create(['live_session_id' => $otherSession->id, 'business_id' => $reviewed->business_id, 'user_id' => $session->created_by]);
    $sameBusiness = commercialEvent('yo 32', $connector);
    $foreign = commercialEvent('yo 32');
    LiveSession::whereKey($foreign->live_session_id)->update(['client_session_id' => $session->client_session_id]);

    expect(array_column(completeCommercial($sameBusiness)->interpretation['intents'], 'code'))->toBe(['UNKNOWN']);
    expect(array_column(completeCommercial($foreign)->interpretation['intents'], 'code'))->toBe(['UNKNOWN']);
    expect(array_column(completeCommercial($reviewed)->interpretation['intents'], 'code'))->toBe(['VARIANT_INQUIRY']);
});

it('keeps the original revision and invalidates prior interpretation after a session review', function () {
    Queue::fake([InterpretLiveComment::class]);
    $event = commercialEvent('yo32');
    $first = completeCommercial($event);
    $client = LiveSession::findOrFail($event->live_session_id)->client_session_id;
    config(['commercial.business_overrides.'.$event->business_id.'.session_contexts.'.$client => ['numeric_sizes' => ['32']]]);

    $next = app(CommercialAnalysisService::class)->reprocess($event);
    app(CommercialAnalysisService::class)->process($event->business_id, $next->id);

    expect($first->fresh()->active)->toBeFalse();
    expect(array_column($first->fresh()->interpretation['intents'], 'code'))->toBe(['UNKNOWN']);
    expect($next->fresh()->active)->toBeTrue();
    expect(array_column($next->fresh()->interpretation['intents'], 'code'))->toBe(['VARIANT_INQUIRY']);
    expect(CommercialAnalysis::where('live_event_id', $event->id)->count())->toBe(2);
    Queue::assertPushed(InterpretLiveComment::class);
});

it('does not apply a reviewed audience size to manual events or configured bots', function (string $sourceKind, array $bots) {
    $event = LiveEvent::factory()->create(['source_kind' => $sourceKind, 'payload' => ['text' => 'yo32', 'authorId' => 'viewer-1', 'authorName' => 'Fixture']]);
    $client = LiveSession::findOrFail($event->live_session_id)->client_session_id;
    config([
        'commercial.business_overrides.'.$event->business_id.'.session_contexts.'.$client => ['numeric_sizes' => ['32']],
        'commercial.business_overrides.'.$event->business_id.'.bot_author_ids' => $bots,
    ]);

    $result = completeCommercial($event)->interpretation;

    expect(array_column($result['intents'], 'code'))->toBe(['UNKNOWN']);
    expect(array_column($result['entities'], 'type'))->not->toContain('SIZE');
})->with(['manual event' => ['manual', []], 'configured bot' => ['platform', ['viewer-1']]]);
