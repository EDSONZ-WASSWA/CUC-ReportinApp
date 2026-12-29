<?php

use App\Models\User;
use App\Support\Access;
use App\Support\CurrentConference;
use Database\Seeders\ProposedFormsSeeder;
use Illuminate\Support\Facades\Auth;

/*
 * Phase 11 (L308, the contract): the Sabbath collections analysis (#20) opens to the members of the
 * unit that owns the weekly form, besides the workspace, the district's pastors and its auditors;
 * never to another unit, and never to an IT admin posted there (D37).
 */

function p11aH(User $user): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user);
}

test('the analysis opens to the unit that owns the weekly form, not to another unit or an IT admin (L308)', function () {
    app(CurrentConference::class)->within($this->cuc()->id, fn () => (new ProposedFormsSeeder)->run());
    $district = $this->district('Makerere');
    $url = "/api/v1/treasury/analysis?district={$district->id}&year=2026";

    $member = $this->makeUser('departmental_director');
    $this->getJson($url, p11aH($member))->assertForbidden();
    $this->postToUnit($member, 'executive_treasurer');
    $this->getJson($url, p11aH($member))->assertOk()->assertJsonPath('meta.district.id', $district->id);

    $admin = $this->makeUser(Access::IT_ADMIN);
    $this->postToUnit($admin, 'executive_treasurer');
    $this->getJson($url, p11aH($admin))->assertForbidden();
});
