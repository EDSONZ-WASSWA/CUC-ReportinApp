<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 11 (L304.1, D91, D92): every fund on any paper, in the cash book's order first, each active,
 * for a conference whose `money.fund_columns` is missing or empty. A conference that saved its own
 * list keeps it. Frozen constants: ConferenceSettingsSeeder::FUND_COLUMNS carries the same list for
 * fresh installs.
 */
return new class extends Migration
{
    private const FUNDS = [
        ['tithe', 'Tithe', 'trust', null],
        ['camp_meeting_offering', 'Camp Meeting Offering', 'trust', null],
        ['sabbath_school', 'Sabbath School', 'combined', 'combined_offering'],
        ['birthday_thanks', 'Birthday Thanks', 'combined', 'combined_offering'],
        ['divine_offering', 'Divine Offering', 'combined', 'combined_offering'],
        ['thirteenth_sabbath', '13th Sabbath', 'trust', null],
        ['gc_session', 'GC Session', 'trust', null],
        ['kireka_hospital', 'Kireka Adventist Hospital (Eddwaliro)', 'trust', null],
        ['prime_radio', 'Prime Radio', 'trust', null],
        ['camp_meeting_expense', 'Camp Meeting Expense', 'local', null],
        ['hope_channel', 'Hope Channel', 'trust', null],
        ['hope_tv', 'Hope TV', 'trust', null],
        ['cuc_media_center', 'CUC Media Center', 'trust', null],
        ['adra', 'ADRA', 'trust', null],
        ['local_offering', 'Local Offering', 'local', null],
    ];

    /** @return list<array<string, mixed>> */
    private function list(): array
    {
        $out = [];
        foreach (self::FUNDS as $i => [$key, $label, $kind, $group]) {
            $out[] = array_filter(['key' => $key, 'label' => ['en' => $label], 'kind' => $kind, 'group' => $group, 'order' => ($i + 1) * 10, 'active' => true],
                fn ($v) => $v !== null);
        }

        return $out;
    }

    public function up(): void
    {
        $value = json_encode($this->list(), JSON_UNESCAPED_UNICODE);
        foreach (DB::table('conferences')->whereNull('deleted_at')->pluck('id') as $conferenceId) {
            $row = DB::table('settings')->where('conference_id', $conferenceId)->where('key', 'money.fund_columns')->whereNull('deleted_at')->first();
            if ($row === null) {
                DB::table('settings')->insert(['conference_id' => $conferenceId, 'key' => 'money.fund_columns', 'value' => $value, 'created_at' => now(), 'updated_at' => now()]);
            } elseif (json_decode((string) $row->value, true) === []) {
                DB::table('settings')->where('id', $row->id)->update(['value' => $value, 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        $value = $this->list();
        foreach (DB::table('settings')->where('key', 'money.fund_columns')->whereNull('deleted_at')->get() as $row) {
            if (json_decode((string) $row->value, true) === $value) {
                DB::table('settings')->where('id', $row->id)->update(['value' => '[]', 'updated_at' => now()]);
            }
        }
    }
};
