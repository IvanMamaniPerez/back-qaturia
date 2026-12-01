<?php

use App\Models\CommercialAnalysis;
use App\Models\LiveConnector;
use App\Models\LiveEvent;
use App\Models\User;
use App\Services\ApiTokenSessionService;
use App\Services\CommercialAnalysisService;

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
