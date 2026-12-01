<?php

use App\Models\CommercialDeviceCapability;
use App\Models\CommercialEvidenceImage;
use App\Models\CommercialEvidenceRequest;
use App\Models\LiveConnector;
use App\Models\LiveEvent;
use App\Models\LiveEventReceipt;
use App\Services\CommercialEvidenceService;
use App\Services\CommercialImageFingerprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once __DIR__.'/../Support/commercial.php';

beforeEach(function () {
    config(['commercial.analysis_enabled' => true, 'commercial.evidence_enabled' => true, 'app.key' => 'base64:'.base64_encode(str_repeat('x', 32))]);
});

function commercialImage(int $red = 50, int $compression = 6): UploadedFile
{
    $image = imagecreatetruecolor(64, 64);
    for ($y = 0; $y < 64; $y++) {
        for ($x = 0; $x < 64; $x++) {
            imagesetpixel($image, $x, $y, imagecolorallocate($image, min(255, $red + $x), $y * 3, 80));
        }
    }
    ob_start();
    imagepng($image, null, $compression);
    $bytes = ob_get_clean();
    imagedestroy($image);

    return UploadedFile::fake()->createWithContent('capture.png', $bytes);
}

function commercialImagePayload(array $identity, array $slot, UploadedFile $file): array
{
    return [...$identity, ...$slot, 'timingQuality' => 'estimated', 'sha256' => hash_file('sha256', $file->getRealPath())];
}

function anotherCommercialCapture($event, array $identity, int $seconds = 1): CommercialEvidenceRequest
{
    $connector = LiveConnector::findOrFail($event->live_connector_id);
    $other = LiveEvent::factory()->create(['business_id' => $connector->business_id, 'live_session_id' => $connector->live_session_id, 'live_connector_id' => $connector->id, 'observed_at' => $event->observed_at->addSeconds($seconds), 'payload' => ['text' => 'quiero esa', 'authorId' => 'viewer-2']]);
    LiveEventReceipt::factory()->create(['live_event_id' => $other->id, 'connection_epoch' => $identity['connectionEpoch'], 'sequence' => LiveEventReceipt::where('live_connector_id', $connector->id)->count()]);
    $analysis = completeCommercial($other);

    return CommercialEvidenceRequest::where('analysis_id', $analysis->id)->firstOrFail();
}

