<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Who serves where: postings, zone leaders, departmentals, officer assistants, delegations, devices. */
return new class extends Migration
{
    public function up(): void
    {
        /*
         * ONE active district_pastor per district. MySQL has no partial unique index, so the generated
         * active_pastor_district column holds the district id only for an active, live District Pastor
         * posting (NULL otherwise); its unique index makes a second active pastor fail in the database.
         * A claim made at registration is 'pending' and never holds the district.
         */
        Schema::create('postings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->foreignId('district_id')->constrained();
            $table->string('position', 24);
            $table->string('status', 16)->default('pending');
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unsignedBigInteger('active_pastor_district')->nullable()->storedAs(
                "if(position = 'district_pastor' and status = 'active' and deleted_at is null, district_id, null)"
            );
            $table->unique('active_pastor_district');
            $table->index('user_id');
        });

        Schema::create('zone_leaders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->constrained();
            $table->foreignId('zone_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('department_users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->constrained();
            $table->foreignId('department_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->string('role', 16)->default('director');
            $table->timestamps();
            $table->softDeletes();
            $table->unsignedTinyInteger('alive_key')->nullable()->storedAs('if(deleted_at is null, 1, null)');
            $table->unique(['department_id', 'user_id', 'alive_key']);
        });

        Schema::create('officer_assistants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->constrained();
            $table->foreignId('assistant_user_id')->constrained('users');
            $table->foreignId('officer_user_id')->constrained('users');
            $table->json('permissions')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('delegations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->unsignedBigInteger('form_id')->nullable(); // NULL = every form; FK added with the forms table
            $table->string('scope_type', 16);
            $table->unsignedBigInteger('scope_id')->nullable();
            $table->date('expires_on')->nullable();
            $table->foreignId('granted_by')->constrained('users');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index('user_id');
        });

        Schema::create('device_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->nullable()->constrained();
            $table->foreignId('user_id')->constrained();
            $table->string('platform', 16);
            $table->text('token');
            $table->char('token_hash', 64)->unique();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_tokens');
        Schema::dropIfExists('delegations');
        Schema::dropIfExists('officer_assistants');
        Schema::dropIfExists('department_users');
        Schema::dropIfExists('zone_leaders');
        Schema::dropIfExists('postings');
    }
};
