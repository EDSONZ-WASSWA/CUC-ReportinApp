<?php

namespace App\Services\Export;

use App\Exceptions\AppException;
use App\Forms\Blocks;
use App\Forms\Visibility;
use App\Models\District;
use App\Models\Form;
use App\Models\Period;
use App\Models\Submission;
use App\Models\User;
use App\Models\Zone;
use App\Services\GivingAccess;
use App\Services\RecipientResolver;
use App\Services\ReportScope;
use App\Services\Structure\StructureTimeline;
use App\Services\Translations\FormLabels;
use App\Services\Translations\Terms;
use Brick\Math\BigDecimal;

/**
 * One compiling engine for the zone summary (D36) and the Union report (D7), L197 (API_CONTRACT.md
 * "Phase 7"): a form's own paper layout with its figures summed over the scope's sent reports of one
 * period of the form's own cycle.
 *
 * - Only sent reports count (`submitted`); a subject without one counts in `expected` only.
 * - Each report is trimmed first: its hidden items (`visible_if`) add nothing, and the caller's
 *   section cut applies (D27, D68). Giving sections are never compiled, for anyone (D2); sign-off,
 *   declaration and signature sections and office-use panels are left out (L210.2, L211.6).
 * - Numbers are summed as decimals: fields, items and table rows by key, matrix cells by row and
 *   column, a church table to one row per subject and a total, a repeating table to its totals.
 *   Text, choice, yes/no, date, month, attachment and `auto` values, percentages and ratings print
 *   "—" (a percentage or a rating does not add up).
 * - Never a late or on-time mark (D53).
 */
final class Compiler
{
    /** The printed text of a value that is not summed. */
    public const DASH = '—';

    /** Types whose values add up. A calculated number adds up unless it is a percentage or a rating. */
    private const SUMMED = ['integer', 'decimal', 'currency', 'calculated'];

    /** Field types the paper prints as text, not answers. */
    private const MARKERS = ['heading', 'blank', 'static_text'];

    /** The block key of the one compiled block of a `blocks` section. */
    private const BLOCK = '_compiled';

    /**
     * @return array{paper: array<string, mixed>, sent: int, expected: int, subject_level: string,
     *               scope: array{type: string, id: ?int, name: string}, districts: list<array<string, mixed>>,
     *               sheet: array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>}}
     */
    public static function build(User $user, Form $form, Period $period, ?Zone $zone = null, string $locale = 'en'): array
    {
        return $user->withPostingMemo(fn () => PaperData::inLocale($locale, fn () => self::compile($user, $form, $period, $zone, $locale)));
    }

    /** Is a field (or column) summed? Numbers are; percentages, ratings and every other type print "—". */
    public static function summable(array $field): bool
    {
        $type = $field['type'] ?? 'integer';
        if (in_array($type, ['percent', 'rating'], true)) {
            return false;
        }

        return in_array($type, self::SUMMED, true) || (! empty($field['calc']) && ! in_array($type, ['text', 'long_text'], true));
    }

