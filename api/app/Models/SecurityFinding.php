<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 10 (L271.2): one finding of security:scan, stored once per rule, subject and window.
 * `conference_id` without a global scope, as audit_logs (L260.3). No soft deletes.
 */
class SecurityFinding extends Model
{
    public const RULES = ['account_failures', 'ip_accounts', 'second_step_locks', 'privileged_new_devices', 'giving_churches', 'reset_pair'];

    protected $guarded = ['id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return ['found_at' => 'datetime', 'reviewed_at' => 'datetime', 'details' => 'array'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by')->withTrashed();
    }
}
