<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The audit log's categories (L243.1), by action: a prefix (`auth.`) or one exact action. The first
 * rule that matches wins; an action no rule matches is `other`. The SQL filter and the label of a
 * row read the same list, so they always agree.
 */
final class AuditCategories
{
    public const CATEGORIES = [
        'sign_in', 'accounts', 'roles', 'configuration', 'forms', 'reports', 'giving_views', 'interventions', 'backups', 'other',
    ];

    /** [category, prefix-or-action, is a prefix] in match order. */
    private const RULES = [
        ['sign_in', 'auth.', true],
        ['roles', 'role.', true],
        ['accounts', 'user.', true],
        ['accounts', 'account.', true],
        ['accounts', 'posting.', true],
        ['accounts', 'zone_leader.', true],
        ['accounts', 'assistant.', true],
        ['accounts', 'delegation.', true],
        ['accounts', 'department.member_', true],
        ['configuration', 'settings.', true],
        ['configuration', 'reporting_policy.', true],
        ['configuration', 'currency.', true],
        ['configuration', 'translations.', true],
        ['configuration', 'target.', true],
        ['configuration', 'department.create', false],
        ['configuration', 'department.update', false],
        ['configuration', 'department.retire', false],
        ['configuration', 'department.restore', false],
        ['configuration', 'zone.', true],
        ['configuration', 'district.', true],
        ['configuration', 'church.', true],
        ['configuration', 'structure_type.', true],
        ['configuration', 'churches.import', false],
        ['configuration', 'form_audiences.', true],
        ['forms', 'form.', true],
        ['forms', 'form_request.', true],
        ['reports', 'submission.', true],
        ['reports', 'edit_request.', true],
        ['reports', 'waiver.', true],
        ['reports', 'reminder.', true],
        ['giving_views', 'giving.view', false],
        // Phase 11 (L303.3, L310): the givers list is giving by name; treasury and audit steps are reports.
        ['giving_views', 'givers.view', false],
        ['reports', 'giver.', true],
        ['reports', 'giver_rights.', true],
        ['reports', 'treasury.', true],
        ['reports', 'finding.', true],
        ['reports', 'audit_period.', true],
        ['reports', 'audit.report', false],
        ['accounts', 'auditor.', true],
        ['configuration', 'local_fund.', true],
        ['configuration', 'privacy.', true],
        ['interventions', 'intervention.', true],
        ['backups', 'backup.', true],
    ];

    public static function of(string $action): string
    {
        foreach (self::RULES as [$category, $value, $prefix]) {
            if ($prefix ? str_starts_with($action, $value) : $action === $value) {
                return $category;
            }
        }

        return 'other';
    }

    /** Keeps the rows of one category; `other` keeps the rows no rule matches. */
    public static function apply(Builder|QueryBuilder $query, string $category, string $column = 'action'): void
    {
        $rules = array_values(array_filter(self::RULES, fn (array $r) => $category === 'other' || $r[0] === $category));
        $match = function ($q) use ($rules, $column) {
            foreach ($rules as [, $value, $prefix]) {
                $prefix
                    ? $q->orWhere($column, 'like', Like::escape($value).'%')
                    : $q->orWhere($column, $value);
            }
        };
        $category === 'other' ? $query->whereNot($match) : $query->where($match);
    }
}
