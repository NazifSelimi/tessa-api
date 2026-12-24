<?php

namespace App\Services;

use App\Models\Product;
use App\Models\User;
use App\Support\SearchWords;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Builder;
use Exception;


class ProductService
{
    public const LOW_STOCK_THRESHOLD = 3;

    /* ===================================================== */
    /* INDEX (WITH FILTERING SUPPORT)                        */
    /* ===================================================== */

    /**
     * Storefront/admin catalogue query used by both listing controllers.
     * Relations here are the data ProductResource needs; keep additions aligned
     * with that DTO to avoid N+1 queries or silent response-field regressions.
     */
    public function paginate(array $filters = [], int $perPage = 20, ?User $viewer = null)
    {
        $relations = [
            'brand',
            'category',
            'translations',
            'images',
            'sale',
            'hairTypes',
            'hairConcerns',
            'catalogCollections',
        ];

        if ($viewer?->isAdmin()) {
            $relations[] = 'collectionAssignments';
        }

        $query = Product::query()
            ->with($relations);

        $this->applyVisibilityFilter($query, $viewer);
        $this->applyFilters($query, $filters);

        // Shop browsing shows a colour line once, for admins too (they browse the shop
        // as a salon or shopper); a search or shades=all still lists single shades.
        $lines = empty($filters['search']) && ($filters['shades'] ?? null) !== 'all'
            ? $this->colourLineSummaries($filters, $viewer)
            : collect();

        if ($lines->isNotEmpty()) {
            $query->where(fn (Builder $card) => $card
                ->whereNull('products.product_family_id')
                ->orWhereIn('products.id', $lines->pluck('id')));
            $query->with('productFamily');
        }

        $page = $query->paginate($perPage);

        foreach ($page->items() as $product) {
            if ($line = $lines->get($product->product_family_id)) {
                $product->setAttribute('shade_count', $line['count']);
                $product->setAttribute('shade_preview', $line['preview']);
            }
        }

        return $page;
    }

    /**
     * For each colour line with shades matching the listing: the first shade
     * (the line's card), how many shades match and a few swatches to preview.
     */
    private function colourLineSummaries(array $filters, ?User $viewer): \Illuminate\Support\Collection
    {
        $query = Product::query()->whereNotNull('products.product_family_id');
        $this->applyVisibilityFilter($query, $viewer);
        $this->applyFilters($query, $filters);

        return $query->reorder()
            ->select(['products.id', 'products.product_family_id', 'products.shade_sort_order', 'products.swatch_image'])
            ->get()
            ->groupBy('product_family_id')
            ->map(function ($shades) {
                $shades = $shades->sortBy([['shade_sort_order', 'asc'], ['id', 'asc']])->values();

                return [
                    'id' => $shades->first()->id,
                    'count' => $shades->count(),
                    'preview' => $shades->map(fn (Product $shade) => $shade->swatchUrl())->filter()->take(5)->values()->all(),
                ];
            });
    }

    /* ===================================================== */
    /* SHOW SINGLE                                           */
    /* ===================================================== */

    /**
     * Hydrates the detail-screen aggregate with the same relations expected by
     * ProductResource. Visibility is intentionally checked by the caller.
     */
    public function find(Product $product, ?User $viewer = null): Product
    {
        $product->load([
            'brand',
            'category',
            'translations',
            'images',
            'sale',
            'hairTypes',
            'hairConcerns',
            'catalogCollections',
            'productFamily',
        ]);

        // Other shades of the same colour line, limited to what this viewer may buy.
        if ($product->product_family_id) {
            $query = Product::query()->where('product_family_id', $product->product_family_id);
            $this->applyVisibilityFilter($query, $viewer);

            $shades = $query
                ->orderByRaw('shade_sort_order IS NULL, shade_sort_order')
                ->orderBy('name')
                ->get(['id', 'name', 'shade_code', 'shade_name', 'swatch_image', 'quantity', 'product_family_id']);

            $product->setRelation('shades', $shades);
        }

        return $product;
    }

    /**
     * Central visibility rule for public catalogue endpoints. Staff roles may
     * inspect stylist-only catalogue rows; a normal authenticated user may not.
     */
    public function canView(Product $product, ?User $viewer = null): bool
    {
        return $product->isAvailableTo($viewer);
    }

    /* ===================================================== */
    /* CREATE                                                */
    /* ===================================================== */

    public function create(array $data): Product
    {
        return DB::transaction(function () use ($data) {

            $product = Product::create($this->extractProductData($data));

            $this->handleTranslations($product, $data);
            $this->handleSale($product, $data);
            $this->handleImage($product, $data);
            $this->syncHairProfile($product, $data);

            return $this->find($product);
        });
    }

    /* ===================================================== */
    /* UPDATE                                                */
    /* ===================================================== */

    public function update(Product $product, array $data): Product
    {
        return DB::transaction(function () use ($product, $data) {

            $product->update($this->extractProductData($data));

            $this->handleTranslations($product, $data);
            $this->handleSale($product, $data);
            $this->handleImage($product, $data);
            $this->syncHairProfile($product, $data);

            return $this->find($product);
        });
    }

