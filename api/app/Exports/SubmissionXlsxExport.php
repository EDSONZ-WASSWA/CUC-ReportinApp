<?php

namespace App\Exports;

use App\Models\Submission;
use App\Services\Export\PaperData;
use Illuminate\Contracts\View\View;
use Maatwebsite\Excel\Concerns\FromView;

/** Excel rendering of one submission — same PaperData model as the PDF. */
class SubmissionXlsxExport implements FromView
{
    public function __construct(private Submission $submission, private ?\App\Models\User $viewer = null)
    {
    }

    public function view(): View
    {
        return view('reports.submission-xlsx', PaperData::build($this->submission, $this->viewer));
    }
}
