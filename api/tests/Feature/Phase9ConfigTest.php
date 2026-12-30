<?php

use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\Church;
use App\Models\Currency;
use App\Models\Department;
use App\Models\Form;
use App\Models\Posting;
use App\Models\ReportingPolicy;
use App\Models\SignInLock;
use App\Models\Target;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Auth\SignInLocks;
use App\Support\ConferenceClock;
use App\Support\CurrentConference;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/*
 * Phase 9 part 6, configuration (L248, L249, L250, L254.1, L255, L256.15–L256.17, L261): the
 * policy approval on every route that writes a policy, departments that retire, the settings
 * history, currencies, targets, the overview's queues, the privacy notice and the help contact.
 */

function p9cH(User $user): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user);
}

function p9cDay(int $days): string
{
    return CarbonImmutable::parse(ConferenceClock::today())->addDays($days)->toDateString();
}

function p9cWithin(callable $fn): mixed
{
    return app(CurrentConference::class)->within(test()->cuc()->id, $fn);
}

function p9cApproval(): array
{
    return ['by' => 'Executive Committee', 'reference' => 'EXCOM 2026/41', 'on' => p9cDay(-1)];
}

beforeEach(function () {
    /** @var TestCase $this */
    Notification::fake();
    $this->admin = $this->makeUser('it_admin');
    $this->officer = $this->makeUser('president');
});

// ---------------------------------------------------------------- the policy approval (L256.15, L261)

it('asks every route that writes a policy for its approval, and keeps it on the row and in the audit entry', function () {
    $headers = p9cH($this->admin);
    $body = ['scope' => 'cycle', 'cycle' => 'monthly', 'key' => 'edit_window_hours', 'value' => 24];

    $this->putJson('/api/v1/admin/reporting-policies', $body, $headers)->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
    $this->putJson('/api/v1/admin/reporting-policies', $body + ['approval' => ['by' => 'X', 'reference' => 'R1', 'on' => p9cDay(-1)]], $headers)
        ->assertUnprocessable()->assertJsonPath('error.details.0.field', 'approval.by');
    $this->putJson('/api/v1/admin/reporting-policies', $body + ['approval' => ['by' => 'EXCOM', 'reference' => 'R1', 'on' => p9cDay(1)]], $headers)
        ->assertUnprocessable()->assertJsonPath('error.details.0.field', 'approval.on');
    // L261.2: the send gate's monthly forms are policy too.
    $this->putJson('/api/v1/admin/reporting-policies', ['scope' => 'cycle', 'cycle' => 'quarterly', 'key' => 'send_gate_monthly_forms', 'value' => []], $headers)
        ->assertUnprocessable();
    // The preview needs none.
    $this->postJson('/api/v1/admin/reporting-policies/preview', $body, $headers)->assertOk();

    $saved = $this->putJson('/api/v1/admin/reporting-policies', $body + ['approval' => p9cApproval()], $headers)->assertOk()->json('policy');
    expect($saved['approval'])->toBe(p9cApproval());
    $row = ReportingPolicy::withoutGlobalScope('conference')->findOrFail($saved['id']);
    expect([$row->approved_by, $row->approval_reference, $row->approved_on->toDateString()])->toBe(array_values(p9cApproval()));
    $entry = AuditLog::query()->where('action', 'reporting_policy.update')->where('subject_id', (string) $row->id)->latest('id')->firstOrFail();
    expect($entry->meta['approval'])->toBe(p9cApproval());
    $listed = collect($this->getJson('/api/v1/admin/reporting-policies', $headers)->assertOk()->json('data'))->firstWhere('id', $row->id);
    expect($listed['approval'])->toBe(p9cApproval());

    // The settings shortcuts: the due offset and the reminder days.
    $this->putJson('/api/v1/admin/settings', ['due_offset_days' => 8], $headers)->assertUnprocessable();
    $this->putJson('/api/v1/admin/settings', ['values' => ['org.short_name' => 'P9C']], $headers)->assertOk();
    $this->putJson('/api/v1/admin/settings', ['due_offset_days' => 8, 'reminder_days_before' => [2], 'approval' => p9cApproval()], $headers)
        ->assertOk()->assertJsonPath('settings.due_offset_days', 8);
    $rows = ReportingPolicy::withoutGlobalScope('conference')->where('scope', 'cycle')->whereIn('key', ['due_rule', 'reminders'])
        ->where('note', 'Set on the settings screen')->get();
    expect($rows)->toHaveCount(6)->and($rows->pluck('approved_by')->unique()->all())->toBe(['Executive Committee']);

    // The builder's due offset.
    $form = ['key' => 'p9c_new_q', 'title' => 'P9C NEW QUARTERLY', 'cycle' => 'quarterly', 'subject_level' => 'district', 'due_offset_days' => 10];
    $this->postJson('/api/v1/design/forms', $form, $headers)->assertUnprocessable();
    $this->postJson('/api/v1/design/forms', $form + ['approval' => p9cApproval()], $headers)->assertCreated();
    $due = p9cWithin(fn () => ReportingPolicy::query()->where('scope', 'form')->where('key', 'due_rule')
        ->where('form_id', Form::query()->where('key', 'p9c_new_q')->value('id'))->firstOrFail());
    expect($due->approval_reference)->toBe('EXCOM 2026/41');
    $this->postJson('/api/v1/design/forms', ['key' => 'p9c_other_q', 'title' => 'P9C OTHER', 'cycle' => 'quarterly', 'subject_level' => 'district'], $headers)
        ->assertCreated();
});

