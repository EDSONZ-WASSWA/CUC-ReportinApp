<?php

use App\Models\AuditLog;
use App\Models\Church;
use App\Models\District;
use App\Models\Posting;
use App\Models\User;
use App\Services\Structure\StructureTimeline;
use App\Support\CurrentConference;
use App\Support\Settings\Settings;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/*
 * Phase 8 Churches for an officer (L226, G2): GET /districts/{id} gives the district, its heading
 * pastor (the earliest current district pastor, or none), its pastors and its churches, with the
 * caller's rename rights; officers, the IT admin and the district's own pastors may read it. Officers
 * rename districts and churches and change their type, audited; adding, retiring and the other
 * register fields stay with the IT admin and the district's pastors.
 */

function p8dH(User $user): array
{
    Auth::forgetGuards();
    Settings::instance()->forget();
    StructureTimeline::forget();

    return test()->tokenHeaders($user);
}

function p8dIn(callable $fn): mixed
{
    return app(CurrentConference::class)->within(test()->cuc()->id, $fn);
}

function p8dChurch(District $district, string $name): Church
{
    return p8dIn(fn () => Church::query()->create(['district_id' => $district->id, 'name' => $name, 'type' => 'organised']));
}

/** A current district posting of a new approved account. */
function p8dPastor(District $district, string $position, string $since, ?Church $church = null, string $status = 'approved'): User
{
    $user = test()->makeUser($position === Posting::ASSOCIATE_PASTOR ? 'associate_pastor' : 'district_pastor', null, $position, ['status' => $status]);
    p8dIn(fn () => Posting::query()->create([
        'user_id' => $user->id, 'post_type' => Posting::TYPE_DISTRICT, 'district_id' => $district->id, 'church_id' => $church?->id,
        'position' => $position, 'status' => 'active', 'starts_on' => $since,
    ]));

    return $user;
}

function p8dAudits(string $action, int $subjectId): Collection
{
    return AuditLog::withoutGlobalScopes()->where('action', $action)->where('subject_id', (string) $subjectId)->get();
}

test('the district page: details, the heading pastor, the pastors and the churches (L226.2, L226.4)', function () {
    /** @var TestCase $this */
    $district = $this->district('Makerere');
    $beta = p8dChurch($district, 'Beta Church');
    $alpha = p8dChurch($district, 'Alpha Church');
    $later = p8dPastor($district, Posting::DISTRICT_PASTOR, '2026-03-01');
    $heading = p8dPastor($district, Posting::DISTRICT_PASTOR, '2025-06-01');
    $associate = p8dPastor($district, Posting::ASSOCIATE_PASTOR, '2026-02-01', $alpha);
    p8dPastor($district, Posting::DISTRICT_PASTOR, '2024-01-01', status: 'pending'); // not approved: never listed

    $page = $this->getJson("/api/v1/districts/{$district->id}", p8dH($this->makeUser('president')))->assertOk()->json();
    expect($page['district'])->toMatchArray(['id' => $district->id, 'name' => 'Makerere', 'zone' => 'Central Kampala Zone', 'church_count' => 2])
        ->and($page['zone'])->toMatchArray(['id' => $district->zone_id, 'code' => 'CKZ', 'type' => 'zone'])
        ->and($page['heading_pastor'])->toBe(['user_id' => $heading->id, 'name' => $heading->name, 'phone' => $heading->phone,
            'email' => $heading->email, 'since' => '2025-06-01'])
        ->and(collect($page['pastors'])->pluck('user_id')->all())->toBe([$heading->id, $later->id, $associate->id])
        ->and($page['pastors'][2])->toMatchArray(['position' => 'associate_pastor', 'church' => ['id' => $alpha->id, 'name' => 'Alpha Church'], 'since' => '2026-02-01'])
        ->and($page['pastors'][0]['church'])->toBeNull()
        ->and(collect($page['churches'])->pluck('name')->all())->toBe(['Alpha Church', 'Beta Church'])
        ->and($page['churches'][0])->toHaveKeys(['id', 'name', 'type', 'type_name', 'district_id'])
        ->and(collect($page['meta']['types']['church'])->pluck('key'))->toContain('organised')
        ->and($page['can'])->toBe(['rename' => true, 'rename_churches' => true]);

    // A vacant post: no heading pastor.
    $masaka = $this->getJson('/api/v1/districts/'.$this->district('Masaka')->id, p8dH($this->makeUser('executive_treasurer')))->assertOk()->json();
    expect($masaka['heading_pastor'])->toBeNull()->and($masaka['pastors'])->toBe([])->and($masaka['churches'])->toBe([]);
    expect($beta->id)->toBeInt();
});

