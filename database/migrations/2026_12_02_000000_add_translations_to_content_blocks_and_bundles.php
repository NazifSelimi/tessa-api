<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Admin-written text in MK, SQ and EN: {"mk": {"title": ...}, "shq": {...}, "en": {...}}. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['content_blocks', 'bundles'] as $table) {
            if (! Schema::hasColumn($table, 'translations')) {
                Schema::table($table, fn (Blueprint $t) => $t->json('translations')->nullable());
            }
        }
    }

    public function down(): void
    {
        foreach (['content_blocks', 'bundles'] as $table) {
            if (Schema::hasColumn($table, 'translations')) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn('translations'));
            }
        }
    }
};
