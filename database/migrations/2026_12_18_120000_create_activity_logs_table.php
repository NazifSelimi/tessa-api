<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What shoppers, salons and admins did on the shop: sign-ins, product views,
 * searches, cart, checkout, invitations and admin changes. Written by the
 * RecordActivity middleware; read in Admin -> Activity. Rows older than
 * config('tessa.activity_log_days') are pruned daily.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            // Random id the shop keeps in the browser, so a guest's steps before
            // signing in can be shown with the account that signed in.
            $table->string('visitor_id', 64)->nullable()->index();
            $table->string('action', 40)->index();
            $table->string('subject_type', 40)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->json('meta')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('created_at')->useCurrent()->index();

            $table->index(['subject_type', 'subject_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_logs');
    }
};
