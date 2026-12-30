<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\AppException;
use App\Exports\CompiledWorkbookExport;
use App\Exports\RosterExport;
use App\Exports\SubmissionsListExport;
use App\Exports\SubmissionXlsxExport;
use App\Http\Controllers\Controller;
use App\Models\Form;
use App\Models\Period;
use App\Models\Submission;
use App\Models\Zone;
use App\Services\AuditLogger;
use App\Services\Export\Compiler;
use App\Services\Export\PaperData;
use App\Services\Reports\RosterAcrossForms;
use App\Services\ReportScope;
use App\Support\ConferenceClock;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DomPdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** PDF/Excel exports — perm reports.export plus the same visibility scope as viewing. */
class ExportController extends Controller
{
    public function pdf(Request $request, Submission $submission)
    {
        Gate::forUser($request->user())->authorize('reports.export');
        abort_unless(ReportScope::canView($request->user(), $submission), 403);

        $part = $request->validate(['part' => ['nullable', 'in:declaration']])['part'] ?? null;
        $data = PaperData::build($submission->loadMissing(['form', 'formVersion', 'period', 'district', 'zone', 'submitter', 'conference']), $request->user(), $this->locale($request));
        if ($part === 'declaration') {
            // Phase 11 (B5, the Lead): the cash declaration on its own, portrait as its paper, from
            // the same model: the blocks from the section that starts its own page.
            $data = self::declarationOnly($data);
        }
        self::auditExport($request, $submission, 'pdf');

        return self::pdfOf($data)->download(($submission->reference_no ?? 'draft').($part ? '-'.$part : '').'.pdf');
    }

    public function xlsx(Request $request, Submission $submission): BinaryFileResponse
    {
        Gate::forUser($request->user())->authorize('reports.export');
        abort_unless(ReportScope::canView($request->user(), $submission), 403);
        self::auditExport($request, $submission, 'xlsx');

        return Excel::download(
            new SubmissionXlsxExport($submission, $request->user(), $this->locale($request)),
            ($submission->reference_no ?? 'draft').'.xlsx',
        );
    }