// ---------------------------------------------------------------- departments (L248.2)

it('retires and restores a department, refuses one in use or an office, and keeps its history', function () {
    $headers = p9cH($this->admin);
    $made = $this->postJson('/api/v1/admin/departments', ['key' => 'p9c_unit', 'name' => 'P9C Unit'], $headers)->assertCreated()->json('department');
    expect(array_keys($made))->toBe(['id', 'key', 'name', 'kind', 'sort', 'members', 'retired_on'])->and($made['retired_on'])->toBeNull();
    $id = $made['id'];

    $this->putJson("/api/v1/admin/departments/{$id}", ['name' => 'P9C Unit'], $headers)->assertOk();
    $this->putJson("/api/v1/admin/departments/{$id}", ['name' => 'P9C Renamed'], $headers)->assertOk()->assertJsonPath('department.name', 'P9C Renamed');

    $office = p9cWithin(fn () => Department::query()->where('key', 'president')->firstOrFail());
    $this->postJson("/api/v1/admin/departments/{$office->id}/retire", [], $headers)->assertUnprocessable()->assertJsonPath('error.code', 'office_not_retirable');
    $owner = p9cWithin(fn () => Department::query()->where('key', 'youth_chaplaincy_music')->firstOrFail());
    $used = $this->postJson("/api/v1/admin/departments/{$owner->id}/retire", [], $headers)->assertStatus(409)->assertJsonPath('error.code', 'department_in_use');
    expect($used->json('error.details.forms'))->not->toBeEmpty()->and($used->json('error.details'))->toHaveKeys(['members', 'forms']);

    $this->postJson("/api/v1/admin/departments/{$id}/retire", ['on' => p9cDay(-1)], $headers)->assertUnprocessable();
    // From a later date: still listed until then.
    $this->postJson("/api/v1/admin/departments/{$id}/retire", ['on' => p9cDay(3)], $headers)->assertOk()->assertJsonPath('department.retired_on', p9cDay(3));
    expect(collect($this->getJson('/api/v1/admin/departments', $headers)->json('data'))->pluck('id'))->toContain($id);
    $this->postJson("/api/v1/admin/departments/{$id}/retire", [], $headers)->assertOk()->assertJsonPath('department.retired_on', ConferenceClock::today());
    $this->postJson("/api/v1/admin/departments/{$id}/retire", [], $headers)->assertUnprocessable()->assertJsonPath('error.code', 'already_retired');
    expect(collect($this->getJson('/api/v1/admin/departments', $headers)->json('data'))->pluck('id'))->not->toContain($id)
        ->and(collect($this->getJson('/api/v1/admin/departments?include_retired=1', $headers)->json('data'))->firstWhere('id', $id)['retired_on'])
        ->toBe(ConferenceClock::today());

    // A retired unit takes no new posting.
    $member = $this->makeUser('departmental_director');
    $this->postJson("/api/v1/admin/departments/{$id}/members", ['user_id' => $member->id], $headers)
        ->assertUnprocessable()->assertJsonPath('error.code', 'item_retired')->assertJsonPath('error.details.field', 'department_id');

    $this->postJson("/api/v1/admin/departments/{$id}/restore", [], $headers)->assertOk()->assertJsonPath('department.retired_on', null);
    $this->postJson("/api/v1/admin/departments/{$id}/restore", [], $headers)->assertUnprocessable()->assertJsonPath('error.code', 'not_retired');
    $this->postJson("/api/v1/admin/departments/{$id}/members", ['user_id' => $member->id], $headers)->assertCreated();
    // In use now: a current member.
    $this->postJson("/api/v1/admin/departments/{$id}/retire", [], $headers)->assertStatus(409)->assertJsonPath('error.details.members', 1);

    $history = $this->getJson("/api/v1/admin/departments/{$id}/history", $headers)->assertOk()->json('data');
    expect(collect($history)->pluck('action')->all())->toBe(['department.restore', 'department.retire', 'department.retire', 'department.update', 'department.create'])
        ->and($history[0])->toMatchArray(['before' => ['retired_on' => ConferenceClock::today()], 'after' => ['retired_on' => null], 'by' => ['id' => $this->admin->id, 'name' => $this->admin->name]])
        ->and($history[3])->toMatchArray(['before' => ['name' => 'P9C Unit'], 'after' => ['name' => 'P9C Renamed']])
        ->and($history[4])->toMatchArray(['before' => null, 'after' => ['key' => 'p9c_unit', 'name' => 'P9C Unit']]);
    $this->getJson("/api/v1/admin/departments/{$id}/history", p9cH($this->officer))->assertForbidden();
});

