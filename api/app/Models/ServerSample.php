<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Phase 10 (L268.5): one sample of the server's load, memory and disks. Platform-wide; pruned after 400 days. */
class ServerSample extends Model
{
    protected $guarded = ['id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'at' => 'datetime', 'load_1' => 'float', 'load_5' => 'float', 'load_15' => 'float',
            'memory_total_mb' => 'integer', 'memory_available_mb' => 'integer', 'disks' => 'array',
            'database_bytes' => 'integer', 'storage_app_bytes' => 'integer',
        ];
    }
}
