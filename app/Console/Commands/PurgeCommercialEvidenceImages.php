<?php

namespace App\Console\Commands;

use App\Models\CommercialEvidenceImage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class PurgeCommercialEvidenceImages extends Command
{
    protected $signature = 'commercial:purge-images {--limit=100 : Maximum images per run}';

    protected $description = 'Delete expired private image bytes while retaining evidence associations for audit';

    public function handle(): int
    {
        $count = 0;
        $ids = CommercialEvidenceImage::whereNull('purged_at')->where('expires_at', '<=', now('UTC'))->orderBy('expires_at')->limit(max(1, min(1000, (int) $this->option('limit'))))->pluck('id');
        foreach ($ids as $id) {
            $count += DB::transaction(function () use ($id): int {
                $image = CommercialEvidenceImage::whereKey($id)->lockForUpdate()->firstOrFail();
                if ($image->purged_at || $image->expires_at->isFuture()) {
                    return 0;
                }
                Storage::disk('commercial_evidence')->delete($image->path);
                $image->update(['purged_at' => now('UTC')]);

                return 1;
            });
        }
        $this->info('Purged images: '.$count);

        return self::SUCCESS;
    }
}
