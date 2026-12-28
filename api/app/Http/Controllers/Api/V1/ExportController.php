<?php

namespace App\Http\Controllers\Api\V1;

use App\Exports\CompiledWorkbookExport;
use App\Exports\SubmissionsListExport;
use App\Exports\SubmissionXlsxExport;
use App\Http\Controllers\Controller;
use App\Models\Form;
use App\Models\Period;
use App\Models\Submission;
use App\Models\Zone;
use App\Services\Export\Compiler;
use App\Services\Export\PaperData;
use App\Services\ReportScope;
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

        $data = PaperData::build($submission->loadMissing(['form', 'formVersion', 'period', 'district', 'zone', 'submitter', 'conference']), $request->user(), $this->locale($request));

        return self::pdfOf($data)->download(($submission->reference_no ?? 'draft').'.pdf');
    }

    public function xlsx(Request $request, Submission $submission): BinaryFileResponse
    {
        Gate::forUser($request->user())->authorize('reports.export');
        abort_unless(ReportScope::canView($request->user(), $submission), 403);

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
            403, 'This district is outside your scope.');

        $query = ReportScope::filteredSubmissionsQuery(
            $request->user(),
            $request->only(['form', 'period', 'year', 'zone', 'district', 'status', 'late', 'month', 'department', 'unit', 'quarter']),
        );

        return Excel::download(new SubmissionsListExport($query), 'submissions-export.xlsx');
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
