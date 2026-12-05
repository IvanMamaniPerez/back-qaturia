<?php

use App\Models\LiveConnector;
use App\Models\LiveEvent;
use App\Models\LiveSession;
use App\Services\CommercialAnalysisService;
use App\Services\CommercialEvaluationRunner;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use VentureDrake\LaravelCrm\Models\Product;

require_once __DIR__.'/../Support/commercial.php';

beforeEach(function () {
    config([
        'commercial.analysis_enabled' => true,
        'commercial.evidence_enabled' => false,
        'commercial.decision_provider' => 'jev',
        'commercial.analyzer_version' => 'jev-v2',
    ]);
    Http::preventStrayRequests();
    $this->freezeTime();
});

function jevResponse(Request $request, float $gate, array $selected = []): array
{
    $answers = [];
    foreach ($request['questions'] as $name => $question) {
        $choice = $name === 'intent' ? ($gate < 0.5 ? 'UNKNOWN' : ($selected['intent'] ?? array_values($selected)[0] ?? 'UNKNOWN')) : ($selected[$name] ?? 'NONE');
        $criteria = $question['criteria'];
        $probabilities = array_fill_keys(array_keys($criteria), 0.1 / (count($criteria) - 1));
        $probabilities[$choice] = 0.9;
        $answers[$name] = ['type' => 'choice', 'choice' => $choice, 'probabilities' => $probabilities];
    }

    return ['answers' => $answers];
}

function jevEvent(LiveConnector $connector, string $author, string $text, int $age, ?int $receivedAge = null): LiveEvent
{
    return LiveEvent::factory()->create([
        'business_id' => $connector->business_id, 'live_session_id' => $connector->live_session_id, 'live_connector_id' => $connector->id,
        'observed_at' => now('UTC')->subSeconds($age), 'received_at' => now('UTC')->subSeconds($receivedAge ?? $age),
        'payload' => ['text' => $text, 'authorId' => $author, 'authorName' => 'Private Viewer'],
    ]);
}

test('semantic abstention prevents keyword matches creating intents, product references or demand', function (string $text) {
    Http::fake(fn (Request $request) => Http::response(jevResponse($request, 0.1, ['purchase' => 'PURCHASE_REQUEST', 'price_payment' => 'PRICE_INQUIRY'])));
    $analysis = completeCommercial(commercialEvent($text));
    expect(array_column($analysis->interpretation['intents'], 'code'))->toBe(['UNKNOWN'])
        ->and($analysis->interpretation['entities'])->toBe([])
        ->and($analysis->interpretation['productReferences'])->toBe([])
        ->and($analysis->interpretation['reasonCodes'])->toContain('JEV_ABSTAINED')
        ->and($analysis->analyzer_version)->toBe('jev-v2');
    $this->assertDatabaseCount('commercial_demand_signals', 0);
    Http::assertSentCount(1);
})->with(['con cuanto', 'quiero que me saludes', 'ya compré ayer', 'no quiero comprar']);

test('context is bounded, causal, separated by author and scoped to the same live', function () {
    $connector = LiveConnector::factory()->create();
    jevEvent($connector, 'same', 'tienes casacas?', 30);
    jevEvent($connector, 'other', 'precio de las casacas', 20);
    jevEvent($connector, 'same', 'too old', 120);
    jevEvent($connector, 'other', 'future by arrival', 15, 0);
    jevEvent($connector, 'other', 'future by observation', 1);
    jevEvent(LiveConnector::factory()->create(), 'same', 'foreign secret', 20);
    $event = jevEvent($connector, 'same', 'con cuanto', 10);
    Http::fake(function (Request $request) {
        expect($request['state']['target_comment'])->toBe('con cuanto')
            ->and(array_column($request['state']['same_author_previous_comments'], 'text'))->toBe(['tienes casacas?'])
            ->and(array_column($request['state']['other_viewers_previous_comments'], 'text'))->toBe(['precio de las casacas'])
            ->and(json_encode($request['state']))->not->toContain('Private Viewer', 'authorId');

        return Http::response(jevResponse($request, 0.9, ['price_payment' => 'PRICE_INQUIRY']));
    });
    $analysis = completeCommercial($event);
    expect(array_column($analysis->interpretation['intents'], 'code'))->toBe(['PRICE_INQUIRY']);
    $this->assertDatabaseHas('commercial_demand_signals', ['live_event_id' => $event->id, 'signal_key' => 'intent:PRICE_INQUIRY']);
});

