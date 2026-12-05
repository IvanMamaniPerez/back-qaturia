<?php

namespace App\Services;

use App\Models\CommercialEvidenceImage;
use App\Models\LiveSession;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\MemcachedStore;
use Illuminate\Cache\NullStore;
use Illuminate\Cache\RedisStore;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class LiveSessionDeletionService
{
    /** The preceding implementation used a fixed 300-second TTL and did not record cache keys. */
    private const LEGACY_CACHE_TTL_SECONDS = 300;

    public function __construct(private LiveSessionIdentityService $identities) {}

    /** @return array{clientSessionId: string, outcome: string, deletedSessionCount: int, deletedImageCount: int} */
    public function delete(User $user, string $clientId): array
    {
        try {
            $previouslyCompleted = DB::transaction(function () use ($user, $clientId): bool {
                $this->identities->lockBusiness($user->team_id);
                $retirement = DB::table('live_session_retirements')->where('business_id', $user->team_id)->where('client_session_id', $clientId)->first();
                if ($retirement) {
                    $this->authorize($user, $retirement->created_by);
                    if ($retirement->completed_at !== null) {
                        return true;
                    }
                }
                $sessions = $this->descendants($user, $clientId);
                foreach ($sessions as $session) {
                    $this->authorize($user, $session->created_by);
                }
                $source = $sessions->firstWhere('client_session_id', $clientId);
                $ownerId = $source->created_by ?? $sessions->first()->created_by ?? $user->id;
                $this->retire($user->team_id, $clientId, $ownerId);
                foreach ($sessions as $session) {
                    $this->retire($user->team_id, $session->client_session_id, $session->created_by);
                }

                return false;
            }, 3);
            if ($previouslyCompleted) {
                return $this->result($clientId, 'already_deleted', 0, 0);
            }

            return DB::transaction(function () use ($user, $clientId): array {
                $this->identities->lockBusiness($user->team_id);
                $retirement = DB::table('live_session_retirements')->where('business_id', $user->team_id)->where('client_session_id', $clientId)->firstOrFail();
                $this->authorize($user, $retirement->created_by);
                if ($retirement->completed_at !== null) {
                    return $this->result($clientId, 'already_deleted', 0, 0);
                }
                $sessions = $this->descendants($user, $clientId);
                foreach ($sessions as $session) {
                    $this->authorize($user, $session->created_by);
                }
                $ids = $sessions->pluck('id')->all();
                $clientIds = $sessions->pluck('client_session_id')->push($clientId)->unique()->all();
                $analyses = DB::table('commercial_analyses')->whereIn('live_session_id', $ids);
                if ((clone $analyses)->whereNull('cache_key')->exists()) {
                    $safeAfter = CarbonImmutable::parse($retirement->retired_at, 'UTC')->addSeconds(max(self::LEGACY_CACHE_TTL_SECONDS, (int) config('commercial.cache_ttl_seconds')));
                    if ($safeAfter->isFuture()) {
                        abort(503, 'LIVE_LEGACY_CACHE_EXPIRING', ['Retry-After' => (string) max(1, (int) ceil(now('UTC')->diffInSeconds($safeAfter)))]);
                    }
                    $this->clearExpiredLegacyCache();
                }
                foreach ((clone $analyses)->whereNotNull('cache_key')->where('cache_key', '!=', '')->distinct()->pluck('cache_key') as $key) {
                    Cache::forget($key);
                    if (Cache::has($key)) {
                        throw new \RuntimeException('SESSION_CACHE_CLEANUP_FAILED');
                    }
                }
                $requests = DB::table('commercial_evidence_requests')->whereIn('live_session_id', $ids)->pluck('id')->all();
                $imageIds = DB::table('commercial_evidence_frames')->whereIn('evidence_request_id', $requests)->distinct()->pluck('image_id')->all();
                $images = CommercialEvidenceImage::where('business_id', $user->team_id)->whereIn('id', $imageIds)->orderBy('id')->lockForUpdate()->get();
                $exclusive = [];
                foreach ($images as $image) {
                    if (DB::table('commercial_evidence_frames')->where('image_id', $image->id)->whereNotIn('evidence_request_id', $requests)->exists()) {
                        continue;
                    }
                    if (! Storage::disk('commercial_evidence')->delete($image->path)) {
                        throw new \RuntimeException('SESSION_IMAGE_CLEANUP_FAILED');
                    }
                    $exclusive[] = $image->id;
                }
                $events = DB::table('live_events')->whereIn('live_session_id', $ids)->pluck('id')->all();
                $connectors = DB::table('live_connectors')->whereIn('live_session_id', $ids)->pluck('id')->all();
                $analysisIds = (clone $analyses)->pluck('id')->all();
                DB::table('commercial_evidence_frames')->whereIn('evidence_request_id', $requests)->delete();
                DB::table('commercial_evidence_requests')->whereIn('id', $requests)->delete();
                DB::table('commercial_evidence_images')->whereIn('id', $exclusive)->delete();
                DB::table('commercial_analysis_feedback')->whereIn('analysis_id', $analysisIds)->delete();
                DB::table('commercial_recommendation_decisions')->where('business_id', $user->team_id)->whereIn('live_session_id', $ids)->delete();
                DB::table('commercial_demand_signals')->whereIn('live_session_id', $ids)->delete();
                DB::table('commercial_analyses')->whereIn('id', $analysisIds)->delete();
                DB::table('commercial_device_capabilities')->whereIn('live_connector_id', $connectors)->delete();
                DB::table('live_comment_states')->whereIn('live_event_id', $events)->delete();
                DB::table('live_event_receipts')->whereIn('live_event_id', $events)->delete();
                DB::table('live_coverage_intervals')->whereIn('live_session_id', $ids)->delete();
                DB::table('live_events')->whereIn('id', $events)->delete();
                DB::table('live_connectors')->whereIn('id', $connectors)->delete();
                DB::table('live_sessions')->whereIn('id', $ids)->delete();
                DB::table('live_session_retirements')->where('business_id', $user->team_id)->whereIn('client_session_id', $clientIds)->update(['completed_at' => now('UTC')]);

                return $this->result($clientId, $sessions->isEmpty() ? 'absent' : 'deleted', $sessions->count(), count($exclusive));
            });
        } catch (HttpException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);
            abort(503, 'LIVE_SESSION_CLEANUP_FAILED', ['Retry-After' => '5']);
        }
    }

    /** Expired database cache rows retain bytes until pruned. Never flush unrelated or live entries. */
    private function clearExpiredLegacyCache(): void
    {
        $store = Cache::getStore();
        if ($store instanceof DatabaseStore) {
            $table = config('cache.stores.'.Cache::getDefaultDriver().'.table');
            if (! is_string($table) || $table === '') {
                throw new \RuntimeException('LEGACY_CACHE_REQUIRES_TARGETED_CLEANUP');
            }
            $prefix = $store->getPrefix().'commercial:';
            $store->getConnection()->table($table)->whereRaw('substr(key, 1, ?) = ?', [strlen($prefix), $prefix])
                ->where('expiration', '<=', now('UTC')->getTimestamp())->delete();

            return;
        }
        if (! $store instanceof RedisStore && ! $store instanceof ArrayStore && ! $store instanceof MemcachedStore && ! $store instanceof NullStore) {
            throw new \RuntimeException('LEGACY_CACHE_REQUIRES_TARGETED_CLEANUP');
        }
    }

    /** Called under the business identity lock; every session is locked before retirement or cleanup.
     * @return Collection<int, LiveSession> */
    private function descendants(User $user, string $clientId): Collection
    {
        $clients = [$clientId];
        do {
            $before = count($clients);
            $clients = array_values(array_unique([...$clients, ...LiveSession::where('business_id', $user->team_id)->whereIn('source_client_session_id', $clients)->pluck('client_session_id')->all()]));
        } while (count($clients) > $before);

        return LiveSession::where('business_id', $user->team_id)->whereIn('client_session_id', $clients)->orderBy('id')->lockForUpdate()->get();
    }

    private function retire(string $businessId, string $clientId, string $ownerId): void
    {
        DB::table('live_session_retirements')->insertOrIgnore(['business_id' => $businessId, 'client_session_id' => $clientId, 'created_by' => $ownerId, 'retired_at' => now('UTC')]);
    }

    private function authorize(User $user, string $creatorId): void
    {
        abort_unless($creatorId === (string) $user->id || (string) $user->business->owner_user_id === (string) $user->id, 404, 'LIVE_SESSION_NOT_ACCESSIBLE');
    }

    /** @return array{clientSessionId: string, outcome: string, deletedSessionCount: int, deletedImageCount: int} */
    private function result(string $clientId, string $outcome, int $sessions, int $images): array
    {
        return ['clientSessionId' => $clientId, 'outcome' => $outcome, 'deletedSessionCount' => $sessions, 'deletedImageCount' => $images];
    }
}
