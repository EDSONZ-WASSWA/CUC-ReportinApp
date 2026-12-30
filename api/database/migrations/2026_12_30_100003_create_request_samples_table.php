<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 10 (L268.2, L270.7, D90): the sampled request log. Every 5xx, every 4xx but 401 and 404,
 * every request over a second and 1 in 20 of the rest, copied from the request lines. Never a body,
 * a header value other than these, an IP address or a token. `conference_id` without a global
 * scope, as audit_logs (L260.3): written outside any conference, read by the system owners only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('request_samples', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('at', 3)->useCurrent();
            $table->char('request_id', 12);
            $table->string('method', 8);
            $table->string('route', 191);
            $table->unsignedSmallInteger('status');
            $table->string('error_code', 60)->nullable();
            $table->unsignedInteger('duration_ms');
            $table->decimal('memory_mb', 7, 1)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('client', 10)->nullable();
            $table->string('app_version', 20)->nullable();
            $table->string('app_build', 40)->nullable();
            $table->string('screen', 100)->nullable();
            $table->string('reason', 8);
            $table->timestamps();
            $table->index('at', 'request_samples_at_index');
            $table->index('request_id', 'request_samples_request_id_index');
            $table->index(['user_id', 'at'], 'request_samples_user_index');
            $table->index(['route', 'at'], 'request_samples_route_index');
            $table->index(['status', 'at'], 'request_samples_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('request_samples');
    }
};
