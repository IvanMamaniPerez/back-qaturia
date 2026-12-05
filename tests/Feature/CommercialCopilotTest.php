<?php

use App\Models\LiveConnector;
use App\Models\LiveEvent;
use App\Models\LiveSession;
use App\Models\User;
use App\Services\ApiTokenSessionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use VentureDrake\LaravelCrm\Models\Product;

require_once __DIR__.'/../Support/commercial.php';

beforeEach(function () {
    config(['commercial.analysis_enabled' => true, 'commercial.evidence_enabled' => false]);
    $this->freezeTime();
});

function copilotComment(LiveConnector $connector, string $author, string $text = 'precio FS-120', int $age = 0): LiveEvent
{
    $event = LiveEvent::factory()->create([
        'business_id' => $connector->business_id, 'live_session_id' => $connector->live_session_id, 'live_connector_id' => $connector->id,
        'observed_at' => now('UTC')->subSeconds($age), 'received_at' => now('UTC'),
        'payload' => ['text' => $text, 'authorId' => $author, 'authorName' => 'Viewer'],
    ]);
    completeCommercial($event);

    return $event;
}

function copilotSession(): LiveConnector
{
    $connector = LiveConnector::factory()->create();
    LiveSession::whereKey($connector->live_session_id)->update(['status' => 'tracking']);
    Product::create(['team_id' => $connector->business_id, 'name' => 'Casaca negra', 'code' => 'FS-120', 'active' => true]);

    return $connector;
}

test('copilot returns recent distinct demand grouped by confirmed catalog reference, not sales', function () {
    $connector = copilotSession();
    $event = copilotComment($connector, 'viewer-a');
    copilotComment($connector, 'viewer-a');
    copilotComment($connector, 'viewer-b');
    copilotComment($connector, 'viewer-old', age: 181);
    $foreign = copilotSession();
    copilotComment($foreign, 'viewer-foreign');
    $uri = '/api/v1/live/sessions/'.$event->live_session_id.'/commercial/recommendations';

    $response = $this->withToken(commercialToken($event))->getJson($uri)->assertOk()
        ->assertJsonPath('status', 'ready')->assertJsonPath('semantics', 'comment_signals_not_sales')
        ->assertJsonCount(1, 'recommendations')
        ->assertJsonPath('recommendations.0.action', 'EXPLAIN_PRICE')
        ->assertJsonPath('recommendations.0.product.productName', 'Casaca negra')
        ->assertJsonPath('recommendations.0.authors', 2)
        ->assertJsonPath('recommendations.0.comments', 3);
    expect($response->json('recommendations.0'))->not->toHaveKey('events');

    $this->getJson('/api/v1/live/sessions/'.$foreign->live_session_id.'/commercial/recommendations')->assertNotFound();
    LiveSession::whereKey($connector->live_session_id)->update(['status' => 'ended_confirmed']);
    $this->getJson($uri)->assertOk()->assertJsonPath('status', 'inactive')->assertJsonCount(0, 'recommendations');
});

test('records idempotent decisions, rejects stale versions and shares state across reads', function () {
    $connector = copilotSession();
    $event = copilotComment($connector, 'viewer-a');
    copilotComment($connector, 'viewer-b');
    $uri = '/api/v1/live/sessions/'.$event->live_session_id.'/commercial/recommendations';
    $candidate = $this->withToken(commercialToken($event))->getJson($uri)->assertOk()->json('recommendations.0');
    $decisionUri = $uri.'/'.$candidate['key'].'/decisions';
    $request = ['decision' => 'snoozed', 'evidenceVersion' => $candidate['evidenceVersion'], 'idempotencyKey' => (string) Str::uuid()];

    $this->postJson($decisionUri, [...$request, 'evidenceVersion' => str_repeat('0', 64)])->assertConflict();
    $receipt = $this->postJson($decisionUri, $request)->assertOk()->json('data');
    $this->postJson($decisionUri, $request)->assertOk()->assertJsonPath('data.id', $receipt['id']);
    $this->postJson($decisionUri, [...$request, 'decision' => 'dismissed'])->assertConflict();
    $this->getJson($uri)->assertOk()->assertJsonCount(0, 'recommendations');
    $this->assertDatabaseCount('commercial_recommendation_decisions', 1);
    $this->travel(61)->seconds();
    $this->getJson($uri)->assertOk()->assertJsonCount(1, 'recommendations');
    $this->travel(181)->seconds();
    $this->getJson($uri)->assertOk()->assertJsonCount(0, 'recommendations');
});

test('does not present partial coverage as complete or repeat signals from one author', function () {
    $connector = copilotSession();
    $event = copilotComment($connector, 'viewer-a');
    copilotComment($connector, 'viewer-a');
    $uri = '/api/v1/live/sessions/'.$event->live_session_id.'/commercial/recommendations';
    $this->withToken(commercialToken($event))->getJson($uri)->assertOk()->assertJsonCount(0, 'recommendations');
    config(['commercial.copilot.maximum_observations' => 1]);
    $this->getJson($uri)->assertOk()->assertJsonPath('status', 'insufficient_coverage')->assertJsonCount(0, 'recommendations');
    expect(DB::table('commercial_recommendation_decisions')->count())->toBe(0);
});

