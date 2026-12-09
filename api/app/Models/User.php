<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

/**
 * Not tenant-scoped by a global scope: sign-in must find an account before any conference is known,
 * and the Platform Owner has none. Services scope user queries to the conference explicitly.
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasRoles, SoftDeletes;

    public const STATUSES = ['pending', 'approved', 'rejected', 'deactivated'];

    protected $guarded = ['id', 'conference_key', 'alive_key', 'created_at', 'updated_at', 'deleted_at'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'lite_look' => 'boolean',
            'must_change_password' => 'boolean',
            'policy_accepted_at' => 'datetime',
            'last_login_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    public function conference(): BelongsTo
    {
        return $this->belongsTo(Conference::class);
    }

    public function postings(): HasMany
    {
        return $this->hasMany(Posting::class);
    }

    public function zoneLeaderships(): HasMany
    {
        return $this->hasMany(ZoneLeader::class);
    }

    public function delegations(): HasMany
    {
        return $this->hasMany(Delegation::class);
    }

    public function isApproved(): bool
    {
        return $this->status === 'approved';
    }
}
