<?php

use App\Forms\Definition;
use App\Models\Church;
use App\Models\District;
use App\Models\Period;
use App\Models\SubmissionRow;
use App\Models\User;
use App\Services\SubmissionService;
use App\Support\CurrentConference;
use Illuminate\Support\Facades\Auth;

/*
 * L174, L186: one rule, the server's, for a church row's status: the required columns that are
 * neither calculated nor read-only count (carry-forward ones too); all filled is `filled`, some is
 * `in_progress`, none is `not_started`; a table with no such column is filled once any writable
 * cell holds a value. Every save records the rows of a church_monthly report, the report shows
 * them as `church_rows`, and a send names the churches still to fill.
 */

function p6rH(User $user): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user);
}

/** @return list<array<string, mixed>> the columns of a seeded form's section */
function p6rColumns(string $formKey, string $section): array
{
    $definition = new Definition(json_decode((string) file_get_contents(database_path("forms/{$formKey}.json")), true));

    return $definition->columnsOf(collect($definition->sections())->firstWhere('key', $section));
}

/** Every required cell of a church_monthly row. */
function p6rMonthRow(): array
{
    return [
        'memberships' => 100, 'ss_membership' => 80, 'tithe_ytd' => 500, 'offering_ytd' => 200, 'kireka_ytd' => 0,
        'camp_offering_ytd' => 0, 'camp_expense_ytd' => 0, 'tithe_returners' => 40, 'offering_returners' => 30,
        'small_groups' => 5, 'baptisms_ytd' => 2,
    ];
}

test('one rule for a church row: required writable cells with carry-forward ones, any cell where none is required (L186)', function () {
    $status = fn (array $columns, array $cells) => SubmissionService::churchRowStatus($columns, $cells)['status'];

    $monthly = p6rColumns('church_monthly', 'stats');
    expect($status($monthly, []))->toBe('not_started')
        ->and($status($monthly, ['memberships' => 0]))->toBe('in_progress') // a typed 0 is a value
        ->and($status($monthly, ['memberships' => '']))->toBe('not_started')
        ->and($status($monthly, p6rMonthRow()))->toBe('filled')
        // Calculated, read-only and optional cells do not count while required ones exist.
        ->and($status($monthly, ['stats_reports' => 3, 'dept_reports' => 2, 'lessons_next_qtr' => 4]))->toBe('not_started')
        ->and(SubmissionService::churchRowStatus($monthly, ['memberships' => 1])['pct'])->toBe(round(100 / 11, 2));

    // The carried membership (3c, carry_forward) is one of the cells to fill.
    $stats = p6rColumns('secretary_stats_q', 'stats');
    $row = ['3a' => 1, '3b' => 1, '4a' => 0, '4b' => 0, '4c' => 0, '4d' => 0, '5a' => 0, '5b' => 0, '5c' => 0, '5d' => 0, '5e' => 0, '16a' => 0, '16b' => 0];
    expect(collect($stats)->firstWhere('key', '3c'))->toMatchArray(['required' => true, 'carry_forward' => true])
        ->and($status($stats, $row))->toBe('in_progress')
        ->and($status($stats, $row + ['3c' => 100]))->toBe('filled');

    // No required column: filled once any writable cell holds a value (before, never).
    $remittances = p6rColumns('monthly_financial', 'remittances');
    expect(collect($remittances)->where('required', true)->all())->toBe([])
        ->and($status($remittances, []))->toBe('not_started')
        ->and($status($remittances, ['total' => 0]))->toBe('not_started') // calculated
        ->and($status($remittances, ['tithe' => 0]))->toBe('filled')
        ->and(SubmissionService::churchRowStatus($remittances, ['kah' => 1500])['pct'])->toBe(100.0);
});

