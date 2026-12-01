<?php

namespace App\Observers;

use App\Services\CommercialCatalogSearch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use VentureDrake\LaravelCrm\Models\Product;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;

class CommercialCatalogObserver
{
    public function __construct(private CommercialCatalogSearch $catalog) {}

    public function saved(Model $model): void
    {
        if ($model->getAttribute('team_id') && Schema::hasTable('commercial_product_search_entries')) {
            $product = $model instanceof Product ? $model : Product::withoutGlobalScope(BelongsToTeamsScope::class)->where('team_id', $model->getAttribute('team_id'))->whereKey($model->getAttribute('product_id'))->first();
            if ($product) {
                $this->catalog->synchronize($product);
            }
        }
    }

    public function deleted(Model $model): void
    {
        $this->saved($model);
    }

    public function restored(Model $model): void
    {
        $this->saved($model);
    }
}