test('moderation and permanent session deletion remove recommendation evidence and decisions', function () {
    $connector = copilotSession();
    $event = copilotComment($connector, 'viewer-a');
    $moderated = copilotComment($connector, 'viewer-b');
    $session = LiveSession::findOrFail($connector->live_session_id);
    $uri = '/api/v1/live/sessions/'.$session->id.'/commercial/recommendations';
    $this->withToken(commercialToken($event))->getJson($uri)->assertOk()->assertJsonCount(1, 'recommendations');
    DB::table('live_comment_states')->insertOrIgnore(['live_event_id' => $moderated->id]);
    DB::table('live_comment_states')->where('live_event_id', $moderated->id)->update(['deleted_at' => now('UTC')]);
    $this->getJson($uri)->assertOk()->assertJsonCount(0, 'recommendations');
    copilotComment($connector, 'viewer-c');
    $candidate = $this->getJson($uri)->assertOk()->json('recommendations.0');
    $this->postJson($uri.'/'.$candidate['key'].'/decisions', [
        'decision' => 'attended', 'evidenceVersion' => $candidate['evidenceVersion'], 'idempotencyKey' => (string) Str::uuid(),
    ])->assertOk();
    $this->assertDatabaseCount('commercial_recommendation_decisions', 1);
    $this->deleteJson('/api/v1/live/sessions/by-client/'.$session->client_session_id)->assertOk();
    $this->assertDatabaseCount('commercial_recommendation_decisions', 0);
});

test('copilot respects read only bearer abilities and denies unauthenticated decisions', function () {
    $connector = copilotSession();
    $event = copilotComment($connector, 'viewer-a');
    copilotComment($connector, 'viewer-b');
    $uri = '/api/v1/live/sessions/'.$event->live_session_id.'/commercial/recommendations';
    $this->getJson($uri)->assertUnauthorized();
    $user = User::findOrFail($connector->user_id);
    $token = app(ApiTokenSessionService::class)->issue($user, 'read only copilot')['access_token'];
    PersonalAccessToken::findToken($token)->update(['abilities' => ['live.read']]);
    $candidate = $this->withToken($token)->getJson($uri)->assertOk()->assertJsonPath('canDecide', false)->json('recommendations.0');
    $this->postJson($uri.'/'.$candidate['key'].'/decisions', [
        'decision' => 'attended', 'evidenceVersion' => $candidate['evidenceVersion'], 'idempotencyKey' => (string) Str::uuid(),
    ])->assertForbidden();
    $this->assertDatabaseCount('commercial_recommendation_decisions', 0);
});

test('copilot suppresses recommendations when analysis is disabled or the session is a replay', function () {
    $connector = copilotSession();
    $event = copilotComment($connector, 'viewer-a');
    copilotComment($connector, 'viewer-b');
    $uri = '/api/v1/live/sessions/'.$event->live_session_id.'/commercial/recommendations';
    $candidate = $this->withToken(commercialToken($event))->getJson($uri)->assertOk()->json('recommendations.0');
    config(['commercial.analysis_enabled' => false]);
    $this->getJson($uri)->assertOk()->assertJsonPath('status', 'disabled')->assertJsonCount(0, 'recommendations');
    $this->postJson($uri.'/'.$candidate['key'].'/decisions', [
        'decision' => 'attended', 'evidenceVersion' => $candidate['evidenceVersion'], 'idempotencyKey' => (string) Str::uuid(),
    ])->assertConflict();
    config(['commercial.analysis_enabled' => true]);
    LiveSession::whereKey($connector->live_session_id)->update(['source_client_session_id' => (string) Str::uuid()]);
    $this->getJson($uri)->assertOk()->assertJsonPath('status', 'inactive')->assertJsonCount(0, 'recommendations');
    $this->assertDatabaseCount('commercial_recommendation_decisions', 0);
});

test('decisions require the currently visible evidence revision and reject unexpected fields', function () {
    $connector = copilotSession();
    $event = copilotComment($connector, 'viewer-a');
    copilotComment($connector, 'viewer-b');
    $uri = '/api/v1/live/sessions/'.$event->live_session_id.'/commercial/recommendations';
    $candidate = $this->withToken(commercialToken($event))->getJson($uri)->assertOk()->json('recommendations.0');
    $request = ['decision' => 'attended', 'evidenceVersion' => $candidate['evidenceVersion'], 'idempotencyKey' => (string) Str::uuid()];
    $decisionUri = $uri.'/'.$candidate['key'].'/decisions';
    $this->postJson($decisionUri, [...$request, 'business_id' => $connector->business_id])->assertUnprocessable()->assertJsonValidationErrors('payload');
    copilotComment($connector, 'viewer-c');
    $this->postJson($decisionUri, $request)->assertConflict();
    $this->assertDatabaseCount('commercial_recommendation_decisions', 0);
});
