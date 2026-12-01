<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\LiveAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CommercialConfigController extends Controller
{
    /** Public capture configuration only. Catalog prices, proprietary rules and provider secrets are omitted. */
    public function show(Request $request, string $session, LiveAccessService $access): JsonResponse
    {
        $access->session($request->user(), $session);

        return response()->json([
            'analysisEnabled' => (bool) config('commercial.analysis_enabled'),
            'evidenceEnabled' => (bool) config('commercial.evidence_enabled'), 'uploadEnabled' => false,
            'storagePolicy' => 'local_only', 'schemaVersion' => 1, 'taxonomyVersion' => (string) config('commercial.taxonomy_version'),
        ]);
    }
}
