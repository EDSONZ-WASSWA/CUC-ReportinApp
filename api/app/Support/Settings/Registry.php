<?php

namespace App\Support\Settings;

use App\Services\Auth\SecondStep;

/**
 * Every conference setting, listed once (docs/p2/DESIGN.md L2, API_CONTRACT.md "Settings registry").
 * Only neutral defaults live here: no conference's own text. A conference's values are rows in
 * `settings` (written by data migration 2026_12_23_300002, DatabaseSeeder and the settings screen),
 * or, for the four values that already had a column, `conferences` columns.
 *
 * Entry shape: group, type, default, public (sent before sign-in), column (a conferences column, or
 * null for a settings row), next (the cycle whose next period a change waits for, or null), rules
 * (Laravel rules for the value), options (allowed values of an enum or list).
 */
final class Registry
{
    // L204: `exports` left with its only item, exports.assembled_forms (L197).
    // L239, L238.2 (phase 9): `security` holds the roles that must also use the second step.
    // L254.1: `privacy` holds the privacy notice, shown by GET /privacy.
    // Phase 11 (L304, L305.5, L306.5): `treasury` holds the church treasury's numbers.
    public const GROUPS = ['organisation', 'calendar', 'money', 'languages', 'dashboard', 'session', 'security', 'backups', 'privacy', 'treasury'];

    public const LANGUAGES = ['en', 'lg'];

    public const CYCLES = ['weekly', 'monthly', 'quarterly', 'biannual', 'annual'];

    public const WEEK_STARTS = ['sunday', 'monday'];

    /**
     * Figures the code computes (D81, L9) and what each needs: `number` and `money` a form and a
     * metric field, `report` a form only.
     */
    public const FIGURES = [
        'membership' => 'number',
        'baptisms' => 'number',
        'seventh_sabbath' => 'number',
        'tithe_received' => 'money',
        'tithe_remitted' => 'money',
        'statistics_report' => 'report',
        'church_grid' => 'report',
        'presidents_report' => 'report',
        'district_monthly_report' => 'report',
        // Phase 6 (L168, L169): the extra statistics and the monthly tithe detail.
        'membership_opening' => 'number',
        'gain_profession' => 'number',
        'gain_letters' => 'number',
        'gain_adjustments' => 'number',
        'loss_letters' => 'number',
        'loss_deaths' => 'number',
        'loss_apostasy' => 'number',
        'loss_missing' => 'number',
        'loss_adjustments' => 'number',
        'tithe_received_m1' => 'money',
        'tithe_received_m2' => 'money',
        'tithe_received_m3' => 'money',
        'tithe_remitted_m1' => 'money',
        'tithe_remitted_m2' => 'money',
        'tithe_remitted_m3' => 'money',
        'tithe_target' => 'money',
    ];

