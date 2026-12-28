<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Church;
use App\Models\District;
use App\Models\Posting;
use App\Models\User;
use App\Services\Accounts\AccountControl;
use App\Services\Postings\PostingRules;
use App\Services\Postings\PostingService;
use App\Support\Like;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/** D31, D40: every post (district, church, zone, unit) is a posting with dates (postings.manage). */
class PostingAdminController extends Controller
{
    /**
     * "All postings" (L247.1): filtered and paged in SQL. `zone` takes the zone's own postings and
     * the district and church postings of its districts (a church posting also by its church's
     * district today). Ids of another conference find nothing (the conference scope). Rows carry
     * `can {end, transfer}` (L262.5).
     */
    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'user_id' => ['nullable', 'integer'],
            'post_type' => ['nullable', Rule::in(array_keys(Posting::POSITIONS))],
            'current' => ['nullable', 'boolean'],
            'zone' => ['nullable', 'integer'],
            'district' => ['nullable', 'integer'],
            'church' => ['nullable', 'integer'],
            'department' => ['nullable', 'integer'],
            'position' => ['nullable', 'string', 'max:40'],
            'status' => ['nullable', 'string', 'in:active,pending,ended'],
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $page = Posting::query()->with(['user:id,name,email', 'district:id,name', 'church:id,name', 'zone:id,name', 'unit:id,key,name,kind'])
            ->when($input['user_id'] ?? null, fn ($q, $id) => $q->where('user_id', $id))
            ->when($input['post_type'] ?? null, fn ($q, $type) => $q->where('post_type', $type))
            ->when($request->boolean('current'), fn ($q) => $q->current())
            ->when($input['zone'] ?? null, fn ($q, $zone) => $q->where(fn ($w) => $w->where('postings.zone_id', $zone)
                ->orWhereIn('postings.district_id', District::query()->where('zone_id', $zone)->select('id'))
                ->orWhereIn('postings.church_id', Church::query()->whereIn('district_id', District::query()->where('zone_id', $zone)->select('id'))->select('id'))))
            ->when($input['district'] ?? null, fn ($q, $id) => $q->where('postings.district_id', $id))
            ->when($input['church'] ?? null, fn ($q, $id) => $q->where('postings.church_id', $id))
            ->when($input['department'] ?? null, fn ($q, $id) => $q->where('postings.department_id', $id))
            ->when($input['position'] ?? null, fn ($q, $position) => $q->where('postings.position', Posting::normalisePosition((string) $position)))
            ->when($input['status'] ?? null, fn ($q, $status) => $q->where('postings.status', $status))
            ->when(filled($input['search'] ?? null), fn ($q) => $q->whereHas('user', fn ($u) => $u->where('name', 'like', '%'.Like::escape(trim((string) $input['search'])).'%')))
            ->orderByDesc('starts_on')->orderByDesc('id')
            ->paginate((int) ($input['per_page'] ?? 50));

        $can = self::can($request->user(), $page->getCollection());

        return response()->json([
            'data' => $page->getCollection()->map(fn (Posting $p) => self::present($p) + ['can' => $can[$p->id]])->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'user_id' => ['required', 'integer', Rule::exists('users', 'id')->where('conference_id', $request->user()->conference_id)],
            'post_type' => ['required', Rule::in(array_keys(Posting::POSITIONS))],
            'position' => ['required', 'string', 'max:40'],
            'district_id' => ['nullable', 'integer', Rule::exists('districts', 'id')->where('conference_id', $request->user()->conference_id)],
            'church_id' => ['nullable', 'integer', Rule::exists('churches', 'id')->where('conference_id', $request->user()->conference_id)],
            'zone_id' => ['nullable', 'integer', Rule::exists('zones', 'id')->where('conference_id', $request->user()->conference_id)],
            'department_id' => ['nullable', 'integer', Rule::exists('departments', 'id')->where('conference_id', $request->user()->conference_id)],
            'starts_on' => ['nullable', 'date'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
            'acknowledge_warnings' => ['nullable', 'boolean'],
        ]);
        $posting = PostingService::open($input, $request->user(), $request->boolean('acknowledge_warnings'));

        return response()->json(['posting' => self::present($posting->load(['user', 'district', 'church', 'zone', 'unit'])), 'warnings' => $posting->warnings], 201);
    }