    /** @return array<string, mixed> */
    private static function compile(User $user, Form $form, Period $period, ?Zone $zone, string $locale): array
    {
        $conferenceId = (int) $form->conference_id;
        $version = $form->versionForPeriod($period);
        if ($version === null) {
            throw AppException::invalid('validation_failed', 'period', message: 'This period is not one of the form\'s own periods.');
        }
        $level = $version->subject_level ?? $form->subject_level;
        if (! in_array($level, ['district', 'zone'], true)) {
            throw new AppException(422, 'not_compilable');
        }
        $on = $period->starts_on->toDateString();

        // The subjects of the scope, listed on the period's start (L17), and the caller's reach.
        $subjects = $level === 'district'
            ? ($zone ? StructureTimeline::districtIds($zone->id, $on, $conferenceId) : StructureTimeline::listedDistrictIds($on, $conferenceId))
            : ($zone ? (StructureTimeline::zoneListed($zone->id, $on, $conferenceId) ? [$zone->id] : []) : StructureTimeline::listedZoneIds($on, $conferenceId));
        $subjects = array_values(array_map('intval', $subjects));
        $reach = array_flip($level === 'district' ? ReportScope::rosterDistrictIds($user, $form, $on) : ReportScope::rosterZoneIds($user, $form, $on));
        foreach ($subjects as $id) {
            abort_unless(isset($reach[$id]), 403, 'Some reports of this scope are outside your view.');
        }

        $definition = self::cut($user, $form, (array) $version->definition);
        $reports = Submission::query()
            ->where('form_id', $form->id)->where('period_id', $period->id)
            ->where('subject_type', $level)->where('status', 'submitted')
            ->whereIn($level === 'district' ? 'district_id' : 'zone_id', $subjects === [] ? [0] : $subjects)
            ->orderBy('id')->get(['id', 'district_id', 'zone_id', 'answers'])
            ->keyBy(fn (Submission $s) => (int) ($level === 'district' ? $s->district_id : $s->zone_id));

        $districts = $level === 'district' ? District::query()->whereIn('id', $subjects)->get(['id', 'name', 'zone_id'])->keyBy('id') : collect();
        $zoneOf = fn (int $id) => $level === 'district' ? (StructureTimeline::zoneOf($id, $on, $conferenceId) ?? (int) $districts->get($id)?->zone_id) : $id;
        $zones = Zone::query()->whereIn('id', collect($subjects)->map($zoneOf)->push($zone?->id)->filter()->unique()->values())
            ->orderBy('sort')->orderBy('id')->get(['id', 'code', 'name', 'type', 'sort'])->keyBy('id');

        // Each sent report trimmed (visible_if), flattened to its numbers by path.
        $values = [];
        $names = [];
        foreach ($reports as $subjectId => $report) {
            $answers = is_array($report->answers) ? $report->answers : [];
            $values[$subjectId] = self::flatten(Visibility::trim($definition, $answers), $answers);
            $names[$subjectId] = $level === 'district' ? (string) $districts->get($subjectId)?->name : (string) $zones->get($subjectId)?->name;
        }
        $sums = self::sum($values);

        // Who is in, in order: by zone sort, then name.
        $openable = $reports->isEmpty() ? collect()
            : ReportScope::submissionsQuery($user)->whereIn('submissions.id', $reports->pluck('id'))->pluck('submissions.id')->flip();
        $pastDue = $form->pastDue($period);
        $entries = collect($subjects)->map(function (int $id) use ($level, $districts, $zones, $zoneOf, $reports, $openable, $pastDue) {
            $z = $zones->get($zoneOf($id));
            $report = $reports->get($id);

            return [
                'zone' => $z ? ['id' => $z->id, 'name' => $z->name, 'type' => $z->type] : null,
                'district' => $level === 'district' ? ['id' => $id, 'name' => (string) $districts->get($id)?->name] : null,
                'status' => $report !== null ? 'sent' : ($pastDue ? 'not_submitted' : 'not_due'),
                'submission_id' => $report !== null && isset($openable[$report->id]) ? $report->id : null,
                '_sort' => [$z?->sort ?? PHP_INT_MAX, $z?->id ?? 0, $level === 'district' ? (string) $districts->get($id)?->name : '', $id],
                '_id' => $id,
            ];
        })->sortBy('_sort')->values();

        $scope = $zone
            ? ['type' => $zone->type === 'station' ? 'station' : 'zone', 'id' => $zone->id, 'name' => $zone->name]
            : ['type' => 'conference', 'id' => null, 'name' => (string) Letterhead::for($conferenceId, $locale)['conference']];
        $sent = $reports->count();
        $expected = count($subjects);

        $answers = self::answers($definition, $sums, $values, $names, $entries->pluck('_id')->all(), $scope['name']);
        $levelName = mb_strtolower(Terms::get($conferenceId, "level.{$level}.one", $locale));
        $notes = [['kind' => 'note', 'section' => null, 'block' => null, 'role' => 'compiled',
            'text' => __('cuc.compile.heading', ['sent' => $sent, 'expected' => $expected, 'level' => $levelName,
                'scope' => $scope['name'], 'period' => $period->label], $locale)]];
        if (self::hasText($definition)) {
            $notes[] = ['kind' => 'note', 'section' => null, 'block' => null, 'role' => 'compiled_text',
                'text' => __('cuc.compile.text_note', ['level' => $levelName], $locale)];
        }
        $compiled = ['sent' => $sent, 'expected' => $expected, 'subject_level' => $level, 'scope' => $scope];
        $paper = PaperData::compiled($definition, $answers, [
            'form_key' => $form->key, 'conference_id' => $conferenceId, 'version' => (int) $version->version,
            'locale' => $locale, 'period' => $period, 'zone' => $zone, 'notes' => $notes, 'compiled' => $compiled,
        ]);

        return [
            'paper' => $paper,
            ...$compiled,
            'districts' => $entries->map(fn (array $e) => array_diff_key($e, ['_sort' => 1, '_id' => 1]))->all(),
            'sheet' => self::sheet($definition, $entries->all(), $values, $level, $scope, $locale, $conferenceId),
        ];
    }

