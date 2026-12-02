<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListLiveEventsRequest;
use App\Http\Requests\StoreLiveSessionRequest;
use App\Http\Resources\LiveSessionResource;
use App\Models\LiveSession;
use App\Services\LiveAccessService;
use App\Services\LiveSessionDeletionService;
use App\Services\LiveSessionIdentityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpKernel\Exception\HttpException;

class LiveSessionController extends Controller
{
    public function __construct(private LiveAccessService $access) {}

    public function index(ListLiveEventsRequest $request): AnonymousResourceCollection
    {
        return LiveSessionResource::collection(LiveSession::where('business_id', $request->user()->team_id)->whereNotExists(fn ($query) => $query->selectRaw('1')->from('live_session_retirements')->whereColumn('live_session_retirements.business_id', 'live_sessions.business_id')->whereColumn('live_session_retirements.client_session_id', 'live_sessions.client_session_id'))
            ->orderByDesc('created_at')->orderByDesc('id')->paginate($request->integer('per_page', 25))->withQueryString());
    }

    /** Create a room authorization; replay source identity is optional and immutable. Retired identities return 410. */
    public function store(StoreLiveSessionRequest $request, LiveSessionIdentityService $identities): LiveSessionResource
    {
        return new LiveSessionResource($identities->create($request->user(), $request->validated()));
    }

    /** Development only. Permanently delete this client identity and explicitly linked descendants. */
    public function destroy(Request $request, string $clientSessionId, LiveSessionDeletionService $deletion): JsonResponse
    {
        abort_unless(app()->environment(['local', 'testing']), 404);

        try {
            return response()->json($deletion->delete($request->user(), $clientSessionId))->header('Cache-Control', 'private, no-store');
        } catch (HttpException $exception) {
            return response()->json(['code' => $exception->getMessage(), 'message' => $exception->getMessage()], $exception->getStatusCode(), $exception->getHeaders())->header('Cache-Control', 'private, no-store');
        }
    }

    public function show(Request $request, string $session): LiveSessionResource
    {
        return new LiveSessionResource($this->access->session($request->user(), $session));
    }
}
