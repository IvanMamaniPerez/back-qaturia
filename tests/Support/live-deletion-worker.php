<?php

use App\Models\LiveSession;
use App\Models\User;
use App\Services\CommercialAnalysisService;
use App\Services\LiveIngestionService;
use App\Services\LiveSessionDeletionService;
use App\Services\LiveSessionIdentityService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Symfony\Component\HttpKernel\Exception\HttpException;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['commercial.analysis_enabled' => true]);
$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
echo "ready\n";
flush();
try {
    $user = User::findOrFail($input['user']);
    match ($input['operation']) {
        'delete' => app(LiveSessionDeletionService::class)->delete($user, $input['client']),
        'create' => app(LiveSessionIdentityService::class)->create($user, $input['data']),
        'process' => app(CommercialAnalysisService::class)->process($user->team_id, $input['analysis']),
        'ingest' => app(LiveIngestionService::class)->ingest($user, LiveSession::findOrFail($input['session']), [$input['envelope']]),
    };
    echo "completed\n";
} catch (ModelNotFoundException) {
    echo "retired\n";
} catch (HttpException $exception) {
    if (! in_array($exception->getStatusCode(), [404, 410], true)) {
        throw $exception;
    }
    echo "retired\n";
}
