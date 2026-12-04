<?php

use App\Http\Controllers\Api\CommercialAnalysisController;
use App\Http\Controllers\Api\CommercialCapabilityController;
use App\Http\Controllers\Api\CommercialConfigController;
use App\Http\Controllers\Api\CommercialCopilotController;
use App\Http\Controllers\Api\CommercialEvidenceController;
use App\Http\Controllers\Api\CommercialEvidenceImageController;
use App\Http\Controllers\Api\CommercialFeedbackController;
use App\Http\Controllers\Api\LiveBatchController;
use App\Http\Controllers\Api\LiveConnectorController;
use App\Http\Controllers\Api\LiveCoverageController;
use App\Http\Controllers\Api\LiveEventController;
use App\Http\Controllers\Api\LiveSessionController;
use App\Http\Middleware\EnsureApiTokenSessionIsValid;
use App\Http\Middleware\EnsureLiveAccess;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/live')->name('live.v1.')->middleware(['auth:sanctum', EnsureApiTokenSessionIsValid::class, EnsureLiveAccess::class, 'throttle:live'])->group(function (): void {
    Route::prefix('sessions/{session}/commercial')->whereUuid('session')->name('commercial.')->group(function (): void {
        Route::get('analyses', [CommercialAnalysisController::class, 'index'])->name('analyses.index');
        Route::get('summary', [CommercialAnalysisController::class, 'summary'])->name('summary');
        Route::get('recommendations', [CommercialCopilotController::class, 'index'])->name('recommendations.index');
        Route::post('recommendations/{recommendation}/decisions', [CommercialCopilotController::class, 'store'])->where('recommendation', '[a-f0-9]{64}')->name('recommendations.decisions.store');
        Route::get('config', [CommercialConfigController::class, 'show'])->name('config');
        Route::put('capabilities', [CommercialCapabilityController::class, 'update'])->name('capabilities.update');
        Route::post('evidence-requests/{evidenceRequest}/images/prepare', [CommercialEvidenceImageController::class, 'prepare'])->whereUuid('evidenceRequest')->name('images.prepare');
        Route::post('evidence-requests/{evidenceRequest}/images', [CommercialEvidenceImageController::class, 'store'])->whereUuid('evidenceRequest')->name('images.store');
        Route::get('images/{image}', [CommercialEvidenceImageController::class, 'show'])->whereUuid('image')->name('images.show');
        Route::get('evidence-requests', [CommercialEvidenceController::class, 'index'])->name('evidence.index');
        Route::post('evidence-requests/{evidenceRequest}/ack', [CommercialEvidenceController::class, 'ack'])->whereUuid('evidenceRequest')->name('evidence.ack');
        Route::post('evidence-requests/{evidenceRequest}/result', [CommercialEvidenceController::class, 'result'])->whereUuid('evidenceRequest')->name('evidence.result');
        Route::patch('analyses/{analysis}/feedback', [CommercialFeedbackController::class, 'update'])->whereUuid('analysis')->name('analyses.feedback');
    });
    Route::post('ingest/batches', [LiveBatchController::class, 'store'])->name('events.ingest');
    Route::get('sessions', [LiveSessionController::class, 'index'])->name('sessions.index');
    Route::delete('sessions/by-client/{clientSessionId}', [LiveSessionController::class, 'destroy'])->whereUuid('clientSessionId')->name('sessions.destroy');
    Route::post('sessions', [LiveSessionController::class, 'store'])->name('sessions.store');
    Route::get('sessions/{session}', [LiveSessionController::class, 'show'])->whereUuid('session')->name('sessions.show');
    Route::post('sessions/{session}/connectors', [LiveConnectorController::class, 'store'])->whereUuid('session')->name('connectors.store');
    Route::delete('sessions/{session}/connectors/{connector}', [LiveConnectorController::class, 'destroy'])->whereUuid(['session', 'connector'])->name('connectors.destroy');
    Route::get('sessions/{session}/coverage', [LiveCoverageController::class, 'index'])->whereUuid('session')->name('coverage.index');
    Route::get('sessions/{session}/events', [LiveEventController::class, 'index'])->whereUuid('session')->name('events.index');
});
