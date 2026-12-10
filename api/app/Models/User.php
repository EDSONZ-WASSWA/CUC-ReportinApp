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
    use HasApiTokens, HasFactory, SoftDeletes;
    use HasRoles {
        hasPermissionTo as private spatieHasPermissionTo;
    }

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

    public function departmentMemberships(): HasMany
    {
        return $this->hasMany(DepartmentUser::class);
    }

    public function isApproved(): bool
    {
        return $this->status === 'approved';
    }

    /**
     * Officer assistants hold the full role grant, but each officer_assistants row narrows it:
     * a permission passes only when some granting officer's permissions JSON lists it. A null
     * JSON means "the role grant" (default read + export). All other roles are unaffected.
     */
    public function hasPermissionTo($permission, $guardName = null): bool
    {
        if (! $this->spatieHasPermissionTo($permission, $guardName)) {
            return false;
        }
        if (! $this->hasRole(\App\Support\Access::OFFICER_ASSISTANT)) {
            return true;
        }
        $name = $permission instanceof \Spatie\Permission\Contracts\Permission ? $permission->name : (string) $permission;
        $grants = OfficerAssistant::query()->where('assistant_user_id', $this->id)->pluck('permissions');
        if ($grants->isEmpty()) {
            return true; // role assignment alone, before any officer narrows it
        }

        return $grants
            ->flatMap(fn (?array $json) => $json ?? \App\Support\Access::grants()[\App\Support\Access::OFFICER_ASSISTANT])
            ->unique()
            ->contains($name);
    }

    /** Permissions after officer-assistant narrowing — what /me and the app should gate on. */
    public function effectivePermissions(): \Illuminate\Support\Collection
    {
        return $this->getAllPermissions()->pluck('name')
            ->filter(fn (string $name) => $this->hasPermissionTo($name))
            ->values();
    }
}
