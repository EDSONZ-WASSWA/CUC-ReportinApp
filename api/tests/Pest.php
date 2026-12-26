<?php

use App\Exports\PaperSheetExport;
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
