<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\AppException;
use App\Http\Controllers\Controller;
use App\Models\DepartmentUser;
use App\Models\DraftFieldEdit;
use App\Models\Form;
use App\Models\Period;
use App\Models\Submission;
use App\Models\SubmissionRevision;
use App\Models\User;
use App\Services\ReportScope;
use App\Services\SectionVisibility;
use App\Services\SubmissionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SubmissionController extends Controller
{
    /** Get or create the caller's draft for a form and period. */
    public function draft(Request $request, Form $form, Period $period): JsonResponse
    {
        abort_if($period->cycle !== $form->cycle, 422, 'That period does not belong to this form’s cycle.');
        abort_unless(ReportScope::canFill($request->user(), $form), 403);
        $submission = SubmissionService::draft($request->user(), $form, $period);

        return response()->json(['submission' => $this->present($submission, true)]);
    }

    /** Save draft answers (autosave). Body: { answers: {...}, na_flags: {...} } */
    public function save(Request $request, Submission $submission): JsonResponse
    {
        $this->canFill($request, $submission);
        $input = $request->validate([
            'answers' => ['required', 'array'],
            'na_flags' => ['nullable', 'array'],
            'changed_paths' => ['nullable', 'array'],
            'changed_paths.*' => ['string', 'regex:/^[A-Za-z0-9_]+(\.[A-Za-z0-9_]+){0,3}$/'],
            'base_version' => ['nullable', 'integer', 'min:1'],
        ]);
        $submission = SubmissionService::saveDraft(
            $submission,
            $input['answers'],
            $input['na_flags'] ?? [],
            $request->user(),
            $input['changed_paths'] ?? null,
            isset($input['base_version']) ? (int) $input['base_version'] : null,
        );

        return response()->json(['submission' => $this->present($submission, true)]);
    }

    /** Submit. Body: { acknowledged_warnings: [...], warning_notes: {...} } */
    public function submit(Request $request, Submission $submission): JsonResponse
    {
        $this->canFill($request, $submission);
        $input = $request->validate([
            'acknowledged_warnings' => ['nullable', 'array'],
            'acknowledged_warnings.*' => ['string'],
            'warning_notes' => ['nullable', 'array'],
        ]);
        $submission = SubmissionService::submit(
            $submission,
            $request->user(),
            $input['acknowledged_warnings'] ?? [],
            $input['warning_notes'] ?? [],
        );

        return response()->json(['submission' => $this->present($submission, true)]);
    }

    /** Recalculated answers, completeness and violations — exactly what submit() checks. */
    public function preview(Request $request, Submission $submission): JsonResponse
    {
        $this->canView($request, $submission);
        $result = SubmissionService::preview($submission);

        // Section visibility: hidden sections' answers and "missing" markers drop out.
        if (! SectionVisibility::canSeeAll($request->user(), $submission)) {
            $definition = $submission->formVersion->definition;
            [$filtered, $answers] = SectionVisibility::filter($definition, $result['answers'], $request->user(), $submission);
            $hidden = array_diff(
                array_column($definition['sections'] ?? [], 'key'),
                array_column($filtered['sections'] ?? [], 'key'),
            );
            $result['answers'] = $answers;
            $result['completeness']['missing'] = array_values(array_filter(
                $result['completeness']['missing'] ?? [],
                fn ($m) => ! collect($hidden)->contains(fn ($s) => str_starts_with((string) $m, $s.'.')),
            ));
        }

        return response()->json($result);
    }

    /** Send a submitted report back for correction. Body: { note } */
    public function sendBack(Request $request, Submission $submission): JsonResponse
    {
        $user = $request->user();
        $this->canView($request, $submission);
        abort_unless($user->hasPermissionTo('reports.return'), 403);
        // Departmental directors return only the forms their departments own.
        if (! $user->hasPermissionTo('reports.view.all')) {
            $departmentIds = DepartmentUser::query()->where('user_id', $user->id)->pluck('department_id');
            abort_unless($submission->form->department_id && $departmentIds->contains($submission->form->department_id), 403);
        }
        $input = $request->validate(['note' => ['required', 'string', 'max:2000']]);
        $submission = SubmissionService::returnToAuthor($submission, $user, $input['note']);

        return response()->json(['submission' => $this->present($submission)]);
    }

    /** Mark a submitted report received at the office ("Date received"). */
    public function received(Request $request, Submission $submission): JsonResponse
    {
        $this->canView($request, $submission);
        $submission = SubmissionService::markReceived($submission, $request->user());

        return response()->json(['submission' => $this->present($submission)]);
    }

    /** Admin: move a submitted report back to draft. Body: { note? } */
    public function reopen(Request $request, Submission $submission): JsonResponse
    {
        $this->canView($request, $submission);
        $input = $request->validate(['note' => ['nullable', 'string', 'max:2000']]);
        $submission = SubmissionService::reopen($submission, $request->user(), $input['note'] ?? null);

        return response()->json(['submission' => $this->present($submission)]);
    }

    /** Version history: action, actor, note, created_at. */
    public function revisions(Request $request, Submission $submission): JsonResponse
    {
        $this->canView($request, $submission);

        $data = $submission->revisions()
            ->with('actor:id,name')
            ->orderBy('version')
            ->get()
            ->map(fn (SubmissionRevision $r) => [
                'version' => $r->version,
                'action' => $r->action,
                'actor' => $r->actor ? ['id' => $r->actor->id, 'name' => $r->actor->name] : null,
                'note' => $r->note,
                'created_at' => $r->created_at?->toIso8601String(),
            ])->values();

        return response()->json(['data' => $data]);
    }

    /** The submissions this user may view, filtered and paginated (build prompt section 11.2). */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'form' => ['nullable', 'string'],
            'period' => ['nullable', 'integer'],
            'year' => ['nullable', 'integer'],
            'zone' => ['nullable', 'integer'],
            'district' => ['nullable', 'integer'],
            'status' => ['nullable', 'string', 'in:draft,submitted,returned'],
            'late' => ['nullable', 'boolean'],
            'grouped' => ['nullable', 'boolean'],
        ]);

        $filters = $request->only(['form', 'period', 'year', 'zone', 'district', 'status', 'late']);
        if ($request->boolean('grouped')) {
            return $this->grouped($request, $filters);
        }

        $query = ReportScope::filteredSubmissionsQuery($request->user(), $filters);

        $page = $query->paginate(25);
        $seeContacts = $request->user()->hasPermissionTo('reports.view.all')
            || $request->user()->hasPermissionTo('reports.view.owned_forms');
        $pastors = $seeContacts ? $this->districtPastors($page->getCollection()->pluck('district_id')->filter()->unique()->all()) : collect();

        $data = $page->getCollection()->map(fn (Submission $s) => $this->present($s, false, $seeContacts, $pastors))->values();

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /**
     * The scoped submissions as a tree instead of pages: officers group by owning
     * department → zone → church; everyone else groups by zone → church. Zone-level
     * reports (no district) hang directly off their zone node. Grouping mirrors who
     * receives the reports — departmentals never see a department level because
     * their scope already is one.
     *
     * @param array{form?: string, period?: int, year?: int, zone?: int, district?: int, status?: string, late?: bool} $filters
     */
    private function grouped(Request $request, array $filters): JsonResponse
    {
        $user = $request->user();
        $submissions = ReportScope::filteredSubmissionsQuery($user, $filters)->limit(5000)->get();

        $seeContacts = $user->hasPermissionTo('reports.view.all')
            || $user->hasPermissionTo('reports.view.owned_forms');
        $pastors = $seeContacts
            ? $this->districtPastors($submissions->pluck('district_id')->filter()->unique()->all())
            : collect();
        $byDepartment = $user->hasPermissionTo('reports.view.all');

        $groups = [];
        foreach ($submissions as $s) {
            $specs = [];
            if ($byDepartment) {
                $dept = $s->form->department;
                $specs[] = ['key' => 'dept:'.($dept?->id ?? 0), 'label' => $dept?->name, 'sort' => $dept?->sort ?? 9999];
            }
            $zone = $s->zone ?? $s->district?->zone;
            $specs[] = ['key' => 'zone:'.($zone?->id ?? 0), 'label' => $zone?->name, 'sort' => $zone?->sort ?? 9999];
            if ($s->district_id) {
                $specs[] = ['key' => 'district:'.$s->district_id, 'label' => $s->district?->name, 'sort' => 0];
            }

            $item = $this->present($s, false, $seeContacts, $pastors);
            $level = &$groups;
            foreach ($specs as $i => $spec) {
                $pos = null;
                foreach ($level as $j => $node) {
                    if ($node['key'] === $spec['key']) {
                        $pos = $j;
                        break;
                    }
                }
                if ($pos === null) {
                    $level[] = ['key' => $spec['key'], 'label' => $spec['label'], 'sort' => $spec['sort'], 'count' => 0, 'children' => [], 'submissions' => []];
                    $pos = count($level) - 1;
                }
                $level[$pos]['count']++;
                if ($i === count($specs) - 1) {
                    $level[$pos]['submissions'][] = $item;
                    break;
                }
                $level = &$level[$pos]['children'];
            }
            unset($level);
        }

        $sortNodes = function (array $nodes) use (&$sortNodes): array {
            usort($nodes, fn (array $a, array $b) => [$a['sort'], $a['label'] ?? ''] <=> [$b['sort'], $b['label'] ?? '']);
            foreach ($nodes as &$node) {
                $node['children'] = $sortNodes($node['children']);
            }

            return $nodes;
        };

        return response()->json([
            'groups' => $sortNodes($groups),
            'total' => $submissions->count(),
        ]);
    }

    /** The caller's own submissions, newest first — the My Forms / My Data list. */
    public function mine(Request $request): JsonResponse
    {
        $subject = $request->user()->postings()->where('status', 'active')->first();
        $query = Submission::query()
            ->with(['form.department', 'period'])
            ->orderByDesc('updated_at')
            ->limit(100);
        if ($subject) {
            $query->where('district_id', $subject->district_id);
        } else {
            $query->where('submitted_by', $request->user()->id);
        }

        return response()->json(['data' => $query->get()->map(fn (Submission $s) => $this->present($s))->values()]);
    }

    public function show(Request $request, Submission $submission): JsonResponse
    {
        $this->canView($request, $submission);

        $lastEdit = DraftFieldEdit::where('submission_id', $submission->id)
            ->with('user:id,name')
            ->latest('edited_at')
            ->first();

        $etag = '"sub-'.$submission->id.'-v'.$submission->answers_version.'-'.($lastEdit?->id ?? 0).'-'.$submission->status.'"';
        if ($request->headers->get('If-None-Match') === $etag) {
            return response()->json(null, 304)->setEtag($etag);
        }

        $payload = $this->present($submission, true);
        $payload['last_edit'] = $lastEdit ? [
            'user_name' => $lastEdit->user?->name,
            'at' => $lastEdit->edited_at->toIso8601String(),
        ] : null;

        return response()->json(['submission' => $payload])->setEtag($etag);
    }

    private function canView(Request $request, Submission $submission): void
    {
        abort_unless(ReportScope::canView($request->user(), $submission), 403, 'This report is outside your scope.');
    }

    private function canFill(Request $request, Submission $submission): void
    {
        abort_unless(ReportScope::canFillSubmission($request->user(), $submission), 403, 'This report belongs to another district.');
    }

    /** One grouped query for the pastors of every district on the page. */
    private function districtPastors(array $districtIds): \Illuminate\Support\Collection
    {
        if ($districtIds === []) {
            return collect();
        }

        return User::query()
            ->where('status', 'approved')
            ->whereHas('postings', fn ($q) => $q->where('status', 'active')->whereIn('district_id', $districtIds))
            ->with(['postings' => fn ($q) => $q->where('status', 'active')->whereIn('district_id', $districtIds)])
            ->get()
            ->flatMap(fn (User $u) => $u->postings->map(fn ($p) => [
                'district_id' => $p->district_id,
                'name' => $u->name,
                'phone' => $u->phone,
                'email' => $u->email,
            ]))
            ->groupBy('district_id');
    }

    /** @return array<string, mixed> */
    private function present(Submission $s, bool $withAnswers = false, bool $withContacts = false, ?\Illuminate\Support\Collection $pastors = null): array
    {
        $out = [
            'id' => $s->id,
            'reference_no' => $s->reference_no,
            'form' => ['key' => $s->form->key, 'title' => $s->form->name],
            'form_key' => $s->form->key,
            'form_name' => $s->form->name,
            'period' => $s->period ? [
                'id' => $s->period->id,
                'label' => $s->period->label,
                'due_on' => $s->form->dueOn($s->period)->toDateString(),
            ] : null,
            'district' => $s->district?->name,
            'district_id' => $s->district_id,
            'zone_id' => $s->zone_id,
            'zone' => $s->district?->zone?->name ?? $s->zone?->name,
            'department' => $s->form->department ? [
                'id' => $s->form->department->id,
                'name' => $s->form->department->name,
            ] : null,
            'status' => $s->status,
            'display_status' => ReportScope::displayStatus($s),
            'completeness_pct' => (float) $s->completeness_pct,
            'is_late' => $s->is_late,
            'submitted_at' => $s->submitted_at?->toIso8601String(),
            'received_at' => $s->received_at?->toIso8601String(),
            'answers_version' => $s->answers_version,
        ];
        if ($withContacts && $s->district_id) {
            $out['pastors'] = $pastors ? $pastors->get($s->district_id, collect())->map(fn ($p) => [
                'name' => $p['name'], 'phone' => $p['phone'], 'email' => $p['email'],
            ])->values()->all() : [];
        }
        if ($withAnswers) {
            [$definition, $answers] = SectionVisibility::filter(
                $s->formVersion->definition, $s->answers ?? [], request()->user(), $s);
            $out['answers'] = $answers;
            $out['definition'] = $definition;
            $out['attachments'] = $s->attachments->map(fn ($a) => [
                'id' => $a->id,
                'field_key' => $a->field_key,
                'mime' => $a->mime,
                'size' => $a->size,
            ])->values()->all();
        }

        return $out;
    }
}
