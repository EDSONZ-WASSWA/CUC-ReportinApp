<?php

namespace Tests;

use App\Models\Conference;
use App\Models\District;
use App\Models\Posting;
use App\Models\User;
use App\Support\CurrentConference;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Spatie\Permission\PermissionRegistrar;

abstract class TestCase extends BaseTestCase
{
    /** With RefreshDatabase the seed runs once, after the migrations; each test then rolls back its own changes. */
    protected $seed = true;

    protected function cuc(): Conference
    {
        return Conference::query()->where('slug', 'cuc')->firstOrFail();
    }

    protected function district(string $name, ?string $zoneCode = null): District
    {
        return District::withoutGlobalScope('conference')
            ->where('name', $name)
            ->when($zoneCode, fn ($q) => $q->whereHas('zone', fn ($z) => $z->withoutGlobalScope('conference')->where('code', $zoneCode)))
            ->firstOrFail();
    }

    /** An approved CUC user with one role, optionally posted (active) to a district. */
    protected function makeUser(string $role, ?District $district = null, string $position = 'district_pastor', array $attributes = []): User
    {
        $conference = $this->cuc();
        $user = User::factory()->create(['conference_id' => $conference->id, ...$attributes]);

        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($conference->id);
        $user->assignRole($role);
        $registrar->setPermissionsTeamId(null);

        if ($district) {
            app(CurrentConference::class)->within($conference->id, fn () => Posting::query()->create([
                'user_id' => $user->id, 'district_id' => $district->id, 'position' => $position,
                'status' => 'active', 'starts_on' => now()->toDateString(),
            ]));
        }

        return $user;
    }

    /** @return array<string, string> */
    protected function tokenHeaders(User $user): array
    {
        return ['Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken, 'Accept' => 'application/json'];
    }
}
