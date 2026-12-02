<?php

use App\Jobs\InterpretLiveComment;
use App\Models\CommercialAnalysis;
use App\Models\CommercialEvidenceFrame;
use App\Models\CommercialEvidenceImage;
use App\Models\CommercialEvidenceRequest;
use App\Models\LiveConnector;
use App\Models\LiveSession;
use App\Models\User;
use App\Services\ApiTokenSessionService;
use App\Services\CommercialAnalysisService;
use App\Services\CommercialFeedbackService;
use Database\Seeders\LivePermissionsSeeder;
use Illuminate\Cache\FileStore;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

require_once __DIR__.'/../Support/commercial.php';

beforeEach(function () {
    config(['commercial.analysis_enabled' => true, 'commercial.evidence_enabled' => true]);
});

function sessionDeletionUrl(string $clientId): string
{
    return '/api/v1/live/sessions/by-client/'.$clientId;
}

function deletionImage(CommercialEvidenceRequest $request, string $position = 'middle'): CommercialEvidenceImage
{
    $image = CommercialEvidenceImage::factory()->create(['business_id' => $request->business_id]);
    Storage::disk('commercial_evidence')->put($image->path, 'private-image-fixture');
    CommercialEvidenceFrame::factory()->create(['evidence_request_id' => $request->id, 'image_id' => $image->id, 'position' => $position, 'source_sha256' => $image->sha256]);

    return $image;
}

test('permanent deletion removes the complete graph and private files while preserving other sessions and shared resources', function () {
    Storage::fake('commercial_evidence');
    [$event, $request] = commercialCapture();
    $session = LiveSession::findOrFail($event->live_session_id);
    $user = User::findOrFail($session->created_by);
    $connector = LiveConnector::findOrFail($event->live_connector_id);
    $private = deletionImage($request, 'start');
    $shared = deletionImage($request);
    DB::table('live_comment_states')->insertOrIgnore(['live_event_id' => $event->id]);
    DB::table('live_coverage_intervals')->insert(['id' => (string) Str::uuid(), 'live_session_id' => $session->id, 'live_connector_id' => $connector->id, 'connection_epoch' => (string) Str::uuid(), 'started_at' => now('UTC'), 'last_observed_at' => now('UTC')]);
    $revision = app(CommercialFeedbackService::class)->correct($user, $session, $request->analysis_id, ['idempotencyKey' => (string) Str::uuid(), 'reason' => 'First review', 'intentCodes' => ['PURCHASE_REQUEST']]);
    app(CommercialFeedbackService::class)->correct($user, $session, $revision->id, ['idempotencyKey' => (string) Str::uuid(), 'reason' => 'Second review', 'intentCodes' => ['PRICE_INQUIRY']]);
    $key = CommercialAnalysis::findOrFail($request->analysis_id)->cache_key;
    Cache::put($key, ['normalizedText' => 'quiero esa'], 300);
    Cache::put('unrelated-entry', 'keep', 300);
    $second = LiveSession::factory()->create(['business_id' => $user->team_id, 'created_by' => $user->id, 'source_room_id' => $session->source_room_id]);
    $otherConnector = LiveConnector::factory()->create(['business_id' => $user->team_id, 'live_session_id' => $second->id, 'user_id' => $user->id, 'device_id' => $connector->device_id]);
    $otherEvent = commercialEvent('hola', $otherConnector);
    $otherAnalysis = completeCommercial($otherEvent);
    $otherRequest = $request->replicate()->forceFill(['analysis_id' => $otherAnalysis->id, 'live_event_id' => $otherEvent->id, 'live_session_id' => $second->id, 'live_connector_id' => $otherConnector->id]);
    $otherRequest->save();
    CommercialEvidenceFrame::factory()->create(['evidence_request_id' => $otherRequest->id, 'image_id' => $shared->id, 'source_sha256' => $shared->sha256]);
    $foreign = commercialEvent();
    $catalogId = DB::table('commercial_product_search_entries')->insertGetId(['business_id' => $user->team_id, 'product_id' => (string) Str::uuid(), 'alias_search' => 'keep catalog']);
    $token = commercialToken($event);

    $this->withToken($token)->deleteJson(sessionDeletionUrl($session->client_session_id))->assertOk()->assertExactJson(['clientSessionId' => $session->client_session_id, 'outcome' => 'deleted', 'deletedSessionCount' => 1, 'deletedImageCount' => 1]);

    foreach (['live_sessions' => ['id' => $session->id], 'live_events' => ['id' => $event->id], 'live_connectors' => ['id' => $connector->id], 'commercial_analyses' => ['live_session_id' => $session->id], 'commercial_demand_signals' => ['live_session_id' => $session->id], 'commercial_evidence_requests' => ['id' => $request->id], 'commercial_evidence_frames' => ['evidence_request_id' => $request->id], 'commercial_device_capabilities' => ['live_connector_id' => $connector->id], 'live_event_receipts' => ['live_event_id' => $event->id], 'live_comment_states' => ['live_event_id' => $event->id], 'live_coverage_intervals' => ['live_session_id' => $session->id], 'commercial_evidence_images' => ['id' => $private->id]] as $table => $attributes) {
        $this->assertDatabaseMissing($table, $attributes);
    }
    $this->assertDatabaseCount('commercial_analysis_feedback', 0);
    $this->assertDatabaseHas('live_sessions', ['id' => $second->id]);
    $this->assertDatabaseHas('live_events', ['id' => $foreign->id]);
    $this->assertDatabaseHas('devices', ['id' => $connector->device_id]);
    $this->assertDatabaseHas('users', ['id' => $user->id]);
    $this->assertDatabaseHas('businesses', ['id' => $user->team_id]);
    $this->assertDatabaseHas('commercial_product_search_entries', ['id' => $catalogId]);
    Storage::disk('commercial_evidence')->assertMissing($private->path);
    Storage::disk('commercial_evidence')->assertExists($shared->path);
    expect(Cache::has($key))->toBeFalse();
    expect(Cache::get('unrelated-entry'))->toBe('keep');
    $this->deleteJson(sessionDeletionUrl($session->client_session_id))->assertOk()->assertJsonPath('outcome', 'already_deleted');
    expect(DB::table('live_session_retirements')->first()->completed_at)->not->toBeNull();
    expect(array_keys((array) DB::table('live_session_retirements')->first()))->toBe(['business_id', 'client_session_id', 'created_by', 'retired_at', 'completed_at']);
    $this->postJson('/api/v1/live/sessions', ['clientSessionId' => $session->client_session_id, 'platform' => 'tiktok', 'sourceRoomId' => $session->source_room_id])->assertGone();
    (new InterpretLiveComment($session->business_id, $request->analysis_id))->handle(app(CommercialAnalysisService::class));
    expect(app(CommercialAnalysisService::class)->enqueue($event))->toBeNull();
    $this->assertDatabaseMissing('commercial_analyses', ['live_event_id' => $event->id]);
});

