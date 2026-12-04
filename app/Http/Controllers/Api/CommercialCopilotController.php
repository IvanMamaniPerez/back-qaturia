<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreCommercialRecommendationDecisionRequest;
use App\Services\CommercialCopilotService;
use App\Services\LiveAccessService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CommercialCopilotController extends Controller
{
    /** Recent observed demand and at most three actionable recommendations. */
    public function index(Request $request, string $session, LiveAccessService $access, CommercialCopilotService $copilot): JsonResponse
    {
        $session = $access->session($request->user(), $session);
        $canDecide = $access->allows($request->user(), 'live.ingest') && (! $request->bearerToken() || $request->user()->tokenCan('live.ingest'));

        return response()->json([...$copilot->snapshot($session, CarbonImmutable::now('UTC')), 'canDecide' => $canDecide])
            ->header('Cache-Control', 'no-store');
    }

    /** Record a presenter decision; does not send a message, reserve or create an order. */
    public function store(StoreCommercialRecommendationDecisionRequest $request, string $session, string $recommendation, LiveAccessService $access, CommercialCopilotService $copilot): JsonResponse
    {
        $session = $access->session($request->user(), $session);

        return response()->json(['data' => $copilot->decide($request->user(), $session, $recommendation, [
            'decision' => (string) $request->string('decision'),
            'evidenceVersion' => (string) $request->string('evidenceVersion'),
            'idempotencyKey' => (string) $request->string('idempotencyKey'),
        ])]);
    }
}