test('every save records the church rows, the report shows them, and a send names the churches still to fill (L174)', function () {
    $district = District::withoutGlobalScope('conference')->orderBy('id')->firstOrFail();
    [$alpha, $beta] = app(CurrentConference::class)->within($this->cuc()->id, fn () => [
        Church::query()->create(['district_id' => $district->id, 'name' => 'Row Alpha Church', 'type' => 'organised']),
        Church::query()->create(['district_id' => $district->id, 'name' => 'Row Beta Church', 'type' => 'organised']),
    ]);
    $pastor = $this->makeUser('district_pastor', $district);
    $november = Period::withoutGlobalScope('conference')->where('cycle', 'monthly')->where('year', 2026)->where('number', 11)->firstOrFail();

    $draft = $this->postJson("/api/v1/forms/church_monthly/periods/{$november->id}/draft", [], p6rH($pastor))->assertSuccessful()->json('submission');
    $id = $draft['id'];
    $rowKeys = array_values(array_filter(array_keys($draft['answers']['stats']), fn ($k) => str_starts_with((string) $k, 'church_')));
    expect($rowKeys)->toContain('church_'.$alpha->id, 'church_'.$beta->id);
    $save = function (array $cells) use ($id, $pastor) {
        $answers = [];
        $paths = [];
        foreach ($cells as $rowKey => $values) {
            foreach ($values as $column => $value) {
                $answers['stats'][$rowKey][$column] = $value;
                $paths[] = "stats.{$rowKey}.{$column}";
            }
        }

        return $this->putJson("/api/v1/submissions/{$id}", ['answers' => $answers, 'changed_paths' => $paths], p6rH($pastor))
            ->assertOk()->json('submission');
    };

    // Alpha full, Beta one cell, every other church nothing: no "mark filled" step.
    $saved = $save(['church_'.$alpha->id => p6rMonthRow(), 'church_'.$beta->id => ['memberships' => 40]]);
    $rows = collect($saved['church_rows'])->keyBy('church_id');
    // L316.3.1: `weekly` is null for a church whose figures are typed (not filled from weekly reports).
    expect($rows[$alpha->id])->toBe(['church_id' => $alpha->id, 'name' => 'Row Alpha Church', 'status' => 'filled', 'weekly' => null])
        ->and($rows[$beta->id]['status'])->toBe('in_progress')
        ->and($rows->except([$alpha->id, $beta->id])->pluck('status')->unique()->values()->all())->toBeIn([[], ['not_started']])
        ->and($rows->keys()->map(fn ($k) => 'church_'.$k)->all())->toBe($rowKeys); // the report's church order
    $stored = fn () => SubmissionRow::withoutGlobalScope('conference')->where('submission_id', $id)->pluck('status', 'church_id');
    expect($stored()[$alpha->id])->toBe('filled')->and($stored()[$beta->id])->toBe('in_progress');

    // Emptied again: not started.
    $save(['church_'.$beta->id => ['memberships' => null]]);
    expect($stored()[$beta->id])->toBe('not_started');

    // Every church filled: the full report shows them all filled.
    $save(collect($rowKeys)->mapWithKeys(fn ($k) => [$k => p6rMonthRow()])->all());
    $this->putJson("/api/v1/submissions/{$id}", ['answers' => ['decl' => ['declaration' => true]], 'changed_paths' => ['decl.declaration']], p6rH($pastor))->assertOk();
    $full = $this->getJson("/api/v1/submissions/{$id}", p6rH($pastor))->assertOk()->json('submission');
    expect(collect($full['church_rows'])->pluck('status')->unique()->values()->all())->toBe(['filled']);

    // A church opened in the district after the report was started has no figures: the send names it.
    app(CurrentConference::class)->within($this->cuc()->id, fn () => Church::query()->create(['district_id' => $district->id, 'name' => 'Row Late Church', 'type' => 'organised']));
    $error = $this->postJson("/api/v1/submissions/{$id}/submit", [], p6rH($pastor))->assertStatus(422)->json('error');
    expect($error['code'])->toBe('rows_unfilled')
        ->and($error['message'])->toStartWith('Every church needs its figures first: 1 still to fill')
        ->and($error['message'])->toContain('Row Late Church');
});
