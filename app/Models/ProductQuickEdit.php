<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One field changed on Admin -> Quick edit; changes saved together share a batch. */
class ProductQuickEdit extends Model
{
    protected $fillable = ['product_id', 'user_id', 'batch', 'field', 'old_value', 'new_value', 'undone_at'];

    protected $casts = ['undone_at' => 'datetime'];
}
