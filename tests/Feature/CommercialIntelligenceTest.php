<?php

use App\Jobs\InterpretLiveComment;
use App\Models\LiveConnector;
use App\Models\LiveEvent;
use App\Models\LiveEventReceipt;
use App\Models\LiveSession;
use App\Services\CommercialAnalysisService;
use App\Services\CommercialCatalogSearch;
use App\Services\CommercialEvaluationRunner;
use App\Services\CommercialInterpreter;
use App\Services\CommercialTextNormalizer;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Models\Product;
use VentureDrake\LaravelCrm\Models\ProductVariation;

beforeEach(function () {
    config(['commercial.analysis_enabled' => true, 'commercial.evidence_enabled' => false]);
});

require_once __DIR__.'/../Support/commercial.php';

test('synthetic es PE corpus covers all intents without network or transactional actions', function () {
    Http::preventStrayRequests();
    $dataset = json_decode(file_get_contents(base_path('tests/Fixtures/commercial-v1.json')), true, 512, JSON_THROW_ON_ERROR);

    $report = app(CommercialEvaluationRunner::class)->run($dataset);

    expect($report['failures'])->toBe([]);
    expect($report['negationErrors'])->toBe(0);
    expect($report['llmCalls'])->toBe(0);
    expect($report['entityValuePolarity']['f1'])->toEqual(1.0);
    $this->assertDatabaseCount('commercial_analyses', 0);
    $this->assertDatabaseCount('commercial_evidence_requests', 0);
    Http::assertNothingSent();
});

test('normalization preserves original Unicode spans SKU emoji and distinct ñ', function () {
    $text = '  año ano FS-120 CASAKITAS 👗 no  ';
    $result = app(CommercialTextNormalizer::class)->normalize($text);

    expect($result['originalText'])->toBe($text);
    expect($result['searchText'])->toBe('año ano fs-120 casaca 👗 no');
    expect(app(CommercialTextNormalizer::class)->normalize("envi\u{0301}an a Piura")['searchText'])->toBe('envian a piura');
    foreach ($result['tokens'] as $token) {
        expect(mb_substr($text, $token['span'][0], $token['span'][1] - $token['span'][0]))->toBe($token['source']);
    }
});

test('persists idempotent analysis and signed demand without catalog video or LLM', function () {
    $event = commercialEvent('no quiero negro quiero azul');

    $analysis = completeCommercial($event);
    app(CommercialAnalysisService::class)->process($event->business_id, $analysis->id);

    expect($analysis->status)->toBe('completed');
    expect($analysis->interpretation['productStatus'])->toBe('UNRESOLVED');
    expect($analysis->interpretation['evidence']['status'])->toBe('disabled');
    $this->assertDatabaseCount('commercial_analyses', 1);
    $this->assertDatabaseHas('commercial_demand_signals', ['polarity' => 'negative', 'signal_key' => 'entity:COLOR:negro:negative']);
    $this->assertDatabaseHas('commercial_demand_signals', ['polarity' => 'positive', 'signal_key' => 'entity:COLOR:azul:positive']);
    $this->assertDatabaseCount('commercial_evidence_requests', 0);
    expect($event->fresh()->payload['text'])->toBe('no quiero negro quiero azul');
});

test('resolves only active exact business SKU and keeps media eligibility for its context', function () {
    $event = commercialEvent('FS-120 precio');
    Product::create(['team_id' => $event->business_id, 'name' => 'Casaca', 'code' => 'FS-120', 'active' => true]);
    Product::create(['team_id' => LiveConnector::factory()->create()->business_id, 'name' => 'Foreign', 'code' => 'FS-120', 'active' => true]);

    $analysis = completeCommercial($event);

    expect($analysis->interpretation['productStatus'])->toBe('EXPLICIT_CONFIRMED');
    expect($analysis->interpretation['productReferences'])->toHaveCount(1);
    expect($analysis->interpretation['evidence']['decision'])->toBe('media_unavailable');
    expect($analysis->interpretation['evidence']['reasonCode'])->toBe('MEDIA_DISABLED');
});

test('keeps unresolved a SKU that exists exclusively in another business', function () {
    $event = commercialEvent('FS-120 precio');
    Product::create(['team_id' => LiveConnector::factory()->create()->business_id, 'name' => 'Foreign', 'code' => 'FS-120', 'active' => true]);

    $analysis = completeCommercial($event);

    expect($analysis->interpretation['productStatus'])->toBe('UNRESOLVED');
    expect($analysis->interpretation['productReferences'])->toBe([]);
});

