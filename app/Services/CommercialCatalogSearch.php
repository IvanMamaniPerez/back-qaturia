<?php

namespace App\Services;

use App\Models\Business;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use VentureDrake\LaravelCrm\Models\Product;
use VentureDrake\LaravelCrm\Models\ProductVariation;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;

class CommercialCatalogSearch
{
    public function __construct(private CommercialTextNormalizer $normalizer) {}

    public function reindex(string $businessId): void
    {
        DB::transaction(function () use ($businessId): void {
            Business::whereKey($businessId)->lockForUpdate()->firstOrFail();
            DB::table('commercial_product_search_entries')->where('business_id', $businessId)->delete();
            $this->products($businessId)
                ->orderBy('id')->chunkById(100, function ($products) use ($businessId): void {
                    foreach ($products as $product) {
                        $this->indexProduct($product, $businessId);
                    }
                });
        });
    }

    public function synchronize(Product $product): void
    {
        $businessId = $product->getAttribute('team_id');
        if (! $businessId) {
            return;
        }
        DB::transaction(function () use ($product, $businessId): void {
            Business::whereKey($businessId)->lockForUpdate()->firstOrFail();
            DB::table('commercial_product_search_entries')->where('business_id', $businessId)->where('product_id', $product->id)->delete();
            $current = $this->products($businessId)->whereKey($product->id)->first();
            if ($current) {
                $this->indexProduct($current, $businessId);
            }
        });
    }

    /** @param list<array<string, mixed>> $references */
    public function referencesAreCurrent(string $businessId, array $references): bool
    {
        foreach ($references as $reference) {
            $product = $this->products($businessId)->where('external_id', $reference['productId'])->first();
            if (! $product || ($reference['variationId'] !== null && ! $this->variations($businessId)->where('product_id', $product->id)->where('external_id', $reference['variationId'])->exists())) {
                return false;
            }
        }

        return true;
    }

    /** @return Builder<Product> */
    public function products(string $businessId): Builder
    {
        return Product::withoutGlobalScope(BelongsToTeamsScope::class)->where('team_id', $businessId)->active();
    }

    /** @return Builder<ProductVariation> */
    public function variations(string $businessId): Builder
    {
        return ProductVariation::withoutGlobalScope(BelongsToTeamsScope::class)->where('team_id', $businessId)->active()->where('published', true);
    }

    private function indexProduct(Product $product, string $businessId): void
    {
        $aliases = [$product->getAttribute('name'), ...config('commercial.business_overrides.'.$businessId.'.aliases.'.$product->getAttribute('external_id'), [])];
        $entries = [];
        foreach ($aliases as $alias) {
            $search = $this->normalizer->normalize($alias, $businessId)['searchText'];
            if ($search !== '') {
                $entries['product:'.$search] = ['business_id' => $businessId, 'product_id' => $product->id, 'variation_id' => null, 'alias_search' => $search];
            }
        }
        foreach ($this->variations($businessId)->where('product_id', $product->id)->orderBy('id')->get() as $variation) {
            $search = $this->normalizer->normalize($variation->getAttribute('name'), $businessId)['searchText'];
            if ($search !== '') {
                $entries['variation:'.$variation->id] = ['business_id' => $businessId, 'product_id' => $product->id, 'variation_id' => $variation->id, 'alias_search' => $search];
            }
        }
        if ($entries !== []) {
            DB::table('commercial_product_search_entries')->insert(array_values($entries));
        }
    }

