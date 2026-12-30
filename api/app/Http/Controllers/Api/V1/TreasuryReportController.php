<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Church;
use App\Models\District;
use App\Models\Form;
use App\Models\Period;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\GivingAccess;
use App\Services\Structure\StructureTimeline;
use App\Services\Treasury\TreasuryAccess;
use App\Services\Treasury\TreasuryDocument;
use App\Services\Treasury\TreasuryReports;
use App\Support\ConferenceClock;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Phase 11 (L308): the register (#19, D2 and audited) and the Sabbath collections analysis (#20). */
class TreasuryReportController extends Controller
{
    public function register(Request $request, ?string $format = null): Response
    {
        $data = $request->validate(['church' => ['required', 'integer'], 'period' => ['required', 'integer']]);
        $church = Church::query()->with('district')->findOrFail((int) $data['church']);
        $period = Period::query()->findOrFail((int) $data['period']);
        abort_unless(in_array($period->cycle, ['monthly', 'quarterly'], true), 422, __('cuc.errors.validation_failed'));
        // Members' giving by name (D2, D51): the church's D2 roles and its auditors; every read audited.
        abort_unless(TreasuryAccess::readsGiving($request->user(), $church), 403);
        $report = TreasuryReports::register($church, $period);
        GivingAccess::shown();
        AuditLogger::record('giving.view', $church->conference_id, $request->user()->id, 'church', $church->id, [
            'context' => 'register', 'period_id' => $period->id, 'format' => $format ?? 'json', 'rows' => count($report['document']['tables'][0]['rows']),
        ]);
        $name = 'register-'.$church->id.'-'.$period->label.'.'.$format;

        return match ($format) {
            'pdf' => TreasuryDocument::pdf($report['document'], $name),
            'xlsx' => TreasuryDocument::xlsx($report['document'], $name),
            default => response()->json($report),
        };
    }

    public function analysis(Request $request, ?string $format = null): Response
    {
        $data = $request->validate(['district' => ['required', 'integer'], 'year' => ['required', 'integer', 'min:2000', 'max:2100']]);
        $district = District::query()->findOrFail((int) $data['district']);
        $user = $request->user();
        $today = ConferenceClock::today((int) $district->conference_id);
        $churchIds = StructureTimeline::churchIds((int) $district->id, $today);
        $allowed = $user->can('treasury.workspace')
            || ($user->hasPermissionTo('reports.sign_off') && $user->currentDistrictIds()->contains((int) $district->id))
            || array_intersect($churchIds, TreasuryAccess::auditedChurchIds($user)) !== []
            || self::ownsWeeklyForm($user);
        abort_unless($allowed, 403);
        $report = TreasuryReports::analysis($district, (int) $data['year']);
        $name = 'analysis-'.$district->id.'-'.$data['year'].'.'.$format;

        return match ($format) {
            'pdf' => TreasuryDocument::pdf($report['document'], $name),
            'xlsx' => TreasuryDocument::xlsx($report['document'], $name),
            default => response()->json($report),
        };
    }

    /**
     * The contract's last audience of the analysis: a person posted today to the unit that owns a
     * weekly treasury form (the Executive Treasurer's office for the proposal). Never an IT admin
     * or system owner (D37): the analysis carries the churches' figures.
     */
    private static function ownsWeeklyForm(User $user): bool
    {
        $units = $user->currentUnitIds();

        return $units->isNotEmpty() && ! $user->holdsAdminRole()
            && Form::query()->where('filler', 'treasury')->where('cycle', 'weekly')->whereIn('department_id', $units)->exists();
    }
}