test('same author context uses observation time and never the latest visible product', function () {
    $this->freezeTime();
    $connector = LiveConnector::factory()->create();
    Product::create(['team_id' => $connector->business_id, 'name' => 'Casaca', 'code' => 'FS-120', 'active' => true]);
    $prior = commercialEvent('FS-120 precio', $connector);
    completeCommercial($prior);
    $this->travel(2)->seconds();
    $next = commercialEvent('separa 2 de la anterior', $connector);

    $analysis = completeCommercial($next);

    expect($analysis->interpretation['productStatus'])->toBe('CONTEXT_CONFIRMED');
    expect($analysis->interpretation['productReferences'][0]['contextEventId'])->toBe($prior->id);
    $foreignAuthor = commercialEvent('separa 2 de la anterior', $connector);
    $payload = $foreignAuthor->payload;
    $payload['authorId'] = 'other-viewer';
    DB::table('live_events')->where('id', $foreignAuthor->id)->update(['payload' => json_encode($payload)]);
    expect(completeCommercial($foreignAuthor->fresh())->interpretation['productStatus'])->toBe('UNRESOLVED');
});

test('reprocess retains prior revision and does not inflate demand', function () {
    Queue::fake([InterpretLiveComment::class]);
    $event = commercialEvent();
    $first = completeCommercial($event);

    $second = app(CommercialAnalysisService::class)->reprocess($event);
    app(CommercialAnalysisService::class)->process($event->business_id, $second->id);

    expect($first->fresh()->active)->toBeFalse();
    expect($second->fresh()->active)->toBeTrue();
    $this->assertDatabaseCount('commercial_analyses', 2);
    $this->assertDatabaseCount('commercial_demand_signals', 4);
    Queue::assertPushed(InterpretLiveComment::class);
});

test('HTTP ingestion keeps its ACK and creates queued analysis before queue publication', function () {
    Queue::fake([InterpretLiveComment::class]);
    $receipt = LiveEventReceipt::factory()->make();
    $event = LiveEvent::findOrFail($receipt->live_event_id);
    $session = LiveSession::findOrFail($event->live_session_id);
    $envelope = $receipt->envelope;
    $envelope['eventId'] = (string) Str::uuid();
    $envelope['sourceMessageId'] = 'new-comment';
    $token = commercialToken($event);

    $this->withToken($token)->postJson('/api/v1/live/ingest/batches', ['batchId' => (string) Str::uuid(), 'contractVersion' => 1, 'liveSessionId' => $session->id, 'events' => [$envelope]])
        ->assertOk()->assertJsonPath('results.0.status', 'accepted');

    $this->assertDatabaseHas('commercial_analyses', ['status' => 'queued']);
    Queue::assertPushed(InterpretLiveComment::class);
});

test('analysis API protects tenant auth and signed incremental cursors', function () {
    $first = commercialEvent();
    completeCommercial($first);
    $sessionId = $first->live_session_id;
    $uri = '/api/v1/live/sessions/'.$sessionId.'/commercial/analyses';
    $this->getJson($uri)->assertUnauthorized();
    $token = commercialToken($first);
    $response = $this->withToken($token)->getJson($uri)->assertOk()->assertJsonPath('data.0.status', 'completed');
    $cursor = $response->json('nextCursor');
    $this->getJson($uri.'?cursor='.urlencode($cursor))->assertOk()->assertJsonCount(0, 'data');
    $this->getJson($uri.'?cursor=invalid')->assertUnprocessable()->assertJsonValidationErrors('cursor');
    $foreign = commercialEvent();
    app('auth')->forgetGuards();
    $this->withToken(commercialToken($foreign))->getJson($uri)->assertNotFound();
});

test('bot observations and moderated comments do not count as spontaneous demand', function () {
    $event = commercialEvent();
    config(['commercial.business_overrides.'.$event->business_id.'.bot_author_ids' => ['viewer-1']]);

    completeCommercial($event);

    $this->assertDatabaseCount('commercial_demand_signals', 0);
});

test('human corrections append audit revisions reproject demand and retry idempotently', function () {
    $event = commercialEvent('no quiero negro quiero azul');
    $analysis = completeCommercial($event);
    $payload = ['idempotencyKey' => (string) Str::uuid(), 'reason' => 'Revisión humana', 'intentCodes' => ['PRODUCT_REJECTION']];
    $uri = '/api/v1/live/sessions/'.$event->live_session_id.'/commercial/analyses/'.$analysis->id.'/feedback';
    $token = commercialToken($event);

    $response = $this->withToken($token)->patchJson($uri, $payload)->assertOk()->assertJsonPath('data.revision', 2);
    $this->patchJson($uri, $payload)->assertOk()->assertJsonPath('data.id', $response->json('data.id'));
    $this->patchJson($uri, [...$payload, 'reason' => 'different'])->assertConflict();

    $this->assertDatabaseCount('commercial_analysis_feedback', 1);
    $this->assertDatabaseCount('commercial_analyses', 2);
    expect($analysis->fresh()->active)->toBeFalse();
    $this->assertDatabaseMissing('commercial_demand_signals', ['signal_key' => 'intent:PURCHASE_REQUEST']);
    $this->assertDatabaseCount('commercial_evidence_requests', 0);
});

