<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Zones (and the station), districts, churches and departments of a conference. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->constrained();
            $table->string('code', 16);
            $table->string('name');
            $table->string('type', 16)->default('zone');
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
            $table->softDeletes();
            $table->unsignedTinyInteger('alive_key')->nullable()->storedAs('if(deleted_at is null, 1, null)');
            $table->unique(['conference_id', 'code', 'alive_key']);
        });

        // District names are unique WITHIN a zone only: "Bunga Central" (KMZ) and "Bunga" (SKZ) coexist.
        // The _ci collation makes the comparison case-insensitive.
        Schema::create('districts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->constrained();
            $table->foreignId('zone_id')->constrained();
            $table->string('name');
            $table->string('status', 16)->default('active');
            $table->timestamps();
            $table->softDeletes();
            $table->unsignedTinyInteger('alive_key')->nullable()->storedAs('if(deleted_at is null, 1, null)');
            $table->unique(['zone_id', 'name', 'alive_key']);
            $table->index('conference_id');
        });

        Schema::create('churches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->constrained();
            $table->foreignId('district_id')->constrained();
            $table->string('name');
            $table->string('type', 16)->default('organised');
            $table->boolean('active')->default(true);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
            $table->softDeletes();
            $table->unsignedTinyInteger('alive_key')->nullable()->storedAs('if(deleted_at is null, 1, null)');
            $table->unique(['district_id', 'name', 'alive_key']);
        });

        Schema::create('departments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->constrained();
            $table->string('key', 64);
            $table->string('name');
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
            $table->softDeletes();
            $table->unsignedTinyInteger('alive_key')->nullable()->storedAs('if(deleted_at is null, 1, null)');
            $table->unique(['conference_id', 'key', 'alive_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('departments');
        Schema::dropIfExists('churches');
        Schema::dropIfExists('districts');
        Schema::dropIfExists('zones');
    }
};
