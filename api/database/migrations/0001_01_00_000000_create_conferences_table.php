<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Runs before the users table: users.conference_id references it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conferences', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug', 64);
            $table->string('logo_path')->nullable();
            $table->json('theme')->nullable();
            $table->string('default_language', 8)->default('en');
            $table->string('default_currency', 8)->default('UGX');
            $table->json('structure_labels')->nullable();
            $table->json('settings')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->string('status', 16)->default('active');
            $table->timestamps();
            $table->softDeletes();
            $table->unsignedTinyInteger('alive_key')->nullable()->storedAs('if(deleted_at is null, 1, null)');
            $table->unique(['slug', 'alive_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conferences');
    }
};
