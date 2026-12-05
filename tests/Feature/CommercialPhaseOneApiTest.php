<?php

use App\Models\LiveConnector;
use App\Models\LiveEvent;
use App\Models\LiveSession;
use App\Services\CommercialAnalysisService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;
use VentureDrake\LaravelCrm\Models\Product;

require_once __DIR__.'/../Support/commercial.php';

function phaseOneJevResponse(Request $request, string $group, string $code): array
{
    $answers = [];
    foreach ($request['questions'] as $name => $question) {
        $criteria = $question['criteria'];
        $choice = $name === 'intent' || $name === $group ? $code : 'NONE';
        $probabilities = array_fill_keys(array_keys($criteria), 0.05 / (count($criteria) - 1));
        $probabilities[$choice] = 0.95;
        $answers[$name] = ['type' => 'choice', 'choice' => $choice, 'probabilities' => $probabilities];
    }

    return ['answers' => $answers];
}

beforeEach(function () {
    config(['commercial.analysis_enabled' => true, 'commercial.evidence_enabled' => false, 'commercial.decision_provider' => 'jev', 'commercial.analyzer_version' => 'jev-v3']);
    $this->freezeTime();
    Http::preventStrayRequests();
});

test('Jev recognizes explicit obstacles without treating neutral questions as objections', function (string $text, string $group, string $code, string $action, array $objections) {
    Http::fake(fn (Request $request) => Http::response(phaseOneJevResponse($request, $group, $code)));
    $result = app(CommercialAnalysisService::class)->evaluate($text);
    expect($result['action'])->toBe($action)
        ->and($result['objectionCodes'])->toBe($objections);
})->with([
    ['precio?', 'price_payment', 'PRICE_INQUIRY', 'EXPLAIN_PRICE', []],
    ['muy caro para mi presupuesto', 'objection', 'PRICE_OBJECTION', 'RECOVER_PURCHASE_INTEREST', ['PRICE_OBJECTION']],
    ['el envío me sale muy caro', 'objection', 'SHIPPING_OBJECTION', 'RECOVER_PURCHASE_INTEREST', ['SHIPPING_OBJECTION']],
    ['no tengo yape ni tarjeta', 'objection', 'PAYMENT_OBJECTION', 'RECOVER_PURCHASE_INTEREST', ['PAYMENT_OBJECTION']],
    ['me preocupa que no sea seguro comprar', 'objection', 'TRUST_OBJECTION', 'RECOVER_PURCHASE_INTEREST', ['TRUST_OBJECTION']],
    ['sin talla M no puedo comprar', 'objection', 'AVAILABILITY_OBJECTION', 'OFFER_ALTERNATIVES', ['AVAILABILITY_OBJECTION']],
    ['dudo que esa tela me quede bien', 'objection', 'PRODUCT_OBJECTION', 'RECOVER_PURCHASE_INTEREST', ['PRODUCT_OBJECTION']],
]);

test('API shows immediate actionable close and evidence of progression without claiming sales', function () {
    $connector = LiveConnector::factory()->create();
    LiveSession::whereKey($connector->live_session_id)->update(['status' => 'tracking']);
    Product::create(['team_id' => $connector->business_id, 'name' => 'Casaca negra', 'code' => 'FS-120', 'active' => true]);
    Http::fake(function (Request $request) {
        $text = $request['state']['target_comment'];
        [$group, $code] = match ($text) {
            'precio FS-120' => ['price_payment', 'PRICE_INQUIRY'],
            'quiero FS-120' => ['purchase', 'PURCHASE_REQUEST'],
            default => ['objection', 'PRICE_OBJECTION'],
        };

        return Http::response(phaseOneJevResponse($request, $group, $code));
    });
    $create = function (string $text, int $age) use ($connector): LiveEvent {
        $event = LiveEvent::factory()->create([
            'business_id' => $connector->business_id, 'live_session_id' => $connector->live_session_id, 'live_connector_id' => $connector->id,
            'observed_at' => now('UTC')->subSeconds($age), 'received_at' => now('UTC')->subSeconds($age),
            'payload' => ['text' => $text, 'authorId' => 'same-buyer', 'authorName' => 'Private Viewer'],
        ]);
        completeCommercial($event);

        return $event;
    };
    $create('precio FS-120', 20);
    $event = $create('quiero FS-120', 10);
    $uri = '/api/v1/live/sessions/'.$event->live_session_id.'/commercial/recommendations';
    $response = $this->withToken(commercialToken($event))->getJson($uri)->assertOk()
        ->assertJsonPath('recommendations.0.action', 'CLOSE_SALES')
        ->assertJsonPath('recommendations.0.category', 'CLOSE_SALES')
        ->assertJsonPath('recommendations.0.advancedAuthors', 1)
        ->assertJsonPath('recommendations.0.stageTransitions.0.from', 'EXPLORING')
        ->assertJsonPath('recommendations.0.stageTransitions.0.to', 'READY_TO_BUY')
        ->assertJsonPath('recommendations.0.authors', 1)
        ->assertJsonPath('demand.0.purchaseIntentAuthors', 1)
        ->assertJsonPath('semantics', 'comment_signals_not_sales');
    expect($response->getContent())->not->toContain('same-buyer', 'Private Viewer');
    $process = new Process(['python3', '-c', <<<'PYTHON'
import json, sys
from jsonschema import Draft202012Validator, FormatChecker, RefResolver
spec = json.load(open('contracts/openapi.json'))
schema = spec['paths']['/api/v1/live/sessions/{session}/commercial/recommendations']['get']['responses']['200']['content']['application/json']['schema']
Draft202012Validator(schema, resolver=RefResolver.from_schema(spec), format_checker=FormatChecker()).validate(json.load(sys.stdin))
PYTHON
    ], base_path(), null, $response->getContent());
    $process->run();
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
    $create('muy caro FS-120', 5);
    $this->getJson($uri)->assertOk()
        ->assertJsonPath('recommendations.0.action', 'RECOVER_PURCHASE_INTEREST')
        ->assertJsonPath('recommendations.0.objectionCodes.0', 'PRICE_OBJECTION')
        ->assertJsonCount(1, 'recommendations');
});