    /** Same filters as GET submissions, streamed in chunks. */
    public function listXlsx(Request $request): BinaryFileResponse
    {
        Gate::forUser($request->user())->authorize('reports.export');
        $request->validate([
            'form' => ['nullable', 'string'],
            'period' => ['nullable', 'integer'],
            'year' => ['nullable', 'integer'],
            'zone' => ['nullable', 'integer'],
            // L192: one district id or a comma list, like the list (L191).
            'district' => ['nullable', 'string', 'max:500', 'regex:/^\d+(,\d+)*$/'],
            'status' => ['nullable', 'string'],
            'late' => ['nullable'],
            // As on the list (L176, L199).
            'month' => ['nullable', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'department' => ['nullable', 'string', 'max:64', 'regex:/^[a-z0-9_]+$/'],
            ...SubmissionController::UNIT_QUARTER_RULES,
        ]);
        SubmissionController::rejectMonthWithQuarter($request);
        // As on the list (F3, L191): a district outside the caller's view is refused.
        abort_unless(ReportScope::seesDistricts($request->user(), ReportScope::districtList($request->query('district'))),
            403, __('cuc.errors.district_outside_scope'));

        $query = ReportScope::filteredSubmissionsQuery(
            $request->user(),
            $request->only(['form', 'period', 'year', 'zone', 'district', 'status', 'late', 'month', 'department', 'unit', 'quarter']),
        );

        return Excel::download(new SubmissionsListExport($query), 'submissions-export.xlsx');
    }

    /**
     * GET submissions/roster.xlsx (L225.3): the roster's query and rules, one row per entry in its
     * order. Lateness is never printed (D53): sent and late are one status, Submitted, and a
     * selection of late reports only is refused (`late_not_exportable`). Display names (L213.1).
     */
    public function rosterXlsx(Request $request): BinaryFileResponse
    {
        Gate::forUser($request->user())->authorize('reports.export');
        [$input, $window, $zone, $statuses] = SubmissionController::rosterQuery($request);
        if (in_array('late', $statuses, true) && ! in_array('sent', $statuses, true)) {
            throw AppException::invalid('late_not_exportable', 'status');
        }
        if (in_array('sent', $statuses, true) && ! in_array('late', $statuses, true)) {
            $statuses[] = 'late';
        }
        $roster = RosterAcrossForms::build($request->user(), $input, $window, $zone, $statuses);

        $entries = [];
        foreach ($roster['zones'] as $z) {
            foreach ($z['forms'] as $entry) {
                $entries[] = [$z['name'], null, $entry];
            }
            foreach ($z['districts'] as $d) {
                foreach ($d['forms'] as $entry) {
                    $entries[] = [$z['name'], $d['name'], $entry];
                }
            }
        }
        $ids = array_values(array_filter(array_map(fn (array $e) => $e[2]['submission_id'], $entries)));
        $reports = $ids === [] ? collect() : Submission::query()->whereIn('id', $ids)->get(['id', 'reference_no', 'submitted_at', 'received_at'])->keyBy('id');
        $timezone = ConferenceClock::timezone((int) $request->user()->conference_id);
        $time = fn ($at) => $at === null ? null : $at->copy()->setTimezone($timezone)->format('Y-m-d H:i');

        $rows = array_map(function (array $e) use ($reports, $time) {
            [$zoneName, $districtName, $entry] = $e;
            $report = $entry['submission_id'] !== null ? $reports->get($entry['submission_id']) : null;
            $sent = in_array($entry['status'], ['sent', 'late'], true);

            return [
                $zoneName,
                $districtName,
                $entry['form']['display_name'],
                $entry['period']['label'],
                $entry['period']['due_on'],
                RosterExport::status($entry),
                $report?->reference_no,
                $sent ? $time($report?->submitted_at) : null,
                $sent ? $time($report?->received_at) : null,
            ];
        }, $entries);

        return Excel::download(new RosterExport($rows), 'roster-'.$window['label'].'.xlsx');
    }

    /**
     * GET forms/{key}/periods/{period}/compiled (L197): the zone summary (`?zone=`) or the Union
     * report (the whole conference), the form's own paper layout with the sums of the sent reports,
     * and who is in. `reports.export` plus the scope rule (Compiler).
     */
    public function compiled(Request $request, Form $form, Period $period): JsonResponse
    {
        Gate::forUser($request->user())->authorize('reports.export');
        $compiled = Compiler::build($request->user(), $form, $period, $this->zone($request), $this->locale($request));

        return response()->json(array_diff_key($compiled, ['sheet' => 1]));
    }

    /** The compiled report as PDF or Excel; `assembled.{format}` is its alias (L197). */
    public function compiledFile(Request $request, Form $form, Period $period, string $format)
    {
        Gate::forUser($request->user())->authorize('reports.export');
        $zone = $this->zone($request);
        $compiled = Compiler::build($request->user(), $form, $period, $zone, $this->locale($request));
        $name = $form->key.'-'.$period->label.($zone ? '-'.$zone->code : '');

        if ($format === 'pdf') {
            return self::pdfOf($compiled['paper'])->download($name.'.pdf');
        }

        return Excel::download(
            new CompiledWorkbookExport($compiled, SubmissionXlsxExport::currency((int) $form->conference_id), (int) $form->conference_id),
            $name.'.xlsx',
        );
    }

    /** `?zone=`: a zone or station of the conference (422 when not an id, 404 when unknown). */
    private function zone(Request $request): ?Zone
    {
        $zoneId = $request->validate(['zone' => ['nullable', 'integer']])['zone'] ?? null;

        return $zoneId === null ? null : Zone::query()->findOrFail((int) $zoneId);
    }

    /** L243.2: every PDF or Excel file of one report is audited (no figures in the entry). */
    private static function auditExport(Request $request, Submission $submission, string $format): void
    {
        AuditLogger::record('submission.export', $submission->conference_id, $request->user()->id, 'submission', $submission->id, [
            'format' => $format, 'reference_no' => $submission->reference_no,
        ]);
    }

    /** The blocks from the first section that starts its own page (`page_break_before`), portrait; `422` when there is none. */
    private static function declarationOnly(array $paper): array
    {
        $blocks = $paper['blocks'] ?? [];
        // L315.6: the letterhead page first; only a form without one starts at its first page break.
        $at = null;
        foreach (['letterhead', 'page_break_before'] as $mark) {
            foreach ($blocks as $i => $block) {
                if (($block['kind'] ?? null) === 'section_title' && ! empty($block[$mark])) {
                    $at = $i;
                    break 2;
                }
            }
        }
        abort_if($at === null, 422, __('cuc.errors.validation_failed'));
        if (! empty($blocks[$at]['letterhead'])) {
            // P54: the declaration's own page: its title under the letterhead, and its own header
            // lines (DATE, CHURCH, DISTRICT) in place of the cash book's.
            $paper['title'] = (string) $blocks[$at]['title'];
            $paper['title_block'] = [];
            $at++;
        }
        $paper['blocks'] = array_values(array_slice($blocks, $at));
        $paper['page']['orientation'] = 'portrait';

        return $paper;
    }

    /** The PDF of a paper model (L109): A4 (print.paper) in the form's orientation. */
    public static function pdfOf(array $paper): DomPdf
    {
        return Pdf::loadView('reports.submission', $paper)
            ->setPaper(strtolower($paper['page']['size'] ?? 'a4'), $paper['page']['orientation'] ?? 'portrait');
    }

    /** The print language (?locale=, an enabled language; default English, like the paper originals). */
    private function locale(Request $request): string
    {
        $enabled = ConfigController::languages((int) $request->user()->conference_id)['enabled'];
        $input = $request->validate(['locale' => ['nullable', 'string', Rule::in($enabled)]]);

        return $input['locale'] ?? 'en';
    }
}
