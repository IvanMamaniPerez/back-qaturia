<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListCommercialAnalysesRequest;
use App\Http\Resources\CommercialAnalysisResource;
use App\Models\CommercialAnalysis;
use App\Services\CommercialCursorPage;
use App\Services\LiveAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CommercialAnalysisController extends Controller
{
    /** Incremental analysis changes, including queued and failed states. Ingestion ACK is independent. */
    public function index(ListCommercialAnalysesRequest $request, string $session, LiveAccessService $access, CommercialCursorPage $cursor): JsonResponse
    {
        $session = $access->session($request->user(), $session);
        $query = CommercialAnalysis::where('business_id', $request->user()->team_id)->where('live_session_id', $session->id)
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->validated('status')));
        $page = $cursor->read($query, $session->business_id.':'.$session->id.':analyses:'.$request->input('status', ''), $request->input('cursor'), $request->integer('per_page', 25));

        return response()->json(['data' => CommercialAnalysisResource::collection($page['rows'])->resolve(), 'nextCursor' => $page['nextCursor'], 'hasMore' => $page['hasMore']]);
    }

    /** Demand counts are comment signals, never verified sales, payments, reservations or stock. */
    public function summary(Request $request, string $session, LiveAccessService $access): JsonResponse
    {
        $session = $access->session($request->user(), $session);
        $analyses = CommercialAnalysis::where('business_id', $request->user()->team_id)->where('live_session_id', $session->id)->where('active', true)->when(config('commercial.decision_provider') === 'jev', fn ($query) => $query->where('analyzer_version', config('commercial.analyzer_version')));
        $signals = DB::table('commercial_demand_signals')->where('business_id', $request->user()->team_id)->where('live_session_id', $session->id)
            ->when(config('commercial.decision_provider') === 'jev', fn ($query) => $query->whereIn('analysis_id', (clone $analyses)->select('id')))
            ->whereNotIn('live_event_id', DB::table('live_comment_states')->whereNotNull('deleted_at')->select('live_event_id'))
            ->selectRaw('signal_key, polarity, count(*) as comments, count(distinct author_key) as authors')->groupBy('signal_key', 'polarity')->orderBy('signal_key')->get();

        return response()->json([
            'analysisStates' => (clone $analyses)->selectRaw('status, count(*) as total')->groupBy('status')->orderBy('status')->get(),
            'signals' => $signals, 'completedComments' => (clone $analyses)->where('status', 'completed')->count(),
            'totalComments' => $session->events()->where('event_type', 'live.comment.received.v1')->count(),
            'semantics' => 'comment_signals_not_sales',
        ]);
    }
}
