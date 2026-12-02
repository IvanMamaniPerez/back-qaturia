<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property array<string, mixed>|null $interpretation
 */
class CommercialAnalysis extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    /** Empty means no cache entry; null identifies legacy rows with an untracked key. */
    protected $attributes = ['cache_key' => ''];

    protected $hidden = ['cache_key'];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['interpretation' => 'array', 'active' => 'boolean'];
    }

    /** Caller holds the LIVE session lock in its transaction. */
    public static function createRevision(LiveEvent $event, string $analyzerVersion): self
    {
        return self::create([
            'business_id' => $event->business_id, 'live_session_id' => $event->live_session_id,
            'live_event_id' => $event->id, 'analyzer_version' => $analyzerVersion,
            'revision' => 1 + (int) self::where('business_id', $event->business_id)->where('live_event_id', $event->id)->where('analyzer_version', $analyzerVersion)->max('revision'),
            'status' => 'queued', 'active' => false,
        ]);
    }

    /** Caller holds the LIVE session lock; historical revisions never replace a newer result.
     * @param array<string, mixed> $interpretation */
    public function complete(array $interpretation, ?int $durationMs = null): void
    {
        $siblings = self::where('business_id', $this->business_id)->where('live_event_id', $this->live_event_id);
        $newerCompleted = (clone $siblings)->where('status', 'completed')->where('active', true)
            ->where(fn ($query) => $query->where('created_at', '>', $this->getRawOriginal('created_at'))->orWhere(fn ($query) => $query->where('created_at', $this->getRawOriginal('created_at'))->where('id', '>', $this->id)))->exists();
        if (! $newerCompleted) {
            $siblings->whereKeyNot($this->id)->update(['active' => false]);
        }
        $this->update([
            'status' => 'completed', 'active' => ! $newerCompleted, 'interpretation' => $interpretation,
            'duration_ms' => $durationMs, 'failure_code' => null,
        ]);
    }
}
