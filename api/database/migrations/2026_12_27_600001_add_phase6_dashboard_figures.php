<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 6 (L168, L169, D81): the figure sources of the extra statistics and of the monthly tithe
 * detail join each conference's `dashboard.figures`. Frozen constants, query builder only (no app
 * code). Only keys missing from the stored value are added, and only where the conference still
 * reads its membership from secretary_stats_q (the statistics keys) or its tithe from church_tithe_q
 * (the tithe keys): a conference that pointed them elsewhere chooses its own. Labels checked against
 * docs/paper-forms/INVENTORY.md (#7 and #9).
 */
return new class extends Migration
{
    /** Added when `membership` is read from this form. */
    private const STATS_FORM = 'secretary_stats_q';

    private const STATS = [
        'membership_opening' => ['form_key' => 'secretary_stats_q', 'field_key' => 'stats.3c'],
        'gain_profession' => ['form_key' => 'secretary_stats_q', 'field_key' => 'stats.4b'],
        'gain_letters' => ['form_key' => 'secretary_stats_q', 'field_key' => 'stats.4c'],
        'gain_adjustments' => ['form_key' => 'secretary_stats_q', 'field_key' => 'stats.4d'],
        'loss_letters' => ['form_key' => 'secretary_stats_q', 'field_key' => 'stats.5a'],
        'loss_deaths' => ['form_key' => 'secretary_stats_q', 'field_key' => 'stats.5b'],
        'loss_apostasy' => ['form_key' => 'secretary_stats_q', 'field_key' => 'stats.5c'],
        'loss_missing' => ['form_key' => 'secretary_stats_q', 'field_key' => 'stats.5d'],
        'loss_adjustments' => ['form_key' => 'secretary_stats_q', 'field_key' => 'stats.5e'],
    ];

    /** Added when `tithe_received` is read from this form. */
    private const TITHE_FORM = 'church_tithe_q';

    private const TITHE = [
        'tithe_received_m1' => ['form_key' => 'church_tithe_q', 'field_key' => 'tithe.m1_received'],
        'tithe_received_m2' => ['form_key' => 'church_tithe_q', 'field_key' => 'tithe.m2_received'],
        'tithe_received_m3' => ['form_key' => 'church_tithe_q', 'field_key' => 'tithe.m3_received'],
        'tithe_remitted_m1' => ['form_key' => 'church_tithe_q', 'field_key' => 'tithe.m1_remitted'],
        'tithe_remitted_m2' => ['form_key' => 'church_tithe_q', 'field_key' => 'tithe.m2_remitted'],
        'tithe_remitted_m3' => ['form_key' => 'church_tithe_q', 'field_key' => 'tithe.m3_remitted'],
        'tithe_target' => ['form_key' => 'church_tithe_q', 'field_key' => 'tithe.quarterly_target'],
    ];

    public function up(): void
    {
        foreach ($this->rows() as [$row, $figures]) {
            $added = $figures;
            if (($figures['membership']['form_key'] ?? null) === self::STATS_FORM) {
                $added += self::STATS;
            }
            if (($figures['tithe_received']['form_key'] ?? null) === self::TITHE_FORM) {
                $added += self::TITHE;
            }
            if ($added !== $figures) {
                $this->save($row->id, $added);
            }
        }
    }

    public function down(): void
    {
        foreach ($this->rows() as [$row, $figures]) {
            $kept = array_filter($figures, fn ($source, $figure) => ((self::STATS + self::TITHE)[$figure] ?? null) !== $source,
                ARRAY_FILTER_USE_BOTH);
            if ($kept !== $figures) {
                $this->save($row->id, $kept);
            }
        }
    }

    /** @return list<array{0: object, 1: array<string, mixed>}> every live `dashboard.figures` row with its map */
    private function rows(): array
    {
        $out = [];
        foreach (DB::table('settings')->where('key', 'dashboard.figures')->whereNull('deleted_at')->orderBy('id')->get(['id', 'value']) as $row) {
            $figures = json_decode((string) $row->value, true);
            if (is_array($figures) && ($figures === [] || ! array_is_list($figures))) {
                $out[] = [$row, $figures];
            }
        }

        return $out;
    }

    private function save(int $id, array $figures): void
    {
        DB::table('settings')->where('id', $id)->update([
            'value' => json_encode($figures, JSON_UNESCAPED_UNICODE),
            'updated_at' => now(),
        ]);
    }
};
