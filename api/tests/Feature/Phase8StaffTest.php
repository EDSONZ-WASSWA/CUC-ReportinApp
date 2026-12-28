<?php

use App\Models\Church;
use App\Models\District;
use App\Models\Posting;
use App\Models\User;
use App\Services\Structure\StructureTimeline;
use App\Support\CurrentConference;
use App\Support\Settings\Settings;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/*
 * Phase 8 Staff (L227, G4): every approved account of the conference, treasurers included, with
 * name, roles, postings (each naming its zone, district, church and unit), phone and email and
 * nothing more; filtered by zone, district, role and search; a page at a time with `meta`.
 */

function p8fH(User $user): array
{
    Auth::forgetGuards();
    Settings::instance()->forget();
    StructureTimeline::forget();

    return test()->tokenHeaders($user);
}

function p8fIn(callable $fn): mixed
{
    return app(CurrentConference::class)->within(test()->cuc()->id, $fn);
}

function p8fTreasurer(District $district, string $churchName): array
{
    $church = p8fIn(fn () => Church::query()->create(['district_id' => $district->id, 'name' => $churchName, 'type' => 'organised']));
    $treasurer = test()->makeUser('church_treasurer', null, 'church_treasurer', ['name' => 'Treasurer of '.$churchName]);
    p8fIn(fn () => Posting::query()->create([
        'user_id' => $treasurer->id, 'post_type' => Posting::TYPE_CHURCH, 'church_id' => $church->id,
        'position' => Posting::CHURCH_TREASURER, 'status' => 'active', 'starts_on' => now()->subDay()->toDateString(),
    ]));

    return [$church, $treasurer];
}

test('staff lists every approved account with its named postings, and nothing more (L227.1, L227.2, D19, D39)', function () {
    /** @var TestCase $this */
    $makerere = $this->district('Makerere');
    [$church, $treasurer] = p8fTreasurer($makerere, 'Alpha Church');
    $pastor = $this->makeUser('district_pastor', $makerere, 'district_pastor', ['name' => 'Pastor Makerere']);
    $this->makeUser('district_pastor', $makerere, 'district_pastor', ['name' => 'Pastor Pending', 'status' => 'pending']);
    $president = $this->makeUser('president', null, 'district_pastor', ['name' => 'The President']);

    $res = $this->getJson('/api/v1/staff?per_page=200', p8fH($president))->assertOk()->json();
    $rows = collect($res['data'])->keyBy('id');
    expect($rows->has($treasurer->id))->toBeTrue()
        ->and($rows->pluck('name'))->not->toContain('Pastor Pending')
        ->and(array_keys($rows[$treasurer->id]))->toBe(['id', 'name', 'roles', 'postings', 'phone', 'email'])
        ->and($rows[$treasurer->id]['roles'])->toBe(['church_treasurer'])
        ->and($rows[$treasurer->id]['postings'][0])->toBe([
            'post_type' => 'church', 'position' => 'church_treasurer', 'target' => 'Alpha Church',
            'zone' => ['id' => $makerere->zone_id, 'name' => 'Central Kampala Zone'],
            'district' => ['id' => $makerere->id, 'name' => 'Makerere'],
            'church' => ['id' => $church->id, 'name' => 'Alpha Church'],
            'unit' => null,
        ])
        ->and($rows[$pastor->id]['postings'][0])->toMatchArray(['post_type' => 'district', 'district' => ['id' => $makerere->id, 'name' => 'Makerere'],
            'zone' => ['id' => $makerere->zone_id, 'name' => 'Central Kampala Zone'], 'church' => null, 'unit' => null])
        ->and($rows[$president->id]['postings'][0]['unit'])->toMatchArray(['key' => 'president'])
        ->and($rows[$president->id]['postings'][0]['zone'])->toBeNull()
        ->and($res['meta'])->toMatchArray(['current_page' => 1, 'per_page' => 200, 'total' => $rows->count()]);
});

test('staff filters by zone, district and role, and pages (L227.2, G4)', function () {
    /** @var TestCase $this */
    $makerere = $this->district('Makerere');
    $masaka = $this->district('Masaka');
    [, $treasurer] = p8fTreasurer($makerere, 'Alpha Church');
    [, $other] = p8fTreasurer($masaka, 'Gamma Church');
    $pastor = $this->makeUser('district_pastor', $makerere);
    $leader = $this->makeUser('zone_leader');
    $this->postToZone($leader, $makerere->zone_id);
    $secretary = $this->makeUser('executive_secretary');
    $get = fn (string $query) => collect($this->getJson('/api/v1/staff?'.$query, p8fH($secretary))->assertOk()->json('data'))->pluck('id');

    expect($get("district={$makerere->id}")->sort()->values()->all())->toBe(collect([$treasurer->id, $pastor->id])->sort()->values()->all())
        ->and($get("zone={$makerere->zone_id}")->sort()->values()->all())->toBe(collect([$treasurer->id, $pastor->id, $leader->id])->sort()->values()->all())
        ->and($get("zone={$masaka->zone_id}")->all())->toBe([$other->id])
        ->and($get('role=church_treasurer')->sort()->values()->all())->toBe(collect([$treasurer->id, $other->id])->sort()->values()->all())
        ->and($get("role=church_treasurer&district={$masaka->id}")->all())->toBe([$other->id])
        ->and($get('search=Gamma')->all())->toBe([$other->id]);

    $this->getJson('/api/v1/staff?role=system_owner', p8fH($secretary))->assertStatus(422)->assertJsonPath('error.details.0.field', 'role');
    $this->getJson('/api/v1/staff?role=bishop', p8fH($secretary))->assertStatus(422);
    $this->getJson('/api/v1/staff?per_page=201', p8fH($secretary))->assertStatus(422);
    $this->getJson('/api/v1/staff?zone=999999', p8fH($secretary))->assertNotFound();
    $this->getJson('/api/v1/staff?district=999999', p8fH($secretary))->assertNotFound();
    $this->getJson("/api/v1/staff?zone={$masaka->zone_id}&district={$makerere->id}", p8fH($secretary))->assertStatus(422)
        ->assertJsonPath('error.code', 'district_not_in_zone');

    // Pages of 2, by name: every account once.
    $first = $this->getJson('/api/v1/staff?per_page=2', p8fH($secretary))->assertOk()->json();
    $total = $first['meta']['total'];
    expect($first['data'])->toHaveCount(2)
        ->and($first['meta'])->toMatchArray(['current_page' => 1, 'per_page' => 2, 'last_page' => (int) ceil($total / 2)]);
    $ids = collect(range(1, $first['meta']['last_page']))
        ->flatMap(fn (int $page) => $this->getJson("/api/v1/staff?per_page=2&page={$page}", p8fH($secretary))->assertOk()->json('data'))
        ->pluck('id');
    expect($ids)->toHaveCount($total)->and($ids->unique())->toHaveCount($total);
    // The default page is 50.
    expect($this->getJson('/api/v1/staff', p8fH($secretary))->assertOk()->json('meta.per_page'))->toBe(50);
});
