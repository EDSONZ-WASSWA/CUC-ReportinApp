<?php

namespace App\Console\Commands;

use App\Models\AppNotification;
use App\Models\Conference;
use App\Models\District;
use App\Models\Form;
use App\Models\Period;
use App\Models\Setting;
use App\Models\Submission;
use App\Models\User;
use App\Models\Zone;
use App\Services\NotificationService;
use App\Support\CurrentConference;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Daily "deadline approaching / just passed" sweep. For every published form and period,
 * pastors (district-level forms) and zone leaders (zone-level forms) without a submitted
 * report get one report_reminder notification on each configured offset day — N days before
 * the due date and N days after it. Officers are intentionally skipped; the overdue sweep
 * already covers them. Idempotent per day: data.key carries the Kampala date.
 */
class NotifyReminders extends Command
{
    protected $signature = 'reports:notify-reminders';

    protected $description = 'Remind pastors and zone leaders of upcoming or just-passed report deadlines';

    /** Scan periods ending within this window — no ancient history, no far future. */
    private const WINDOW_BACK_DAYS = 90;

    private const WINDOW_AHEAD_DAYS = 60;

    private int $sent = 0;

    public function handle(): int
    {
        Conference::query()->each(function (Conference $conference) {
            app(CurrentConference::class)->within($conference->id, fn () => $this->sweep($conference));
        });
        $this->info("Sent {$this->sent} reminder notification(s).");

        return self::SUCCESS;
    }

    private function sweep(Conference $conference): void
    {
        $before = $this->dayList('reporting.reminder_days_before', [7]);
        $after = $this->dayList('reporting.reminder_days_after', [5]);
        if ($before === [] && $after === []) {
            return;
        }

        // All day arithmetic in Africa/Kampala — the business timezone deadlines mean.
        $today = Carbon::now('Africa/Kampala')->startOfDay();

        $periods = Period::query()
            ->where('ends_on', '>=', $today->copy()->subDays(self::WINDOW_BACK_DAYS)->toDateString())
            ->where('ends_on', '<=', $today->copy()->addDays(self::WINDOW_AHEAD_DAYS)->toDateString())
            ->get();
        if ($periods->isEmpty()) {
            return;
        }

        $forms = Form::query()->where('status', 'published')->get();
        $districts = District::query()->where('status', 'active')->get();
        // Zones have no status column — the global scope already excludes soft-deleted ones.
        $zones = Zone::query()->get();

        foreach ($periods as $period) {
            foreach ($forms->where('cycle', $period->cycle) as $form) {
                $due = $form->dueOn($period);
                $matches = collect($before)->contains(fn (int $n) => $due->copy()->subDays($n)->toDateString() === $today->toDateString())
                    || collect($after)->contains(fn (int $n) => $due->copy()->addDays($n)->toDateString() === $today->toDateString());
                if (! $matches) {
                    continue;
                }

                $subjects = $form->subject_level === 'district'
                    ? $districts->map(fn (District $d) => ['type' => 'district', 'id' => $d->id, 'name' => $d->name])
                    : $zones->map(fn (Zone $z) => ['type' => 'zone', 'id' => $z->id, 'name' => $z->name]);

                $submitted = Submission::query()
                    ->where('form_id', $form->id)
                    ->where('period_id', $period->id)
                    ->where('status', 'submitted')
                    ->pluck('subject_key')
                    ->all();

                foreach ($subjects as $subject) {
                    $subjectKey = "{$subject['type']}:{$subject['id']}";
                    if (in_array($subjectKey, $submitted, true)) {
                        continue;
                    }
                    $this->remind($conference, $form, $period, $subject, $subjectKey, $due, $today);
                }
            }
        }
    }

    private function remind(Conference $conference, Form $form, Period $period, array $subject, string $subjectKey, Carbon $due, Carbon $today): void
    {
        $key = "autoremind:{$form->key}:{$period->id}:{$subject['type']}:{$subject['id']}:{$today->toDateString()}";
        if (AppNotification::query()->where('type', 'report_reminder')->where('data->key', $key)->exists()) {
            return;
        }

        $recipients = $subject['type'] === 'district'
            ? User::query()->where('status', 'approved')
                ->whereHas('postings', fn ($q) => $q->where('status', 'active')->where('district_id', $subject['id']))->get()
            : User::query()->where('status', 'approved')
                ->whereHas('zoneLeaderships', fn ($q) => $q->whereNull('ends_on')->where('zone_id', $subject['id']))->get();
        if ($recipients->isEmpty()) {
            return;
        }

        NotificationService::notify($recipients, $conference->id, 'report_reminder',
            ['form' => $form->name, 'subject' => $subject['name'], 'period' => $period->label, 'due' => $due->toDateString()],
            ['key' => $key, 'form' => $form->key, 'period_id' => $period->id, 'subject_key' => $subjectKey]);
        $this->sent += $recipients->count();
    }

    /**
     * JSON-array-of-ints setting with the same storage pattern as reporting.due_offset_days.
     * Missing/invalid rows fall back to the default; an empty array disables that direction.
     *
     * @return array<int, int>
     */
    private function dayList(string $key, array $default): array
    {
        $raw = Setting::query()->where('key', $key)->value('value');
        if ($raw === null) {
            return $default;
        }
        $decoded = is_array($raw) ? $raw : json_decode((string) $raw, true);
        if (! is_array($decoded)) {
            return $default;
        }

        return array_values(array_filter(array_map(
            fn ($v) => is_numeric($v) ? max(0, min(30, (int) $v)) : null,
            $decoded,
        ), fn ($v) => $v !== null));
    }
}
