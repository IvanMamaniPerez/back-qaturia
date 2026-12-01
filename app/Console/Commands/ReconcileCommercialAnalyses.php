<?php

namespace App\Console\Commands;

use App\Jobs\InterpretLiveComment;
use App\Models\CommercialAnalysis;
use App\Models\LiveEvent;
use App\Services\CommercialAnalysisService;
use App\Services\CommercialEvidenceService;
use Illuminate\Console\Command;

class ReconcileCommercialAnalyses extends Command
{
    protected $signature = 'commercial:reconcile {--limit=100 : Maximum comments to recover} {--event= : Reprocess one canonical event UUID without capture}';

    protected $description = 'Recover durable commercial analyses and expire optional evidence commands';

    public function handle(CommercialAnalysisService $analyses, CommercialEvidenceService $evidence): int
    {
        $expired = $evidence->reconcile();
        if (! config('commercial.analysis_enabled')) {
            $this->info('Commercial analysis disabled. Expired commands: '.$expired);

            return self::SUCCESS;
        }
        if ($this->option('event')) {
            $event = LiveEvent::where('event_type', 'live.comment.received.v1')->findOrFail($this->option('event'));
            $analyses->reprocess($event);

            return self::SUCCESS;
        }
        $limit = max(1, min(1000, (int) $this->option('limit')));
        $recovered = 0;
        foreach (CommercialAnalysis::whereIn('status', ['queued', 'failed'])->where('updated_at', '<', now('UTC')->subMinute())->orderBy('updated_at')->limit($limit)->get() as $analysis) {
            InterpretLiveComment::dispatch($analysis->business_id, $analysis->id);
            $recovered++;
        }
        foreach (LiveEvent::where('event_type', 'live.comment.received.v1')->whereNotIn('id', CommercialAnalysis::where('analyzer_version', config('commercial.analyzer_version'))->select('live_event_id'))->orderBy('observed_at')->orderBy('id')->limit($limit - $recovered)->get() as $event) {
            $analyses->enqueue($event);
            $recovered++;
        }
        $this->info('Recovered comments: '.$recovered.'; expired commands: '.$expired);

        return self::SUCCESS;
    }
}