    public function end(Request $request, Posting $posting): JsonResponse
    {
        $input = $request->validate(['ends_on' => ['nullable', 'date'], 'reason' => ['nullable', 'string', 'max:200']]);
        $posting = PostingService::end($posting, $input['ends_on'] ?? null, $request->user(), $input['reason'] ?? null);

        return response()->json([
            'posting' => self::present($posting->load(['user', 'district', 'church', 'zone', 'unit'])),
            'warnings' => $posting->warnings,
        ]);
    }

    public function transfer(Request $request): JsonResponse
    {
        $input = $request->validate([
            'posting_id' => ['required', 'integer'],
            'ends_on' => ['required', 'date'],
            'to_user_id' => ['required', 'integer', Rule::exists('users', 'id')->where('conference_id', $request->user()->conference_id)],
            'starts_on' => ['required', 'date'],
            'position' => ['nullable', 'string', 'max:40'],
            'church_id' => ['nullable', 'integer', Rule::exists('churches', 'id')->where('conference_id', $request->user()->conference_id)],
            'acknowledge_warnings' => ['nullable', 'boolean'],
        ]);
        $from = Posting::query()->findOrFail($input['posting_id']);
        $to = PostingService::transfer($from, $input, $request->user(), $request->boolean('acknowledge_warnings'));

        return response()->json(['posting' => self::present($to->load(['user', 'district', 'church', 'zone', 'unit'])), 'warnings' => $to->warnings], 201);
    }

    /** Every row's `postings` carry `can {end, transfer}` too (L262.5), for the transfer tool. */
    public function toFix(Request $request): JsonResponse
    {
        $rows = PostingRules::toFix();
        $ids = collect($rows)->flatMap(fn (array $row) => array_column($row['postings'], 'id'))->unique()->values()->all();
        $can = self::can($request->user(), Posting::query()->whereIn('id', $ids)->get());
        foreach ($rows as $r => $row) {
            foreach ($row['postings'] as $i => $brief) {
                $rows[$r]['postings'][$i]['can'] = $can[$brief['id']] ?? ['end' => false, 'transfer' => false];
            }
        }

        return response()->json(['data' => $rows]);
    }

    /**
     * L262.5: what the caller may do with each posting, as PostingService::end and transfer decide
     * (AccountControl::assertCanPost): without `accounts.privileged.manage`, nothing on an office
     * posting or a privileged holder's posting. The holders are read in full once, for their roles.
     *
     * @param  Collection<int, Posting>  $postings
     * @return array<int, array{end: bool, transfer: bool}>
     */
    private static function can(User $actor, Collection $postings): array
    {
        $rights = AccountControl::canManagePrivileged($actor);
        $privilegedHolders = $rights ? [] : User::query()->whereIn('id', $postings->pluck('user_id')->unique()->values()->all())->get()
            ->filter(fn (User $u) => AccountControl::isPrivileged($u))->pluck('id')->flip()->all();

        return $postings->mapWithKeys(function (Posting $p) use ($rights, $privilegedHolders) {
            $allowed = $rights || (! AccountControl::isPrivilegedPosting($p) && ! isset($privilegedHolders[$p->user_id]));

            return [$p->id => ['end' => $allowed, 'transfer' => $allowed]];
        })->all();
    }

    /** @return array<string, mixed> */
    public static function present(Posting $p): array
    {
        return [
            'id' => $p->id,
            'user' => $p->user instanceof User ? ['id' => $p->user->id, 'name' => $p->user->name] : null,
            'post_type' => $p->post_type,
            'position' => $p->position,
            'district' => $p->district ? ['id' => $p->district->id, 'name' => $p->district->name] : null,
            'church' => $p->church ? ['id' => $p->church->id, 'name' => $p->church->name] : null,
            'zone' => $p->zone ? ['id' => $p->zone->id, 'name' => $p->zone->name] : null,
            'unit' => $p->unit ? ['id' => $p->unit->id, 'key' => $p->unit->key, 'name' => $p->unit->name, 'kind' => $p->unit->kind] : null,
            'status' => $p->status,
            'starts_on' => $p->starts_on?->toDateString(),
            'ends_on' => $p->ends_on?->toDateString(),
            'handover_from_id' => $p->handover_from_id,
            'end_reason' => $p->end_reason,
        ];
    }
}
