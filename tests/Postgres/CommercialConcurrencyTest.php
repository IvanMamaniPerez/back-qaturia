<?php

use App\Jobs\InterpretLiveComment;
use App\Models\CommercialAnalysis;
use App\Models\CommercialEvidenceImage;
use App\Models\CommercialEvidenceRequest;
use App\Models\LiveConnector;
use App\Models\LiveEvent;
use App\Models\LiveEventReceipt;
use App\Models\LiveSession;
use App\Models\User;
use App\Services\ApiTokenSessionService;
use App\Services\CommercialAnalysisService;
use App\Services\CommercialCatalogSearch;
use App\Services\CommercialEvidenceImageService;
use App\Services\CommercialEvidenceService;
use App\Services\CommercialInterpreter;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\CommercialPostgresTestCase;
use VentureDrake\LaravelCrm\Models\Product;

uses(CommercialPostgresTestCase::class);

test('PostgreSQL serializes simultaneous jobs into one interpretation demand projection and capture', function () {
    Queue::fake([InterpretLiveComment::class]);
    $event = LiveEvent::factory()->create(['payload' => ['text' => 'quiero esa', 'authorId' => 'concurrent-viewer', 'authorName' => null]]);
    $connector = LiveConnector::findOrFail($event->live_connector_id);
    $receipt = LiveEventReceipt::factory()->create(['live_event_id' => $event->id]);
    app(CommercialEvidenceService::class)->capability($connector, ['connectionEpoch' => $receipt->connection_epoch, 'streamGeneration' => (string) Str::uuid(), 'mediaAvailable' => true, 'consent' => true, 'captureEnabled' => true, 'horizonMs' => 120000, 'remainingCaptures' => 3]);
    $analysis = app(CommercialAnalysisService::class)->enqueue($event);
    $workers = [];
    DB::beginTransaction();
    LiveSession::whereKey($event->live_session_id)->lockForUpdate()->firstOrFail();
    try {
        foreach ([1, 2] as $number) {
            $worker = new Process([PHP_BINARY, base_path('tests/Support/commercial-worker.php')], base_path(), ['APP_ENV' => 'testing', 'CACHE_STORE' => 'array'], json_encode(['business' => $event->business_id, 'analysis' => $analysis->id]), 30);
            $worker->start();
            $worker->waitUntil(fn ($type, $output): bool => str_contains($output, 'ready'));
            $workers[] = $worker;
        }
    } finally {
        DB::rollBack();
    }
    foreach ($workers as $worker) {
        $worker->wait();
        expect($worker->isSuccessful())->toBeTrue($worker->getErrorOutput());
    }

    expect($analysis->fresh()->status)->toBe('completed');
    expect(DB::table('commercial_analyses')->where('live_event_id', $event->id)->count())->toBe(1);
    expect($analysis->fresh()->interpretation['intents'])->toHaveCount(1);
    expect(DB::table('commercial_evidence_requests')->where('live_event_id', $event->id)->count())->toBe(1);
    expect(DB::table('commercial_demand_signals')->where('live_event_id', $event->id)->count())->toBe(1);
    Queue::assertPushed(InterpretLiveComment::class);
});

test('PostgreSQL commits before queue dispatch and rolls back unpublished work', function () {
    Queue::fake([InterpretLiveComment::class]);
    $event = LiveEvent::factory()->create();
    DB::beginTransaction();
    app(CommercialAnalysisService::class)->enqueue($event);
    Queue::assertNothingPushed();
    DB::rollBack();
    expect(CommercialAnalysis::where('live_event_id', $event->id)->count())->toBe(0);
    Queue::assertNothingPushed();

    DB::transaction(fn () => app(CommercialAnalysisService::class)->enqueue($event));

    Queue::assertPushed(InterpretLiveComment::class);
    expect(CommercialAnalysis::where('live_event_id', $event->id)->value('status'))->toBe('queued');
});

