<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * L239.4: a device an account has signed in from, by the sha256 of the device id the app keeps.
 * Read at sign-in by the user's id: no tenant scope, like users. No soft deletes, like tokens.
 */
class SignInDevice extends Model
{
    protected $guarded = ['id', 'created_at', 'updated_at'];

    protected $hidden = ['device_id_hash'];

    protected function casts(): array
    {
        return ['first_seen_at' => 'datetime', 'last_seen_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