test('uncertain choices and invalid responses never fall back to regex', function () {
    Http::fake(function (Request $request) {
        if ($request['state']['target_comment'] !== 'precio') {
            return Http::response(['answers' => []]);
        }
        $response = jevResponse($request, 0.95, ['price_payment' => 'PRICE_INQUIRY']);
        $response['answers']['price_payment']['probabilities'] = ['PRICE_INQUIRY' => 0.48, 'PROMOTION_INQUIRY' => 0.01, 'PAYMENT_METHOD_INQUIRY' => 0.01, 'SHIPPING_INQUIRY' => 0.05, 'NONE' => 0.45];

        return Http::response($response);
    });
    $result = app(CommercialAnalysisService::class)->evaluate('precio');
    expect(array_column($result['intents'], 'code'))->toBe(['UNKNOWN']);
    $event = commercialEvent('quiero dos casacas');
    $service = app(CommercialAnalysisService::class);
    $analysis = $service->enqueue($event);
    expect(fn () => $service->process($event->business_id, $analysis->id))->toThrow(RuntimeException::class, 'JEV_INVALID_RESPONSE');
    expect($analysis->fresh()->status)->toBe('failed');
    $this->assertDatabaseCount('commercial_demand_signals', 0);
});

test('accepted semantic intent feeds existing copilot while historical rules are excluded', function () {
    $connector = LiveConnector::factory()->create();
    LiveSession::whereKey($connector->live_session_id)->update(['status' => 'tracking']);
    Product::create(['team_id' => $connector->business_id, 'name' => 'Casaca negra', 'code' => 'FS-120', 'active' => true]);
    config(['commercial.decision_provider' => 'rules', 'commercial.analyzer_version' => 'rules-v2.4']);
    completeCommercial(jevEvent($connector, 'old-a', 'precio FS-120', 20));
    completeCommercial(jevEvent($connector, 'old-b', 'precio FS-120', 19));
    config(['commercial.decision_provider' => 'jev', 'commercial.analyzer_version' => 'jev-v2']);
    Http::fake(fn (Request $request) => Http::response(jevResponse($request, 0.92, ['price_payment' => 'PRICE_INQUIRY'])));
    $event = jevEvent($connector, 'new-a', 'precio FS-120', 9);
    completeCommercial($event);
    $uri = '/api/v1/live/sessions/'.$event->live_session_id.'/commercial/recommendations';
    $this->withToken(commercialToken($event))->getJson($uri)->assertOk()->assertJsonCount(0, 'recommendations');
    completeCommercial(jevEvent($connector, 'new-b', 'precio FS-120', 8));
    $this->getJson($uri)->assertOk()->assertJsonCount(1, 'recommendations')
        ->assertJsonPath('recommendations.0.action', 'EXPLAIN_PRICE')
        ->assertJsonPath('recommendations.0.authors', 2);
    expect(DB::table('commercial_demand_signals')->count())->toBeGreaterThan(2);
});

test('truncated inference fails rather than promoting a regex match', function () {
    Http::fake(function (Request $request) {
        $response = jevResponse($request, 0.9, ['price_payment' => 'PRICE_INQUIRY']);
        $response['usage'] = ['truncated' => true];

        return Http::response($response);
    });
    expect(fn () => app(CommercialAnalysisService::class)->evaluate('precio casaca'))->toThrow(RuntimeException::class, 'JEV_TRUNCATED_INPUT');
});

test('semantic requests keep the complete target and reject inconsistent typed choices', function () {
    $text = str_repeat('a', 1100).' precio casaca';
    Http::fake(function (Request $request) use ($text) {
        expect($request['state']['target_comment'])->toBe($text);
        $response = jevResponse($request, 0.9, ['price_payment' => 'PRICE_INQUIRY']);
        $response['answers']['intent']['choice'] = 'PURCHASE_REQUEST';

        return Http::response($response);
    });
    expect(fn () => app(CommercialAnalysisService::class)->evaluate($text))->toThrow(RuntimeException::class, 'JEV_INVALID_CHOICE');
});

test('context cannot inject regex size decisions into semantic abstention', function () {
    Http::fake(fn (Request $request) => Http::response(jevResponse($request, 0.1)));
    $result = app(CommercialAnalysisService::class)->evaluate('38', context: ['numericSize' => ['sourceText' => '38', 'span' => [0, 2], 'value' => '38', 'reasonCode' => 'REVIEWED_SESSION_SIZE']]);
    expect(array_column($result['intents'], 'code'))->toBe(['UNKNOWN'])
        ->and($result['entities'])->toBe([]);
});

test('accepted unresolved products are not counted as model abstention', function () {
    Http::fake(fn (Request $request) => Http::response(jevResponse($request, 0.9, ['price_payment' => 'PRICE_INQUIRY'])));
    $report = app(CommercialEvaluationRunner::class)->run([
        'datasetVersion' => 'semantic-test', 'reviewStatus' => 'synthetic',
        'items' => [['id' => 'price', 'text' => 'precio casaca', 'intents' => ['PRICE_INQUIRY'], 'productStatus' => 'UNRESOLVED', 'evidenceDecision' => 'not_requested']],
    ]);
    expect($report['abstentionRate'])->toEqual(0);
});
