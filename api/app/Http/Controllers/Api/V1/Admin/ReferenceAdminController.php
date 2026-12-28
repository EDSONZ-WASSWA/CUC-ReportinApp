<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Exceptions\AppException;
use App\Forms\Definition;
use App\Http\Controllers\Controller;
use App\Models\Church;
use App\Models\Currency;
use App\Models\District;
use App\Models\Form;
use App\Models\FormVersion;
use App\Models\Target;
use App\Models\Zone;
use App\Services\AuditLogger;
use App\Support\Settings\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Reference data: currencies (one default, deactivated not deleted) and targets. Conference
 * settings are SettingsAdminController.
 */
class ReferenceAdminController extends Controller
{
    // ---- Currencies ----

    public function currencies(): JsonResponse
    {
        return response()->json(['data' => Currency::query()->orderByDesc('is_default')->orderBy('code')->get()
            ->map(fn (Currency $c) => $c->only('id', 'code', 'name', 'symbol', 'decimals', 'is_default', 'active'))]);
    }

    public function storeCurrency(Request $request): JsonResponse
    {
        $input = $request->validate([
            'code' => ['required', 'string', 'max:8', 'alpha'],
            'name' => ['required', 'string', 'max:100'],
            'symbol' => ['required', 'string', 'max:16'],
            'decimals' => ['nullable', 'integer', 'min:0', 'max:4'],
            'is_default' => ['nullable', 'boolean'],
        ]);
        $currency = DB::transaction(function () use ($input, $request) {
            if ($input['is_default'] ?? false) {
                Currency::query()->update(['is_default' => false]);
            }

            return Currency::create($input + ['conference_id' => $request->user()->conference_id]);
        });
        AuditLogger::record('currency.create', $currency->conference_id, $request->user()->id, 'currency', $currency->id, ['code' => $currency->code]);

        return response()->json(['currency' => $currency->only('id', 'code', 'name', 'symbol', 'decimals', 'is_default', 'active')], 201);
    }

    public function updateCurrency(Request $request, Currency $currency): JsonResponse
    {
        $input = $request->validate([
            'name' => ['sometimes', 'string', 'max:100'],
            'symbol' => ['sometimes', 'string', 'max:16'],
            'decimals' => ['nullable', 'integer', 'min:0', 'max:4'],
            'is_default' => ['nullable', 'boolean'],
            'active' => ['nullable', 'boolean'],
        ]);
        $input = array_filter($input, fn ($v) => $v !== null);
        foreach (['is_default', 'active'] as $flag) {
            if (array_key_exists($flag, $input)) {
                $input[$flag] = filter_var($input[$flag], FILTER_VALIDATE_BOOLEAN);
            }
        }
        // There is always exactly one default (L256.17): another currency is made the default instead.
        if (($input['is_default'] ?? null) === false && $currency->is_default) {
            throw AppException::invalid('default_currency_required', 'is_default');
        }
        $fields = ['name', 'symbol', 'decimals', 'is_default', 'active'];
        $before = $currency->only($fields);
        DB::transaction(function () use ($input, $currency) {
            if (($input['is_default'] ?? false) && ! $currency->is_default) {
                Currency::query()->whereKeyNot($currency->id)->update(['is_default' => false]);
                $input['active'] = true;
            }
            $currency->update($input);
        });
        $after = $currency->fresh()->only($fields);
        $changed = array_keys(array_filter($after, fn ($v, $k) => $before[$k] != $v, ARRAY_FILTER_USE_BOTH));
        if ($changed !== []) {
            AuditLogger::record('currency.update', $currency->conference_id, $request->user()->id, 'currency', $currency->id, [
                'before' => array_intersect_key($before, array_flip($changed)), 'after' => array_intersect_key($after, array_flip($changed)),
            ]);
        }

        return response()->json(['currency' => $currency->fresh()->only('id', 'code', 'name', 'symbol', 'decimals', 'is_default', 'active')]);
    }

    // ---- Targets (L249; officers, targets.manage) ----

    public const TARGET_SCOPES = ['church', 'district', 'zone', 'conference'];

    /** A target's key fields, which only a new target sets. */
    private const TARGET_KEYS = ['form_key', 'field_key', 'scope_type', 'scope_id', 'year', 'quarter'];

