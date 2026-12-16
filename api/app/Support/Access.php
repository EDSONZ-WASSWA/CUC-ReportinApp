<?php

namespace App\Support;

/**
 * The role and permission catalogue (build prompt sections 11.1 and 11.3) and the default grant of
 * permissions to roles. The grant table is a decision (the prompt lists the permissions, not who
 * holds them); see DECISIONS.md. Code checks permissions, never role names, except for data scope.
 */
final class Access
{
    public const PLATFORM_OWNER = 'platform_owner';
    public const CONFERENCE_ADMIN = 'conference_admin';
    public const PRESIDENT = 'president';
    public const EXECUTIVE_SECRETARY = 'executive_secretary';
    public const EXECUTIVE_TREASURER = 'executive_treasurer';
    public const OFFICER_ASSISTANT = 'officer_assistant';
    public const DEPARTMENTAL_DIRECTOR = 'departmental_director';
    public const ZONE_LEADER = 'zone_leader';
    public const DISTRICT_PASTOR = 'district_pastor';
    public const ASSOCIATE_PASTOR = 'associate_pastor';
    public const DELEGATED_USER = 'delegated_user';

    /** Role key => English label. */
    public const ROLES = [
        self::PLATFORM_OWNER => 'Platform Owner',
        self::CONFERENCE_ADMIN => 'Conference Administrator',
        self::PRESIDENT => 'President',
        self::EXECUTIVE_SECRETARY => 'Executive Secretary',
        self::EXECUTIVE_TREASURER => 'Executive Treasurer',
        self::OFFICER_ASSISTANT => 'Officer Assistant',
        self::DEPARTMENTAL_DIRECTOR => 'Departmental Director',
        self::ZONE_LEADER => 'Zone Leader',
        self::DISTRICT_PASTOR => 'District Pastor',
        self::ASSOCIATE_PASTOR => 'Associate Pastor',
        self::DELEGATED_USER => 'Delegated User',
    ];

    public const OFFICERS = [self::PRESIDENT, self::EXECUTIVE_SECRETARY, self::EXECUTIVE_TREASURER];

    /** May approve or reject registrations and create accounts (section 3 and 11.4). */
    public const APPROVERS = [...self::OFFICERS, self::CONFERENCE_ADMIN];

    public const PERMISSIONS = [
        'users.approve', 'users.update', 'users.reset_password', 'departments.create',
        'forms.design.any', 'forms.design.own',
        'reports.fill.district', 'reports.fill.zone',
        'reports.view.all', 'reports.view.owned_forms', 'reports.view.zone', 'reports.view.district',
        'reports.return', 'reports.mark_received', 'reports.reopen', 'reports.export',
        'announcements.send', 'reminders.send', 'delegations.manage', 'targets.manage',
        'backups.manage', 'currencies.manage', 'settings.manage', 'data.purge', 'audit.view',
        'demo.manage', 'conferences.manage',
    ];

    private const OFFICER_GRANTS = [
        'users.approve', 'users.update', 'departments.create', 'forms.design.any', 'reports.view.all',
        'reports.return', 'reports.export', 'announcements.send', 'reminders.send', 'delegations.manage',
        'targets.manage', 'audit.view',
    ];

    /** @return array<string, list<string>> role => permissions */
    public static function grants(): array
    {
        $adminOnlyExcluded = ['conferences.manage', 'demo.manage'];

        return [
            self::PLATFORM_OWNER => ['conferences.manage', 'demo.manage'],
            self::CONFERENCE_ADMIN => array_values(array_diff(self::PERMISSIONS, $adminOnlyExcluded)),
            self::PRESIDENT => self::OFFICER_GRANTS,
            self::EXECUTIVE_SECRETARY => [...self::OFFICER_GRANTS, 'users.reset_password', 'reports.mark_received'],
            self::EXECUTIVE_TREASURER => self::OFFICER_GRANTS,
            self::OFFICER_ASSISTANT => ['reports.view.all', 'reports.export'],
            self::DEPARTMENTAL_DIRECTOR => ['forms.design.own', 'reports.view.owned_forms', 'reports.return', 'reports.export', 'announcements.send'],
            self::ZONE_LEADER => ['reports.view.zone', 'reports.fill.zone', 'reports.fill.district', 'reports.view.district', 'reports.export'],
            self::DISTRICT_PASTOR => ['reports.fill.district', 'reports.view.district', 'reports.export'],
            self::ASSOCIATE_PASTOR => ['reports.fill.district', 'reports.view.district', 'reports.export'],
            self::DELEGATED_USER => [],
        ];
    }
}
