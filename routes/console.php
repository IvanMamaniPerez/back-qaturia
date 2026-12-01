<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('commercial:purge-images --limit=100')->everyMinute()->withoutOverlapping(2);

Schedule::command('commercial:reconcile --limit=100')->everyMinute()->withoutOverlapping(2)->when(fn (): bool => (bool) config('commercial.analysis_enabled') || (bool) config('commercial.evidence_enabled'));
