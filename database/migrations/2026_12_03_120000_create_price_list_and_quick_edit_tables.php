<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Quick edit (Admin -> Quick edit):
 * - price_list_items: the supplier price list last uploaded (code, name, retail, salon price),
 *   shown next to each product so the admin can take its price with one click.
 * - product_quick_edits: every change made on that page (old and new value), so it can be undone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('price_list_items', function (Blueprint $t) {
            $t->id();
            $t->string('code')->nullable()->index();
            $t->string('name');
            $t->decimal('retail_price', 10, 2)->nullable();
            $t->decimal('salon_price', 10, 2)->nullable();
            // Set when the admin pairs a row whose code is not on any product.
            $t->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            // null = to look at, 'not_on_site' = the shop does not sell it, 'ignored' = leave it.
            $t->string('status', 16)->nullable();
            $t->string('source')->nullable();
            $t->timestamps();
        });

        Schema::create('product_quick_edits', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->uuid('batch')->index();
            $t->string('field', 32);
            $t->text('old_value')->nullable();
            $t->text('new_value')->nullable();
            $t->timestamp('undone_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_quick_edits');
        Schema::dropIfExists('price_list_items');
    }
};
