<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\AcknowledgeCommercialEvidenceRequest;
use App\Http\Requests\ListCommercialEvidenceRequest;
use App\Http\Requests\StoreCommercialEvidenceResultRequest;
use App\Http\Resources\CommercialEvidenceResource;
use App\Models\CommercialEvidenceRequest;
use App\Services\CommercialCursorPage;
use App\Services\CommercialEvidenceService;
use App\Services\LiveAccessService;
use Illuminate\Http\JsonResponse;

class CommercialEvidenceController extends Controller
{
    public function __construct(private LiveAccessService $access, private CommercialEvidenceService $evidence) {}

    /** Durable commands for this authorized user/device/epoch/generation. Polling works without WebSockets. */
    public function index(ListCommercialEvidenceRequest $request, string $session, CommercialCursorPage $cursor): JsonResponse
    {
        $session = $this->access->session($request->user(), $session);
        $connector = $this->evidence->connector($request->user(), $session, $request->validated('connectorInstanceId'));
        $this->evidence->reconcile();
        $query = CommercialEvidenceRequest::with('frames.image')->where('business_id', $request->user()->team_id)->where('live_session_id', $session->id)
            ->where('live_connector_id', $connector->id)->where('connection_epoch', $request->validated('connectionEpoch'))->where('stream_generation', $request->validated('streamGeneration'));
        $page = $cursor->read($query, $session->business_id.':'.$session->id.':'.$connector->id.':'.$request->validated('connectionEpoch').':'.$request->validated('streamGeneration'), $request->input('cursor'), $request->integer('per_page', 25));
        $page['rows']->each(fn ($row) => $row->setAttribute('connector_instance_id', $connector->connector_instance_id));

        return response()->json(['data' => CommercialEvidenceResource::collection($page['rows'])->resolve(), 'nextCursor' => $page['nextCursor'], 'hasMore' => $page['hasMore']]);
    }

    /** Taking a command is separate from reporting a capture. Repeated ACK is idempotent. */
    public function ack(AcknowledgeCommercialEvidenceRequest $request, string $session, string $evidenceRequest): CommercialEvidenceResource
    {
        $session = $this->access->session($request->user(), $session);
        $result = $this->evidence->transition($request->user(), $session, $evidenceRequest, $request->validated(), false);
        $result->setAttribute('connector_instance_id', $request->validated('connectorInstanceId'));

        return new CommercialEvidenceResource($result->load('frames.image'));
    }

    /** Finish after all planned images are uploaded or reused. Identical retry returns the stored result; conflicting retry returns 409. */
    public function result(StoreCommercialEvidenceResultRequest $request, string $session, string $evidenceRequest): CommercialEvidenceResource
    {
        $session = $this->access->session($request->user(), $session);
        $result = $this->evidence->transition($request->user(), $session, $evidenceRequest, $request->validated(), true);
        $result->setAttribute('connector_instance_id', $request->validated('connectorInstanceId'));

        return new CommercialEvidenceResource($result->load('frames.image'));
    }
}
