<?php

namespace App\Support\Settings;

use App\Forms\MetricFields;
use App\Services\SettingsService;

/**
 * Where each figure the code computes comes from (D81, L9, L55): setting `dashboard.figures`,
 * validated against published form versions when it is saved. The code names figures, never forms
 * or fields; a figure with no source reads as "no data".
 */
final class FigureSources
{
    public const TOTALS_ROW = '_totals';

    /** @return array{form_key: string, field_key?: string, row_key?: string}|null */
    public static function source(string $figure, ?int $conferenceId = null): ?array
    {
        $all = Settings::instance()->get('dashboard.figures', $conferenceId);
        $source = is_array($all) ? ($all[$figure] ?? null) : null;

        return is_array($source) && is_string($source['form_key'] ?? null) ? $source : null;
    }

    /**
     * A money figure read from the treasurers' final weekly totals (L307.3, L313.6):
     * `{source: "treasury", fund?|kind?|group?, measure}` as saved, else null. A target never is (L313.8).
     *
     * @return array{source: string, fund?: string, kind?: string, group?: string, measure: string}|null
     */
    public static function treasury(string $figure, ?int $conferenceId = null): ?array
    {
        $all = Settings::instance()->get('dashboard.figures', $conferenceId);
        $source = is_array($all) ? ($all[$figure] ?? null) : null;

        return $figure !== 'tithe_target' && is_array($source) && ($source['source'] ?? null) === 'treasury' ? $source : null;
    }

    public static function form(string $figure, ?int $conferenceId = null): ?string
    {
        return self::source($figure, $conferenceId)['form_key'] ?? null;
    }

    public static function field(string $figure, ?int $conferenceId = null): ?string
    {
        $field = self::source($figure, $conferenceId)['field_key'] ?? null;

        return is_string($field) ? $field : null;
    }

    /**
     * The row the figure's total is read from (L55): the saved `row_key` when there is one, null
     * (the metric with no row) for a scalar field, else the totals row of a table column.
     */
    public static function row(string $figure, ?int $conferenceId = null): ?string
    {
        $source = self::source($figure, $conferenceId);
        $row = $source['row_key'] ?? null;
        if (is_string($row) && $row !== '') {
            return $row;
        }
        $field = $source['field_key'] ?? null;
        if ($source === null || ! is_string($field)) {
            return self::TOTALS_ROW;
        }

        return self::read($source['form_key'], $field, $conferenceId) === MetricFields::SCALAR ? null : self::TOTALS_ROW;
    }

    /**
     * Whether the figure has rows per church (L223.3): its source field is a church-table column of
     * the form's governing (else latest) published version, read from its totals row.
     */
    public static function perChurch(string $figure, ?int $conferenceId = null): bool
    {
        $source = self::source($figure, $conferenceId);
        $field = $source['field_key'] ?? null;
        if ($source === null || ! is_string($field) || self::row($figure, $conferenceId) !== self::TOTALS_ROW) {
            return false;
        }
        $settings = Settings::instance();
        $id = $settings->conferenceId($conferenceId);
        if ($id === null) {
            return false;
        }
        $formKey = $source['form_key'];
        $columns = $settings->remember($id, 'church_columns:'.$formKey, function () use ($id, $formKey) {
            $definition = SettingsService::publishedDefinition($id, $formKey);

            return $definition === null ? [] : MetricFields::churchColumns($definition);
        });

        return in_array($field, $columns, true);
    }

    /** `scalar`, `total` or null for a field of a form's governing (else latest) published version. */
    private static function read(string $formKey, string $field, ?int $conferenceId): ?string
    {
        $settings = Settings::instance();
        $id = $settings->conferenceId($conferenceId);
        if ($id === null) {
            return null;
        }
        $fields = $settings->remember($id, 'metric_fields:'.$formKey, function () use ($id, $formKey) {
            $definition = SettingsService::publishedDefinition($id, $formKey);

            return $definition === null ? [] : MetricFields::of($definition);
        });

        return $fields[$field]['read'] ?? null;
    }
}