test('deletes linked replay descendants when the source was never synchronized and rejects every late identity', function () {
    $event = commercialEvent();
    $user = User::findOrFail(LiveSession::findOrFail($event->live_session_id)->created_by);
    $source = (string) Str::uuid();
    $first = (string) Str::uuid();
    $second = (string) Str::uuid();
    $this->withToken(commercialToken($event));
    foreach ([[$first, $source], [$second, $first]] as [$client, $parent]) {
        $this->postJson('/api/v1/live/sessions', ['clientSessionId' => $client, 'sourceClientSessionId' => $parent, 'sourceRoomId' => 'test-replay-fixture', 'platform' => 'tiktok'])->assertCreated()->assertJsonPath('data.sourceClientSessionId', $parent);
    }
    $this->deleteJson(sessionDeletionUrl($source))->assertOk()->assertJsonPath('deletedSessionCount', 2);
    foreach ([$source, $first, $second] as $client) {
        $this->postJson('/api/v1/live/sessions', ['clientSessionId' => $client, 'sourceRoomId' => 'test-replay-fixture', 'platform' => 'tiktok'])->assertGone();
        $this->postJson('/api/v1/live/sessions', ['clientSessionId' => (string) Str::uuid(), 'sourceClientSessionId' => $client, 'sourceRoomId' => 'test-replay-fixture', 'platform' => 'tiktok'])->assertGone();
    }
    $this->assertDatabaseHas('live_sessions', ['id' => $event->live_session_id]);
    $this->assertDatabaseCount('live_session_retirements', 3);
});