// ---------------------------------------------------------------- settings history, currencies (L248.3, L248.4)

it('lists a setting\'s history, logo file names only, and audits currencies before and after', function () {
    $headers = p9cH($this->admin);
    $this->putJson('/api/v1/admin/settings', ['values' => ['org.short_name' => 'P9C']], $headers)->assertOk();
    $this->putJson('/api/v1/admin/settings', ['values' => ['org.short_name' => 'P9C2']], $headers)->assertOk();
    $this->putJson('/api/v1/admin/settings', ['due_offset_days' => 6, 'approval' => p9cApproval()], $headers)->assertOk();
    AuditLogger::record('settings.update', $this->cuc()->id, $this->admin->id, 'conference', $this->cuc()->id,
        ['key' => 'org.logo', 'old' => 'brand/1/old-logo.png', 'new' => 'brand/1/new-logo.png']);

    $page = $this->getJson('/api/v1/admin/settings/history?key=org.short_name', $headers)->assertOk()->json();
    expect($page['meta'])->toMatchArray(['current_page' => 1, 'total' => 2])
        ->and($page['data'][0])->toMatchArray(['key' => 'org.short_name', 'old' => 'P9C', 'new' => 'P9C2', 'applies_from' => null, 'by' => ['id' => $this->admin->id, 'name' => $this->admin->name]]);
    expect($this->getJson('/api/v1/admin/settings/history?key=org.logo', $headers)->json('data.0'))->toMatchArray(['old' => 'old-logo.png', 'new' => 'new-logo.png']);
    // The shortcuts' entries name no key and are not listed.
    expect(collect($this->getJson('/api/v1/admin/settings/history', $headers)->json('data'))->pluck('key')->filter(fn ($k) => $k === '')->all())->toBe([]);
    $this->getJson('/api/v1/admin/settings/history?key=no.such.key', $headers)->assertUnprocessable();

    $default = p9cWithin(fn () => Currency::query()->where('is_default', true)->firstOrFail());
    $this->putJson("/api/v1/admin/currencies/{$default->id}", ['is_default' => false], $headers)
        ->assertUnprocessable()->assertJsonPath('error.code', 'default_currency_required');
    $this->putJson("/api/v1/admin/currencies/{$default->id}", ['decimals' => 5], $headers)->assertUnprocessable();
    $this->putJson("/api/v1/admin/currencies/{$default->id}", ['symbol' => 'Sh', 'decimals' => $default->decimals], $headers)
        ->assertOk()->assertJsonPath('currency.symbol', 'Sh');
    $entry = AuditLog::query()->where('action', 'currency.update')->where('subject_id', (string) $default->id)->sole();
    expect($entry->meta)->toBe(['before' => ['symbol' => $default->symbol], 'after' => ['symbol' => 'Sh']]);
    $this->putJson("/api/v1/admin/currencies/{$default->id}", ['symbol' => 'Sh'], $headers)->assertOk();
    expect(AuditLog::query()->where('action', 'currency.update')->where('subject_id', (string) $default->id)->count())->toBe(1);
});

