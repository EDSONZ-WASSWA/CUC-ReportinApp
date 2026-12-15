<?php

namespace Database\Seeders;

use App\Models\Conference;
use App\Models\Department;
use App\Models\Form;
use App\Models\FormVersion;
use App\Support\CurrentConference;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Publishes every definition in database/forms/*.json for each conference. Idempotent: a form whose
 * definition is unchanged (same checksum) is left alone; a changed file adds a new version and leaves
 * old versions (and the submissions filled in them) untouched.
 */
class FormSeeder extends Seeder
{
    public function run(): void
    {
        $files = glob(database_path('forms/*.json')) ?: [];
        sort($files);

        foreach (Conference::query()->get() as $conference) {
            app(CurrentConference::class)->within($conference->id, function () use ($files) {
                foreach ($files as $file) {
                    $this->publish(json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR));
                }
            });
        }
    }

    /** @param array<string, mixed> $definition */
    private function publish(array $definition): void
    {
        $checksum = hash('sha256', json_encode($definition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        DB::transaction(function () use ($definition, $checksum) {
            $department = isset($definition['owner_department'])
                ? Department::query()->where('key', $definition['owner_department'])->first()
                : null;

            $form = Form::query()->firstOrCreate(['key' => $definition['key']], [
                'name' => $definition['title']['en'],
                'display_name' => $definition['display_name'] ?? null,
                'department_id' => $department?->id,
                'cycle' => $definition['cycle'],
                'subject_level' => $definition['subject_level'],
                'due_rule' => $definition['due_rule'] ?? null,
                'status' => 'published',
            ]);

            $current = $form->currentVersion;
            if ($current?->checksum === $checksum) {
                return;
            }
            // Never clobber a version published through the form builder (created_by is
            // set by DesignController; seeder-created versions leave it null).
            if ($current?->created_by !== null) {
                $this->command?->line("  skipped {$definition['key']} (builder-managed version)");

                return;
            }

            $version = FormVersion::query()->create([
                'form_id' => $form->id,
                'version' => ($current?->version ?? 0) + 1,
                'definition' => $definition,
                'checksum' => $checksum,
                'published_at' => now(),
            ]);
            $form->update([
                'current_version_id' => $version->id,
                'name' => $definition['title']['en'],
                'display_name' => $definition['display_name'] ?? $form->display_name,
            ]);
            $this->command?->line("  published {$definition['key']} v{$version->version}");
        });
    }
}
