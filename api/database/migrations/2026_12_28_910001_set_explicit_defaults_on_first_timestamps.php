<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * L257.5: on MariaDB with `explicit_defaults_for_timestamp` off, the first NOT NULL timestamp of a
 * table that names no default gets `DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP`, so any
 * update of the row, a soft delete included, rewrote these four columns. Each is redefined with an
 * explicit default and no ON UPDATE; each stays NOT NULL, as it was. The values already stored are
 * not changed. Frozen constants (no app code).
 */
return new class extends Migration
{
    /** table => column; every one NOT NULL today. */
    private const COLUMNS = [
        'submission_signoffs' => 'signed_at',
        'submission_receipts' => 'received_at',
        'form_version_approvals' => 'decided_at',
        'revoked_tokens' => 'revoked_at',
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as $table => $column) {
            Schema::table($table, function (Blueprint $blueprint) use ($column) {
                $blueprint->timestamp($column)->useCurrent()->change();
            });
        }
    }

    /**
     * Nothing: putting the old definition back would bring back the rewrite on update, which is the
     * fault this migration removes.
     */
    public function down(): void {}
};
