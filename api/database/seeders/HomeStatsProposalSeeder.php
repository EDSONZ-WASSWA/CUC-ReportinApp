<?php

namespace Database\Seeders;

use App\Models\Form;
use App\Models\FormHomeStat;
use App\Services\AuditLogger;
use App\Services\Forms\FormPresenter;
use App\Services\Forms\HomeStats;
use App\Support\CurrentConference;
use Illuminate\Database\Seeder;

/**
 * L198, D41: the Home statistics proposed in docs/p5/HOME_STATS_PROPOSAL.md, and the youth
 * investiture rates by club (L167, D87) as `ratio` cards, seeded as each form's statistics.
 * Idempotent and never over a builder change: a form gets them only when it has never had any
 * statistic (soft-deleted rows count, so a removal in the builder stays removed). Rows the checks
 * refuse (a field the form no longer has) are left out. Each seeded form is audited
 * `form.home_stats.seed`. The owner changes them in the builder.
 */
class HomeStatsProposalSeeder extends Seeder
{
    /** form key => [field_key, kind, total, English label, denominator_key?] */
    public const PROPOSAL = [
        'church_monthly' => [
            ['stats.memberships', 'kpi', 'latest', 'Membership'],
            ['stats.baptisms_ytd', 'line', 'sum', 'Baptisms per quarter'],
            ['stats.tithe_ytd', 'bars_zone', 'sum', 'Tithe by zone'],
            ['stats.small_groups', 'kpi', 'latest', 'Active small groups'],
        ],
        'district_monthly' => [
            ['c.c6', 'line', 'sum', 'Baptisms per month (district leaders)'],
            ['b.b1', 'bars_district', 'sum', 'Churches visited this month'],
        ],
        'secretary_stats_q' => [
            ['stats.6', 'kpi', 'latest', 'Membership at the end of the quarter'],
            ['stats.6', 'donut', 'latest', 'Membership by zone'],
            ['stats.4a', 'line', 'sum', 'Baptisms per quarter'],
            ['stats.4b', 'kpi', 'sum', 'Profession of faith'],
            ['stats.5d', 'kpi', 'sum', 'Members missing'],
            ['stats.21', 'kpi', 'latest', 'Churches'],
        ],
        'church_tithe_q' => [
            ['tithe.total_received', 'kpi', 'sum', 'Tithe received this quarter'],
            ['tithe.total_remitted', 'line', 'sum', 'Tithe remitted to the conference per quarter'],
            ['tithe.outstanding', 'bars_zone', 'sum', 'Tithe outstanding by zone'],
        ],
        'monthly_financial' => [
            ['remittances.total', 'line', 'sum', 'Monthly remittances'],
        ],
        'land_q' => [
            ['f.f_no_titles', 'bars_zone', 'latest', 'Church lands without titles, by zone'],
            ['f.f_disputes', 'kpi', 'latest', 'Lands with unresolved disputes'],
            ['f.f_new', 'kpi', 'sum', 'New land acquisitions this quarter'],
        ],
        'development_h' => [
            ['structures.st_incomplete', 'bars_zone', 'latest', 'Churches with incomplete buildings, by zone'],
            ['projects.p_q', 'kpi', 'sum', 'Raised by local development fundraisers'],
        ],
        'digital_media_q' => [
            ['media.fb_followers', 'kpi', 'latest', 'Facebook followers'],
            ['media.yt_followers', 'kpi', 'latest', 'YouTube subscribers'],
            ['media.yt_watch_hours', 'line', 'sum', 'YouTube watch hours per quarter'],
            ['media.fb_reach', 'bars_zone', 'sum', 'Facebook reach by zone'],
        ],
        'personal_ministries_q' => [
            ['items.i25', 'kpi', 'sum', 'Baptisms this quarter'],
            ['items.i24', 'line', 'sum', 'Converts per quarter'],
            ['items.i4', 'bars_zone', 'sum', 'Bible studies by zone'],
            ['items.i14', 'kpi', 'latest', 'Active small groups'],
        ],
        'sabbath_school_q' => [
            ['b.b_total', 'kpi', 'latest', 'Sabbath School membership'],
            ['f.f2', 'line', 'sum', 'Average weekly attendance'],
            ['g.g7', 'bars_zone', 'sum', 'Baptisms from Sabbath School evangelism, by zone'],
        ],
        'womens_ministries_q' => [
            ['report.baptisms', 'kpi', 'sum', 'Baptisms this quarter'],
            ['report.sda_women', 'line', 'sum', 'SDA women attending per quarter'],
            ['report.non_sda_women', 'kpi', 'sum', 'Non-SDA women attending'],
            ['report.evangelistic_meetings', 'bars_zone', 'sum', 'Evangelistic meeting series by zone'],
        ],
        'youth_q' => [
            ['a_membership.total', 'kpi', 'latest', 'Club and ministry membership'],
            ['a.a1', 'bars_zone', 'latest', 'Active clubs and ministries by zone'],
            ['b.b3', 'kpi', 'sum', 'Students baptised through PCM'],
            ['c.c2', 'kpi', 'sum', 'Baptisms from institutional ministry'],
            ['a_persons.invested', 'kpi', 'sum', 'Persons invested this quarter'],
            ['a_persons.inducted', 'kpi', 'sum', 'Persons inducted this quarter'],
            // L167, D87: each club's investiture rate, persons invested ÷ the club's members (item 3);
            // Master Guides and Senior Youth Leaders against item 2.
            ['a_persons.adventurers.invested', 'ratio', 'sum', 'Adventurer investiture rate', 'a_membership.adventurer.total'],
            ['a_persons.pathfinders.invested', 'ratio', 'sum', 'Pathfinder investiture rate', 'a_membership.pathfinder.total'],
            ['a_persons.ambassadors.invested', 'ratio', 'sum', 'Ambassador investiture rate', 'a_membership.ambassador.total'],
            ['a_persons.mg_syl.invested', 'ratio', 'sum', 'Master Guide and Senior Youth Leader investiture rate', 'a.a2'],
        ],
        'youth_m' => [
            ['a.a3', 'line', 'sum', 'Youth baptisms per month'],
            ['a.a2', 'line', 'sum', 'Young people taking part per month'],
        ],
    ];

    public function run(): void
    {
        $forms = Form::withoutGlobalScope('conference')->whereIn('key', array_keys(self::PROPOSAL))->orderBy('id')->get();
        foreach ($forms as $form) {
            app(CurrentConference::class)->within((int) $form->conference_id, fn () => self::seedForm($form));
        }
    }

    /** @return int the statistics written (0 when the form already has or had some) */
    public static function seedForm(Form $form): int
    {
        if (FormHomeStat::withTrashed()->where('form_id', $form->id)->exists()) {
            return 0;
        }
        $stats = array_map(fn (array $row, int $i) => [
            'field_key' => $row[0], 'kind' => $row[1], 'total' => $row[2], 'label' => ['en' => $row[3]],
            'denominator_key' => $row[4] ?? null, 'sort' => $i + 1, 'active' => true,
        ], self::PROPOSAL[$form->key] ?? [], array_keys(self::PROPOSAL[$form->key] ?? []));
        [$rows] = HomeStats::lenient(HomeStats::fields($form), $stats);
        if ($rows === []) {
            return 0;
        }
        foreach ($rows as $row) {
            FormHomeStat::query()->create(['form_id' => $form->id] + $row);
        }
        AuditLogger::record('form.home_stats.seed', (int) $form->conference_id, null, 'form', $form->id,
            ['before' => [], 'after' => FormPresenter::homeStats($form), 'seeded' => true]);

        return count($rows);
    }
}
