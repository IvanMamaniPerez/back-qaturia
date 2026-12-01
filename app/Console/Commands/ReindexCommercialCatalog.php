<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Services\CommercialCatalogSearch;
use Illuminate\Console\Command;

class ReindexCommercialCatalog extends Command
{
    protected $signature = 'commercial:reindex-catalog {business : Business UUID}';

    protected $description = 'Rebuild tenant-scoped lexical catalog entries from existing CRM products';

    public function handle(CommercialCatalogSearch $catalog): int
    {
        $business = Business::findOrFail($this->argument('business'));
        $catalog->reindex($business->id);
        $this->info('Catalog search index rebuilt.');

        return self::SUCCESS;
    }
}
