<?php

namespace App\Jobs;

use App\Services\CommercialAnalysisService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class InterpretLiveComment implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public int $backoff = 5;

    public function __construct(public string $businessId, public string $analysisId)
    {
        $this->afterCommit();
    }

    public function handle(CommercialAnalysisService $analyses): void
    {
        $analyses->process($this->businessId, $this->analysisId);
    }
}
