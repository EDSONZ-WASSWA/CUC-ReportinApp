<?php

namespace App\Console\Commands;

use App\Models\AppNotification;
use App\Models\Conference;
use App\Models\DepartmentUser;
use App\Models\District;
use App\Models\Form;
use App\Models\Period;
use App\Models\Submission;
use App\Models\User;
use App\Services\NotificationService;
use App\Support\Access;
use App\Support\CurrentConference;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Daily "missed the date" sweep (build prompt section 3). For every period whose due date passed
 * in the last 60 days, every expected subject without a submitted report triggers one in-app
 * notification per interested user. Idempotent: data.key marks each (form, period, subject) once.
 */
class NotifyOverdue extends Command
{
    protected $signature = 'reports:notify-overdue';

    protected $description = 'Notify officers, departments, zone leaders and pastors about reports past their due date';

    private const WINDOW_DAYS = 60;

    public function handle(): int
    {
        Conference::query()->each(function (Conference $conference) {
            app(CurrentConference::class)->within($conference->id, fn () => $this->sweep($conference));
        });

        return self::SUCCESS;
    }

    private function sweep(Conference $conference): void
    {
        $periods = Period::query()
            ->where('due_on', '<', now()->toDateString())
            ->where('due_on', '>=', now()->subDays(self::WINDOW_DAYS)->toDateString())
            ->get();
        if ($periods->isEmpty()) {
            return;
        }

        $forms = Form::query()->where('status', 'published')->get();
        $districts = District::query()->where('status', 'active')->with('zone')->get();
        $officers = $this->officers();

        foreach ($periods as $period) {
            foreach ($forms->where('cycle', $period->cycle) as $form) {
                if (! $form->dueOn($period)->endOfDay()->isPast()) {
                    continue;
                }
                $subjects = $form->subject_level === 'district'
                    ? $districts->map(fn (District $d) => ['type' => 'district', 'id' => $d->id, 'district' => $d])
                    : \App\Models\Zone::query()->get()->map(fn ($z) => ['type' => 'zone', 'id' => $z->id, 'zone' => $z]);

                $missing = Submission::query()
                    ->where('form_id', $form->id)
                    ->where('period_id', $period->id)
                    ->where('status', 'submitted')
                    ->pluck('subject_key')
                    ->all();

                foreach ($subjects as $subject) {
                    $subjectKey = "{$subject['type']}:{$subject['id']}";
                    if (in_array($subjectKey, $missing, true)) {
                        continue;
                    }
                    $this->notifyMissing($conference, $form, $period, $subject, $subjectKey, $officers);
                }
            }
        }
    }

    private function notifyMissing(Conference $conference, Form $form, Period $period, array $subject, string $subjectKey, Collection $officers): void
    {
        $key = "overdue:{$form->key}:{$period->id}:{$subjectKey}";
        $alreadySent = AppNotification::query()
            ->where('type', 'report_overdue')
            ->where('data->key', $key)
            ->exists();
        if ($alreadySent) {
            return;
        }

        $subjectName = ($subject['district'] ?? $subject['zone'] ?? null)?->name ?? $subjectKey;
        $replace = ['form' => $form->name, 'period' => $period->label, 'subject' => $subjectName, 'due' => $period->due_on->toDateString()];
        $data = ['key' => $key, 'form' => $form->key, 'period_id' => $period->id, 'subject_key' => $subjectKey];

        $pastors = collect();
        if ($subject['type'] === 'district') {
            $pastors = User::query()
                ->where('status', 'approved')
                ->whereHas('postings', fn ($q) => $q->where('status', 'active')->where('district_id', $subject['id']))
                ->get(['id', 'name', 'phone', 'email']);
        }

        // Officers and the owning department get the pastors' contacts so they can follow up.
        $withContacts = $data + ['pastors' => $pastors->map(fn (User $u) => [
            'name' => $u->name, 'phone' => $u->phone, 'email' => $u->email,
        ])->values()->all()];

        $departmentMembers = $form->department_id
            ? User::query()->whereIn('id', DepartmentUser::query()->where('department_id', $form->department_id)->select('user_id'))->get()
            : collect();

        $zoneLeader = isset($subject['district'])
            ? User::query()->whereHas('zoneLeaderships', fn ($q) => $q->whereNull('ends_on')->where('zone_id', $subject['district']->zone_id))->get()
            : User::query()->whereHas('zoneLeaderships', fn ($q) => $q->whereNull('ends_on')->where('zone_id', $subject['id']))->get();

        NotificationService::notify($officers->merge($departmentMembers), $conference->id, 'report_overdue', $replace, $withContacts);
        NotificationService::notify($zoneLeader->merge($pastors), $conference->id, 'report_overdue', $replace, $data);
    }

    /** The three officers: president, executive secretary, executive treasurer. */
    private function officers(): Collection
    {
        return User::query()
            ->where('users.status', 'approved')
            ->whereIn('users.id', DB::table('model_has_roles')
                ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
                ->where('model_has_roles.model_type', User::class)
                ->whereIn('roles.name', Access::OFFICERS)
                ->select('model_has_roles.model_id'))
            ->get();
    }
}
