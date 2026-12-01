<?php

namespace App\Console\Commands;

use App\Services\CommercialAnalysisService;
use App\Services\CommercialEvaluationRunner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

class EvaluateCommercialCorpus extends Command
{
    protected $signature = 'commercial:evaluate {--text= : Interpret one comment without persistence} {--dataset= : Annotated JSON corpus; defaults to synthetic v1}';

    protected $description = 'Evaluate commercial text without LIVE events, capture commands, messages or quota effects';

    public function handle(CommercialAnalysisService $analyses, CommercialEvaluationRunner $runner): int
    {
        if ($this->option('text') !== null) {
            Validator::make(['text' => $this->option('text')], ['text' => ['required', 'string', 'max:4000']])->validate();
            $result = $analyses->evaluate($this->option('text'));
        } else {
            $path = $this->option('dataset') ?: base_path('tests/Fixtures/commercial-v1.json');
            $contents = file_get_contents($path);
            if ($contents === false) {
                $this->error('DATASET_UNREADABLE');

                return self::FAILURE;
            }
            $dataset = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
            Validator::make($dataset, [
                'datasetVersion' => ['required', 'string'], 'reviewStatus' => ['required', 'string'],
                'items' => ['required', 'array', 'min:1'], 'items.*.id' => ['required', 'string', 'distinct'],
                'items.*.text' => ['required', 'string', 'max:4000'], 'items.*.intents' => ['required', 'array'],
                'items.*.productStatus' => ['required', 'string'], 'items.*.evidenceDecision' => ['required', 'string'],
            ])->validate();
            $result = $runner->run($dataset);
        }
        $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