test('absence is successful and retryable without creating an empty session or leaking another business', function () {
    $event = commercialEvent();
    $foreign = commercialEvent();
    $foreignSession = LiveSession::findOrFail($foreign->live_session_id);
    $this->withToken(commercialToken($event))->deleteJson(sessionDeletionUrl($foreignSession->client_session_id))->assertOk()->assertJsonPath('outcome', 'absent');
    $this->deleteJson(sessionDeletionUrl($foreignSession->client_session_id))->assertOk()->assertJsonPath('outcome', 'already_deleted');
    $this->assertDatabaseHas('live_sessions', ['id' => $foreignSession->id]);
    app('auth')->forgetGuards();
    $this->withToken(commercialToken($foreign))->postJson('/api/v1/live/sessions', ['clientSessionId' => $foreignSession->client_session_id, 'sourceRoomId' => $foreignSession->source_room_id, 'platform' => 'tiktok'])->assertOk();
});

test('requires authentication ingestion ability and session creator or business owner authorization', function () {
    $this->seed(LivePermissionsSeeder::class);
    $event = commercialEvent();
    $session = LiveSession::findOrFail($event->live_session_id);
    $owner = User::findOrFail($session->created_by);
    $url = sessionDeletionUrl($session->client_session_id);
    $this->deleteJson($url)->assertUnauthorized();
    $readToken = $owner->createToken('read-only', ['live.read'])->plainTextToken;
    $this->withToken($readToken)->deleteJson($url)->assertForbidden();
    $member = User::factory()->create(['crm_access' => true, 'team_id' => $owner->team_id]);
    $member->givePermissionTo('live.ingest');
    app('auth')->forgetGuards();
    $this->withToken(app(ApiTokenSessionService::class)->issue($member, 'member')['access_token'])->deleteJson($url)->assertNotFound();
    $this->assertDatabaseCount('live_session_retirements', 0);
    $own = LiveSession::factory()->create(['business_id' => $owner->team_id, 'created_by' => $member->id]);
    $this->deleteJson(sessionDeletionUrl($own->client_session_id))->assertOk();
    app('auth')->forgetGuards();
    $this->withToken(commercialToken($event))->deleteJson($url)->assertOk();
});

test('validates ownership of every descendant before retiring any identity', function () {
    $this->seed(LivePermissionsSeeder::class);
    $event = commercialEvent();
    $session = LiveSession::findOrFail($event->live_session_id);
    $member = User::factory()->create(['crm_access' => true, 'team_id' => $session->business_id]);
    $member->givePermissionTo('live.ingest');
    $owned = LiveSession::factory()->create(['business_id' => $session->business_id, 'created_by' => $member->id]);
    $session->update(['source_client_session_id' => $owned->client_session_id]);
    $this->withToken(app(ApiTokenSessionService::class)->issue($member, 'member')['access_token'])->deleteJson(sessionDeletionUrl($owned->client_session_id))->assertNotFound();
    $this->assertDatabaseCount('live_session_retirements', 0);
    $this->assertDatabaseHas('live_sessions', ['id' => $owned->id]);
});

test('storage failure preserves the deletion graph and retries missing files safely after a partial cleanup', function () {
    Exceptions::fake();
    $disk = Storage::fake('commercial_evidence');
    [$event, $request] = commercialCapture();
    $session = LiveSession::findOrFail($event->live_session_id);
    $images = collect([deletionImage($request, 'start'), deletionImage($request, 'end')])->sortBy('id')->values();
    $failure = Mockery::mock(FilesystemAdapter::class);
    $failure->shouldReceive('delete')->with($images[0]->path)->once()->andReturnUsing(fn () => $disk->delete($images[0]->path));
    $failure->shouldReceive('delete')->with($images[1]->path)->once()->andReturn(false);
    Storage::shouldReceive('disk')->with('commercial_evidence')->andReturn($failure, $failure, $disk);
    $token = commercialToken($event);
    $this->withToken($token)->deleteJson(sessionDeletionUrl($session->client_session_id))->assertServiceUnavailable()->assertJsonPath('message', 'LIVE_SESSION_CLEANUP_FAILED');
    Exceptions::assertReported(RuntimeException::class);
    $this->assertDatabaseHas('live_sessions', ['id' => $session->id]);
    $this->assertDatabaseCount('commercial_evidence_images', 2);
    $disk->assertMissing($images[0]->path);
    $disk->assertExists($images[1]->path);
    $this->getJson('/api/v1/live/sessions/'.$session->id)->assertNotFound();
    $this->postJson('/api/v1/live/sessions', ['clientSessionId' => $session->client_session_id, 'platform' => 'tiktok', 'sourceRoomId' => $session->source_room_id])->assertGone();
    expect(DB::table('live_session_retirements')->first()->completed_at)->toBeNull();
    $this->deleteJson(sessionDeletionUrl($session->client_session_id))->assertOk()->assertJsonPath('outcome', 'deleted');
    $disk->assertMissing($images[1]->path);
    $this->assertDatabaseCount('commercial_evidence_images', 0);
});

