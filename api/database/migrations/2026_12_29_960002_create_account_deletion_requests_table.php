<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 9 part 6 (L254.2): a person's request to close their own account, and the IT admin's
 * decision. At most one pending request per account (the generated pending_key).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_deletion_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->nullable()->constrained();
            $table->foreignId('user_id')->constrained('users');
            $table->text('reason');
            $table->string('status', 12)->default('pending');
            $table->foreignId('decided_by')->nullable()->constrained('users');
            $table->timestamp('decided_at')->nullable();
            $table->string('note', 500)->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unsignedTinyInteger('pending_key')->nullable()->storedAs("if(status = 'pending' and deleted_at is null, 1, null)");
            $table->index(['conference_id', 'status'], 'account_deletion_requests_status_index');
            $table->unique(['user_id', 'pending_key'], 'account_deletion_requests_pending_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_deletion_requests');
    }
};