test('PostgreSQL enforces analysis tenant identity and retrieves lexical candidates without confirming them', function () {
    $one = LiveEvent::factory()->create();
    $two = LiveEvent::factory()->create();
    expect(fn () => DB::transaction(fn () => CommercialAnalysis::create(['business_id' => $two->business_id, 'live_session_id' => $one->live_session_id, 'live_event_id' => $one->id, 'analyzer_version' => 'rules-v1', 'revision' => 1])))->toThrow(QueryException::class);
    Product::create(['team_id' => $one->business_id, 'name' => 'Casaca impermeable', 'code' => 'PG-01', 'active' => true]);
    $interpretation = app(CommercialInterpreter::class)->interpret('precio casaca', $one->business_id);

    $result = app(CommercialCatalogSearch::class)->resolve($one->business_id, $interpretation);

    expect($result['productStatus'])->toBe('SUGGESTED');
    expect($result['productReferences'])->not->toBeEmpty();
    expect($result['productReferences'][0]['match'])->toBe('lexical_candidate');
});

test('real HTTP PostgreSQL ingestion ACK remains durable before a separate queue worker completes analysis', function () {
    $connector = LiveConnector::factory()->create();
    $session = LiveSession::findOrFail($connector->live_session_id);
    $user = User::findOrFail($connector->user_id);
    $token = app(ApiTokenSessionService::class)->issue($user, 'commercial HTTP integration')['access_token'];
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errorNumber, $errorMessage);
    expect($socket)->not->toBeFalse($errorMessage);
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $port = substr($address, strrpos($address, ':') + 1);
    $environment = [
        'APP_ENV' => 'testing', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array',
        'QUEUE_CONNECTION' => 'database', 'COMMERCIAL_ANALYSIS_ENABLED' => 'true', 'COMMERCIAL_EVIDENCE_ENABLED' => 'true', 'APP_KEY' => 'base64:'.base64_encode(str_repeat('x', 32)),
    ];
    $server = new Process([PHP_BINARY, '-S', '127.0.0.1:'.$port, '-t', 'public', 'public/index.php'], base_path(), $environment, null, 40);
    $server->start();
    try {
        $server->waitUntil(fn ($type, $output): bool => str_contains($output, 'Development Server'));
        $envelope = [
            'eventId' => (string) Str::uuid(), 'eventType' => 'live.comment.received.v1', 'schemaVersion' => 1,
            'idempotencyKey' => (string) Str::uuid(), 'platform' => 'tiktok', 'connectorKind' => $connector->connector_kind,
            'connectorInstanceId' => $connector->connector_instance_id, 'connectionEpoch' => (string) Str::uuid(), 'sequence' => 1,
            'clientSessionId' => $session->client_session_id, 'sourceRoomId' => $session->source_room_id,
            'sourceEventType' => 'CHAT', 'sourceMessageId' => (string) Str::uuid(), 'sourceKind' => 'platform',
            'observedAt' => now('UTC')->toISOString(), 'payload' => ['text' => 'quiero esa', 'authorId' => 'real-http-viewer', 'authorName' => null],
        ];
        $batch = ['batchId' => (string) Str::uuid(), 'contractVersion' => 1, 'liveSessionId' => $session->id, 'events' => [$envelope]];
        $http = Http::withToken($token)->acceptJson()->timeout(10);
        $commercial = 'http://127.0.0.1:'.$port.'/api/v1/live/sessions/'.$session->id.'/commercial';
        $identity = ['connectorInstanceId' => $connector->connector_instance_id, 'connectionEpoch' => $envelope['connectionEpoch'], 'streamGeneration' => (string) Str::uuid()];
        $capability = $http->put($commercial.'/capabilities', [...$identity, 'mediaAvailable' => true, 'consent' => true, 'captureEnabled' => true, 'horizonMs' => 120000, 'remainingCaptures' => 3]);
        expect($capability->status())->toBe(200, $capability->body());
        $response = $http->post('http://127.0.0.1:'.$port.'/api/v1/live/ingest/batches', $batch);
        expect($response->status())->toBe(200, $response->body());
        expect($response->json('results.0.status'))->toBe('accepted');
        $eventId = $response->json('results.0.canonicalEventId');
        expect(CommercialAnalysis::where('live_event_id', $eventId)->value('status'))->toBe('queued');
        $retry = $http->post('http://127.0.0.1:'.$port.'/api/v1/live/ingest/batches', $batch);
        expect($retry->json('results.0.status'))->toBe('duplicate');
        $worker = new Process([PHP_BINARY, 'artisan', 'queue:work', 'database', '--once', '--no-interaction'], base_path(), $environment, null, 30);
        $worker->run();
        expect($worker->isSuccessful())->toBeTrue($worker->getErrorOutput());
        $read = $http->get('http://127.0.0.1:'.$port.'/api/v1/live/sessions/'.$session->id.'/commercial/analyses');
        expect($read->status())->toBe(200, $read->body());
        expect($read->json('data.0.status'))->toBe('completed');
        expect($read->json('data.0.interpretation.productStatus'))->toBe('UNRESOLVED');
        $requests = $http->get($commercial.'/evidence-requests', $identity);
        expect($requests->status())->toBe(200, $requests->body());
        $command = $requests->json('data.0');
        $captureUrl = $commercial.'/evidence-requests/'.$command['requestId'];
        expect($http->post($captureUrl.'/ack', $identity)->status())->toBe(200);
        foreach ($command['capture'] as $slot) {
            $file = UploadedFile::fake()->image('capture.png', 64, 64);
            $bytes = $file->getContent();
            $prepare = $http->post($captureUrl.'/images/prepare', [...$identity, ...$slot, 'timingQuality' => 'estimated', 'sha256' => hash('sha256', $bytes)]);
            expect($prepare->status())->toBe(200, $prepare->body());
            if ($prepare->json('uploadRequired')) {
                $upload = Http::withToken($token)->acceptJson()->attach('image', $bytes, 'capture.png')->post($captureUrl.'/images', ['uploadToken' => $prepare->json('uploadToken')]);
                expect($upload->status())->toBe(200, $upload->body());
            }
        }
        $result = $http->post($captureUrl.'/result', [...$identity, 'status' => 'uploaded']);
        expect($result->status())->toBe(200, $result->body());
        expect($result->json('data.status'))->toBe('uploaded');
        expect($result->json('data.images'))->toHaveCount(3);
        $image = $http->get('http://127.0.0.1:'.$port.$result->json('data.images.0.contentPath'));
        expect($image->status())->toBe(200, $image->body());
        expect($image->header('Content-Type'))->toBe('image/png');
        foreach (CommercialEvidenceImage::whereHas('frames.evidenceRequest', fn ($query) => $query->where('live_event_id', $eventId))->get() as $asset) {
            Storage::disk('commercial_evidence')->delete($asset->path);
        }
    } finally {
        $server->stop();
    }
});

