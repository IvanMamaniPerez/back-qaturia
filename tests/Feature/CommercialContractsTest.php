<?php

use App\Http\Resources\CommercialAnalysisResource;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

require_once __DIR__.'/../Support/commercial.php';

test('commercial publication preserves all legacy operation revisions and the diagnostics baseline', function () {
    $legacy = json_decode(file_get_contents(base_path('tests/Fixtures/commercial-legacy-revisions.json')), true, 512, JSON_THROW_ON_ERROR);
    $index = json_decode(file_get_contents(base_path('contracts/operations-index.json')), true, 512, JSON_THROW_ON_ERROR);
    $actual = array_column($index['operations'], 'revision', 'operationId');
    foreach ($legacy as $operation => $revision) {
        expect($actual[$operation])->toBe($revision, $operation);
    }
    $new = array_filter(array_keys($actual), fn (string $id): bool => str_starts_with($id, 'live.v1.commercial.'));
    expect($new)->toHaveCount(11);
    $version = json_decode(file_get_contents(base_path('contracts/contract-version.json')), true, 512, JSON_THROW_ON_ERROR);
    expect($version['diagnostics_count'])->toBe(44);
});

test('real interpretation and capture resources conform to published JSON schemas', function () {
    config(['commercial.analysis_enabled' => true]);
    $event = commercialEvent();
    $analysis = completeCommercial($event);
    $spec = json_decode(file_get_contents(base_path('contracts/openapi.json')), true, 512, JSON_THROW_ON_ERROR);
    expect($spec['components']['schemas'])->toHaveKey('CommercialInterpretation');
    $payload = [
        'CommercialInterpretation' => $analysis->interpretation,
        'CommercialAnalysisResource' => (new CommercialAnalysisResource($analysis))->resolve(),
    ];
    $process = new Process(['python3', '-c', <<<'PYTHON'
import json, sys
from jsonschema import Draft202012Validator, FormatChecker, RefResolver
spec = json.load(open('contracts/openapi.json'))
for name, sample in json.load(sys.stdin).items():
    Draft202012Validator(spec['components']['schemas'][name], resolver=RefResolver.from_schema(spec), format_checker=FormatChecker()).validate(sample)
PYTHON
    ], base_path(), null, json_encode($payload, JSON_THROW_ON_ERROR));

    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
});

test('simulation command returns the production DTO without LIVE events commands or quota writes', function () {
    $this->artisan('commercial:evaluate', ['--text' => 'a cuanto esa'])->expectsOutputToContain('PRICE_INQUIRY')->assertSuccessful();

    $this->assertDatabaseCount('live_events', 0);
    $this->assertDatabaseCount('commercial_analyses', 0);
    $this->assertDatabaseCount('commercial_evidence_requests', 0);
    $this->assertDatabaseCount('commercial_demand_signals', 0);
});

test('published capture result schema rejects missing success metadata nulls and arbitrary URLs', function () {
    $process = new Process(['python3', '-c', <<<'PYTHON'
import json
from jsonschema import Draft202012Validator, FormatChecker, RefResolver, ValidationError
spec = json.load(open('contracts/openapi.json'))
validator = Draft202012Validator(spec['components']['schemas']['StoreCommercialEvidenceResultRequest'], resolver=RefResolver.from_schema(spec), format_checker=FormatChecker())
identity = dict(connectorInstanceId='aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', connectionEpoch='bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', streamGeneration='cccccccc-cccc-4ccc-8ccc-cccccccccccc')
valid = dict(identity, status='captured_local', evidenceId='dddddddd-dddd-4ddd-8ddd-dddddddddddd', sha256='a'*64, width=640, height=360, timingQuality='estimated')
validator.validate(valid)
validator.validate(dict(identity, status='unavailable', reasonCode='NO_MEDIA_SOURCE'))
for payload in [dict(identity, status='captured_local'), dict(valid, width=None), dict(valid, url='https://example.test/frame.jpg')]:
    try:
        validator.validate(payload)
    except ValidationError:
        continue
    raise AssertionError('Invalid capture accepted by OpenAPI')
PYTHON
    ], base_path());

    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
});

test('image upload and config responses conform to the published commercial schemas', function () {
    config(['commercial.analysis_enabled' => true, 'commercial.evidence_enabled' => true, 'app.key' => 'base64:'.base64_encode(str_repeat('x', 32))]);
    Storage::fake('commercial_evidence');
    [$event, $command, $identity, $uri] = commercialCapture();
    $this->withToken(commercialToken($event))->postJson($uri.'/'.$command->id.'/ack', $identity)->assertOk();
    $file = UploadedFile::fake()->image('capture.png', 64, 64);
    $prepare = $this->postJson($uri.'/'.$command->id.'/images/prepare', [...$identity, ...$command->capture_plan[1], 'timingQuality' => 'estimated', 'sha256' => hash('sha256', $file->getContent())])->assertOk();
    $upload = $this->post($uri.'/'.$command->id.'/images', ['uploadToken' => $prepare->json('uploadToken'), 'image' => $file], ['Accept' => 'application/json'])->assertOk();
    $config = $this->getJson('/api/v1/live/sessions/'.$event->live_session_id.'/commercial/config')->assertOk();
    $payload = ['live.v1.commercial.images.prepare.post' => $prepare->json(), 'live.v1.commercial.images.store.post' => $upload->json(), 'live.v1.commercial.config.get' => $config->json()];
    $process = new Process(['python3', '-c', <<<'PYTHON'
import json, sys
from jsonschema import Draft202012Validator, FormatChecker, RefResolver
spec = json.load(open('contracts/openapi.json'))
operations = {operation['operationId']: operation for path in spec['paths'].values() for operation in path.values() if isinstance(operation, dict) and 'operationId' in operation}
for name, sample in json.load(sys.stdin).items():
    schema = operations[name]['responses']['200']['content']['application/json']['schema']
    Draft202012Validator(schema, resolver=RefResolver.from_schema(spec), format_checker=FormatChecker()).validate(sample)
PYTHON
    ], base_path(), null, json_encode($payload, JSON_THROW_ON_ERROR));
    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
});