    /* ===================================================== */
    /* DELETE                                                */
    /* ===================================================== */

    public function delete(Product $product): void
    {
        DB::transaction(function () use ($product) {

            $product->translations()->delete();
            $product->images()->delete();
            $product->sale()->delete();

            $product->delete();
        });
    }

    /* ===================================================== */
    /* RELATED PRODUCTS                                      */
    /* ===================================================== */

    public function related(Product $product, int $limit = 3, ?User $viewer = null)
    {
        $query = Product::with(['brand', 'images', 'catalogCollections'])
            ->where('category_id', $product->category_id)
            ->where('id', '!=', $product->id)
            ->limit($limit);

        $this->applyVisibilityFilter($query, $viewer);

        return $query->get();
    }

    /* ===================================================== */
    /* LATEST                                                */
    /* ===================================================== */

    public function latest(int $limit = 3, ?User $viewer = null)
    {
        $query = Product::with(['images', 'sale', 'catalogCollections'])
            ->latest()
            ->limit($limit);

        $this->applyVisibilityFilter($query, $viewer);

        return $query->get();
    }

    /* ===================================================== */
    /* SEARCH                                                */
    /* ===================================================== */

    public function search(string $query, int $limit = 10, ?User $viewer = null)
    {
        $builder = Product::query()
            ->with(['brand', 'category', 'translations', 'images', 'sale', 'catalogCollections'])
            ->limit($limit);

        $this->applySearch($builder, $query);

        $this->applyVisibilityFilter($builder, $viewer);

        return $builder->get();
    }

    /* ===================================================== */
    /* PRODUCTS ON SALE                                      */
    /* ===================================================== */

    /**
     * Currently has no in-repository caller. Retain only if a scheduled job or
     * external consumer depends on it; otherwise remove it with a regression
     * test rather than allowing a second, undocumented sale-query contract.
     */
    public function activeSales()
    {
        return Product::whereHas('sale', function ($query) {
            $query->where('start_date', '<=', now())
                ->where('end_date', '>=', now());
        })
            ->with(['sale', 'images', 'catalogCollections'])
            ->get();
    }

    /* ===================================================== */
    /* STOCK CONTROL                                         */
    /* ===================================================== */

    public function reduceStock(Product $product, int $quantity): void
    {
        if (!$product->inStock($quantity)) {
            throw new Exception('Insufficient stock.');
        }

        $product->decrement('quantity', $quantity);
    }

    /* ===================================================== */
    /* PRICE RESOLUTION                                      */
    /* ===================================================== */

    public function resolvePrice(Product $product, bool $isStylist = false): float
    {
        return $product->resolvePrice($isStylist);
    }

    /* ===================================================== */
    /* PRIVATE METHODS                                       */
    /* ===================================================== */

    private function extractProductData(array $data): array
    {
        return collect($data)->only([
            'name',
            'brand_id',
            'category_id',
            'quantity',
            'price',
            'stylist_price',
            'cost_price',
            'stylist_only',
            'visible_to_guests',
            'visible_to_customers',
            'visible_to_stylists',
        ])->toArray();
    }

    private function handleTranslations(Product $product, array $data): void
    {
        if (!isset($data['translations']) || !is_array($data['translations'])) {
            return;
        }

        $translations = $data['translations'];

        // Accept either [{ locale, description }] or { en: "...", mk: "..." } input.
        if (array_keys($translations) !== range(0, count($translations) - 1)) {
            $translations = collect($translations)
                ->map(fn ($description, $locale) => [
                    'locale' => $locale,
                    'description' => $description,
                ])
                ->values()
                ->all();
        }

        foreach ($translations as $translation) {
            if (!isset($translation['locale'])) {
                continue;
            }

            $description = $translation['description'] ?? null;

            if ($description === null || $description === '') {
                $product->translations()->where('locale', $translation['locale'])->delete();
                continue;
            }

            $product->translations()->updateOrCreate(
                ['locale' => $translation['locale']],
                ['description' => $description]
            );
        }
    }

    private function applyVisibilityFilter(Builder $query, ?User $viewer = null): void
    {
        $query->availableTo($viewer);
    }

    private function handleSale(Product $product, array $data): void
    {
        if (!isset($data['sale'])) {
            return;
        }

        if (empty($data['sale'])) {
            $product->sale()->delete();
            return;
        }

        $product->sale()->updateOrCreate(
            ['product_id' => $product->id],
            $data['sale']
        );
    }

    private function handleImage(Product $product, array $data): void
    {
        if (isset($data['image_assets']) && is_array($data['image_assets'])) {
            $product->images()->get()->each->delete();

            foreach ($data['image_assets'] as $asset) {
                $product->images()->create($asset);
            }

            return;
        }

        if (!isset($data['image'])) {
            return;
        }

        $product->images()->get()->each->delete();

        $product->images()->create([
            'name' => $data['image']
        ]);
    }