test('PostgreSQL simultaneous image uploads for overlapping comments store one private asset', function () {
    config(['app.key' => 'base64:'.base64_encode(str_repeat('x', 32))]);
    Queue::fake([InterpretLiveComment::class]);
    $connector = LiveConnector::factory()->create();
    $session = LiveSession::findOrFail($connector->live_session_id);
    $user = User::findOrFail($connector->user_id);
    $identity = ['connectorInstanceId' => $connector->connector_instance_id, 'connectionEpoch' => (string) Str::uuid(), 'streamGeneration' => (string) Str::uuid()];
    app(CommercialEvidenceService::class)->capability($connector, [...$identity, 'mediaAvailable' => true, 'consent' => true, 'captureEnabled' => true, 'horizonMs' => 120000, 'remainingCaptures' => 3]);
    $image = UploadedFile::fake()->image('capture.png', 64, 64);
    $storageRoot = sys_get_temp_dir().'/commercial-images-'.Str::uuid();
    $workers = [];
    $requests = [];
    for ($number = 1; $number <= 2; $number++) {
        $event = LiveEvent::factory()->create(['live_connector_id' => $connector->id, 'business_id' => $connector->business_id, 'live_session_id' => $session->id, 'payload' => ['text' => 'quiero esa', 'authorId' => 'concurrent-image-viewer']]);
        LiveEventReceipt::factory()->create(['live_event_id' => $event->id, 'sequence' => $number, 'connection_epoch' => $identity['connectionEpoch']]);
        $analysis = app(CommercialAnalysisService::class)->enqueue($event);
        app(CommercialAnalysisService::class)->process($event->business_id, $analysis->id);
        $request = CommercialEvidenceRequest::where('analysis_id', $analysis->id)->firstOrFail();
        app(CommercialEvidenceService::class)->transition($user, $session, $request->id, $identity, false);
        $prepare = app(CommercialEvidenceImageService::class)->prepare($user, $session, $request->id, [...$identity, 'position' => 'middle', 'offsetMs' => -1000, 'timingQuality' => 'estimated', 'sha256' => hash('sha256', $image->getContent())]);
        $requests[] = ['user' => $user->id, 'session' => $session->id, 'request' => $request->id, 'uploadToken' => $prepare['uploadToken'], 'imagePath' => $image->getRealPath(), 'storageRoot' => $storageRoot];
    }
    DB::beginTransaction();
    LiveSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
    try {
        foreach ($requests as $payload) {
            $worker = new Process([PHP_BINARY, base_path('tests/Support/commercial-worker.php')], base_path(), ['APP_ENV' => 'testing', 'APP_KEY' => config('app.key'), 'CACHE_STORE' => 'array'], json_encode($payload), 30);
            $worker->start();
            $worker->waitUntil(fn ($type, $output): bool => str_contains($output, 'ready'));
            $workers[] = $worker;
        }
    } finally {
        DB::rollBack();
    }
    try {
        foreach ($workers as $worker) {
            $worker->wait();
            expect($worker->isSuccessful())->toBeTrue($worker->getErrorOutput());
        }
        $assets = CommercialEvidenceImage::whereHas('frames.evidenceRequest', fn ($query) => $query->where('live_session_id', $session->id))->get();
        expect($assets)->toHaveCount(1);
        expect($assets->first()->frames()->count())->toBe(2);
        expect(File::allFiles($storageRoot))->toHaveCount(1);
    } finally {
        File::deleteDirectory($storageRoot);
    }
    Queue::assertPushed(InterpretLiveComment::class, 2);
});

