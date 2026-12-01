<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreCommercialCapabilityRequest;
use App\Services\CommercialEvidenceService;
use App\Services\LiveAccessService;
use Illuminate\Http\JsonResponse;

class CommercialCapabilityController extends Controller
{
    /** Announce short-lived local capture capability and consent, independent of recording and vision. */
    public function update(StoreCommercialCapabilityRequest $request, string $session, LiveAccessService $access, CommercialEvidenceService $evidence): JsonResponse
    {
        $session = $access->session($request->user(), $session);
        $connector = $evidence->connector($request->user(), $session, $request->validated('connectorInstanceId'));
        $capability = $evidence->capability($connector, $request->validated());

        return response()->json(['connectorInstanceId' => $connector->connector_instance_id, 'expiresAt' => $capability->expires_at->toISOString()]);
    }
}
