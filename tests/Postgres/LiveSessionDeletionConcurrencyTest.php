<?php

use App\Jobs\InterpretLiveComment;
use App\Models\CommercialAnalysis;
use App\Models\LiveConnector;
use App\Models\LiveEvent;
use App\Models\LiveEventReceipt;
use App\Models\LiveSession;
use App\Models\User;
use App\Services\ApiTokenSessionService;
use App\Services\CommercialAnalysisService;
use App\Services\LiveSessionDeletionService;
use App\Services\LiveSessionIdentityService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;
use Tests\CommercialPostgresTestCase;

uses(CommercialPostgresTestCase::class);

/** @param list<array<string, mixed>> $payloads */
function runDeletionWorkers(array $payloads, Closure $lock): void
{
    $workers = [];
    DB::beginTransaction();
    try {
        $lock();
        foreach ($payloads as $payload) {
            $process = new Process([PHP_BINARY, base_path('tests/Support/live-deletion-worker.php')], base_path(), ['APP_ENV' => 'testing', 'CACHE_STORE' => 'database', 'QUEUE_CONNECTION' => 'sync'], json_encode($payload), 40);
            $process->start();
            $process->waitUntil(fn ($type, $output): bool => str_contains($output, 'ready'));
            $workers[] = $process;
        }
    } finally {
        DB::rollBack();
    }
    foreach ($workers as $worker) {
        $worker->wait();
        expect($worker->isSuccessful())->toBeTrue($worker->getErrorOutput());
    }
}

test('PostgreSQL serializes replay creation against retirement of a never synchronized source', function () {
    $connector = LiveConnector::factory()->create();
    $user = User::findOrFail($connector->user_id);
    $source = (string) Str::uuid();
    $replay = (string) Str::uuid();
    runDeletionWorkers([
        ['operation' => 'delete', 'user' => $user->id, 'client' => $source],
        ['operation' => 'create', 'user' => $user->id, 'data' => ['clientSessionId' => $replay, 'sourceClientSessionId' => $source, 'platform' => 'tiktok', 'sourceRoomId' => 'test-replay-concurrency']],
    ], fn () => app(LiveSessionIdentityService::class)->lockBusiness($user->team_id));

    expect(LiveSession::where('business_id', $user->team_id)->where('client_session_id', $replay)->exists())->toBeFalse();
    expect(DB::table('live_session_retirements')->where('business_id', $user->team_id)->where('client_session_id', $source)->value('completed_at'))->not->toBeNull();
});

test('PostgreSQL deletion races safely with ingestion and an already queued analysis without orphan cache writes', function () {
    config(['cache.default' => 'database']);
    Queue::fake([InterpretLiveComment::class]);
    $event = LiveEvent::factory()->create(['payload' => ['text' => 'quiero esa', 'authorId' => 'deletion-viewer']]);
    $session = LiveSession::findOrFail($event->live_session_id);
    $user = User::findOrFail($session->created_by);
    $analysis = app(CommercialAnalysisService::class)->enqueue($event);
    $receipt = LiveEventReceipt::factory()->create(['live_event_id' => $event->id]);
    $envelope = $receipt->envelope;
    $envelope['eventId'] = (string) Str::uuid();
    $envelope['idempotencyKey'] = (string) Str::uuid();
    $envelope['sourceMessageId'] = (string) Str::uuid();
    $envelope['sequence'] = 999;
    runDeletionWorkers([
        ['operation' => 'process', 'user' => $user->id, 'analysis' => $analysis->id],
        ['operation' => 'ingest', 'user' => $user->id, 'session' => $session->id, 'envelope' => $envelope],
        ['operation' => 'delete', 'user' => $user->id, 'client' => $session->client_session_id],
    ], fn () => LiveSession::whereKey($session->id)->lockForUpdate()->firstOrFail());

    expect(LiveSession::whereKey($session->id)->exists())->toBeFalse();
    expect(LiveEvent::where('live_session_id', $session->id)->exists())->toBeFalse();
    expect(CommercialAnalysis::where('live_session_id', $session->id)->exists())->toBeFalse();
    expect(DB::table('cache')->where('key', 'like', '%commercial:%')->exists())->toBeFalse();
    app(CommercialAnalysisService::class)->process($user->team_id, $analysis->id);
    expect(app(CommercialAnalysisService::class)->enqueue($event))->toBeNull();
    Queue::assertPushed(InterpretLiveComment::class);
});