test('PostgreSQL serves recent copilot recommendations and persists an idempotent presenter decision', function () {
    $connector = LiveConnector::factory()->create();
    LiveSession::whereKey($connector->live_session_id)->update(['status' => 'tracking']);
    Product::create(['team_id' => $connector->business_id, 'name' => 'Casaca copilot', 'code' => 'CP-120', 'active' => true]);
    foreach (['viewer-a', 'viewer-b'] as $author) {
        $event = LiveEvent::factory()->create([
            'business_id' => $connector->business_id, 'live_session_id' => $connector->live_session_id, 'live_connector_id' => $connector->id,
            'payload' => ['text' => 'precio CP-120', 'authorId' => $author, 'authorName' => 'Viewer'],
        ]);
        $analysis = app(CommercialAnalysisService::class)->enqueue($event);
        app(CommercialAnalysisService::class)->process($event->business_id, $analysis->id);
    }
    $user = User::findOrFail($connector->user_id);
    $token = app(ApiTokenSessionService::class)->issue($user, 'PostgreSQL copilot integration')['access_token'];
    $uri = '/api/v1/live/sessions/'.$connector->live_session_id.'/commercial/recommendations';
    $candidate = $this->withToken($token)->getJson($uri)->assertOk()->assertJsonCount(1, 'recommendations')
        ->assertJsonPath('recommendations.0.authors', 2)->assertJsonPath('recommendations.0.product.productName', 'Casaca copilot')->json('recommendations.0');
    $request = ['decision' => 'attended', 'evidenceVersion' => $candidate['evidenceVersion'], 'idempotencyKey' => (string) Str::uuid()];
    $receipt = $this->postJson($uri.'/'.$candidate['key'].'/decisions', $request)->assertOk()->json('data.id');
    $this->postJson($uri.'/'.$candidate['key'].'/decisions', $request)->assertOk()->assertJsonPath('data.id', $receipt);
    $this->getJson($uri)->assertOk()->assertJsonCount(0, 'recommendations');
    expect(DB::table('commercial_recommendation_decisions')->where('live_session_id', $connector->live_session_id)->count())->toBe(1);
});
