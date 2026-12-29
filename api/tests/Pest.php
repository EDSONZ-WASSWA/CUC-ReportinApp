<?php

use App\Exports\PaperSheetExport;
use App\Models\Backup;
use App\Models\District;
use App\Models\Form;
use App\Models\FormVersion;
use App\Models\Period;
use App\Models\Submission;
use App\Services\BackupService;
use App\Support\CurrentConference;
use App\Support\Security\BackupCipher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');
pest()->extend(TestCase::class)->in('Unit');

/*
 * Reading the paper model (L109) in tests: the table blocks as plain rows of cell texts (a totals row
 * starts with "*totals*" and its label), the column labels, and the text of the Excel sheet.
 */

/** @return list<array<string, mixed>> the table blocks of a paper model */
function paperTables(array $model): array
{
    return array_values(array_filter($model['blocks'] ?? [], fn ($b) => ($b['kind'] ?? null) === 'table'));
}

/** @return list<list<string>> the rows of a table block as cell texts ('' for a dotted cell) */
function paperTableRows(array $model, int $index = 0): array
{
    $table = paperTables($model)[$index];
    $rows = array_map(fn ($row) => array_map(fn ($c) => (string) ($c['text'] ?? ''), $row['cells']), $table['rows']);
    if ($table['totals'] !== null) {
        $cells = array_map(fn ($c) => (string) ($c['text'] ?? ''), $table['totals']['cells']);
        $cells[0] = '*totals*'.$cells[0];
        $rows[] = $cells;
    }

    return $rows;
}

/** @return list<string> the column labels of a table block */
function paperTableColumns(array $model, int $index = 0): array
{
    return array_column(paperTables($model)[$index]['columns'], 'label');
}

/** The text of every cell of the sheet a paper model makes (L111), one line per row. */
function paperSheetText(array $model, ?string $currency = null, ?int $conferenceId = null): string
{
    $path = tempnam(sys_get_temp_dir(), 'paper').'.xlsx';
    file_put_contents($path, Excel::raw(new PaperSheetExport($model, $currency, $conferenceId), ExcelFormat::XLSX));
    $text = '';
    foreach (IOFactory::load($path)->getActiveSheet()->toArray() as $row) {
        $text .= implode('|', array_map('strval', array_filter($row, fn ($c) => $c !== null)))."\n";
    }
    @unlink($path);

    return $text;
}

/**
 * A scratch database for a restore test, made and dropped on a connection of its own. CREATE and
 * DROP DATABASE commit the open transaction of the connection they run on: on the test connection
 * they would end RefreshDatabase's transaction, so the next test would rebuild cuc_v3_testing (about
 * nine minutes) and this test's rows would stay in it. `$restore` gets a connection to the scratch
 * database; the test connection's transaction is never touched.
 *
 * @param  callable(PDO): void  $restore
 */
function withScratchDatabase(string $name, callable $restore): void
{
    $cfg = config('database.connections.'.config('database.default'));
    $dsn = "mysql:host={$cfg['host']};port={$cfg['port']};charset=utf8mb4";
    $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
    $server = new PDO($dsn, $cfg['username'], $cfg['password'], $options);
    $server->exec("DROP DATABASE IF EXISTS `{$name}`");
    $server->exec("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    try {
        $scratch = new PDO("{$dsn};dbname={$name}", $cfg['username'], $cfg['password'], $options);
        $restore($scratch);
    } finally {
        $scratch = null;
        $server->exec("DROP DATABASE IF EXISTS `{$name}`");
    }
}

/**
 * The SQL inside a backup made by a test (L242): decrypted with the test run's key pair, then
 * gunzipped. The decrypted copy is deleted at once; with $removeFile the encrypted file goes too.
 */
function backupSql(Backup $backup, bool $removeFile = true): string
{
    $file = BackupService::absolutePath($backup);
    $out = $file.'.test-'.bin2hex(random_bytes(4)).'.gz';
    try {
        $sha = BackupCipher::decrypt($file, $out, TestCase::backupKeypair());
        expect($sha)->toBe($backup->plain_sha256);
        $sql = gzdecode((string) file_get_contents($out));
    } finally {
        @unlink($out);
        if ($removeFile) {
            @unlink($file);
        }
    }

    return (string) $sql;
}

/*
 * L244: a sent report whose giving section names a member and an amount nobody else uses, so a
 * test can look for either in any answer, file or backup.
 */
const SENTINEL_MEMBER = 'Zebedee Quillfeather-Okwonga';
const SENTINEL_AMOUNT = 7340921;

/** A district's sent Q4 2026 sabbath_school_q report on a new version with a giving section holding the sentinels. */
function sentinelReport(District $district, string $reference = 'SENTINEL-1'): Submission
{
    $definition = ['schema_version' => 2, 'key' => 'sabbath_school_q', 'title' => ['en' => 'SENTINEL TEST'], 'cycle' => 'quarterly',
        'subject_level' => 'district', 'entry_mode' => 'district', 'checks' => [], 'sections' => [
            ['key' => 'main', 'letter' => 'A', 'title' => ['en' => 'GENERAL'], 'layout' => 'fields', 'fields' => [
                ['key' => 'members', 'type' => 'integer', 'label' => ['en' => 'Members']],
            ]],
            ['key' => 'gv', 'letter' => 'B', 'title' => ['en' => 'GIVING'], 'layout' => 'fields', 'personal_data' => 'giving', 'fields' => [
                ['key' => 'member', 'type' => 'text', 'label' => ['en' => 'Member'], 'member_name' => true],
                ['key' => 'amount', 'type' => 'integer', 'label' => ['en' => 'Amount']],
            ]],
        ]];
    $conferenceId = test()->cuc()->id;

    return app(CurrentConference::class)->within($conferenceId, function () use ($definition, $district, $reference) {
        $form = Form::query()->where('key', 'sabbath_school_q')->firstOrFail();
        $version = FormVersion::query()->create([
            'form_id' => $form->id, 'version' => (int) FormVersion::query()->where('form_id', $form->id)->max('version') + 1,
            'definition' => $definition, 'checksum' => hash('sha256', (string) json_encode($definition)),
            'cycle' => 'quarterly', 'subject_level' => 'district',
        ]);
        $period = Period::query()->where('cycle', 'quarterly')->where('year', 2026)->where('number', 4)->firstOrFail();

        return Submission::query()->create([
            'form_id' => $form->id, 'form_version_id' => $version->id, 'period_id' => $period->id,
            'subject_type' => 'district', 'district_id' => $district->id, 'zone_id' => $district->zone_id,
            'status' => 'submitted', 'submitted_at' => now(), 'first_submitted_at' => now(),
            'reference_no' => $reference, 'answers_version' => 1,
            'answers' => ['main' => ['members' => 40], 'gv' => ['member' => SENTINEL_MEMBER, 'amount' => SENTINEL_AMOUNT]],
            'edit_window_ends_at' => now()->addDays(3),
        ]);
    });
}
