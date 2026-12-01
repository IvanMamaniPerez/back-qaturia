<?php

use App\Models\CommercialAnalysis;
use App\Models\CommercialEvidenceRequest;
use App\Models\LiveConnector;
use App\Models\LiveEvent;
use App\Models\LiveEventReceipt;
use App\Models\User;
use App\Services\ApiTokenSessionService;
use App\Services\CommercialAnalysisService;
use App\Services\CommercialEvidenceService;
use Illuminate\Support\Str;

function commercialEvent(string $text = 'quiero dos casakitas negras M', ?LiveConnector $connector = null): LiveEvent
{
    return LiveEvent::factory()->create([
        ...($connector ? ['business_id' => $connector->business_id, 'live_session_id' => $connector->live_session_id, 'live_connector_id' => $connector->id] : []),
        'payload' => ['text' => $text, 'authorId' => 'viewer-1', 'authorName' => 'Viewer'],
    ]);
}

function completeCommercial(LiveEvent $event): CommercialAnalysis
{
    $analysis = app(CommercialAnalysisService::class)->enqueue($event);
    app(CommercialAnalysisService::class)->process($event->business_id, $analysis->id);

    return $analysis->fresh();
}

function commercialToken(LiveEvent $event): string
{
    $connector = LiveConnector::findOrFail($event->live_connector_id);

    return app(ApiTokenSessionService::class)->issue(User::findOrFail($connector->user_id), 'commercial test')['access_token'];
}

function commercialCapture(): array
{
    $event = commercialEvent('quiero esa');
    $receipt = LiveEventReceipt::factory()->create(['live_event_id' => $event->id]);
    $connector = LiveConnector::findOrFail($event->live_connector_id);
    $generation = (string) Str::uuid();
    $data = [
        'connectorInstanceId' => $connector->connector_instance_id,
        'connectionEpoch' => $receipt->connection_epoch, 'streamGeneration' => $generation,
        'mediaAvailable' => true, 'consent' => true, 'captureEnabled' => true, 'horizonMs' => 30000, 'remainingCaptures' => 2,
    ];
    app(CommercialEvidenceService::class)->capability($connector, $data);
    $analysis = completeCommercial($event);
    $command = CommercialEvidenceRequest::where('analysis_id', $analysis->id)->firstOrFail();
    $identity = array_intersect_key($data, array_flip(['connectorInstanceId', 'connectionEpoch', 'streamGeneration']));
    $uri = '/api/v1/live/sessions/'.$event->live_session_id.'/commercial/evidence-requests';

    return [$event, $command, $identity, $uri];
}
