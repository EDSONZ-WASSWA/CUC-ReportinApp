<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 11 (L336.8): an audit finding and its correction name a repeating-table row by its id, so an
 * edit that adds or removes a row never moves a finding onto another giver's row. A finding stored
 * before names the row by place (`cash_book.3.fund_tithe`); its `path` and `correction.path` take
 * the `~<id>` of the row at that place in its report's current answers (inside blocks too). Data
 * only. Runs after 200008, which gave every stored row its id.
 *
 * The rules of FindingPaths::byId, frozen here (a migration runs no app code). A row without a
 * valid id, or a place the report no longer holds, is left as it is; an id path is never changed,
 * so a second run writes nothing. Only `path` and `correction` are updated, through the query
 * builder, in chunks by id, and only while the finding's `updated_at`, `path` and status are as
 * read: no model events fire, and statuses, values, timestamps and audit rows stay as they are.
 */
return new class extends Migration
{
    /** @var array<int, array{0: array<string, mixed>, 1: list<array<string, mixed>>}> answers and sections by submission id */
    private array $reports = [];

    public function up(): void
    {
        DB::table('audit_findings')->select(['id', 'submission_id', 'path', 'correction', 'status', 'updated_at'])
            ->chunkById(200, function ($rows) {
                foreach ($rows as $row) {
                    [$answers, $sections] = $this->report((int) $row->submission_id);
                    $path = $row->path === null ? null : $this->byId($sections, $answers, (string) $row->path);
                    $correction = $row->correction === null ? null : json_decode((string) $row->correction, true);
                    $named = $correction;
                    if (is_array($correction) && is_string($correction['path'] ?? null)) {
                        $named['path'] = $this->byId($sections, $answers, $correction['path']);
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