test('feedback rejects source spans beyond the original text and arbitrary products', function () {
    $event = commercialEvent('hola');
    $analysis = completeCommercial($event);
    $uri = '/api/v1/live/sessions/'.$event->live_session_id.'/commercial/analyses/'.$analysis->id.'/feedback';
    $payload = ['idempotencyKey' => (string) Str::uuid(), 'reason' => 'Revisión humana', 'entities' => [['type' => 'COLOR', 'sourceSpan' => [0, 100], 'normalizedValue' => 'rojo', 'polarity' => 'positive']]];

    $this->withToken(commercialToken($event))->patchJson($uri, $payload)->assertUnprocessable()->assertJsonValidationErrors('entities');
    $this->patchJson($uri, ['idempotencyKey' => (string) Str::uuid(), 'reason' => 'Revisión humana', 'productId' => 'foreign'])->assertNotFound();

    $this->assertDatabaseCount('commercial_analysis_feedback', 0);
});

test('older revision finishing late cannot replace a newer completed interpretation', function () {
    Queue::fake([InterpretLiveComment::class]);
    $event = commercialEvent();
    completeCommercial($event);
    $older = app(CommercialAnalysisService::class)->reprocess($event);
    $newer = app(CommercialAnalysisService::class)->reprocess($event);

    app(CommercialAnalysisService::class)->process($event->business_id, $newer->id);
    app(CommercialAnalysisService::class)->process($event->business_id, $older->id);

    expect($older->fresh()->active)->toBeFalse();
    expect($newer->fresh()->active)->toBeTrue();
    $this->assertDatabaseMissing('commercial_demand_signals', ['analysis_id' => $older->id]);
    Queue::assertPushed(InterpretLiveComment::class);
});

test('worker failure rolls back derived data and a retry can recover the same analysis', function () {
    Queue::fake([InterpretLiveComment::class]);
    $event = commercialEvent();
    $analysis = app(CommercialAnalysisService::class)->enqueue($event);
    DB::table('live_events')->where('id', $event->id)->update(['event_type' => 'live.social.action.v1']);

    expect(fn () => app(CommercialAnalysisService::class)->process($event->business_id, $analysis->id))->toThrow(LogicException::class, 'NOT_A_LIVE_COMMENT');

    expect($analysis->fresh()->status)->toBe('failed');
    expect($analysis->fresh()->interpretation)->toBeNull();
    $this->assertDatabaseCount('commercial_demand_signals', 0);
    $this->assertDatabaseCount('commercial_evidence_requests', 0);
    DB::table('live_events')->where('id', $event->id)->update(['event_type' => 'live.comment.received.v1']);
    app(CommercialAnalysisService::class)->process($event->business_id, $analysis->id);
    expect($analysis->fresh()->status)->toBe('completed');
    Queue::assertPushed(InterpretLiveComment::class);
});

test('missing analyses are recovered by the bounded reconciler and remain canonical', function () {
    Queue::fake([InterpretLiveComment::class]);
    $event = commercialEvent();

    $this->artisan('commercial:reconcile', ['--limit' => 1])->assertSuccessful();
    $this->artisan('commercial:reconcile', ['--limit' => 1])->assertSuccessful();

    $this->assertDatabaseCount('commercial_analyses', 1);
    Queue::assertPushed(InterpretLiveComment::class, fn (InterpretLiveComment $job): bool => $job->businessId === $event->business_id);
});

test('currency decimals are money rather than quantities and a denied payment remains unverified', function () {
    $interpreter = app(CommercialInterpreter::class);

    $money = $interpreter->interpret('precio S/12.50');
    $payment = $interpreter->interpret('no pagué');

    expect(array_column($money['entities'], 'type'))->not->toContain('QUANTITY');
    expect($money['entities'][0]['normalizedValue'])->toBe(['amount' => '12.50', 'currency' => 'PEN']);
    expect(array_column($payment['intents'], 'code'))->not->toContain('PAYMENT_CLAIM');
});

test('cache connection failure falls back to deterministic interpretation without orphan commands', function () {
    $event = commercialEvent();
    Cache::shouldReceive('get')->once()->andThrow(new RuntimeException('Cache transport unavailable'));

    $analysis = completeCommercial($event);

    expect($analysis->status)->toBe('completed');
    expect($analysis->interpretation['cacheStatus'])->toBe('cache_miss');
    $this->assertDatabaseCount('commercial_analyses', 1);
    $this->assertDatabaseCount('commercial_evidence_requests', 0);
});