    /** @var array<string, array<string, mixed>>|null the list, built once per process (it holds no conference data) */
    private static ?array $all = null;

    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        return self::$all ??= [
            'org.name' => self::entry('organisation', 'string', null, public: true, column: 'name', rules: ['required', 'string', 'min:1', 'max:200']),
            'org.short_name' => self::entry('organisation', 'string', '', public: true, rules: ['present', 'nullable', 'string', 'max:32']),
            'org.app_name' => self::entry('organisation', 'string', 'Reporting', public: true, rules: ['required', 'string', 'max:60']),
            'org.logo' => self::entry('organisation', 'read_only', null, public: true, column: 'logo_path'),
            'org.reference_prefix' => self::entry('organisation', 'string', '', rules: ['present', 'nullable', 'string', 'max:32']),
            'org.letterhead.address' => self::entry('organisation', 'text', '', public: true, rules: ['present', 'nullable', 'string', 'max:200']),
            'org.letterhead.phone' => self::entry('organisation', 'string', '', public: true, rules: ['present', 'nullable', 'string', 'max:40']),
            'org.letterhead.email' => self::entry('organisation', 'email', '', public: true, rules: ['present', 'nullable', 'email', 'max:120']),
            'org.letterhead.website' => self::entry('organisation', 'url', '', public: true, rules: ['present', 'nullable', 'url:http,https', 'max:120']),
            // L255: whom to ask for help, on the sign-in and help screens (GET /config `organisation.help`).
            'help.contact_name' => self::entry('organisation', 'string', '', public: true, rules: ['present', 'nullable', 'string', 'max:120']),
            'help.contact_phone' => self::entry('organisation', 'string', '', public: true, rules: ['present', 'nullable', 'string', 'max:40']),
            'help.contact_email' => self::entry('organisation', 'email', '', public: true, rules: ['present', 'nullable', 'email', 'max:120']),
            'pdf.office_use_label' => self::entry('organisation', 'string', '— for office use', rules: ['present', 'nullable', 'string', 'max:120']),
            'pdf.footer_text' => self::entry('organisation', 'string', 'Generated from the reporting system', rules: ['present', 'nullable', 'string', 'max:200']),

            'calendar.timezone' => self::entry('calendar', 'timezone', null, rules: ['required', 'string', 'timezone:all']),
            'calendar.week_start' => self::entry('calendar', 'enum', 'sunday', next: 'weekly', rules: ['required', 'string'], options: self::WEEK_STARTS),
            'calendar.fiscal_year_start_month' => self::entry('calendar', 'integer', 1, next: 'annual', rules: ['required', 'integer', 'in:1,4,7,10'], options: [1, 4, 7, 10]),
            'calendar.cycles' => self::entry('calendar', 'list', self::CYCLES, rules: ['required', 'array', 'min:1'], options: self::CYCLES),
            // L215.2: the go-live date; a period that ends before it is not expected (App\Support\ReportingStart).
            'reporting.starts_on' => self::entry('calendar', 'date', null, rules: ['nullable', 'date_format:Y-m-d']),

            'money.default_currency' => self::entry('money', 'enum', null, column: 'default_currency', rules: ['required', 'string', 'max:8']),
            'money.denominations' => self::entry('money', 'currencies', [], rules: ['present', 'array']),
            'money.fund_columns' => self::entry('money', 'fund_columns', [], rules: ['present', 'array', 'max:40']),

            'languages.enabled' => self::entry('languages', 'list', ['en'], public: true, rules: ['required', 'array', 'min:1'], options: self::LANGUAGES),
            'languages.default' => self::entry('languages', 'enum', null, public: true, column: 'default_language', rules: ['required', 'string'], options: self::LANGUAGES),

            'dashboard.figures' => self::entry('dashboard', 'figures', [], rules: ['present', 'array']),
            // L197: `exports.assembled_forms` left the registry (every form compiles); stored values stay unread.

            // L239.2 (D46's defaults): web sessions end after these minutes idle, by class, and after
            // web_max_hours in any case; phones after native_days. `session.idle_timeout_minutes`
            // left the registry; its stored rows stay, unread.
            'session.web_idle_minutes_privileged' => self::entry('session', 'integer', 15, rules: ['required', 'integer', 'min:5', 'max:240']),
            'session.web_idle_minutes_other' => self::entry('session', 'integer', 30, rules: ['required', 'integer', 'min:5', 'max:240']),
            'session.web_max_hours' => self::entry('session', 'integer', 12, rules: ['required', 'integer', 'min:1', 'max:72']),
            'session.native_days' => self::entry('session', 'integer', 30, rules: ['required', 'integer', 'min:1', 'max:90']),

            // L238.2: roles that must use the second step as well; the required ones cannot be removed.
            'security.second_step_extra_roles' => self::entry('security', 'roles', [], rules: ['present', 'array'], options: SecondStep::EXTRA_ROLE_OPTIONS),

            'backups.file_prefix' => self::entry('backups', 'string', 'backup-', rules: ['required', 'string', 'regex:/^[a-z0-9][a-z0-9-]{0,39}$/']),
            // L242.4: keep the newest keep_daily backups, plus the newest of each of the last keep_monthly
            // months. `backups.retention` left the registry; its stored rows stay, unread.
            'backups.keep_daily' => self::entry('backups', 'integer', 14, rules: ['required', 'integer', 'min:1', 'max:60']),
            'backups.keep_monthly' => self::entry('backups', 'integer', 12, rules: ['required', 'integer', 'min:0', 'max:36']),

            // L254.1: the owner's approved privacy notice, `{en, lg?}`, served by GET /privacy (not by /config).
            'privacy.policy' => self::entry('privacy', 'localized_text', [], rules: ['present', 'array']),

            // ---- Phase 11 (L303.6, L304, L305.5, L306.5) ----
            // D92: the share of a combined group that stays in the local church budget; read at publish.
            'money.combined_local_pct' => self::entry('money', 'integer', 50, rules: ['required', 'integer', 'min:0', 'max:100']),
            // P49: the church-defined local funds of the cash book; read at publish.
            'treasury.local_columns_max' => self::entry('treasury', 'integer', 4, rules: ['required', 'integer', 'min:0', 'max:8']),
            'treasury.banking_days' => self::entry('treasury', 'integer', 3, rules: ['required', 'integer', 'min:0', 'max:14']),
            // B8: the weekly report's field holding the declaration's total, for the reconciliation (L309).
            'treasury.declaration_total' => self::entry('treasury', 'string', 'total_bankings', rules: ['required', 'string', 'regex:/^[a-z][a-z0-9_]{0,63}$/']),
            'treasury.usual_range.lookback' => self::entry('treasury', 'integer', 12, rules: ['required', 'integer', 'min:6', 'max:52']),
            'treasury.usual_range.min_weeks' => self::entry('treasury', 'integer', 6, rules: ['required', 'integer', 'min:3', 'max:52']),
            'treasury.usual_range.mad' => self::entry('treasury', 'integer', 4, rules: ['required', 'integer', 'min:1', 'max:10']),
            'treasury.usual_range.ratio' => self::entry('treasury', 'integer', 2, rules: ['required', 'integer', 'min:2', 'max:10']),
            // D47 (provisional, Q29): the notice read to a new giver; each saved change makes a new version.
            'privacy.giver_notice' => self::entry('privacy', 'localized_text', ['en' => self::GIVER_NOTICE], rules: ['present', 'array']),
            'privacy.giver_notice_version' => self::entry('privacy', 'read_only', 1),
            'privacy.retention' => self::entry('privacy', 'retention', ['giving_rows' => ['years' => 7, 'action' => 'anonymise']], rules: ['present', 'array']),
            // D47: nothing is anonymised until a system owner confirms (POST /admin/privacy/retention-confirmed).
            'privacy.retention_confirmed' => self::entry('privacy', 'read_only', false),
        ];
    }

    /**
     * Phase 11 (D47, Q29): the neutral placeholder notice, until the owner's approved text is saved.
     * It names what is kept, why, who sees it and for how long.
     */
    public const GIVER_NOTICE = 'Your name, your gender and what you give are recorded by the church treasurer to keep the church\'s accounts. '
        .'They are seen only by the church treasurer, the district pastor, the conference officers and the church auditors. '
        .'They are kept for 7 years after the year of the gift, then your name is removed. (To be replaced by the conference\'s approved text.)';

    /** Phase 11 (L303.6): the record types `privacy.retention` holds, and what may happen to them. */
    public const RETENTION_TYPES = ['giving_rows'];

    /** @return array<string, mixed>|null */
    public static function get(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }

    /**
     * @param  list<string>  $rules
     * @param  list<string>|null  $options
     * @return array<string, mixed>
     */
    private static function entry(
        string $group,
        string $type,
        mixed $default,
        bool $public = false,
        ?string $column = null,
        ?string $next = null,
        array $rules = [],
        ?array $options = null,
    ): array {
        return compact('group', 'type', 'default', 'public', 'column', 'next', 'rules', 'options');
    }
}
