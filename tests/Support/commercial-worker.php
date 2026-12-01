<?php

use App\Services\CommercialAnalysisService;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['commercial.analysis_enabled' => true, 'commercial.evidence_enabled' => true]);
$input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
echo "ready\n";
flush();
app(CommercialAnalysisService::class)->process($input['business'], $input['analysis']);
echo "completed\n";
