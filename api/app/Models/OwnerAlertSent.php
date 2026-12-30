<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Phase 10 (L276.6): an owner alert that was sent: its kind, who received it and when; never its content. */
class OwnerAlertSent extends Model
{
    protected $table = 'owner_alerts_sent';

    protected $guarded = ['id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return ['sent_at' => 'datetime'];
    }
}