    public function targets(Request $request): JsonResponse
    {
        $request->validate(['form' => ['nullable', 'string'], 'year' => ['nullable', 'integer']]);
        $rows = Target::query()->with('form:id,key,name')
            ->when($request->filled('form'), fn ($q) => $q->whereHas('form', fn ($f) => $f->where('key', $request->input('form'))))
            ->when($request->filled('year'), fn ($q) => $q->where('year', (int) $request->input('year')))
            ->orderBy('year')->orderBy('field_key')
            ->paginate(50);
        $names = self::scopeNames($rows->getCollection());

        return response()->json($rows->through(fn (Target $t) => $t->toArray() + ['scope_name' => $names[$t->scope_type.':'.$t->scope_id] ?? null]));
    }

    public function storeTarget(Request $request): JsonResponse
    {
        $conferenceId = (int) $request->user()->conference_id;
        $input = $request->validate([
            'form_key' => ['required', 'string', Rule::exists('forms', 'key')->where('conference_id', $conferenceId)->whereNull('deleted_at')],
            'field_key' => ['required', 'string', 'max:128'],
            'scope_type' => ['required', 'string', Rule::in(self::TARGET_SCOPES)],
            'scope_id' => [Rule::requiredIf(fn () => $request->input('scope_type') !== 'conference'), 'nullable', 'integer'],
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'quarter' => ['nullable', 'integer', 'min:1', 'max:4'],
            'value' => self::valueRules('required'),
            'currency' => ['nullable', 'string', 'max:8'],
        ]);
        $form = Form::query()->where('key', $input['form_key'])->firstOrFail();
        $year = (int) $input['year'];
        $column = self::targetColumn($form, $input['field_key'], $year) ?? throw AppException::invalid('target_field_unknown', 'field_key');
        if ($column === 'church_table' && $input['scope_type'] !== 'church') {
            throw AppException::invalid('target_scope_mismatch', 'scope_type');
        }
        $scopeId = $input['scope_type'] === 'conference' ? null : (int) $input['scope_id'];
        if ($scopeId !== null && ! self::scopeModel($input['scope_type'])::query()->whereKey($scopeId)->exists()) {
            throw AppException::invalid('target_scope_unknown', 'scope_id');
        }
        $currency = self::activeCurrency($input['currency'] ?? Settings::instance()->get('money.default_currency', $conferenceId));
        $quarter = isset($input['quarter']) ? (int) $input['quarter'] : null;

        $target = DB::transaction(function () use ($form, $input, $scopeId, $year, $quarter, $currency, $conferenceId) {
            $existing = Target::query()->lockForUpdate()->where('form_id', $form->id)->where('field_key', $input['field_key'])
                ->where('scope_type', $input['scope_type'])
                ->when($scopeId === null, fn ($q) => $q->whereNull('scope_id'), fn ($q) => $q->where('scope_id', $scopeId))
                ->where('year', $year)
                ->when($quarter === null, fn ($q) => $q->whereNull('quarter'), fn ($q) => $q->where('quarter', $quarter))
                ->value('id');
            if ($existing !== null) {
                throw AppException::conflict('target_exists', ['id' => (int) $existing]);
            }

            return Target::create([
                'conference_id' => $conferenceId, 'form_id' => $form->id, 'field_key' => $input['field_key'],
                'scope_type' => $input['scope_type'], 'scope_id' => $scopeId, 'year' => $year, 'quarter' => $quarter,
                'value' => $input['value'], 'currency' => $currency,
            ]);
        });
        $target->load('form:id,key,name');
        AuditLogger::record('target.create', $target->conference_id, $request->user()->id, 'target', $target->id,
            ['before' => null, 'after' => self::targetAudit($target)]);

        return response()->json(['target' => self::targetRow($target)], 201);
    }

    public function updateTarget(Request $request, Target $target): JsonResponse
    {
        $input = $request->validate([
            'value' => self::valueRules('sometimes'),
            'currency' => ['sometimes', 'string', 'max:8'],
            ...array_fill_keys(self::TARGET_KEYS, ['prohibited']),
        ]);
        if (array_key_exists('currency', $input)) {
            $input['currency'] = self::activeCurrency($input['currency']);
        }
        $target->load('form:id,key,name');
        $before = self::targetAudit($target);
        $target->update(array_intersect_key($input, array_flip(['value', 'currency'])));
        $after = self::targetAudit($target->fresh('form:id,key,name'));
        $changed = array_keys(array_filter($after, fn ($v, $k) => $before[$k] !== $v, ARRAY_FILTER_USE_BOTH));
        if ($changed !== []) {
            AuditLogger::record('target.update', $target->conference_id, $request->user()->id, 'target', $target->id, [
                'before' => array_intersect_key($before, array_flip($changed)), 'after' => array_intersect_key($after, array_flip($changed)),
            ]);
        }

        return response()->json(['target' => self::targetRow($target->fresh('form:id,key,name'))]);
    }

