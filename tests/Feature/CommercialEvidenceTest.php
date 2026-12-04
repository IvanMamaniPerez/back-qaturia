<?php

use App\Models\LiveConnector;
use App\Models\User;
use App\Services\CommercialAnalysisService;
use App\Services\CommercialEvidencePolicy;
use App\Services\CommercialEvidenceService;
use Illuminate\Support\Str;

require_once __DIR__.'/../Support/commercial.php';

beforeEach(function () {
    config(['commercial.analysis_enabled' => true, 'commercial.evidence_enabled' => true]);
});

test('legacy local evidence polling ACK result and retry remain compatible', function () {
    $this->freezeTime();
    [$event, $command, $identity, $uri] = commercialCapture();
    $command->update(['capture_plan' => null]);
    $token = commercialToken($event);
    $this->withToken($token)->getJson($uri.'?'.http_build_query($identity))->assertOk()
        ->assertJsonPath('data.0.requestId', $command->id)->assertJsonPath('data.0.storagePolicy', 'local_only');
    $this->postJson($uri.'/'.$command->id.'/ack', $identity)->assertOk()->assertJsonPath('data.status', 'acknowledged');
    $this->postJson($uri.'/'.$command->id.'/ack', $identity)->assertOk();
    $result = [...$identity, 'status' => 'captured_local', 'evidenceId' => (string) Str::uuid(), 'sha256' => str_repeat('a', 64), 'width' => 640, 'height' => 360, 'offsetMs' => -500, 'timingQuality' => 'estimated', 'localHandle' => (string) Str::uuid()];
    $this->postJson($uri.'/'.$command->id.'/result', $result)->assertOk()->assertJsonPath('data.status', 'captured_local');
    $this->postJson($uri.'/'.$command->id.'/result', $result)->assertOk();
    $this->postJson($uri.'/'.$command->id.'/result', [...$result, 'sha256' => str_repeat('b', 64)])->assertConflict();

    $this->assertDatabaseCount('commercial_evidence_requests', 1);
    $this->assertDatabaseHas('commercial_analyses', ['live_event_id' => $event->id, 'status' => 'completed']);
    $this->assertDatabaseHas('commercial_device_capabilities', ['live_connector_id' => $event->live_connector_id, 'remaining_captures' => 1]);
});

test('evidence expires while analysis and demand remain completed', function () {
    $this->freezeTime();
    [$event, $command, $identity, $uri] = commercialCapture();
    $this->travel(121)->seconds();

    $this->withToken(commercialToken($event))->postJson($uri.'/'.$command->id.'/ack', $identity)->assertOk()->assertJsonPath('data.status', 'expired');

    expect($command->fresh()->status)->toBe('expired');
    $this->assertDatabaseHas('commercial_analyses', ['live_event_id' => $event->id, 'status' => 'completed']);
    $this->assertDatabaseHas('commercial_demand_signals', ['live_event_id' => $event->id, 'signal_key' => 'intent:PURCHASE_REQUEST']);
});

test('rejects wrong generation foreign instance bytes URLs paths and malformed result metadata', function () {
    $this->freezeTime();
    [$event, $command, $identity, $uri] = commercialCapture();
    $this->withToken(commercialToken($event))->postJson($uri.'/'.$command->id.'/ack', [...$identity, 'streamGeneration' => (string) Str::uuid()])->assertConflict();
    $this->postJson($uri.'/'.$command->id.'/ack', [...$identity, 'connectorInstanceId' => (string) Str::uuid()])->assertNotFound();
    $this->postJson($uri.'/'.$command->id.'/result', [...$identity, 'status' => 'captured_local', 'url' => 'http://127.0.0.1/private', 'image' => 'base64', 'localHandle' => '/tmp/frame.jpg'])
        ->assertUnprocessable()->assertJsonValidationErrors(['payload', 'localHandle', 'sha256', 'width', 'height', 'evidenceId', 'timingQuality']);

    expect($command->fresh()->status)->toBe('pending');
    expect($command->fresh()->result)->toBeNull();
});

test('requires ACK before accepting capture result', function () {
    $this->freezeTime();
    [$event, $command, $identity, $uri] = commercialCapture();

    $this->withToken(commercialToken($event))->postJson($uri.'/'.$command->id.'/result', [...$identity, 'status' => 'unavailable', 'reasonCode' => 'NO_MEDIA_SOURCE'])->assertConflict();

    expect($command->fresh()->result)->toBeNull();
});

test('capability rollover cancels stale requests and rejects old epoch results', function () {
    $this->freezeTime();
    [$event, $command, $identity, $uri] = commercialCapture();
    $newIdentity = [...$identity, 'connectionEpoch' => (string) Str::uuid(), 'streamGeneration' => (string) Str::uuid()];
    $payload = [...$newIdentity, 'mediaAvailable' => true, 'consent' => true, 'captureEnabled' => true, 'horizonMs' => 10000, 'remainingCaptures' => 5];

    $this->withToken(commercialToken($event))->putJson('/api/v1/live/sessions/'.$event->live_session_id.'/commercial/capabilities', $payload)->assertOk();
    $this->postJson($uri.'/'.$command->id.'/ack', $identity)->assertConflict();

    expect($command->fresh()->status)->toBe('canceled');
});