    /**
     * The definition as this caller may compile it: label overlays (L11), the section cut (D27, D68:
     * officers and owner-unit members see every section), never a giving section (D2) and none of
     * the sections meant for one report's own handling (L210.2, L211.6: no one declared, signed or
     * handled the compiled sum), inside `blocks` too.
     */
    private static function cut(User $user, Form $form, array $definition): array
    {
        $definition = FormLabels::overlay($definition, $form->key, (int) $form->conference_id);
        $keys = array_column($definition['sections'] ?? [], 'key');
        $visible = $user->hasPermissionTo('reports.view.all') ? $keys
            : (RecipientResolver::visibleSections($user, $form, $keys) ?? $keys);
        $drop = [...GivingAccess::givingSections($definition)];
        $definition['sections'] = array_values(array_filter($definition['sections'] ?? [], fn ($s) => is_array($s)
            && in_array($s['key'] ?? null, $visible, true) && ! in_array($s['key'], $drop, true)
            && ! self::ownHandling($s)));
        foreach ($definition['sections'] as &$section) {
            if (($section['layout'] ?? null) === 'blocks') {
                $section['block_sections'] = array_values(array_map(self::withoutDeclarations(...), array_filter((array) ($section['block_sections'] ?? []),
                    fn ($s) => is_array($s) && ($s['personal_data'] ?? null) !== 'giving' && ! self::ownHandling($s))));
            } else {
                $section = self::withoutDeclarations($section);
            }
        }
        unset($section);

        return $definition;
    }

    /**
     * A section meant for one report's own handling (L210.2, L211.6): a sign-off, an office-use
     * review panel (`review_panel`, land_q's "FOR CUC OFFICE USE"), or a declaration and signatures
     * section: its only answers are a `declaration` tick and names or text beside it, no number.
     */
    private static function ownHandling(array $section): bool
    {
        $layout = $section['layout'] ?? 'fields';
        if (in_array($layout, ['sign_off', 'declaration'], true) || ! empty($section['review_panel'])) {
            return true;
        }
        if (in_array($layout, ['blocks', 'matrix', 'church_table', 'repeating_table'], true)) {
            return false;
        }
        $items = self::items($section);

        return collect($items)->contains(fn (array $i) => ($i['type'] ?? null) === 'declaration')
            && ! collect($items)->contains(fn (array $i) => self::summable($i));
    }

    /** A section that keeps its numbers loses its `declaration` ticks alone (L211.6). */
    private static function withoutDeclarations(array $section): array
    {
        foreach (['fields', 'items', 'rows'] as $list) {
            if (is_array($section[$list] ?? null)) {
                $section[$list] = array_values(array_filter($section[$list], fn ($i) => ! is_array($i) || ($i['type'] ?? null) !== 'declaration'));
            }
        }

        return $section;
    }

