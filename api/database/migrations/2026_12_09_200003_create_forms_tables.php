<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Form definitions (versioned JSON), reporting periods and targets. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('forms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->constrained();
            $table->string('key', 64);
            $table->string('name');
            $table->foreignId('department_id')->nullable()->constrained();
            $table->string('cycle', 16);
            $table->string('subject_level', 16)->default('district');
            $table->json('due_rule')->nullable();
            $table->string('status', 16)->default('draft');
            $table->unsignedBigInteger('current_version_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unsignedTinyInteger('alive_key')->nullable()->storedAs('if(deleted_at is null, 1, null)');
            $table->unique(['conference_id', 'key', 'alive_key']);
        });

        Schema::create('form_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->constrained();
            $table->foreignId('form_id')->constrained();
            $table->unsignedInteger('version');
            $table->json('definition');
            $table->char('checksum', 64);
            $table->timestamp('published_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->softDeletes();
            $table->unsignedTinyInteger('alive_key')->nullable()->storedAs('if(deleted_at is null, 1, null)');
            $table->unique(['form_id', 'version', 'alive_key']);
        });

        Schema::table('forms', function (Blueprint $table) {
            $table->foreign('current_version_id')->references('id')->on('form_versions');
        });
        Schema::table('delegations', function (Blueprint $table) {
            $table->foreign('form_id')->references('id')->on('forms');
        });

        /** One reporting window: a month (1-12), quarter (1-4) or half (1-2), depending on cycle. */
        Schema::create('periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->constrained();
            $table->string('cycle', 16);
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('number');
            $table->date('starts_on');
            $table->date('ends_on');
            $table->date('due_on');
            $table->string('label', 64);
            $table->timestamps();
            $table->softDeletes();
            $table->unsignedTinyInteger('alive_key')->nullable()->storedAs('if(deleted_at is null, 1, null)');
            $table->unique(['conference_id', 'cycle', 'year', 'number', 'alive_key'], 'periods_unique');
        });

        Schema::create('targets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->constrained();
            $table->foreignId('form_id')->constrained();
            $table->string('field_key', 128);
            $table->string('scope_type', 16);
            $table->unsignedBigInteger('scope_id')->nullable();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('quarter')->nullable();
            $table->decimal('value', 20, 4);
            $table->timestamps();
            $table->softDeletes();
            $table->index(['form_id', 'field_key', 'year']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('targets');
        Schema::dropIfExists('periods');
        Schema::table('delegations', fn (Blueprint $table) => $table->dropForeign(['form_id']));
        Schema::table('forms', fn (Blueprint $table) => $table->dropForeign(['current_version_id']));
        Schema::dropIfExists('form_versions');
        Schema::dropIfExists('forms');
    }
};
