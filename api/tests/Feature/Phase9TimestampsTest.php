<?php

use App\Models\Form;
use App\Models\Period;
use App\Models\Submission;
use App\Models\SubmissionSignoff;
use App\Support\CurrentConference;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/*
 * L257.5: on MariaDB with `explicit_defaults_for_timestamp` off, the first NOT NULL timestamp of a
 * table that names no default is rewritten by every update of its row. Migration
 * 2026_12_28_910001 gave the four such columns an explicit default; the guard below keeps any new
 * one out.
 */

test('no column but updated_at is rewritten when its row is updated (L257.5)', function () {
    $rows = DB::select(
        "SELECT TABLE_NAME AS t, COLUMN_NAME AS c, EXTRA AS e FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND LOWER(EXTRA) LIKE '%on update%' AND COLUMN_NAME <> 'updated_at'
         ORDER BY TABLE_NAME, COLUMN_NAME",
    );

    expect(array_map(fn ($r) => "{$r->t}.{$r->c} ({$r->e})", $rows))->toBe([]);
});

test('the four columns keep NOT NULL and default to the current time (L257.5)', function () {
    foreach (['submission_signoffs' => 'signed_at', 'submission_receipts' => 'received_at',
        'form_version_approvals' => 'decided_at', 'revoked_tokens' => 'revoked_at'] as $table => $column) {
        $info = DB::selectOne(
            'SELECT IS_NULLABLE AS n, COLUMN_DEFAULT AS d, EXTRA AS e FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, $column],
        );
        expect($info->n)->toBe('NO', "{$table}.{$column} nullable")
            ->and(strtolower((string) $info->d))->toContain('current_timestamp')
            ->and(strtolower((string) $info->e))->not->toContain('on update');
    }
});

test('soft-deleting or clearing a sign-off leaves signed_at as it was (L257.5)', function () {
    /** @var TestCase $this */
    $district = $this->district('Makerere');
    $pastor = $this->makeUser('district_pastor', $district);
    $signedAt = now()->subDays(3)->startOfSecond();

    $signoff = app(CurrentConference::class)->within($this->cuc()->id, function () use ($district, $pastor, $signedAt) {
        $form = Form::query()->where('key', 'sabbath_school_q')->firstOrFail();
        $period = Period::query()->where('cycle', 'quarterly')->where('year', 2026)->where('number', 4)->firstOrFail();
        $submission = Submission::query()->create([
            'form_id' => $form->id, 'form_version_id' => $form->current_version_id, 'period_id' => $period->id,
            'subject_type' => 'district', 'district_id' => $district->id, 'zone_id' => $district->zone_id,
            'status' => 'submitted', 'submitted_at' => now(), 'first_submitted_at' => now(),
            'reference_no' => 'P9T-'.$district->id, 'answers_version' => 1, 'answers' => [],
        ]);

        return SubmissionSignoff::query()->create([
            'submission_id' => $submission->id, 'side' => 'pastor', 'user_id' => $pastor->id, 'signed_at' => $signedAt,
        ]);
    });
    $stored = fn () => DB::table('submission_signoffs')->where('id', $signoff->id)->value('signed_at');
    $before = $stored();

    $this->travel(2)->hours();
    $signoff->update(['cleared_at' => now(), 'cleared_reason' => 'edited']);
    expect($stored())->toBe($before);

    $signoff->delete();
    expect($stored())->toBe($before)
        ->and(DB::table('submission_signoffs')->where('id', $signoff->id)->value('deleted_at'))->not->toBeNull()
        ->and(SubmissionSignoff::withoutGlobalScopes()->withTrashed()->find($signoff->id)->signed_at->equalTo($signedAt))->toBeTrue();
});
