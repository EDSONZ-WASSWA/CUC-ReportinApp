<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 11 (L335, L336.2): every stored repeating-table row gets its id `_row` (10 characters of
 * [a-z0-9]), so a client names a row only by its id. Data only, no schema change.
 *
 * The rules of SubmissionService::withRowIds, frozen here (a migration runs no app code): a row
 * with a valid id keeps it; a row without one, or whose id an earlier row of its table holds, gets
 * a new one. `_` keys (`_totals`) are not rows; inside a `blocks` section every block is a table
 * holder except `_meta` and `_totals`. Matrices and church tables have no ids.
 *
 * Idempotent: a submission whose rows already hold valid distinct ids is not written. Only the
 * `answers` column is updated, through the query builder, in chunks by id, and only while the
 * report's `answers_version` and `updated_at` are as read: no model events fire,
 * so `answers_version`, `updated_at`, the status, every figure, the revisions and the audit rows
 * stay as they are. Revision snapshots and offline copies are read for printing and history only,
 * never edited by path, so they are left as stored.
 */
return new class extends Migration
{
    private const ID_KEY = '_row';

    private const ALPHABET = 'abcdefghijklmnopqrstuvwxyz0123456789';

    /** @var array<int, list<array<string, mixed>>> sections by form version id */
    private array $sections = [];

    public function up(): void
    {
        DB::table('submissions')->select(['id', 'form_version_id', 'answers', 'answers_version', 'updated_at'])->whereNotNull('answers')
            ->chunkById(200, function ($rows) {
                foreach ($rows as $row) {
                    $answers = json_decode((string) $row->answers, true);
                    if (! is_array($answers)) {
                        continue;
                    }
                    $named = $this->named($this->sectionsOf((int) $row->form_version_id), $answers);
                    if ($named === $answers) {
                        continue;
                    }
                    // Only while the report is as read: a save made meanwhile (the site may be live)
                    // is never overwritten, and that save named its rows itself.
                    DB::table('submissions')->where('id', $row->id)->where('answers_version', $row->answers_version)
                        ->where(fn ($q) => $row->updated_at === null ? $q->whereNull('updated_at') : $q->where('updated_at', $row->updated_at))
                        ->update(['answers' => json_encode($named, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
                }
            });
    }

    public function down(): void
    {
        // The ids are harmless to keep; nothing is undone.
    }

    /** @return list<array<string, mixed>> */
    private function sectionsOf(int $versionId): array
    {
        if (! array_key_exists($versionId, $this->sections)) {
            $definition = json_decode((string) DB::table('form_versions')->where('id', $versionId)->value('definition'), true);
            $this->sections[$versionId] = is_array($definition['sections'] ?? null) ? $definition['sections'] : [];
        }

        return $this->sections[$versionId];
    }

    /** @param  list<array<string, mixed>>  $sections */
    private function named(array $sections, array $answers): array
    {
        foreach ($sections as $section) {
            $key = is_array($section) ? ($section['key'] ?? null) : null;
            if (! is_string($key) || ! is_array($answers[$key] ?? null)) {
                continue;
            }
            $layout = $section['layout'] ?? null;
            if ($layout === 'blocks') {
                $inner = is_array($section['block_sections'] ?? null) ? $section['block_sections'] : [];
                foreach ($answers[$key] as $blockKey => $block) {
                    if (is_array($block) && ! in_array((string) $blockKey, ['_meta', '_totals'], true)) {
                        $answers[$key][$blockKey] = $this->named($inner, $block);
                    }
                }

                continue;
            }
            if ($layout === 'repeating_table') {
                $answers[$key] = $this->rows($answers[$key]);
            }
        }

        return $answers;
    }

    private function rows(array $rows): array
    {
        $seen = [];
        foreach ($rows as $rowKey => $row) {
            if (! is_array($row) || str_starts_with((string) $rowKey, '_')) {
                continue;
            }
            $id = $row[self::ID_KEY] ?? null;
            if (! is_string($id) || preg_match('/^[a-z0-9]{10}$/', $id) !== 1 || isset($seen[$id])) {
                do {
                    $id = '';
                    for ($i = 0; $i < 10; $i++) {
                        $id .= self::ALPHABET[random_int(0, 35)];
                    }
                } while (isset($seen[$id]));
                $rows[$rowKey] = [self::ID_KEY => $id] + $row;
            }
            $seen[$id] = true;
        }

        return $rows;
    }
};