test('who may read the district page, and what they may rename (L226.4, G2)', function () {
    /** @var TestCase $this */
    $district = $this->district('Makerere');
    p8dChurch($district, 'Alpha Church');
    $url = "/api/v1/districts/{$district->id}";

    $this->getJson($url, p8dH($this->makeUser('it_admin')))->assertOk()->assertJsonPath('can', ['rename' => true, 'rename_churches' => true]);
    $this->getJson($url, p8dH($this->makeUser('officer_assistant')))->assertOk()->assertJsonPath('can', ['rename' => false, 'rename_churches' => false]);
    $this->getJson($url, p8dH($this->makeUser('district_pastor', $district)))->assertOk()->assertJsonPath('can', ['rename' => false, 'rename_churches' => true]);
    $this->getJson($url, p8dH($this->makeUser('district_pastor', $this->district('Masaka'))))->assertForbidden();
    $director = $this->makeUser('departmental_director');
    $this->postToUnit($director, 'youth_chaplaincy_music');
    $this->getJson($url, p8dH($director))->assertForbidden();
    $this->getJson('/api/v1/districts/999999', p8dH($this->makeUser('president')))->assertNotFound();
});

test('an officer renames a district and a church and changes a church\'s type, audited; adding, retiring and the other fields are refused (L226.3, G2)', function () {
    /** @var TestCase $this */
    $district = $this->district('Makerere');
    $church = p8dChurch($district, 'Alpha Church');
    $president = $this->makeUser('president');
    $h = p8dH($president);

    $this->putJson("/api/v1/districts/{$district->id}", ['name' => 'Makerere North'], $h)->assertOk()->assertJsonPath('district.name', 'Makerere North');
    $audit = p8dAudits('district.update', $district->id)->last();
    expect($audit->user_id)->toBe($president->id)
        ->and($audit->meta)->toMatchArray(['before' => ['name' => 'Makerere'], 'after' => ['name' => 'Makerere North'], 'via' => 'officer']);

    $this->putJson("/api/v1/churches/{$church->id}", ['name' => 'Alpha SDA Church', 'type' => 'company'], p8dH($president))->assertOk()
        ->assertJsonPath('church.name', 'Alpha SDA Church')->assertJsonPath('church.type', 'company');
    expect(p8dAudits('church.update', $church->id)->last()->meta)->toMatchArray(['after' => ['name' => 'Alpha SDA Church', 'type' => 'company'], 'via' => 'officer']);

    // The register's other fields, retiring and adding stay with the IT admin and the district's pastors (D19, G6, G7).
    $this->putJson("/api/v1/churches/{$church->id}", ['name' => 'Alpha', 'active' => true], p8dH($president))->assertForbidden();
    $this->putJson("/api/v1/churches/{$church->id}", ['active' => false], p8dH($president))->assertForbidden();
    $this->putJson("/api/v1/churches/{$church->id}", ['sort' => 3], p8dH($president))->assertForbidden();
    $this->putJson("/api/v1/churches/{$church->id}", ['district_id' => $this->district('Masaka')->id], p8dH($president))->assertForbidden();
    $this->postJson('/api/v1/churches', ['district_id' => $district->id, 'name' => 'Gamma Church', 'type' => 'organised'], p8dH($president))->assertForbidden();
    expect(p8dIn(fn () => Church::query()->where('name', 'Gamma Church')->exists()))->toBeFalse()
        ->and($church->fresh()->retired_on)->toBeNull()
        ->and($church->fresh()->name)->toBe('Alpha SDA Church');

    // Unchanged for the others: the district's pastor maintains its register, a director renames nothing.
    $pastor = $this->makeUser('district_pastor', $district);
    $this->putJson("/api/v1/churches/{$church->id}", ['sort' => 3], p8dH($pastor))->assertOk();
    $this->putJson("/api/v1/districts/{$district->id}", ['name' => 'Makerere South'], p8dH($pastor))->assertForbidden();
    $this->putJson("/api/v1/churches/{$church->id}", ['name' => 'Elsewhere'], p8dH($this->makeUser('district_pastor', $this->district('Masaka'))))
        ->assertForbidden()->assertJsonPath('error.message', 'You can only maintain the register of your own district.');
});
