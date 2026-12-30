<?php

use Brick\Math\BigDecimal;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 11 (L336.8): an audit finding and its correction name a repeating-table row by its id, so an
 * edit that adds or removes a row never moves a finding onto another giver's row. A finding stored
 * before names the row by place (`cash_book.3.fund_tithe`); its `path` and `correction.path` take
 * the `~<id>` of the row at that place in its report's current answers (inside blocks too). Data
 * only. Runs after 200008, which gave every stored row its id.
 *
 * The rules of FindingPaths::byId, frozen here (a migration runs no app code). L337.7: the report
 * as it is now may not be the report the finding was raised on, so only what is sure is converted:
 * a correction only when the cell at its place still holds its `old` (compared as the confirmation
 * compares: numbers by value, a giver cell by its keys); the finding's own `path` only when its
 * report has no edit, audit adjustment, return or resend from the moment it was raised, or when it names
 * the row of a correction converted with it. Anything else keeps its place. A row without a valid
 * id, or a place the report no longer holds, is left as it is; an id path is never changed, so a
 * second run writes nothing. Only `path` and `correction` are updated, through the query builder,
 * in chunks by id, and only while the finding's `updated_at`, `path` and status are as read: no
 * model events fire, and statuses, values, timestamps and audit rows stay as they are.
 */
