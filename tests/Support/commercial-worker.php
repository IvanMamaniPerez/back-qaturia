<?php

use App\Models\LiveSession;
use App\Models\User;
use App\Services\CommercialAnalysisService;
use App\Services\CommercialEvidenceImageService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\UploadedFile;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['commercial.analysis_enabled' => true, 'commercial.evidence_enabled' => true]);
$input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
echo "ready\n";
flush();
if (isset($input['uploadToken'])) {
    config(['filesystems.disks.commercial_evidence.root' => $input['storageRoot']]);
    app(CommercialEvidenceImageService::class)->store(
        User::findOrFail($input['user']), LiveSession::findOrFail($input['session']),
        $input['request'], $input['uploadToken'], new UploadedFile($input['imagePath'], 'capture.png', null, null, true),
    );
} else {
    app(CommercialAnalysisService::class)->process($input['business'], $input['analysis']);
}
echo "completed\n";
