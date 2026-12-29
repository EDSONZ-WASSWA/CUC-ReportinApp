{{-- Phase 11 (L303.6, L308, L309, L310.6): the treasury's generated documents (rights export, register #19,
     analysis #20, statements, audit report). Plain tables built by App\Services\Treasury\TreasuryDocument;
     never "late" or "on time" (D53). --}}
<!DOCTYPE html>
<html lang="{{ $locale ?? 'en' }}">
<head>
<meta charset="utf-8">
<title>{{ $title }}</title>
<style>
    @page { margin: 14mm 12mm 16mm 12mm; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 8.5pt; color: #000; }
    .org { text-align: center; font-weight: bold; font-size: 10pt; text-transform: uppercase; }
    h1 { text-align: center; font-size: 11pt; margin: 4px 0 6px; text-transform: uppercase; }
    .lines { margin: 0 0 8px; }
    .lines div { margin: 1px 0; }
    table { width: 100%; border-collapse: collapse; margin: 0 0 10px; page-break-inside: auto; }
    caption { text-align: left; font-weight: bold; padding: 2px 0; }
    th, td { border: 0.6pt solid #000; padding: 2px 3px; vertical-align: top; }
    th { background: #eee; font-weight: bold; }
    td.r, th.r { text-align: right; }
    td.c, th.c { text-align: center; }
    tfoot td { font-weight: bold; }
    tr { page-break-inside: avoid; }
    .footer { position: fixed; bottom: -10mm; left: 0; right: 0; font-size: 7pt; color: #333; }
</style>
</head>
<body>
@php($cls = fn (array $table, int $i) => ['right' => 'r', 'center' => 'c'][$table['align'][$i] ?? 'left'] ?? '')
@if(!empty($organisation))<div class="org">{{ $organisation }}</div>@endif
<h1>{{ $title }}</h1>
@if(!empty($lines))
<div class="lines">@foreach($lines as $line)<div>{{ $line }}</div>@endforeach</div>
@endif
@foreach($tables as $table)
<table>
    @if(!empty($table['caption']))<caption>{{ $table['caption'] }}</caption>@endif
    <thead><tr>@foreach($table['head'] as $i => $h)<th class="{{ $cls($table, $i) }}">{{ $h }}</th>@endforeach</tr></thead>
    <tbody>
    @forelse($table['rows'] as $row)
        <tr>@foreach($row as $i => $cell)<td class="{{ $cls($table, $i) }}">{{ $cell }}</td>@endforeach</tr>
    @empty
        <tr><td colspan="{{ max(1, count($table['head'])) }}">{{ $table['empty'] ?? '' }}</td></tr>
    @endforelse
    </tbody>
    @if(!empty($table['foot']))
    <tfoot><tr>@foreach($table['foot'] as $i => $cell)<td class="{{ $cls($table, $i) }}">{{ $cell }}</td>@endforeach</tr></tfoot>
    @endif
</table>
@endforeach
@if(!empty($footer))<div class="footer">{{ $footer }}</div>@endif
</body>
</html>