test('PostgreSQL committed cache entries are tracked and evicted only for the deleted session', function () {
    config(['cache.default' => 'database']);
    Queue::fake([InterpretLiveComment::class]);
    $event = LiveEvent::factory()->create();
    $session = LiveSession::findOrFail($event->live_session_id);
    $user = User::findOrFail($session->created_by);
    $analysis = app(CommercialAnalysisService::class)->enqueue($event);
    app(CommercialAnalysisService::class)->process($user->team_id, $analysis->id);
    $key = $analysis->fresh()->cache_key;
    expect(Cache::has($key))->toBeTrue();
    Cache::put('deletion-unrelated', 'keep', 300);

    $result = app(LiveSessionDeletionService::class)->delete($user, $session->client_session_id);

    expect($result['outcome'])->toBe('deleted');
    expect(Cache::has($key))->toBeFalse();
    expect(Cache::get('deletion-unrelated'))->toBe('keep');
    Queue::assertPushed(InterpretLiveComment::class);
});

test('real authenticated HTTP deletes linked sessions idempotently and rejects late creation', function () {
    $connector = LiveConnector::factory()->create();
    $user = User::findOrFail($connector->user_id);
    $token = app(ApiTokenSessionService::class)->issue($user, 'deletion HTTP fixture')['access_token'];
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errorNumber, $errorMessage);
    expect($socket)->not->toBeFalse($errorMessage);
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $port = substr($address, strrpos($address, ':') + 1);
    $server = new Process([PHP_BINARY, '-S', '127.0.0.1:'.$port, '-t', 'public', 'public/index.php'], base_path(), ['APP_ENV' => 'testing', 'CACHE_STORE' => 'database', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync'], null, 40);
    $server->start();
    try {
        $server->waitUntil(fn ($type, $output): bool => str_contains($output, 'Development Server'));
        $base = 'http://127.0.0.1:'.$port.'/api/v1/live/sessions';
        $http = Http::withToken($token)->acceptJson()->timeout(10);
        $client = (string) Str::uuid();
        $payload = ['clientSessionId' => $client, 'platform' => 'tiktok', 'sourceRoomId' => 'deletion-http-fixture'];
        $created = $http->post($base, $payload);
        expect($created->status())->toBe(201, $created->body());
        $replay = $http->post($base, ['clientSessionId' => (string) Str::uuid(), 'sourceClientSessionId' => $client, 'platform' => 'tiktok', 'sourceRoomId' => 'deletion-http-replay']);
        expect($replay->status())->toBe(201, $replay->body());
        $deleted = $http->delete($base.'/by-client/'.$client);
        expect($deleted->status())->toBe(200, $deleted->body());
        expect($deleted->json('outcome'))->toBe('deleted');
        expect($deleted->json('deletedSessionCount'))->toBe(2);
        $retry = $http->delete($base.'/by-client/'.$client);
        expect($retry->status())->toBe(200, $retry->body());
        expect($retry->json('outcome'))->toBe('already_deleted');
        expect($http->post($base, $payload)->status())->toBe(410);
        expect($http->get($base.'/'.$created->json('data.id'))->status())->toBe(404);
        expect(Http::acceptJson()->delete($base.'/by-client/'.$client)->status())->toBe(401);
    } finally {
        $server->stop();
    }
});

test('PostgreSQL physically removes expired legacy commercial cache rows without flushing live entries', function () {
    $this->freezeTime();
    config(['cache.default' => 'database']);
    Queue::fake([InterpretLiveComment::class]);
    $event = LiveEvent::factory()->create();
    $session = LiveSession::findOrFail($event->live_session_id);
    $user = User::findOrFail($session->created_by);
    $analysis = app(CommercialAnalysisService::class)->enqueue($event);
    app(CommercialAnalysisService::class)->process($user->team_id, $analysis->id);
    CommercialAnalysis::whereKey($analysis->id)->update(['cache_key' => null]);
    $prefix = Cache::getStore()->getPrefix();
    Cache::put('commercial:legacy-expired-test', ['normalizedText' => 'private fixture'], 300);
    Cache::put('commercial:live-other-test', 'keep', 600);
    try {
        app(LiveSessionDeletionService::class)->delete($user, $session->client_session_id);
        $this->fail('Legacy cache cleanup must first wait for expiration.');
    } catch (HttpException $exception) {
        expect($exception->getStatusCode())->toBe(503);
    }
    $this->travel(301)->seconds();

    app(LiveSessionDeletionService::class)->delete($user, $session->client_session_id);

    expect(DB::table('cache')->where('key', $prefix.'commercial:legacy-expired-test')->exists())->toBeFalse();
    expect(Cache::get('commercial:live-other-test'))->toBe('keep');
    Queue::assertPushed(InterpretLiveComment::class);
});
