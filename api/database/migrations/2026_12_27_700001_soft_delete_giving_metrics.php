<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * G9 (D2): members' giving never sits in an aggregate. MetricsFlattener no longer writes a value of a
 * section marked `personal_data: "giving"`; this data step soft-deletes the rows it wrote before.
 * Frozen logic, no app code: the definitions are read as stored (v1 or v2 alike carry
 * `personal_data`, and blocks carry their inner sections in `block_sections`).
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        foreach (DB::table('form_versions')->orderBy('id')->get(['id', 'definition']) as $version) {
            $definition = json_decode((string) $version->definition, true);
            if (! is_array($definition)) {
                continue;
            }
            [$flat, $inner] = $this->givingSections($definition);
            if ($flat === [] && $inner === []) {
                continue;
            }
            $submissions = DB::table('submissions')->where('form_version_id', $version->id)->select('id');
            DB::table('metrics')->whereNull('deleted_at')->whereIn('submission_id', $submissions)
                ->where(function ($q) use ($flat, $inner) {
                    foreach ($flat as $key) {
                        $q->orWhereRaw("SUBSTRING_INDEX(field_key, '.', 1) = ?", [$key]);
                    }
                    foreach ($inner as $key) {
                        $q->orWhere(fn ($b) => $b->whereRaw("SUBSTRING_INDEX(field_key, '.', 1) = ?", [$key])->whereNotNull('row_key'));
                    }
                })
                ->update(['deleted_at' => $now]);
        }
    }

    /** Giving metrics must not come back. */
    public function down(): void {}

    /** @return array{0: list<string>, 1: list<string>} giving section keys, and giving inner section keys of blocks */
    private function givingSections(array $definition): array
    {
        $flat = [];
        $inner = [];
        foreach ($definition['sections'] ?? [] as $section) {
            if (! is_array($section) || ! is_string($section['key'] ?? null)) {
                continue;
            }
            if (($section['personal_data'] ?? null) === 'giving') {
                $flat[] = $section['key'];
            }
            foreach ((array) ($section['block_sections'] ?? []) as $block) {
                if (is_array($block) && is_string($block['key'] ?? null) && ($block['personal_data'] ?? null) === 'giving') {
                    $inner[] = $block['key'];
                }
            }
        }

        return [$flat, $inner];
    }
};
