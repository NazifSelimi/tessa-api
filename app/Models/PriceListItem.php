<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One row of the supplier price list shown on Admin -> Quick edit. */
class PriceListItem extends Model
{
    public const STATUSES = ['not_on_site', 'ignored'];

    protected $fillable = ['code', 'name', 'retail_price', 'salon_price', 'product_id', 'status', 'source'];

    protected $casts = [
        'retail_price' => 'decimal:2',
        'salon_price' => 'decimal:2',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** Codes compare without spaces, case or a trailing ".0" a spreadsheet adds to numbers. */
    public static function normalizeCode(mixed $code): ?string
    {
        $code = trim((string) $code);
        $code = preg_replace('/\.0+$/', '', $code);
        $code = mb_strtolower(preg_replace('/\s+/u', ' ', $code));

        return $code === '' ? null : $code;
    }
}
