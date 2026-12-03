<?php

namespace App\Services\PriceList;

use App\Models\PriceListItem;
use App\Models\Product;
use App\Models\ProductQuickEdit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Admin -> Quick edit: every product with its price, salon price, stock and whether it
 * is on the site, next to the matching price list row. Each save is logged so it can be undone.
 */
class QuickEditor
{
    public const FIELDS = ['price', 'stylist_price', 'quantity', 'visible'];

    /** @return array{products: list<array>, unmatched: list<array>, list: array} */
    public function overview(): array
    {
        $items = PriceListItem::query()->orderBy('id')->get();
        $byProduct = $this->matchItems($items);
        $matchedIds = collect($byProduct)->map(fn (PriceListItem $i) => $i->id)->flip();

        $lastEdits = ProductQuickEdit::query()
            ->whereNull('undone_at')
            ->select('product_id', DB::raw('MAX(id) as id'))
            ->groupBy('product_id')
            ->pluck('id', 'product_id');
        $editTimes = ProductQuickEdit::query()->whereIn('id', $lastEdits->values())->pluck('created_at', 'product_id');

        $products = Product::query()
            ->with(['brand:id,name', 'images' => fn ($q) => $q->orderBy('sort_order')])
            ->orderBy('name')
            ->get()
            ->map(fn (Product $p) => $this->row($p, $byProduct[$p->id] ?? null, $editTimes[$p->id] ?? null))
            ->values()
            ->all();

        $unmatched = $items->reject(fn (PriceListItem $i) => $matchedIds->has($i->id))
            ->map(fn (PriceListItem $i) => $this->listRow($i))
            ->values()
            ->all();

        return [
            'products' => $products,
            'unmatched' => $unmatched,
            'list' => [
                'source' => $items->first()?->source,
                'importedAt' => $items->first()?->created_at?->toIso8601String(),
                'rows' => $items->count(),
            ],
        ];
    }

    /** One product's row, as the list shows it. */
    public function rowFor(Product $product): array
    {
        $product->loadMissing(['brand:id,name', 'images' => fn ($q) => $q->orderBy('sort_order')]);
        $item = $this->matchItems(PriceListItem::query()->orderBy('id')->get())[$product->id] ?? null;
        $last = ProductQuickEdit::query()->where('product_id', $product->id)->whereNull('undone_at')->latest('id')->value('created_at');

        return $this->row($product, $item, $last);
    }

    /** Price list rows by product id: a row paired by hand first, then by product code. */
    private function matchItems(Collection $items): array
    {
        $codes = [];
        Product::query()->select(['id', 'manufacturer_code', 'sku', 'ean'])->each(function (Product $p) use (&$codes) {
            foreach (['manufacturer_code', 'sku', 'ean'] as $field) {
                if ($code = PriceListItem::normalizeCode($p->{$field})) {
                    $codes[$code][] = $p->id;
                }
            }
        });

        $byProduct = [];
        foreach ($items->whereNotNull('product_id') as $item) {
            $byProduct[$item->product_id] = $item;
        }
        foreach ($items->whereNull('product_id') as $item) {
            if ($item->status === 'not_on_site') {
                continue;
            }
            $ids = array_values(array_unique($codes[PriceListItem::normalizeCode($item->code)] ?? []));
            if (count($ids) === 1 && !isset($byProduct[$ids[0]])) {
                $byProduct[$ids[0]] = $item;
            }
        }

        return $byProduct;
    }

    public function row(Product $p, ?PriceListItem $item = null, $lastEditAt = null): array
    {
        $image = $p->images->first();

        return [
            'id' => $p->id,
            'name' => $p->name,
            'brand' => $p->brand?->name,
            'code' => $p->manufacturer_code ?: $p->sku,
            'price' => $p->price !== null ? (float) $p->price : null,
            'stylistPrice' => $p->stylist_price !== null ? (float) $p->stylist_price : null,
            'stock' => (int) $p->quantity,
            'visible' => $p->visibleTo() !== [],
            'audience' => Product::audienceLabel($p->visibleTo()),
            'thumbnail' => $image ? asset('storage/images/' . $image->name) : null,
            'list' => $item ? $this->listRow($item) : null,
            'lastEditAt' => $lastEditAt ? (is_string($lastEditAt) ? $lastEditAt : $lastEditAt->toIso8601String()) : null,
        ];
    }

