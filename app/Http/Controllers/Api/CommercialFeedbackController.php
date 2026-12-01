<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateCommercialFeedbackRequest;
use App\Http\Resources\CommercialAnalysisResource;
use App\Services\CommercialFeedbackService;
use App\Services\LiveAccessService;

class CommercialFeedbackController extends Controller
{
    /** Append a human revision and reproject demand without issuing captures or transactions. */
    public function update(UpdateCommercialFeedbackRequest $request, string $session, string $analysis, LiveAccessService $access, CommercialFeedbackService $feedback): CommercialAnalysisResource
    {
        $session = $access->session($request->user(), $session);
        abort_unless($access->allows($request->user(), 'live.review'), 403, 'COMMERCIAL_REVIEW_PERMISSION_DENIED');

        return new CommercialAnalysisResource($feedback->correct($request->user(), $session, $analysis, $request->validated()));
    }
}
