<?php

namespace App\Services\Reports;

use App\Models\Form;
use App\Models\Period;
use App\Models\User;
use App\Services\ReportScope;
use App\Support\Settings\FigureSources;
use Illuminate\Support\Collection;

/**
 * The per-church figures of a district (GET reports/church-figures) and who may see them (G7, G10):
 * each figure comes from its own form (setting `dashboard.figures`, D81), and a caller sees a
 * figure only for a district whose reports of that form they may see (the roster rule,
 * ReportScope::rosterDistrictsQuery, on the period's start).
 */
final class ChurchFigures
{
    /** Output column => dashboard figure. */
    public const FIGURES = [
        'members' => 'membership',
        'baptisms' => 'baptisms',
        'seventh_sabbath' => 'seventh_sabbath',
        'tithe_received' => 'tithe_received',
        'tithe_remitted' => 'tithe_remitted',
    ];

    /** @var array<int, array<int, true>|null> form id => the district ids the caller sees it for */
    private array $districtsByForm = [];

    /** @var Collection<string, Form> form key => form, for every figure with a source */
    private Collection $forms;

    /** @var array<string, array{0: string, 1: string}> column => [form key, field key] */
    private array $sources = [];

    public function __construct(private readonly User $user, private readonly Period $period)
    {
        foreach (self::FIGURES as $column => $figure) {
            $form = FigureSources::form($figure);
            $field = FigureSources::field($figure);
            if ($form !== null && $field !== null) {
                $this->sources[$column] = [$form, $field];
            }
        }
        $keys = array_values(array_unique(array_column($this->sources, 0)));
        $this->forms = $keys === [] ? collect() : Form::query()->whereIn('key', $keys)->get()->keyBy('key');
    }

    /** @return array<string, array{0: string, 1: string}> column => [form key, field key] of the figures with a source */
    public function sources(): array
    {
        return $this->sources;
    }

    /** @return Collection<string, Form> */
    public function forms(): Collection
    {
        return $this->forms;
    }

    /** May the caller see this column's figure for the district? */
    public function sees(string $column, int $districtId): bool
    {
        $form = isset($this->sources[$column]) ? $this->forms->get($this->sources[$column][0]) : null;

        return $form !== null && isset($this->districtsOf($form)[$districtId]);
    }

    /** May the caller see any figure for the district (the roster's `can.church_figures`)? */
    public function seesAny(int $districtId): bool
    {
        foreach (array_keys($this->sources) as $column) {
            if ($this->sees($column, $districtId)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<int, true> the districts the caller may see the form's reports for, on the period's start */
    private function districtsOf(Form $form): array
    {
        if (! array_key_exists($form->id, $this->districtsByForm)) {
            $query = ReportScope::rosterDistrictsQuery($this->user, $form, $this->period->starts_on->toDateString());
            $this->districtsByForm[$form->id] = $query === null ? [] : array_fill_keys($query->pluck('id')->map(fn ($id) => (int) $id)->all(), true);
        }

        return $this->districtsByForm[$form->id];
    }
}