test('legacy untracked cache must expire before a final success while other cache entries survive', function (string $status) {
    $this->freezeTime();
    [$event, $request] = commercialCapture();
    $session = LiveSession::findOrFail($event->live_session_id);
    CommercialAnalysis::whereKey($request->analysis_id)->update(['cache_key' => null, 'status' => $status, ...($status === 'failed' ? ['interpretation' => null] : [])]);
    Cache::put('legacy-fixture', ['normalizedText' => 'quiero esa'], 300);
    Cache::put('unrelated-fixture', 'keep', 600);
    $this->withToken(commercialToken($event))->deleteJson(sessionDeletionUrl($session->client_session_id))->assertServiceUnavailable()->assertJsonPath('message', 'LIVE_LEGACY_CACHE_EXPIRING')->assertHeader('Retry-After', '300');
    $this->assertDatabaseHas('live_events', ['id' => $event->id]);
    $this->travel(301)->seconds();
    $this->deleteJson(sessionDeletionUrl($session->client_session_id))->assertOk();
    expect(Cache::has('legacy-fixture'))->toBeFalse();
    expect(Cache::get('unrelated-fixture'))->toBe('keep');
})->with(['completed', 'failed']);

test('rejects replay ownership conflicts cycles and changing the durable replay source on retries', function () {
    $this->seed(LivePermissionsSeeder::class);
    $event = commercialEvent();
    $session = LiveSession::findOrFail($event->live_session_id);
    $source = (string) Str::uuid();
    $client = (string) Str::uuid();
    $this->withToken(commercialToken($event))->postJson('/api/v1/live/sessions', ['clientSessionId' => $client, 'sourceClientSessionId' => $source, 'platform' => 'tiktok', 'sourceRoomId' => 'replay'])->assertCreated();
    $this->postJson('/api/v1/live/sessions', ['clientSessionId' => $source, 'sourceClientSessionId' => $client, 'platform' => 'tiktok', 'sourceRoomId' => 'replay'])->assertConflict()->assertJsonPath('message', 'LIVE_SESSION_SOURCE_CYCLE');
    $this->postJson('/api/v1/live/sessions', ['clientSessionId' => $client, 'sourceClientSessionId' => $session->client_session_id, 'platform' => 'tiktok', 'sourceRoomId' => 'replay'])->assertConflict();
    $other = User::factory()->create(['crm_access' => true, 'team_id' => $session->business_id]);
    $other->givePermissionTo('live.ingest');
    app('auth')->forgetGuards();
    $this->withToken(app(ApiTokenSessionService::class)->issue($other, 'other')['access_token'])->postJson('/api/v1/live/sessions', ['clientSessionId' => $source, 'platform' => 'tiktok', 'sourceRoomId' => 'root'])->assertNotFound();
    $this->postJson('/api/v1/live/sessions', ['clientSessionId' => (string) Str::uuid(), 'sourceClientSessionId' => $source, 'platform' => 'tiktok', 'sourceRoomId' => 'root'])->assertNotFound();
});

test('permanent deletion is unavailable outside local and testing environments', function () {
    $event = commercialEvent();
    $session = LiveSession::findOrFail($event->live_session_id);
    app()->instance('env', 'production');
    $this->withToken(commercialToken($event))->deleteJson(sessionDeletionUrl($session->client_session_id))->assertNotFound();
    $this->assertDatabaseHas('live_sessions', ['id' => $session->id]);
});

test('a targeted cache cleanup failure keeps references for a later successful retry', function () {
    Exceptions::fake();
    [$event] = commercialCapture();
    $session = LiveSession::findOrFail($event->live_session_id);
    $cache = Cache::getFacadeRoot();
    Cache::shouldReceive('forget')->once()->andThrow(new RuntimeException('Cache unavailable'));
    $this->withToken(commercialToken($event))->deleteJson(sessionDeletionUrl($session->client_session_id))->assertServiceUnavailable()->assertExactJson(['code' => 'LIVE_SESSION_CLEANUP_FAILED', 'message' => 'LIVE_SESSION_CLEANUP_FAILED']);
    Exceptions::assertReported(RuntimeException::class);
    $this->assertDatabaseHas('live_events', ['id' => $event->id]);
    Cache::swap($cache);
    $this->deleteJson(sessionDeletionUrl($session->client_session_id))->assertOk();
    $this->assertDatabaseMissing('live_sessions', ['id' => $session->id]);
});