    public function listRow(PriceListItem $i): array
    {
        return [
            'id' => $i->id,
            'code' => $i->code,
            'name' => $i->name,
            'retail' => $i->retail_price !== null ? (float) $i->retail_price : null,
            'salon' => $i->salon_price !== null ? (float) $i->salon_price : null,
            'status' => $i->status,
            'productId' => $i->product_id,
        ];
    }

    /** Saves the given fields; returns the product row. Nothing is logged for a value that did not change. */
    public function update(Product $product, array $values, ?int $userId): Product
    {
        return DB::transaction(function () use ($product, $values, $userId) {
            $product = Product::query()->lockForUpdate()->findOrFail($product->id);
            $batch = (string) Str::uuid();
            $log = [];

            foreach (['price', 'stylist_price', 'quantity'] as $field) {
                if (!array_key_exists($field, $values)) {
                    continue;
                }
                $old = $product->{$field};
                $new = $values[$field];
                if ($old !== null && $new !== null && (float) $old === (float) $new) {
                    continue;
                }
                $product->{$field} = $new;
                $log[] = [$field, $old, $new];
            }

            if (array_key_exists('visible', $values)) {
                $before = $product->visibleTo();
                if ($values['visible'] && $before === []) {
                    $product->setVisibleTo($this->audiencesBeforeHiding($product) ?? Product::AUDIENCES);
                } elseif (!$values['visible'] && $before !== []) {
                    $product->setVisibleTo([]);
                }
                if ($product->visibleTo() !== $before) {
                    $log[] = ['visible', json_encode($before), json_encode($product->visibleTo())];
                }
            }

            $product->save();

            foreach ($log as [$field, $old, $new]) {
                ProductQuickEdit::create([
                    'product_id' => $product->id,
                    'user_id' => $userId,
                    'batch' => $batch,
                    'field' => $field,
                    'old_value' => $old === null ? null : (string) $old,
                    'new_value' => $new === null ? null : (string) $new,
                ]);
            }

            return $product;
        });
    }

    /** Undoes the newest change on this product. Stock goes back by the difference, so sales since then stay counted. */
    public function undo(Product $product): ?Product
    {
        return DB::transaction(function () use ($product) {
            $last = ProductQuickEdit::query()->where('product_id', $product->id)->whereNull('undone_at')->latest('id')->first();
            if (!$last) {
                return null;
            }
            $product = Product::query()->lockForUpdate()->findOrFail($product->id);
            $edits = ProductQuickEdit::query()->where('batch', $last->batch)->whereNull('undone_at')->get();

            foreach ($edits as $edit) {
                match ($edit->field) {
                    'quantity' => $product->quantity = max(0, (int) $product->quantity - ((int) $edit->new_value - (int) $edit->old_value)),
                    'visible' => $product->setVisibleTo(json_decode((string) $edit->old_value, true) ?: []),
                    default => $product->{$edit->field} = $edit->old_value,
                };
            }
            $product->save();
            ProductQuickEdit::query()->whereIn('id', $edits->pluck('id'))->update(['undone_at' => now()]);

            return $product;
        });
    }

    /** Who could see the product before it was last hidden here, so showing it again restores that. */
    private function audiencesBeforeHiding(Product $product): ?array
    {
        $edit = ProductQuickEdit::query()
            ->where('product_id', $product->id)
            ->where('field', 'visible')
            ->where('new_value', '[]')
            ->latest('id')
            ->first();
        $audiences = $edit ? json_decode((string) $edit->old_value, true) : null;

        return $audiences ?: null;
    }

    /** Replaces the price list with these rows; pairings made by hand carry over to the same code and name. */
    public function replaceList(array $rows, ?string $source): int
    {
        return DB::transaction(function () use ($rows, $source) {
            $kept = PriceListItem::query()
                ->where(fn ($q) => $q->whereNotNull('product_id')->orWhereNotNull('status'))
                ->get()
                ->keyBy(fn (PriceListItem $i) => PriceListItem::normalizeCode($i->code) . '|' . mb_strtolower(trim($i->name)));
            PriceListItem::query()->delete();
            $now = now();
            foreach (array_chunk($rows, 500) as $chunk) {
                PriceListItem::insert(array_map(function ($r) use ($kept, $source, $now) {
                    $old = $kept[PriceListItem::normalizeCode($r['code']) . '|' . mb_strtolower(trim($r['name']))] ?? null;

                    return [...$r, 'product_id' => $old?->product_id, 'status' => $old?->status, 'source' => $source, 'created_at' => $now, 'updated_at' => $now];
                }, $chunk));
            }

            return count($rows);
        });
    }
}
