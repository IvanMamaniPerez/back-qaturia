<?php

namespace App\Services;

use App\Models\Business;
use App\Models\LiveSession;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class LiveSessionIdentityService
{
    /** Serialize identity creation/retirement, without blocking PostgreSQL FK key-share locks. */
    public function lockBusiness(string $businessId): void
    {
        Business::whereKey($businessId)->lock(DB::getDriverName() === 'pgsql' ? 'for no key update' : true)->firstOrFail();
    }

    public function retired(LiveSession $session): bool
    {
        return DB::table('live_session_retirements')->where('business_id', $session->business_id)->where('client_session_id', $session->client_session_id)->exists();
    }

    /** Call after acquiring the session lock; a fresh query observes a retirement committed while waiting. */
    public function assertActive(LiveSession $session): void
    {
        abort_if($this->retired($session), 410, 'LIVE_SESSION_RETIRED');
    }

    /** @param array<string, mixed> $data */
    public function create(User $user, array $data): LiveSession
    {
        return DB::transaction(function () use ($user, $data): LiveSession {
            $this->lockBusiness($user->team_id);
            $this->assertAvailable($user, $data['clientSessionId']);
            $existing = LiveSession::where('business_id', $user->team_id)->where('client_session_id', $data['clientSessionId'])->first();
            if ($existing) {
                abort_unless($existing->platform === $data['platform'] && $existing->source_room_id === $data['sourceRoomId']
                    && $existing->source_client_session_id === ($data['sourceClientSessionId'] ?? null), 409, 'SESSION_IDENTITY_CONFLICT');

                return $existing;
            }
            $this->assertClaimOwner($user, $data['clientSessionId']);
            $ancestor = $data['sourceClientSessionId'] ?? null;
            $visited = [$data['clientSessionId']];
            while ($ancestor !== null) {
                abort_if(in_array($ancestor, $visited, true), 409, 'LIVE_SESSION_SOURCE_CYCLE');
                $visited[] = $ancestor;
                $this->assertAvailable($user, $ancestor);
                $this->assertClaimOwner($user, $ancestor);
                $source = LiveSession::where('business_id', $user->team_id)->where('client_session_id', $ancestor)->first();
                abort_if($source && $source->created_by !== $user->id, 404, 'LIVE_SESSION_NOT_ACCESSIBLE');
                $ancestor = $source?->source_client_session_id;
            }

            return LiveSession::create([
                'business_id' => $user->team_id, 'client_session_id' => $data['clientSessionId'], 'created_by' => $user->id,
                'source_client_session_id' => $data['sourceClientSessionId'] ?? null,
                'platform' => $data['platform'], 'source_room_id' => $data['sourceRoomId'],
                'creator' => $data['creator'] ?? null, 'initial_creator' => $data['creator'] ?? null,
                'title' => $data['title'] ?? null, 'initial_title' => $data['title'] ?? null, 'status' => 'initialized',
            ]);
        }, 3);
    }

    private function assertAvailable(User $user, string $clientId): void
    {
        $retired = DB::table('live_session_retirements')->where('business_id', $user->team_id)->where('client_session_id', $clientId)->first();
        if ($retired) {
            abort_unless($retired->created_by === $user->id || (string) $user->business->owner_user_id === (string) $user->id, 404, 'LIVE_SESSION_NOT_ACCESSIBLE');
            abort(410, 'LIVE_SESSION_RETIRED');
        }
    }

    /** A replay can claim an unsynchronized source identity only for its own creator. */
    private function assertClaimOwner(User $user, string $clientId): void
    {
        abort_if(LiveSession::where('business_id', $user->team_id)->where('source_client_session_id', $clientId)->where('created_by', '!=', $user->id)->exists(), 404, 'LIVE_SESSION_NOT_ACCESSIBLE');
    }
}