    /**
     * A report's numbers by path: `s.k` (a field, item or table row), `s.row.col` and `s._totals.col`
     * (a matrix), `s.col` (a church table's subject total, a repeating table's column total), and
     * `s.<inner path>` summed over the active blocks of a `blocks` section (L211.1).
     *
     * @return array<string, BigDecimal>
     */
    private static function flatten(array $definition, array $answers): array
    {
        $out = [];
        foreach ($definition['sections'] ?? [] as $section) {
            $key = (string) $section['key'];
            $data = is_array($answers[$key] ?? null) ? $answers[$key] : [];
            foreach (self::sectionValues($section, $data, $answers) as $path => $value) {
                $out[$key.'.'.$path] = $value;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $root  the report's whole answers (a `blocks` section reads its scope, `_meta`)
     * @return array<string, BigDecimal> one section's numbers, paths relative to the section
     */
    private static function sectionValues(array $section, array $data, array $root = []): array
    {
        $out = [];
        $add = function (string $path, mixed $value) use (&$out) {
            if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
                $out[$path] = ($out[$path] ?? BigDecimal::zero())->plus(BigDecimal::of((string) $value));
            }
        };
        $columns = array_values(array_filter($section['columns'] ?? [], fn ($c) => is_array($c) && isset($c['key']) && self::summable($c)));
        switch ($section['layout'] ?? 'fields') {
            case 'matrix':
                $rows = array_filter($section['rows'] ?? [], fn ($r) => is_array($r) && isset($r['key']));
                foreach ($rows as $row) {
                    foreach ($columns as $c) {
                        $add($row['key'].'.'.$c['key'], $data[$row['key']][$c['key']] ?? null);
                    }
                }
                // The stored totals, else (a report without them) the sum of the rows of each column
                // the form totals, as a church table does.
                foreach ($columns as $c) {
                    if (is_array($data['_totals'] ?? null) && array_key_exists($c['key'], $data['_totals'])) {
                        $add('_totals.'.$c['key'], $data['_totals'][$c['key']]);

                        continue;
                    }
                    if (($c['total'] ?? null) === 'sum') {
                        foreach ($rows as $row) {
                            $add('_totals.'.$c['key'], $data[$row['key']][$c['key']] ?? null);
                        }
                    }
                }
                break;
            case 'church_table':
                foreach ($columns as $c) {
                    if (is_array($data['_totals'] ?? null) && array_key_exists($c['key'], $data['_totals'])) {
                        $add($c['key'], $data['_totals'][$c['key']]);

                        continue;
                    }
                    foreach ($data as $rowKey => $row) {
                        if (! str_starts_with((string) $rowKey, '_') && is_array($row)) {
                            $add($c['key'], $row[$c['key']] ?? null);
                        }
                    }
                }
                break;
            case 'repeating_table':
                foreach (array_filter($columns, fn ($c) => ($c['total'] ?? null) === 'sum') as $c) {
                    foreach ($data as $rowKey => $row) {
                        if (! str_starts_with((string) $rowKey, '_') && is_array($row)) {
                            $add($c['key'], $row[$c['key']] ?? null);
                        }
                    }
                }
                break;
            case 'blocks':
                // L211.1: only the active blocks under the stored scope count, the rule of the metrics
                // and the completeness check: whole district, its `_district` block; per church, the
                // church blocks. Values left in the other mode's blocks add nothing.
                foreach (Blocks::activeKeys($section, [...$root, $section['key'] => $data]) as $blockKey) {
                    $block = $data[$blockKey] ?? null;
                    if (! is_array($block) || str_starts_with((string) $blockKey, '_totals')) {
                        continue;
                    }
                    foreach (Visibility::trimSections($section['block_sections'] ?? [], $block) as $inner) {
                        foreach (self::sectionValues($inner, is_array($block[$inner['key']] ?? null) ? $block[$inner['key']] : []) as $path => $value) {
                            $out[$inner['key'].'.'.$path] = ($out[$inner['key'].'.'.$path] ?? BigDecimal::zero())->plus($value);
                        }
                    }
                }
                break;
            case 'sign_off':
                break;
            default:
                foreach (self::items($section) as $item) {
                    if (self::summable($item)) {
                        $add((string) $item['key'], $data[$item['key']] ?? null);
                    }
                }
        }

        return $out;
    }

    /** @return list<array<string, mixed>> the answer items of a scalar section (fields, items, table rows) */
    private static function items(array $section): array
    {
        $rows = ($section['layout'] ?? null) === 'table' ? ($section['rows'] ?? []) : [];

        return array_values(array_filter([...($section['fields'] ?? []), ...($section['items'] ?? []), ...$rows],
            fn ($i) => is_array($i) && isset($i['key']) && ! in_array($i['type'] ?? null, self::MARKERS, true)));
    }

    /**
     * @param  array<int, array<string, BigDecimal>>  $values
     * @return array<string, BigDecimal>
     */
    private static function sum(array $values): array
    {
        $sums = [];
        foreach ($values as $paths) {
            foreach ($paths as $path => $value) {
                $sums[$path] = ($sums[$path] ?? BigDecimal::zero())->plus($value);
            }
        }

        return $sums;
    }

    /**
     * The compiled answers the paper model prints: sums in the form's own places, "—" for what is not
     * summed, a church table's one row per subject, a repeating table's totals only.
     *
     * @param  array<string, BigDecimal>  $sums
     * @param  array<int, array<string, BigDecimal>>  $values
     * @param  array<int, string>  $names
     * @param  list<int>  $order
     */
    private static function answers(array $definition, array $sums, array $values, array $names, array $order, string $scopeName): array
    {
        $answers = [];
        foreach ($definition['sections'] ?? [] as $section) {
            $key = (string) $section['key'];
            if (($section['layout'] ?? null) === 'church_table') {
                $rows = [];
                foreach ($order as $id) {
                    if (! isset($names[$id], $values[$id])) {
                        continue;
                    }
                    $row = ['_church_name' => $names[$id]];
                    foreach ($section['columns'] ?? [] as $c) {
                        if (is_array($c) && isset($c['key'])) {
                            $row[$c['key']] = self::summable($c) ? self::num($values[$id][$key.'.'.$c['key']] ?? null) : self::DASH;
                        }
                    }
                    $rows['subject_'.$id] = $row;
                }
                $rows['_totals'] = self::columnSums($section, $sums, $key.'.');
                $answers[$key] = $rows;

                continue;
            }
            if (($section['layout'] ?? null) === 'blocks') {
                $block = ['_church_name' => $scopeName];
                foreach ($section['block_sections'] ?? [] as $inner) {
                    $block[$inner['key']] = self::sectionAnswers($inner, $sums, $key.'.'.$inner['key'].'.');
                }
                $answers[$key] = [self::BLOCK => $block];

                continue;
            }
            $answers[$key] = self::sectionAnswers($section, $sums, $key.'.');
        }

        return $answers;
    }

    /** @param array<string, BigDecimal> $sums */
    private static function sectionAnswers(array $section, array $sums, string $prefix): array
    {
        return match ($section['layout'] ?? 'fields') {
            'matrix' => (function () use ($section, $sums, $prefix) {
                $out = [];
                foreach (array_filter($section['rows'] ?? [], fn ($r) => is_array($r) && isset($r['key'])) as $row) {
                    foreach ($section['columns'] ?? [] as $c) {
                        if (is_array($c) && isset($c['key'])) {
                            $out[$row['key']][$c['key']] = self::summable($c) ? self::num($sums[$prefix.$row['key'].'.'.$c['key']] ?? null) : self::DASH;
                        }
                    }
                }
                $out['_totals'] = self::columnSums($section, $sums, $prefix.'_totals.');

                return $out;
            })(),
            'repeating_table', 'church_table' => ['_totals' => self::columnSums($section, $sums, $prefix)],
            'sign_off' => [],
            default => collect(self::items($section))->mapWithKeys(fn (array $i) => [
                $i['key'] => self::summable($i) ? self::num($sums[$prefix.$i['key']] ?? null) : self::DASH,
            ])->all(),
        };
    }

    /** @param array<string, BigDecimal> $sums */
    private static function columnSums(array $section, array $sums, string $prefix): array
    {
        $out = [];
        foreach ($section['columns'] ?? [] as $c) {
            if (is_array($c) && isset($c['key']) && self::summable($c) && isset($sums[$prefix.$c['key']])) {
                $out[$c['key']] = self::num($sums[$prefix.$c['key']]);
            }
        }

        return $out;
    }

    /** A sum as the paper reads it: an int when whole, else a decimal string (never a float). */
    private static function num(?BigDecimal $value): int|string|null
    {
        if ($value === null) {
            return null;
        }
        $stripped = $value->strippedOfTrailingZeros();

        return $stripped->getScale() === 0 ? $stripped->toInt() : (string) $stripped;
    }

    /** Does the cut definition print an answer that is not summed (the "text answers" note)? */
    private static function hasText(array $definition): bool
    {
        foreach ($definition['sections'] ?? [] as $section) {
            $sections = ($section['layout'] ?? null) === 'blocks' ? ($section['block_sections'] ?? []) : [$section];
            foreach ($sections as $s) {
                $candidates = in_array($s['layout'] ?? 'fields', ['matrix', 'church_table', 'repeating_table'], true)
                    ? array_filter($s['columns'] ?? [], fn ($c) => is_array($c) && isset($c['key']))
                    : self::items($s);
                foreach ($candidates as $item) {
                    if (! self::summable($item) && ! (($item['type'] ?? null) === 'auto' && isset($item['source']))) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * The "Districts" sheet (L197, D36): one row per subject, a subtotal per zone, the conference
     * total; the number columns in paper order. Never late or on time (D53).
     *
     * @param  list<array<string, mixed>>  $entries
     * @param  array<int, array<string, BigDecimal>>  $values
     * @return array{columns: list<array{path: string, label: string, money: bool}>, rows: list<array<string, mixed>>}
     */
    private static function sheet(array $definition, array $entries, array $values, string $level, array $scope, string $locale, int $conferenceId): array
    {
        $columns = self::sheetColumns($definition);
        $rows = [];
        $byZone = collect($entries)->groupBy(fn ($e) => $e['zone']['id'] ?? 0);
        $grand = [];
        foreach ($byZone as $zoneEntries) {
            $zoneSum = [];
            foreach ($zoneEntries as $e) {
                $mine = $values[$e['_id']] ?? null;
                $rows[] = ['kind' => 'subject', 'zone' => $e['zone']['name'] ?? '', 'district' => $e['district']['name'] ?? '',
                    'status' => __($mine !== null ? 'cuc.compile.status_sent' : 'cuc.compile.status_not_submitted', [], $locale),
                    'values' => $mine === null ? [] : array_map(fn ($c) => self::num($mine[$c['path']] ?? null), array_column($columns, null, 'path'))];
                foreach ($mine ?? [] as $path => $v) {
                    $zoneSum[$path] = ($zoneSum[$path] ?? BigDecimal::zero())->plus($v);
                    $grand[$path] = ($grand[$path] ?? BigDecimal::zero())->plus($v);
                }
            }
            $zoneName = $zoneEntries->first()['zone']['name'] ?? '';
            if ($level === 'district' || $scope['type'] !== 'conference') {
                $rows[] = ['kind' => 'subtotal', 'zone' => __('cuc.compile.zone_total', ['zone' => $zoneName], $locale), 'district' => '', 'status' => '',
                    'values' => array_map(fn ($c) => self::num($zoneSum[$c['path']] ?? null), array_column($columns, null, 'path'))];
            }
        }
        if ($scope['type'] === 'conference') {
            $rows[] = ['kind' => 'total', 'zone' => __('cuc.compile.conference_total', ['conference' => $scope['name']], $locale), 'district' => '', 'status' => '',
                'values' => array_map(fn ($c) => self::num($grand[$c['path']] ?? null), array_column($columns, null, 'path'))];
        }
        $levels = Letterhead::for($conferenceId, $locale)['level_names'];

        return [
            'headings' => [$levels['zone'].'/'.$levels['station'], $levels['district'], __('cuc.compile.status', [], $locale)],
            'columns' => $columns,
            'rows' => $rows,
        ];
    }

    /** @return list<array{path: string, label: string, money: bool}> the Districts sheet's number columns, in paper order */
    private static function sheetColumns(array $definition): array
    {
        $out = [];
        $label = fn (mixed $l) => PaperData::label($l);
        $add = function (string $path, string $text, array $field) use (&$out) {
            $out[] = ['path' => $path, 'label' => trim($text), 'money' => ($field['type'] ?? null) === 'currency'];
        };
        $walk = function (array $sections, string $prefix) use (&$walk, $add, $label) {
            foreach ($sections as $section) {
                $key = (string) $section['key'];
                $columns = array_values(array_filter($section['columns'] ?? [], fn ($c) => is_array($c) && isset($c['key']) && self::summable($c)));
                switch ($section['layout'] ?? 'fields') {
                    case 'blocks':
                        $walk($section['block_sections'] ?? [], $prefix.$key.'.');
                        break;
                    case 'matrix':
                        foreach (array_filter($section['rows'] ?? [], fn ($r) => is_array($r) && isset($r['key'])) as $row) {
                            foreach ($columns as $c) {
                                $add($prefix.$key.'.'.$row['key'].'.'.$c['key'], $label($row['label'] ?? $row['key']).' — '.$label($c['label'] ?? $c['key']), $c);
                            }
                        }
                        break;
                    case 'church_table':
                        foreach ($columns as $c) {
                            $add($prefix.$key.'.'.$c['key'], $label($c['label'] ?? $c['key']), $c);
                        }
                        break;
                    case 'repeating_table':
                        foreach (array_filter($columns, fn ($c) => ($c['total'] ?? null) === 'sum') as $c) {
                            $add($prefix.$key.'.'.$c['key'], $label($c['label'] ?? $c['key']), $c);
                        }
                        break;
                    case 'sign_off':
                        break;
                    default:
                        foreach (self::items($section) as $item) {
                            if (self::summable($item)) {
                                $no = (string) ($item['no'] ?? '');
                                $add($prefix.$key.'.'.$item['key'], ($no !== '' ? $no.'. ' : '').$label($item['label'] ?? $item['key']), $item);
                            }
                        }
                }
            }
        };
        $walk($definition['sections'] ?? [], '');

        return $out;
    }
}