    private function syncHairProfile(Product $product, array $data): void
    {
        if (array_key_exists('hair_type_ids', $data)) {
            $product->hairTypes()->sync($data['hair_type_ids'] ?? []);
        }

        if (array_key_exists('hair_concern_ids', $data)) {
            $product->hairConcerns()->sync($data['hair_concern_ids'] ?? []);
        }
    }

    /**
     * Every word must match the product name, its brand or its category, so
     * "7.1 fanola" finds Fanola's 7.1 shade and "mask botugen" finds the mask.
     * Macedonian and Albanian words also match their English catalogue word.
     */
    private function applySearch(Builder $query, string $text): void
    {
        foreach (SearchWords::parse($text) as $alternatives) {
            $patterns = array_map(fn (string $word) => '%' . addcslashes($word, '%_\\') . '%', $alternatives);
            $anyOf = fn (string $column) => function (Builder $match) use ($patterns, $column) {
                foreach ($patterns as $pattern) {
                    $match->orWhere($column, 'like', $pattern);
                }
            };

            $query->where(fn (Builder $match) => $match
                ->where($anyOf('products.name'))
                ->orWhereHas('brand', fn (Builder $brand) => $brand->where($anyOf('name')))
                ->orWhereHas('category', fn (Builder $category) => $category->where($anyOf('name'))));
        }
    }

    private function applyFilters(Builder $query, array $filters): void
    {
        if (!empty($filters['brand_id'])) {
            $query->where('brand_id', $filters['brand_id']);
        }

        if (!empty($filters['category_id'])) {
            $query->where('category_id', $filters['category_id']);
        }

        if (!empty($filters['category_ids'])) {
            $query->whereIn('category_id', array_map('intval', explode(',', $filters['category_ids'])));
        }

        if (!empty($filters['collection'])) {
            $query->whereHas('catalogCollections', function (Builder $collectionQuery) use ($filters) {
                $collectionQuery->where('product_collections.slug', $filters['collection']);
            });
        }

        if (!empty($filters['min_price'])) {
            $query->where('products.price', '>=', $filters['min_price']);
        }

        if (!empty($filters['max_price'])) {
            $query->where('products.price', '<=', $filters['max_price']);
        }

        if (!empty($filters['search'])) {
            $this->applySearch($query, (string) $filters['search']);
        }

        if (!empty($filters['on_sale'])) {
            $query->whereHas('sale', function ($q) {
                $q->where('start_date', '<=', now())
                    ->where('end_date', '>=', now());
            });
        }

        if (!empty($filters['in_stock'])) {
            $query->where('products.quantity', '>', 0);
        }

        // Admin work queue; other viewers never receive products in review.
        if (($filters['review'] ?? null) === 'in_review') {
            $query->whereNot(fn (Builder $ready) => $ready->readyForSale());
        } elseif (($filters['review'] ?? null) === 'ready') {
            $query->readyForSale();
        }

        if (($filters['price_status'] ?? null) === 'missing') {
            $query->where(fn (Builder $q) => $q->where('products.price', '<=', 0)
                ->orWhereNull('products.price')
                ->orWhere('products.stylist_price', '<=', 0)
                ->orWhereNull('products.stylist_price'));
        }

        match ($filters['stock'] ?? null) {
            'low' => $query->whereBetween('products.quantity', [1, self::LOW_STOCK_THRESHOLD]),
            'out' => $query->where('products.quantity', '<=', 0),
            default => null,
        };

        // Admin filter on who a product is shown to.
        match ($filters['visibility'] ?? null) {
            'hidden' => $query->where('products.visible_to_guests', false)
                ->where('products.visible_to_customers', false)
                ->where('products.visible_to_stylists', false),
            'limited' => $query->where(fn (Builder $q) => $q->where('products.visible_to_guests', false)
                ->orWhere('products.visible_to_customers', false)
                ->orWhere('products.visible_to_stylists', false)),
            'everyone' => $query->where('products.visible_to_guests', true)
                ->where('products.visible_to_customers', true)
                ->where('products.visible_to_stylists', true),
            'guests', 'customers', 'stylists' => $query->where('products.visible_to_' . $filters['visibility'], true),
            default => null,
        };

        // Sorting — use database-driven sort_priority on categories
        $sort = $filters['sort'] ?? 'name_asc';

        if (!isset($filters['category_id'])) {
            $query->join('categories', 'products.category_id', '=', 'categories.id')
                  ->orderBy('categories.sort_priority', 'asc')
                  ->select('products.*');
        }

        match ($sort) {
            'name_desc'  => $query->orderBy('products.name', 'desc'),
            'price_asc'  => $query->orderBy('products.price', 'asc'),
            'price_desc' => $query->orderBy('products.price', 'desc'),
            'newest'     => $query->orderBy('products.created_at', 'desc'),
            // Older storefront clients use this value. Products have no
            // featured column, so newest is the stable, honest fallback.
            'featured'   => $query->orderBy('products.created_at', 'desc'),
            default      => $query->orderBy('products.name', 'asc'),
        };
    }
}