test('queue publication failure leaves durable queued work that can be processed later', function () {
    $event = commercialEvent();
    $dispatcher = Mockery::mock(Dispatcher::class);
    $dispatcher->shouldReceive('dispatch')->once()->andThrow(new RuntimeException('Redis queue unavailable'));
    app()->instance(Dispatcher::class, $dispatcher);

    $analysis = app(CommercialAnalysisService::class)->enqueue($event);

    expect($analysis->fresh()->status)->toBe('queued');
    app(CommercialAnalysisService::class)->process($event->business_id, $analysis->id);
    expect($analysis->fresh()->status)->toBe('completed');
});

test('an explicit SKU mention without a question still resolves the catalog reference', function () {
    $event = commercialEvent('FS-120');
    Product::create(['team_id' => $event->business_id, 'name' => 'Casaca', 'code' => 'FS-120', 'active' => true]);

    $analysis = completeCommercial($event);

    expect($analysis->interpretation['productStatus'])->toBe('EXPLICIT_CONFIRMED');
    expect($analysis->interpretation['evidence']['decision'])->toBe('media_unavailable');
    expect($analysis->interpretation['evidence']['reasonCode'])->toBe('MEDIA_DISABLED');
});

test('the search index stores only search data and resolves current CRM public identifiers', function () {
    $event = commercialEvent('precio referencia exclusiva');
    $product = Product::create(['team_id' => $event->business_id, 'name' => 'Producto padre', 'active' => true]);
    $variation = ProductVariation::create([
        'team_id' => $event->business_id, 'product_id' => $product->id, 'name' => 'Referencia exclusiva', 'active' => true, 'published' => true,
    ]);
    $newPublicId = (string) Str::uuid();
    DB::table($variation->getTable())->where('id', $variation->id)->update(['external_id' => $newPublicId]);

    $analysis = completeCommercial($event);

    expect($analysis->interpretation['productReferences'][0]['variationId'])->toBe($newPublicId);
    expect($analysis->interpretation['productReferences'][0]['productId'])->toBe($product->getAttribute('external_id'));
    $entry = DB::table('commercial_product_search_entries')->where('variation_id', $variation->id)->first();
    expect(array_keys((array) $entry))->toBe(['id', 'business_id', 'product_id', 'variation_id', 'alias_search']);
});

test('equivalent catalog aliases create one search entry and reindexing preserves its revision', function () {
    $event = commercialEvent('precio casaca');
    $product = Product::create(['team_id' => $event->business_id, 'name' => 'Casaca', 'active' => true]);
    config(['commercial.business_overrides.'.$event->business_id.'.aliases.'.$product->getAttribute('external_id') => ['casaca', 'CASACA', '  casaca  ']]);
    $catalog = app(CommercialCatalogSearch::class);
    $catalog->reindex($event->business_id);
    $revision = $catalog->revision($event->business_id);

    $catalog->reindex($event->business_id);

    $this->assertDatabaseCount('commercial_product_search_entries', 1);
    expect($catalog->revision($event->business_id))->toBe($revision);
    expect(completeCommercial($event)->interpretation['productStatus'])->toBe('EXPLICIT_CONFIRMED');
});

test('catalog code changes invalidate cached interpretations without a duplicate code in the index', function () {
    Queue::fake([InterpretLiveComment::class]);
    $event = commercialEvent('FS-120 precio');
    $product = Product::create(['team_id' => $event->business_id, 'name' => 'Casaca', 'code' => 'FS-120', 'active' => true]);
    $first = completeCommercial($event);
    DB::table($product->getTable())->where('id', $product->id)->update(['code' => 'FS-121']);
    $revision = app(CommercialAnalysisService::class)->reprocess($event);

    app(CommercialAnalysisService::class)->process($event->business_id, $revision->id);

    expect($first->interpretation['productStatus'])->toBe('EXPLICIT_CONFIRMED');
    expect($revision->fresh()->interpretation['productStatus'])->toBe('UNRESOLVED');
    expect($revision->fresh()->interpretation['cacheStatus'])->toBe('cache_miss');
    Queue::assertPushed(InterpretLiveComment::class);
});

test('configured bot comments are excluded consistently from demand and evidence', function () {
    $event = commercialEvent('quiero esa');
    config(['commercial.evidence_enabled' => true, 'commercial.business_overrides.'.$event->business_id.'.bot_author_ids' => ['viewer-1']]);

    $analysis = completeCommercial($event);

    expect($analysis->interpretation['evidence']['reasonCode'])->toBe('NON_SPONTANEOUS_COMMENT');
    $this->assertDatabaseCount('commercial_demand_signals', 0);
    $this->assertDatabaseCount('commercial_evidence_requests', 0);
});
