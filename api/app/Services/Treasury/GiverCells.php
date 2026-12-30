<?php

namespace App\Services\Treasury;

use App\Exceptions\AppException;
use App\Models\Giver;
use App\Models\Submission;

/**
 * The `giver` cells of a cash book on save (L302.5, L303, D93). The client sends the giver's id from
 * the church's list (or loose cash); the server writes the name and gender with the row, so a later
 * correction or merge never rewrites a sent report:
 * - a draft (or a returned report) takes the giver's name and gender as they are now;
 * - a sent report being edited keeps the name and gender it was sent with for a giver it already had;
 * - a merged giver is replaced by the one kept;
 * - an id that is not on the church's list is refused (`422 giver_not_in_church`).
 */
final class GiverCells
{
    /** The stored shape of a cell, from what the client sent. */
    public static function coerce(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }
        if (! empty($value['anonymised'])) {
            return ['anonymised' => true];
        }
        if (! empty($value['loose'])) {
            return ['loose' => true];
        }
        if (isset($value['giver_id']) && is_numeric($value['giver_id']) && (int) $value['giver_id'] > 0) {
            return ['giver_id' => (int) $value['giver_id']];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $section  a repeating table
     * @param  list<array<string, mixed>>  $rows  the sanitised rows
     * @return list<array<string, mixed>>
     */
    public static function resolve(array $section, array $rows, Submission $submission): array
    {
        $columns = array_values(array_filter(array_map(fn ($c) => is_array($c) && ($c['type'] ?? null) === 'giver' ? $c['key'] : null, $section['columns'] ?? [])));
        if ($columns === [] || $rows === []) {
            return $rows;
        }
        $ids = [];
        foreach ($rows as $row) {
            foreach ($columns as $column) {
                if (isset($row[$column]['giver_id'])) {
                    $ids[] = (int) $row[$column]['giver_id'];
                }
            }
        }
        $snapshots = self::snapshots($section, $columns, $submission);
        $sent = ! in_array($submission->status, ['draft', 'returned'], true);
        $givers = $ids === [] || $submission->church_id === null ? collect()
            : Giver::query()->where('church_id', $submission->church_id)->whereIn('id', array_unique($ids))->get()->keyBy('id');
        $kept = [];

        foreach ($rows as $i => $row) {
            foreach ($columns as $column) {
                $id = isset($row[$column]['giver_id']) ? (int) $row[$column]['giver_id'] : null;
                if ($id === null) {
                    continue;
                }
                if ($sent && isset($snapshots[$id])) {
                    $rows[$i][$column] = ['giver_id' => $id, ...$snapshots[$id]];

                    continue;
                }
                $giver = $givers->get($id);
                if ($giver !== null && $giver->merged_into_id !== null) {
                    $keptId = $kept[$id] ??= $giver->keptId();
                    $giver = Giver::query()->where('church_id', $submission->church_id)->find($keptId);
                }
                if ($giver === null || $giver->anonymised_at !== null) {
                    if (isset($snapshots[$id])) {
                        $rows[$i][$column] = ['giver_id' => $id, ...$snapshots[$id]];

                        continue;
                    }
                    throw AppException::invalid('giver_not_in_church', "{$section['key']}.{$i}.{$column}");
                }
                $rows[$i][$column] = ['giver_id' => (int) $giver->id, 'name' => $giver->name, 'gender' => $giver->gender];
            }
        }

        return $rows;
    }

    /**
     * The name and gender each giver id was stored with in this report's current answers.
     *
     * @param  list<string>  $columns
     * @return array<int, array{name: string, gender: string}>
     */
    private static function snapshots(array $section, array $columns, Submission $submission): array
    {
        $stored = $submission->answers[$section['key']] ?? [];
        $out = [];
        foreach (is_array($stored) ? $stored : [] as $key => $row) {
            if (! is_array($row) || str_starts_with((string) $key, '_')) {
                continue;
            }
            foreach ($columns as $column) {
                $cell = $row[$column] ?? null;
                if (is_array($cell) && isset($cell['giver_id'], $cell['name'])) {
                    $out[(int) $cell['giver_id']] = ['name' => (string) $cell['name'], 'gender' => (string) ($cell['gender'] ?? '')];
                }
            }
        }

        return $out;
    }
}