// ---------------------------------------------------------------- targets (L249)

it('sets church targets of a target column, one per place and period, audited, for the officers only', function () {
    $district = $this->district('Bunga Central');
    $church = p9cWithin(fn () => Church::query()->create(['district_id' => $district->id, 'name' => 'P9C Target Church', 'type' => 'organised']));
    $year = (int) ConferenceClock::now()->year;
    $body = ['form_key' => 'church_tithe_q', 'field_key' => 'quarterly_target', 'scope_type' => 'church', 'scope_id' => $church->id, 'year' => $year, 'quarter' => 1, 'value' => 1500000];

    $this->postJson('/api/v1/admin/targets', $body, p9cH($this->admin))->assertForbidden();
    $headers = p9cH($this->officer);
    $made = $this->postJson('/api/v1/admin/targets', $body, $headers)->assertCreated()->json('target');
    expect($made)->toMatchArray(['scope_type' => 'church', 'scope_id' => $church->id, 'scope_name' => 'P9C Target Church', 'year' => $year, 'quarter' => 1, 'currency' => 'UGX'])
        ->and((float) $made['value'])->toBe(1500000.0);
    $this->postJson('/api/v1/admin/targets', $body, $headers)->assertStatus(409)->assertJsonPath('error.code', 'target_exists')->assertJsonPath('error.details.id', $made['id']);
    $this->postJson('/api/v1/admin/targets', ['quarter' => 2] + $body, $headers)->assertCreated();

    $this->postJson('/api/v1/admin/targets', ['field_key' => 'tithe.total'] + $body, $headers)->assertUnprocessable()->assertJsonPath('error.code', 'target_field_unknown');
    $this->postJson('/api/v1/admin/targets', ['scope_type' => 'district', 'scope_id' => $district->id] + $body, $headers)->assertUnprocessable()->assertJsonPath('error.code', 'target_scope_mismatch');
    $this->postJson('/api/v1/admin/targets', ['scope_id' => 999999, 'quarter' => 3] + $body, $headers)->assertUnprocessable()->assertJsonPath('error.code', 'target_scope_unknown');
    $this->postJson('/api/v1/admin/targets', ['currency' => 'XYZ', 'quarter' => 3] + $body, $headers)->assertUnprocessable()->assertJsonPath('error.code', 'currency_unknown');
    $this->postJson('/api/v1/admin/targets', ['value' => -1, 'quarter' => 3] + $body, $headers)->assertUnprocessable();
    $this->postJson('/api/v1/admin/targets', ['value' => '1.23456', 'quarter' => 3] + $body, $headers)->assertUnprocessable();

    $this->putJson("/api/v1/admin/targets/{$made['id']}", ['year' => $year + 1], $headers)->assertUnprocessable()->assertJsonPath('error.details.0.field', 'year');
    $this->putJson("/api/v1/admin/targets/{$made['id']}", ['value' => 1750000.5], $headers)->assertOk()->assertJsonPath('target.scope_name', 'P9C Target Church');
    $update = AuditLog::query()->where('action', 'target.update')->where('subject_id', (string) $made['id'])->sole();
    expect($update->meta)->toBe(['before' => ['value' => '1500000.0000'], 'after' => ['value' => '1750000.5000']]);
    $create = AuditLog::query()->where('action', 'target.create')->where('subject_id', (string) $made['id'])->sole();
    expect($create->meta['before'])->toBeNull()->and($create->meta['after'])->toMatchArray(['form' => 'church_tithe_q', 'field_key' => 'quarterly_target', 'currency' => 'UGX']);

    $row = collect($this->getJson("/api/v1/admin/targets?form=church_tithe_q&year={$year}", $headers)->assertOk()->json('data'))->firstWhere('id', $made['id']);
    expect($row)->toMatchArray(['currency' => 'UGX', 'scope_name' => 'P9C Target Church']);

    $this->deleteJson("/api/v1/admin/targets/{$made['id']}", [], $headers)->assertOk();
    $delete = AuditLog::query()->where('action', 'target.delete')->where('subject_id', (string) $made['id'])->sole();
    expect($delete->meta['after'])->toBeNull()->and($delete->meta['before']['value'])->toBe('1750000.5000')
        ->and(Target::withoutGlobalScope('conference')->withTrashed()->find($made['id'])->trashed())->toBeTrue();
    // Gone, so it may be set again.
    $this->postJson('/api/v1/admin/targets', $body, $headers)->assertCreated();
});

