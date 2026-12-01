<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\PrepareCommercialEvidenceImageRequest;
use App\Http\Requests\StoreCommercialEvidenceImageRequest;
use App\Models\CommercialEvidenceImage;
use App\Services\CommercialEvidenceImageService;
use App\Services\LiveAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CommercialEvidenceImageController extends Controller
{
    public function __construct(private LiveAccessService $access, private CommercialEvidenceImageService $images) {}

    /** Reuse a matching image within this stream's overlapping interval, or issue an upload token. */
    public function prepare(PrepareCommercialEvidenceImageRequest $request, string $session, string $evidenceRequest): JsonResponse
    {
        return response()->json($this->images->prepare($request->user(), $this->access->session($request->user(), $session), $evidenceRequest, $request->validated()));
    }

    /** Upload one JPEG, PNG or WebP image. The server verifies its SHA-256 and visual fingerprint. */
    public function store(StoreCommercialEvidenceImageRequest $request, string $session, string $evidenceRequest): JsonResponse
    {
        return response()->json($this->images->store($request->user(), $this->access->session($request->user(), $session), $evidenceRequest, $request->validated('uploadToken'), $request->file('image')));
    }

    /** Private bytes; authorization and session membership are checked on every read. */
    public function show(Request $request, string $session, string $image): StreamedResponse
    {
        $session = $this->access->session($request->user(), $session);
        $asset = CommercialEvidenceImage::where('business_id', $request->user()->team_id)->whereNull('purged_at')->where('expires_at', '>', now('UTC'))
            ->whereHas('frames.evidenceRequest', fn ($query) => $query->where('live_session_id', $session->id))->findOrFail($image);
        abort_unless(Storage::disk('commercial_evidence')->exists($asset->path), 404);

        return Storage::disk('commercial_evidence')->response($asset->path, $asset->id, ['Content-Type' => $asset->mime_type,
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'], 'inline');
    }
}