test('revoked connectors and tokens cannot poll or claim commands', function () {
    $this->freezeTime();
    [$event, $command, $identity, $uri] = commercialCapture();
    LiveConnector::whereKey($event->live_connector_id)->update(['revoked_at' => now()]);
    $token = commercialToken($event);

    $this->withToken($token)->getJson($uri.'?'.http_build_query($identity))->assertNotFound();
    $this->postJson($uri.'/'.$command->id.'/ack', $identity)->assertNotFound();
    User::findOrFail(LiveConnector::findOrFail($event->live_connector_id)->user_id)->tokens()->delete();
    app('auth')->forgetGuards();
    $this->withToken($token)->getJson($uri.'?'.http_build_query($identity))->assertUnauthorized();
});

test('reprocessing completed analysis never creates another capture', function () {
    $this->freezeTime();
    [$event] = commercialCapture();

    $revision = app(CommercialAnalysisService::class)->reprocess($event);
    app(CommercialAnalysisService::class)->process($event->business_id, $revision->id);

    expect($revision->fresh()->interpretation['evidence']['reasonCode'])->toBe('REPROCESS_NO_CAPTURE');
    $this->assertDatabaseCount('commercial_evidence_requests', 1);
});

test('fresh absent disabled and exhausted media degrade without losing analysis', function (string $condition, string $status) {
    $this->freezeTime();
    $event = commercialEvent('precio esa');
    if ($condition !== 'absent') {
        $connector = LiveConnector::findOrFail($event->live_connector_id);
        app(CommercialEvidenceService::class)->capability($connector, [
            'connectionEpoch' => (string) Str::uuid(), 'streamGeneration' => (string) Str::uuid(),
            'mediaAvailable' => true, 'consent' => $condition !== 'disabled', 'captureEnabled' => true,
            'horizonMs' => 30000, 'remainingCaptures' => $condition === 'exhausted' ? 0 : 2,
        ]);
    }

    $analysis = completeCommercial($event);

    expect($analysis->status)->toBe('completed');
    expect($analysis->interpretation['evidence']['status'])->toBe($status);
    $this->assertDatabaseCount('commercial_evidence_requests', 0);
})->with([['absent', 'unavailable'], ['disabled', 'disabled'], ['exhausted', 'unavailable']]);

test('different businesses and members cannot act on another users connector', function () {
    $this->freezeTime();
    [$event, $command, $identity, $uri] = commercialCapture();
    $foreign = commercialEvent();

    $this->withToken(commercialToken($foreign))->postJson($uri.'/'.$command->id.'/ack', $identity)->assertNotFound();

    expect($command->fresh()->status)->toBe('pending');
});

test('commercial writes consistently reject unexpected ownership fields', function (string $operation) {
    $this->freezeTime();
    [$event, $command, $identity, $uri] = commercialCapture();
    $base = '/api/v1/live/sessions/'.$event->live_session_id.'/commercial';
    [$method, $url, $payload] = match ($operation) {
        'ack' => ['POST', $uri.'/'.$command->id.'/ack', $identity],
        'result' => ['POST', $uri.'/'.$command->id.'/result', [...$identity, 'status' => 'unavailable']],
        'capability' => ['PUT', $base.'/capabilities', [...$identity, 'mediaAvailable' => true, 'consent' => true, 'captureEnabled' => true, 'horizonMs' => 10000, 'remainingCaptures' => 2]],
        'feedback' => ['PATCH', $base.'/analyses/'.$command->analysis_id.'/feedback', ['idempotencyKey' => (string) Str::uuid(), 'reason' => 'Revisión humana', 'intentCodes' => ['PRICE_INQUIRY']]],
    };

    $this->withToken(commercialToken($event))->json($method, $url, [...$payload, 'businessId' => (string) Str::uuid()])
        ->assertUnprocessable()->assertJsonValidationErrors('payload');

    expect($command->fresh()->status)->toBe('pending');
})->with(['ack', 'result', 'capability', 'feedback']);

test('keeps visual context for product inquiries even with an identified product', function (string $status) {
    $interpretation = [
        'intents' => [['code' => 'VARIANT_INQUIRY']], 'productStatus' => $status,
        'entities' => [], 'productReferences' => [],
    ];
    $capability = ['media_available' => true, 'consent' => true, 'capture_enabled' => true, 'remaining_captures' => 3];

    $result = app(CommercialEvidencePolicy::class)->decide($interpretation, $capability);

    expect($result['decision'])->toBe('evidence_requested');
})->with(['UNRESOLVED', 'SUGGESTED', 'EXPLICIT_CONFIRMED', 'CONTEXT_CONFIRMED', 'CONFLICTING_EVIDENCE']);

test('retains visual product context from attributes without requesting images for social comments', function (array $entities, string $intent, string $decision) {
    $interpretation = ['intents' => [['code' => $intent]], 'productStatus' => 'UNRESOLVED', 'entities' => $entities, 'productReferences' => []];
    $capability = ['media_available' => true, 'consent' => true, 'capture_enabled' => true, 'remaining_captures' => 3];

    $result = app(CommercialEvidencePolicy::class)->decide($interpretation, $capability);

    expect($result['decision'])->toBe($decision);
})->with([
    'color' => [[['type' => 'COLOR', 'polarity' => 'positive']], 'UNKNOWN', 'evidence_requested'],
    'size' => [[['type' => 'SIZE', 'polarity' => 'positive']], 'UNKNOWN', 'evidence_requested'],
    'social' => [[], 'GREETING', 'evidence_not_needed'],
    'spam' => [[['type' => 'COLOR', 'polarity' => 'positive']], 'SPAM', 'evidence_not_needed'],
    'rejected color remains product context' => [[['type' => 'COLOR', 'polarity' => 'negative']], 'UNKNOWN', 'evidence_requested'],
]);