test('uploads start middle end private images and requires all frames before completion', function () {
    $this->freezeTime();
    Storage::fake('commercial_evidence');
    [$event, $command, $identity, $uri] = commercialCapture();
    $base = $uri.'/'.$command->id;
    $this->withToken(commercialToken($event))->postJson($base.'/ack', $identity)->assertOk()
        ->assertJsonPath('data.storagePolicy', 'private_upload')
        ->assertJsonPath('data.capture', [['position' => 'start', 'offsetMs' => -5000], ['position' => 'middle', 'offsetMs' => -1000], ['position' => 'end', 'offsetMs' => 3000]]);
    $this->postJson($base.'/result', [...$identity, 'status' => 'uploaded'])->assertConflict()->assertJsonPath('message', 'EVIDENCE_IMAGES_REQUIRED');
    foreach ($command->capture_plan as $index => $slot) {
        $file = commercialImage(20 + $index * 90);
        $payload = commercialImagePayload($identity, $slot, $file);
        $prepare = $this->postJson($base.'/images/prepare', $payload)->assertOk()->assertJsonPath('uploadRequired', true);
        $response = $this->post($base.'/images', ['uploadToken' => $prepare->json('uploadToken'), 'image' => $file], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('reused', false);
        $this->post($base.'/images', ['uploadToken' => $prepare->json('uploadToken'), 'image' => $file], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('reused', true);
        $image = CommercialEvidenceImage::latest('created_at')->where('sha256', $payload['sha256'])->firstOrFail();
        Storage::disk('commercial_evidence')->assertExists($image->path);
        $this->get($response->json('evidence.images.'.$index.'.contentPath'))->assertOk()->assertHeader('Content-Type', 'image/png')->assertStreamedContent(file_get_contents($file->getRealPath()));
    }
    $this->postJson($base.'/result', [...$identity, 'status' => 'uploaded'])->assertOk()->assertJsonPath('data.status', 'uploaded')->assertJsonCount(3, 'data.images');
    $this->travel(121)->seconds();
    $this->postJson($base.'/ack', $identity)->assertOk()->assertJsonPath('data.status', 'uploaded');
    $this->postJson($base.'/result', [...$identity, 'status' => 'uploaded'])->assertOk();
    $this->assertDatabaseCount('commercial_evidence_images', 3);
    $this->assertDatabaseCount('commercial_evidence_frames', 3);
    expect(Storage::disk('commercial_evidence')->allFiles())->toHaveCount(3);
});

test('short windows request only middle with the three second boundary preserved', function (int $duration, array $positions) {
    $this->freezeTime();
    config(['commercial.relative_start_ms' => 0, 'commercial.relative_end_ms' => $duration]);
    [, $command] = commercialCapture();

    expect(array_column($command->capture_plan, 'position'))->toBe($positions);
})->with([[1999, ['middle']], [2999, ['middle']], [3000, ['start', 'middle', 'end']]]);

test('reuses matching images across overlapping comments without uploading bytes again', function (bool $perceptual) {
    $this->freezeTime();
    Storage::fake('commercial_evidence');
    [$event, $command, $identity, $uri] = commercialCapture();
    $this->withToken(commercialToken($event))->postJson($uri.'/'.$command->id.'/ack', $identity)->assertOk();
    $file = commercialImage();
    $payload = commercialImagePayload($identity, $command->capture_plan[1], $file);
    $token = $this->postJson($uri.'/'.$command->id.'/images/prepare', $payload)->assertOk()->json('uploadToken');
    $this->post($uri.'/'.$command->id.'/images', ['uploadToken' => $token, 'image' => $file], ['Accept' => 'application/json'])->assertOk();
    $other = anotherCommercialCapture($event, $identity);
    $this->postJson($uri.'/'.$other->id.'/ack', $identity)->assertOk();
    $secondFile = $perceptual ? commercialImage(51, 9) : $file;
    $secondPayload = commercialImagePayload($identity, $other->capture_plan[1], $secondFile);
    if ($perceptual) {
        $fingerprint = app(CommercialImageFingerprint::class)->inspect($secondFile);
        $secondPayload += ['perceptualHash' => $fingerprint['perceptual_hash'], 'visualSignature' => $fingerprint['visual_signature']];
        expect($secondPayload['sha256'])->not->toBe($payload['sha256']);
    }
    $this->postJson($uri.'/'.$other->id.'/images/prepare', $secondPayload)->assertOk()->assertJsonPath('uploadRequired', false)->assertJsonPath('uploadToken', null);
    expect($command->frames()->first()->image_id)->toBe($other->frames()->first()->image_id);
    $this->assertDatabaseCount('commercial_evidence_images', 1);
    expect(Storage::disk('commercial_evidence')->allFiles())->toHaveCount(1);
})->with([false, true]);

test('server deduplicates visually similar reencoded uploads and excludes disjoint ranges', function () {
    $this->freezeTime();
    Storage::fake('commercial_evidence');
    [$event, $command, $identity, $uri] = commercialCapture();
    $this->withToken(commercialToken($event));
    CommercialDeviceCapability::whereKey($event->live_connector_id)->update(['remaining_captures' => 10]);
    foreach ([[$command, commercialImage()], [anotherCommercialCapture($event, $identity), commercialImage(51, 9)], [anotherCommercialCapture($event, $identity, 60), commercialImage()]] as [$request, $file]) {
        $base = $uri.'/'.$request->id;
        $this->postJson($base.'/ack', $identity)->assertOk();
        $token = $this->postJson($base.'/images/prepare', commercialImagePayload($identity, $request->capture_plan[1], $file))->assertOk()->assertJsonPath('uploadRequired', true)->json('uploadToken');
        $this->post($base.'/images', ['uploadToken' => $token, 'image' => $file], ['Accept' => 'application/json'])->assertOk();
    }
    $this->assertDatabaseCount('commercial_evidence_images', 2);
    expect(Storage::disk('commercial_evidence')->allFiles())->toHaveCount(2);
});

test('rejects missing ACK invalid position forged tokens hashes formats sizes and unknown fields', function () {
    $this->freezeTime();
    Storage::fake('commercial_evidence');
    [$event, $command, $identity, $uri] = commercialCapture();
    $base = $uri.'/'.$command->id;
    $file = commercialImage();
    $payload = commercialImagePayload($identity, $command->capture_plan[1], $file);
    $this->postJson($base.'/images/prepare', $payload)->assertUnauthorized();
    $this->withToken(commercialToken($event))->postJson($base.'/images/prepare', $payload)->assertConflict();
    $this->postJson($base.'/ack', $identity)->assertOk();
    $this->postJson($base.'/images/prepare', [...$payload, 'offsetMs' => 3000])->assertUnprocessable();
    $this->postJson($base.'/images/prepare', [...$payload, 'business_id' => $event->business_id])->assertUnprocessable();
    $token = $this->postJson($base.'/images/prepare', $payload)->assertOk()->json('uploadToken');
    $this->post($base.'/images', ['uploadToken' => 'forged', 'image' => $file], ['Accept' => 'application/json'])->assertUnprocessable();
    $this->post($base.'/images', ['uploadToken' => $token, 'image' => commercialImage(200)], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonPath('message', 'IMAGE_HASH_MISMATCH');
    $this->post($base.'/images', ['uploadToken' => $token, 'image' => UploadedFile::fake()->createWithContent('movie.mp4', 'video')], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('image');
    $this->post($base.'/images', ['uploadToken' => $token, 'image' => UploadedFile::fake()->image('huge.png')->size(5121)], ['Accept' => 'application/json'])->assertUnprocessable();
    $this->assertDatabaseCount('commercial_evidence_images', 0);
    expect(Storage::disk('commercial_evidence')->allFiles())->toBe([]);
});

test('private evidence rejects other tenants stale generations and withdrawn consent and purges expired bytes', function () {
    $this->freezeTime();
    Storage::fake('commercial_evidence');
    [$event, $command, $identity, $uri] = commercialCapture();
    $base = $uri.'/'.$command->id;
    $this->withToken(commercialToken($event))->postJson($base.'/ack', $identity)->assertOk();
    $file = commercialImage();
    $payload = commercialImagePayload($identity, $command->capture_plan[1], $file);
    $this->postJson($base.'/images/prepare', [...$payload, 'streamGeneration' => (string) Str::uuid()])->assertConflict();
    $token = $this->postJson($base.'/images/prepare', $payload)->assertOk()->json('uploadToken');
    $path = $this->post($base.'/images', ['uploadToken' => $token, 'image' => $file], ['Accept' => 'application/json'])->assertOk()->json('evidence.images.0.contentPath');
    $foreign = commercialEvent();
    app('auth')->forgetGuards();
    $this->withToken(commercialToken($foreign))->getJson($path)->assertNotFound();
    $this->postJson($base.'/images/prepare', $payload)->assertNotFound();
    app('auth')->forgetGuards();
    $this->withToken(commercialToken($event));
    app(CommercialEvidenceService::class)->capability(LiveConnector::findOrFail($event->live_connector_id), [...$identity, 'mediaAvailable' => true, 'consent' => false, 'captureEnabled' => true, 'horizonMs' => 30000, 'remainingCaptures' => 2]);
    $this->post($base.'/images', ['uploadToken' => $token, 'image' => $file], ['Accept' => 'application/json'])->assertConflict();
    $asset = CommercialEvidenceImage::firstOrFail();
    $this->travel(8)->days();
    $this->artisan('commercial:purge-images')->assertSuccessful();
    Storage::disk('commercial_evidence')->assertMissing($asset->path);
    $this->getJson($path)->assertNotFound();
    expect($asset->fresh()->purged_at)->not->toBeNull();
    $this->assertDatabaseCount('commercial_evidence_frames', 1);
});

test('a new stream generation uploads its own image even when bytes and time match an older stream', function () {
    $this->freezeTime();
    Storage::fake('commercial_evidence');
    [$event, $command, $identity, $uri] = commercialCapture();
    $this->withToken(commercialToken($event))->postJson($uri.'/'.$command->id.'/ack', $identity)->assertOk();
    $file = commercialImage();
    $payload = commercialImagePayload($identity, $command->capture_plan[1], $file);
    $token = $this->postJson($uri.'/'.$command->id.'/images/prepare', $payload)->assertOk()->json('uploadToken');
    $this->post($uri.'/'.$command->id.'/images', ['uploadToken' => $token, 'image' => $file], ['Accept' => 'application/json'])->assertOk();
    $identity['streamGeneration'] = (string) Str::uuid();
    app(CommercialEvidenceService::class)->capability(LiveConnector::findOrFail($event->live_connector_id), [...$identity, 'mediaAvailable' => true, 'consent' => true, 'captureEnabled' => true, 'horizonMs' => 30000, 'remainingCaptures' => 2]);
    $other = anotherCommercialCapture($event, $identity);
    $this->postJson($uri.'/'.$other->id.'/ack', $identity)->assertOk();
    $payload = commercialImagePayload($identity, $other->capture_plan[1], $file);
    $token = $this->postJson($uri.'/'.$other->id.'/images/prepare', $payload)->assertOk()->assertJsonPath('uploadRequired', true)->json('uploadToken');
    $this->post($uri.'/'.$other->id.'/images', ['uploadToken' => $token, 'image' => $file], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('reused', false);

    $this->assertDatabaseCount('commercial_evidence_images', 2);
    expect(Storage::disk('commercial_evidence')->allFiles())->toHaveCount(2);
});