// ---------------------------------------------------------------- the overview (L250.1, L261.4)

it('gives the overview queues by permission, without the three removed attention items', function () {
    $district = $this->district('Masaka');
    $claimant = $this->makeUser('district_pastor', attributes: ['status' => 'pending']);
    p9cWithin(fn () => Posting::query()->create(['user_id' => $claimant->id, 'post_type' => Posting::TYPE_DISTRICT, 'district_id' => $district->id,
        'position' => 'district_pastor', 'status' => 'pending']));
    User::factory()->create(['conference_id' => $this->cuc()->id, 'status' => 'pending']); // no claim: not a registration
    $locked = $this->makeUser('district_pastor');
    SignInLock::query()->insert(['conference_id' => $locked->conference_id, 'user_id' => $locked->id, 'scope' => SignInLock::IDENTIFIER,
        'key_hash' => SignInLocks::identifierHash((string) $locked->email), 'level' => 1, 'locked_until' => now()->addMinutes(15),
        'last_locked_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    Backup::query()->create(['path' => 'backups/ok.zip', 'size' => 10, 'status' => Backup::SUCCEEDED, 'finished_at' => now()->subDays(3)]);
    Backup::query()->create(['path' => null, 'size' => 0, 'status' => Backup::FAILED, 'finished_at' => now()->subDay()]);

    $body = $this->getJson('/api/v1/admin/overview', p9cH($this->admin))->assertOk()->json();
    expect(array_keys($body['queues']))->toBe(['registrations', 'edit_requests', 'postings_to_fix', 'form_requests', 'interventions', 'backups', 'support_issues', 'locked_accounts', 'deletion_requests'])
        ->and($body['queues']['registrations'])->toBe(1)
        ->and($body['queues']['locked_accounts'])->toBe(1)
        ->and($body['queues']['interventions'])->toBe(['pending' => 0, 'live' => 0])
        ->and($body['queues']['backups']['failed'])->toBeTrue()
        ->and($body['queues']['postings_to_fix'])->toBeInt()
        ->and($body['system']['last_backup_days'])->toBe(3)
        ->and(array_keys($body['attention']))->toBe(['backup_never_downloaded', 'backup_days_since_download']);

    $officer = $this->getJson('/api/v1/admin/overview', p9cH($this->officer))->assertOk()->json();
    expect($officer)->not->toHaveKey('queues')->and($officer)->not->toHaveKey('attention');
});

// ---------------------------------------------------------------- privacy and help (L254.1, L255)

it('publishes the privacy notice and the help contact through the settings', function () {
    $this->getJson('/api/v1/privacy')->assertOk()->assertExactJson(['text' => null, 'updated_at' => null]);
    expect($this->getJson('/api/v1/config')->assertOk()->json('organisation'))
        ->toMatchArray(['help' => ['name' => '', 'phone' => '', 'email' => ''], 'privacy_published' => false]);

    $headers = p9cH($this->admin);
    $groups = collect($this->getJson('/api/v1/admin/settings', $headers)->assertOk()->json('groups'));
    // Phase 11 adds `treasury` and phase 10 (L278) `app` (the store links) before `privacy`, still last (L339.1).
    expect($groups->pluck('key')->all())->toBe(['organisation', 'calendar', 'money', 'languages', 'dashboard', 'session', 'security', 'backups', 'treasury', 'app', 'privacy']);
    $raw = $this->getJson('/api/v1/admin/settings', $headers)->getContent();
    expect($raw)->toContain('"key":"privacy.policy","type":"localized_text","value":{},"default":{}')
        ->and(collect($groups->firstWhere('key', 'organisation')['items'])->pluck('key'))->toContain('help.contact_name', 'help.contact_phone', 'help.contact_email');

    $this->putJson('/api/v1/admin/settings', ['values' => ['privacy.policy' => ['fr' => 'Non']]], $headers)
        ->assertUnprocessable()->assertJsonPath('error.details.0.field', 'values.privacy.policy');
    $this->putJson('/api/v1/admin/settings', ['values' => ['privacy.policy' => ['Only a list']]], $headers)->assertUnprocessable();
    $this->putJson('/api/v1/admin/settings', ['values' => ['privacy.policy' => ['en' => str_repeat('a', 20001)]]], $headers)->assertUnprocessable();
    $this->putJson('/api/v1/admin/settings', ['values' => ['help.contact_email' => 'not-an-email']], $headers)->assertUnprocessable();

    $this->putJson('/api/v1/admin/settings', ['values' => [
        'privacy.policy' => ['en' => "We keep your reports.\nWe never sell them.", 'lg' => ''],
        'help.contact_name' => ' CUC ICT desk ', 'help.contact_phone' => '+256 700 111222', 'help.contact_email' => 'help@example.test',
    ]], $headers)->assertOk();
    Auth::forgetGuards();
    $privacy = $this->getJson('/api/v1/privacy')->assertOk()->json();
    expect($privacy['text'])->toBe(['en' => "We keep your reports.\nWe never sell them.", 'lg' => null])->and($privacy['updated_at'])->not->toBeNull();
    expect($this->getJson('/api/v1/config')->json('organisation'))
        ->toMatchArray(['help' => ['name' => 'CUC ICT desk', 'phone' => '+256 700 111222', 'email' => 'help@example.test'], 'privacy_published' => true]);
    $entry = AuditLog::query()->where('action', 'settings.update')->where('meta->key', 'privacy.policy')->sole();
    expect($entry->meta['old'])->toBe([])->and($entry->meta['new'])->toBe(['en' => "We keep your reports.\nWe never sell them."]);
});