    public function destroyTarget(Request $request, Target $target): JsonResponse
    {
        $before = self::targetAudit($target->load('form:id,key,name'));
        $target->delete();
        AuditLogger::record('target.delete', $target->conference_id, $request->user()->id, 'target', $target->id,
            ['before' => $before, 'after' => null]);

        return response()->json(['ok' => true]);
    }

    /** @return list<mixed> 0 or more, DECIMAL(20,4) */
    private static function valueRules(string $presence): array
    {
        return [$presence, 'numeric', 'min:0', 'max:9999999999999999.9999', 'decimal:0,4'];
    }

    /** An active currency code of the conference, else `422 currency_unknown`. */
    private static function activeCurrency(mixed $code): string
    {
        $code = is_string($code) ? trim($code) : '';
        if ($code === '' || ! Currency::query()->where('code', $code)->where('active', true)->exists()) {
            throw AppException::invalid('currency_unknown', 'currency');
        }

        return $code;
    }

    /**
     * Where a target's field is, when a published version of the form in force on some day of $year
     * has it as a church-table column marked `"prefill": "target"` (the only kind the drafts read).
     */
    private static function targetColumn(Form $form, string $key, int $year): ?string
    {
        $published = $form->versions()->whereNotNull('published_at')->orderBy('version')->get();
        if ($published->isEmpty()) {
            return null;
        }
        $first = "{$year}-01-01";
        $last = "{$year}-12-31";
        $atStart = $published->filter(fn (FormVersion $v) => Form::appliesFrom($v) <= $first)->last() ?? $published->first();
        $later = $published->filter(fn (FormVersion $v) => Form::appliesFrom($v) > $first && Form::appliesFrom($v) <= $last);
        foreach ([$atStart, ...$later->all()] as $version) {
            $definition = new Definition(is_array($version->definition) ? $version->definition : []);
            foreach ($definition->sections() as $section) {
                if (($section['layout'] ?? null) !== 'church_table') {
                    continue;
                }
                foreach ($definition->columnsOf($section) as $c) {
                    if (($c['key'] ?? null) === $key && ($c['prefill'] ?? null) === 'target') {
                        return 'church_table';
                    }
                }
            }
        }

        return null;
    }

    /** @return class-string<Church|District|Zone> */
    private static function scopeModel(string $type): string
    {
        return match ($type) {
            'church' => Church::class,
            'district' => District::class,
            default => Zone::class,
        };
    }

    /**
     * @param  iterable<Target>  $targets
     * @return array<string, string> "type:id" => the place's name
     */
    private static function scopeNames(iterable $targets): array
    {
        $ids = [];
        $conference = false;
        foreach ($targets as $t) {
            if ($t->scope_type === 'conference') {
                $conference = true;
            } elseif ($t->scope_id !== null) {
                $ids[$t->scope_type][] = (int) $t->scope_id;
            }
        }
        $names = [];
        foreach ($ids as $type => $list) {
            if (! in_array($type, ['church', 'district', 'zone'], true)) {
                continue;
            }
            foreach (self::scopeModel($type)::query()->withTrashed()->whereIn('id', array_unique($list))->pluck('name', 'id') as $id => $name) {
                $names["{$type}:{$id}"] = (string) $name;
            }
        }
        if ($conference) {
            $names['conference:'] = (string) Settings::instance()->conference()?->name;
        }

        return $names;
    }

    /** @return array<string, mixed> the answer's target */
    private static function targetRow(Target $t): array
    {
        return $t->only('id', 'field_key', 'scope_type', 'scope_id') + [
            'scope_name' => self::scopeNames([$t])[$t->scope_type.':'.$t->scope_id] ?? null,
        ] + $t->only('year', 'quarter', 'value', 'currency');
    }

    /** @return array<string, mixed> what the audit entry records */
    private static function targetAudit(Target $t): array
    {
        return [
            'form' => $t->form?->key, 'field_key' => $t->field_key, 'scope_type' => $t->scope_type,
            'scope_id' => $t->scope_id === null ? null : (int) $t->scope_id, 'year' => (int) $t->year,
            'quarter' => $t->quarter === null ? null : (int) $t->quarter, 'value' => (string) $t->value, 'currency' => $t->currency,
        ];
    }
}