    /** @param array<string, mixed> $interpretation
     * @return array<string, mixed> */
    public function resolve(string $businessId, array $interpretation): array
    {
        if ($interpretation['productStatus'] === 'NOT_APPLICABLE') {
            return $interpretation;
        }
        $tokens = array_column($interpretation['tokens'], 'source');
        $products = $this->products($businessId)
            ->whereNotNull('code')->whereIn('code', $tokens)->orderBy('id')->limit(10)->get();
        $references = [];
        $ambiguousCode = $products->groupBy('code')->contains(fn ($group): bool => $group->count() > 1);
        foreach ($products as $product) {
            $negative = count(array_filter($interpretation['entities'], fn (array $entity): bool => $entity['type'] === 'PRODUCT_CODE' && $entity['sourceText'] === $product->getAttribute('code') && $entity['polarity'] === 'negative')) > 0;
            $references[] = ['productId' => $product->getAttribute('external_id'), 'variationId' => null, 'status' => $ambiguousCode ? 'CONFLICTING_EVIDENCE' : ($negative ? 'SUGGESTED' : 'EXPLICIT_CONFIRMED'), 'origin' => 'catalog', 'match' => 'exact_code', 'polarity' => $negative ? 'negative' : 'positive'];
        }
        if ($references === []) {
            $search = $interpretation['searchText'];
            $entries = DB::table('commercial_product_search_entries')->where('business_id', $businessId)
                ->whereRaw((DB::getDriverName() === 'pgsql' ? 'strpos' : 'instr')."(?, ' ' || alias_search || ' ') > 0", [' '.$search.' '])->orderBy('id')->limit(20)->get();
            $match = 'exact_alias';
            if ($entries->isEmpty() && DB::getDriverName() === 'pgsql') {
                $query = implode(' ', array_column(array_filter($interpretation['entities'], fn (array $entity): bool => in_array($entity['type'], ['PRODUCT_CATEGORY', 'PRODUCT_NAME'], true)), 'normalizedValue'));
                $query = $query !== '' ? $query : $search;
                $entries = DB::table('commercial_product_search_entries')->where('business_id', $businessId)
                    ->whereRaw("alias_tsv @@ websearch_to_tsquery('spanish', ?) OR alias_search % ?", [$query, $query])
                    ->orderByRaw("ts_rank_cd(alias_tsv, websearch_to_tsquery('spanish', ?)) DESC, similarity(alias_search, ?) DESC", [$query, $query])
                    ->orderBy('id')->limit(10)->get();
                $match = 'lexical_candidate';
            }
            $currentProducts = $this->products($businessId)->whereIn('id', $entries->pluck('product_id'))->get()->keyBy('id');
            $currentVariations = $this->variations($businessId)->whereIn('id', $entries->pluck('variation_id')->filter())->get()->keyBy('id');
            foreach ($entries as $entry) {
                $product = $currentProducts->get($entry->product_id);
                $variation = $entry->variation_id ? $currentVariations->get($entry->variation_id) : null;
                if (! $product || ($entry->variation_id && (! $variation || $variation->getAttribute('product_id') !== $product->id))) {
                    continue;
                }
                $references[] = ['productId' => $product->getAttribute('external_id'), 'variationId' => $variation?->getAttribute('external_id'), 'status' => $match === 'exact_alias' && ! in_array('negative', array_column($interpretation['entities'], 'polarity'), true) ? 'EXPLICIT_CONFIRMED' : 'SUGGESTED', 'origin' => 'catalog', 'match' => $match, 'polarity' => 'positive'];
            }
        }
        $unique = [];
        foreach ($references as $reference) {
            $unique[$reference['productId'].':'.$reference['variationId']] = $reference;
        }
        $references = array_values($unique);
        if (count($references) > 1 && $products->isEmpty()) {
            $references = array_map(fn (array $reference): array => [...$reference, 'status' => 'SUGGESTED'], $references);
        }
        $interpretation['productReferences'] = $references;
        if ($references !== []) {
            $allConfirmed = count(array_filter($references, fn (array $reference): bool => $reference['status'] !== 'EXPLICIT_CONFIRMED')) === 0;
            $interpretation['productStatus'] = in_array('CONFLICTING_EVIDENCE', array_column($references, 'status'), true) ? 'CONFLICTING_EVIDENCE' : ($allConfirmed ? 'EXPLICIT_CONFIRMED' : 'SUGGESTED');
            $interpretation['uncertainty'] = $interpretation['productStatus'] === 'CONFLICTING_EVIDENCE' ? 'conflicting' : ($allConfirmed ? null : 'unresolved');
            $interpretation['reasonCodes'] = [$allConfirmed ? 'CATALOG_EXACT_MATCH' : 'CATALOG_CANDIDATES_ONLY'];
        }

        return $interpretation;
    }

    public function revision(string $businessId): string
    {
        $productsTable = (new Product)->getTable();
        $entries = $this->products($businessId)->join('commercial_product_search_entries as entries', $productsTable.'.id', '=', 'entries.product_id')
            ->where('entries.business_id', $businessId)->orderBy('entries.product_id')->orderBy('entries.variation_id')->orderBy('entries.alias_search')
            ->select('entries.product_id', 'entries.variation_id', 'entries.alias_search', $productsTable.'.code')->toBase()->get();

        return hash('sha256', json_encode($entries, JSON_THROW_ON_ERROR));
    }
}