return new class extends Migration
{
    /**
     * The revisions after which a sent report's rows may have changed (L337.7). L338.1: a return
     * too, since a returned report takes draft saves that write no revision.
     */
    private const EDITS = ['edit', 'audit_adjustment', 'return', 'resubmit'];

    /** @var array<int, array{0: array<string, mixed>, 1: list<array<string, mixed>>}> answers and sections by submission id */
    private array $reports = [];

    public function up(): void
    {
        DB::table('audit_findings')->select(['id', 'submission_id', 'path', 'correction', 'status', 'created_at', 'updated_at'])
            ->chunkById(200, function ($rows) {
                foreach ($rows as $row) {
                    [$answers, $sections] = $this->report((int) $row->submission_id);
                    $correction = $row->correction === null ? null : json_decode((string) $row->correction, true);
                    $named = $correction;
                    // A correction: only while its cell still holds the value it was raised against.
                    $at = is_array($correction) && is_string($correction['path'] ?? null) ? $correction['path'] : null;
                    if ($at !== null && array_key_exists('old', $correction) && $this->same($this->cell($answers, $at), $correction['old'])) {
                        $named['path'] = $this->byId($sections, $answers, $at);
                    }
                    // The finding's own path: the rows of the converted correction, or a report unchanged since the raise.
                    $path = $row->path;
                    $byId = $path === null ? null : $this->byId($sections, $answers, (string) $path);
                    if ($byId !== $path && (($named !== $correction && $this->sameRows($byId, (string) $named['path']))
                        || ! $this->editedSince((int) $row->submission_id, $row->created_at))) {
                        $path = $byId;
                    }
                    if ($path === $row->path && $named === $correction) {
                        continue;
                    }
                    $update = ['path' => $path];
                    if ($named !== $correction) {
                        $update['correction'] = json_encode($named, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                    }
                    DB::table('audit_findings')->where('id', $row->id)->where('status', $row->status)
                        ->where(fn ($q) => $row->path === null ? $q->whereNull('path') : $q->where('path', $row->path))
                        ->where(fn ($q) => $row->updated_at === null ? $q->whereNull('updated_at') : $q->where('updated_at', $row->updated_at))
                        ->update($update);
                }
            });
    }

    public function down(): void
    {
        // An id path names the same row; nothing is undone.
    }

    /** Whether the report's rows may have changed since $since: an edit, an audit adjustment, a return or a resend at or after it. */
    private function editedSince(int $submissionId, ?string $since): bool
    {
        return $since === null || DB::table('submission_revisions')->where('submission_id', $submissionId)
            ->whereIn('action', self::EDITS)->where('created_at', '>=', $since)->exists();
    }

    /** Whether every row $byId names by id (up to its last one) is the row $named names at the same place. */
    private function sameRows(string $byId, string $named): bool
    {
        $a = explode('.', $byId);
        $last = null;
        foreach ($a as $k => $segment) {
            if (str_starts_with($segment, '~')) {
                $last = $k;
            }
        }

        return $last !== null && array_slice($a, 0, $last + 1) === array_slice(explode('.', $named), 0, $last + 1);
    }

    /** The value at a dot path of index segments (an id path is never read here: it is never converted). */
    private function cell(array $answers, string $path): mixed
    {
        $node = $answers;
        foreach (explode('.', $path) as $segment) {
            if (! is_array($node) || ! array_key_exists($segment, $node)) {
                return null;
            }
            $node = $node[$segment];
        }

        return $node;
    }

    /** As the confirmation compares (L315.5.9): numbers by value, arrays by their keys, the rest exactly. */
    private function same(mixed $a, mixed $b): bool
    {
        return $this->normalised($a) === $this->normalised($b);
    }

    private function normalised(mixed $value): mixed
    {
        if (is_int($value) || is_float($value)) {
            return 'n:'.BigDecimal::of((string) $value)->stripTrailingZeros();
        }
        if (is_array($value)) {
            $out = array_map(fn ($v) => $this->normalised($v), $value);
            if (! array_is_list($out)) {
                ksort($out);
            }

            return $out;
        }

        return $value;
    }

    /** @return array{0: array<string, mixed>, 1: list<array<string, mixed>>} */
    private function report(int $submissionId): array
    {
        if (! array_key_exists($submissionId, $this->reports)) {
            $report = DB::table('submissions')->where('id', $submissionId)->first(['answers', 'form_version_id']);
            $answers = $report === null ? null : json_decode((string) $report->answers, true);
            $definition = $report === null ? null : json_decode((string) DB::table('form_versions')->where('id', $report->form_version_id)->value('definition'), true);
            $this->reports[$submissionId] = [is_array($answers) ? $answers : [], is_array($definition['sections'] ?? null) ? $definition['sections'] : []];
        }

        return $this->reports[$submissionId];
    }

    /** @param  list<array<string, mixed>>  $sections */
    private function byId(array $sections, array $answers, string $path): string
    {
        $parts = explode('.', $path);
        foreach ($sections as $section) {
            if (is_array($section) && ($section['key'] ?? null) === $parts[0]) {
                return implode('.', [$parts[0], ...$this->ids($section, is_array($answers[$parts[0]] ?? null) ? $answers[$parts[0]] : [], array_slice($parts, 1))]);
            }
        }

        return $path;
    }

    /**
     * @param  list<string>  $rest
     * @return list<string>
     */
    private function ids(array $section, array $answers, array $rest): array
    {
        if ($rest === []) {
            return $rest;
        }
        $layout = $section['layout'] ?? 'fields';
        if ($layout === 'repeating_table' && ctype_digit($rest[0])) {
            $id = is_array($answers[(int) $rest[0]] ?? null) ? ($answers[(int) $rest[0]]['_row'] ?? null) : null;
            if (is_string($id) && preg_match('/^[a-z0-9]{10}$/', $id) === 1) {
                $rest[0] = '~'.$id;
            }

            return $rest;
        }
        if ($layout === 'blocks' && count($rest) >= 3) {
            foreach ($section['block_sections'] ?? [] as $sub) {
                if (is_array($sub) && ($sub['key'] ?? null) === $rest[1]) {
                    $inner = is_array($answers[$rest[0]][$rest[1]] ?? null) ? $answers[$rest[0]][$rest[1]] : [];

                    return [$rest[0], $rest[1], ...$this->ids($sub, $inner, array_slice($rest, 2))];
                }
            }
        }

        return $rest;
    }
};