test('the deletion success response conforms to the published JSON contract', function () {
    $event = commercialEvent();
    $session = LiveSession::findOrFail($event->live_session_id);
    $response = $this->withToken(commercialToken($event))->deleteJson(sessionDeletionUrl($session->client_session_id))->assertOk();
    $process = new Process(['python3', '-c', <<<'PYTHON'
import json, sys
from jsonschema import Draft202012Validator, FormatChecker
spec = json.load(open('contracts/openapi.json'))
Draft202012Validator(spec['components']['schemas']['LiveSessionDeletionResult'], format_checker=FormatChecker()).validate(json.load(sys.stdin))
PYTHON
    ], base_path(), null, json_encode($response->json(), JSON_THROW_ON_ERROR));
    $process->run();
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
});

test('the reconciler does not redispatch analyses while their session cleanup is pending', function () {
    $this->freezeTime();
    $event = commercialEvent();
    $session = LiveSession::findOrFail($event->live_session_id);
    Queue::fake([InterpretLiveComment::class]);
    app(CommercialAnalysisService::class)->enqueue($event);
    $this->travel(61)->seconds();
    DB::table('live_session_retirements')->insert(['business_id' => $session->business_id, 'client_session_id' => $session->client_session_id, 'created_by' => $session->created_by, 'retired_at' => now('UTC')]);

    $this->artisan('commercial:reconcile', ['--limit' => 100])->expectsOutputToContain('Recovered comments: 0')->assertSuccessful();

    Queue::assertPushed(InterpretLiveComment::class, 1);
});

test('expired legacy database cache bytes are removed while active commercial and unrelated entries remain', function () {
    $this->freezeTime();
    config(['cache.default' => 'database']);
    [$event, $request] = commercialCapture();
    $session = LiveSession::findOrFail($event->live_session_id);
    CommercialAnalysis::whereKey($request->analysis_id)->update(['cache_key' => null]);
    $prefix = Cache::getStore()->getPrefix();
    Cache::put('commercial:legacy-fixture', ['normalizedText' => 'quiero esa'], 300);
    Cache::put('commercial:active-unrelated', 'keep', 600);
    Cache::put('unrelated-entry', 'keep', 600);
    $this->withToken(commercialToken($event))->deleteJson(sessionDeletionUrl($session->client_session_id))->assertServiceUnavailable();
    $this->travel(301)->seconds();

    $this->deleteJson(sessionDeletionUrl($session->client_session_id))->assertOk();

    $this->assertDatabaseMissing('cache', ['key' => $prefix.'commercial:legacy-fixture']);
    expect(Cache::get('commercial:active-unrelated'))->toBe('keep');
    expect(Cache::get('unrelated-entry'))->toBe('keep');
});

test('an unsupported legacy cache store cannot produce a false final deletion success', function () {
    $this->freezeTime();
    Exceptions::fake();
    [$event, $request] = commercialCapture();
    $session = LiveSession::findOrFail($event->live_session_id);
    CommercialAnalysis::whereKey($request->analysis_id)->update(['cache_key' => null]);
    DB::table('live_session_retirements')->insert(['business_id' => $session->business_id, 'client_session_id' => $session->client_session_id, 'created_by' => $session->created_by, 'retired_at' => now('UTC')->subSeconds(301)]);
    $fileStore = new FileStore(new Filesystem, sys_get_temp_dir().'/unused-deletion-cache');
    Cache::shouldReceive('getStore')->once()->andReturn($fileStore);

    $this->withToken(commercialToken($event))->deleteJson(sessionDeletionUrl($session->client_session_id))->assertServiceUnavailable()->assertJsonPath('code', 'LIVE_SESSION_CLEANUP_FAILED');

    Exceptions::assertReported(RuntimeException::class);
    $this->assertDatabaseHas('live_events', ['id' => $event->id]);
    expect(DB::table('live_session_retirements')->first()->completed_at)->toBeNull();
});
