<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('users', 'apple_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('apple_id')->nullable()->after('facebook_id');
                $table->unique('apple_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'apple_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropUnique('users_apple_id_unique');
                $table->dropColumn('apple_id');
            });
        }
    }
};
