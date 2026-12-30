<?php

namespace Database\Seeders;

use App\Forms\DefinitionUpgrader;
use App\Forms\DefinitionValidator;
use App\Forms\FundExpansion;
use App\Models\Department;
use App\Models\Form;
use App\Models\FormVersion;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Phase 11 (D1, L300): the proposed forms in `database/forms/proposed/` (the church's weekly
 * report) for test and screenshot databases only. The owner has not given their contents, so this
 * refuses production, a set `DB_URL`, and any database whose name is not a scratch name, as
 * `tools/e2e-enrol-second-step.php` does. `FormSeeder` never reads that folder.
 */
class ProposedFormsSeeder extends Seeder
{
    /** cuc_v3_pNshots, cuc_v3_e2e…, cuc_v3_testing or cuc_v3_testing_<suffix>. */
    public const SCRATCH = '/^cuc_v3_(p\d+[a-z]*shots|e2e[a-z0-9_]*|testing(_[a-z0-9]+)?)$/';

    public function run(): void
    {
        self::assertScratch();
        foreach (glob(database_path('forms/proposed/*.json')) ?: [] as $file) {
            $this->publish(json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR));
        }
    }

    public static function assertScratch(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('Refused: APP_ENV is production. The proposed forms are never published there (D1).');
        }
        $connection = config('database.default');
        if ((string) (getenv('DB_URL') ?: config("database.connections.{$connection}.url") ?? '') !== '') {
            throw new RuntimeException('Refused: DB_URL is set. Name the scratch database with DB_DATABASE only.');
        }
        $database = (string) config("database.connections.{$connection}.database");
        if (preg_match(self::SCRATCH, $database) !== 1) {
            throw new RuntimeException("Refused: '{$database}' is not a scratch database (cuc_v3_pNshots, cuc_v3_e2e…, cuc_v3_testing…).");
        }
    }

    /** @param array<string, mixed> $definition */
    private function publish(array $definition): void
    {
        $definition = FundExpansion::expand($definition);
        $issues = DefinitionValidator::review(DefinitionUpgrader::toV2($definition), Department::query()->pluck('key')->all());
        if ($issues !== []) {
            throw new RuntimeException("Proposed form '".($definition['key'] ?? '?')."' at {$issues[0]['path']}: {$issues[0]['message']} ({$issues[0]['code']})");
        }
        $checksum = FormVersion::checksumOf($definition);
        DB::transaction(function () use ($definition, $checksum) {
            $department = Department::query()->where('key', $definition['owner_department'] ?? '')->first();
            $form = Form::query()->firstOrCreate(['key' => $definition['key']], [
                'name' => $definition['title']['en'], 'display_name' => $definition['display_name'] ?? null,
                'department_id' => $department?->id, 'cycle' => $definition['cycle'], 'subject_level' => $definition['subject_level'],
                'due_rule' => $definition['due_rule'] ?? null, 'status' => 'published',
            ]);
            $current = $form->currentVersion;
            if ($current?->checksum === $checksum) {
                return;
            }
            $version = FormVersion::query()->create([
                'form_id' => $form->id, 'version' => ($current?->version ?? 0) + 1, 'definition' => $definition, 'checksum' => $checksum,
                'cycle' => $definition['cycle'], 'subject_level' => $definition['subject_level'],
                'published_at' => now(), 'state' => FormVersion::STATE_PUBLISHED, 'applies_from' => null,
            ]);
            $form->update(['current_version_id' => $version->id, ...$form->attributesFromDefinition($definition)]);
            $this->command?->line("  published (proposal) {$definition['key']} v{$version->version}");
        });
    }
}
