<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\PriceListItem;
use App\Models\Product;
use App\Services\PriceList\PriceListReader;
use App\Services\PriceList\QuickEditor;
use App\Services\ProductImport\SheetReader;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/** Admin -> Quick edit: change price, salon price, stock and visibility of any product in one list. */
class AdminQuickEditController extends Controller
{
    public function __construct(private QuickEditor $editor) {}

    public function index()
    {
        return ApiResponse::ok($this->editor->overview());
    }

    public function update(Request $request, Product $product)
    {
        $values = $request->validate([
            'price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999'],
            'stylist_price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999'],
            'quantity' => ['sometimes', 'integer', 'min:0', 'max:1000000'],
            'visible' => ['sometimes', 'boolean'],
        ]);

        $product = $this->editor->update($product, $values, $request->user()?->id);

        return ApiResponse::ok($this->freshRow($product));
    }

    public function undo(Product $product)
    {
        $product = $this->editor->undo($product);

        return $product
            ? ApiResponse::ok($this->freshRow($product), 200, null, 'Undone')
            : ApiResponse::error('Nothing to undo for this product.', 422);
    }

    public function uploadList(Request $request, PriceListReader $reader)
    {
        $request->validate(['file' => ['required', 'file', 'max:10240']]);
        $file = $request->file('file');
        $extension = strtolower($file->getClientOriginalExtension());
        if (!in_array($extension, SheetReader::EXTENSIONS, true)) {
            return ApiResponse::error('Use an Excel (.xlsx, .xls) or CSV file. From Numbers: File -> Export To -> Excel.', 422);
        }

        try {
            $rows = $reader->read($file->getRealPath(), $extension);
        } catch (RuntimeException $e) {
            return ApiResponse::error($e->getMessage(), 422);
        }
        if ($rows === []) {
            return ApiResponse::error('The list has no rows with a price.', 422);
        }

        $count = $this->editor->replaceList($rows, $file->getClientOriginalName());

        return ApiResponse::ok(['rows' => $count], 200, null, "{$count} rows loaded");
    }

    /** Pair a price list row with a product, or mark it "not on the site". */
    public function updateListItem(Request $request, PriceListItem $item)
    {
        $values = $request->validate([
            'product_id' => ['sometimes', 'nullable', 'exists:products,id'],
            'status' => ['sometimes', 'nullable', Rule::in(PriceListItem::STATUSES)],
        ]);
        if (!empty($values['product_id'])) {
            // One row per product: a product paired again lets go of its old row.
            PriceListItem::query()->where('product_id', $values['product_id'])->whereKeyNot($item->id)->update(['product_id' => null]);
            $values['status'] = null;
        }
        $item->update($values);

        return ApiResponse::ok($this->editor->listRow($item->fresh()));
    }

    private function freshRow(Product $product): array
    {
        return $this->editor->rowFor($product->fresh());
    }
}
