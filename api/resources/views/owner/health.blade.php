@use('App\Support\Owner\Format')
@use('App\Support\Owner\Svg')
@extends('owner.layout')

@section('content')
<h1>{{ __('owner.nav.health') }}</h1>
@php $status = $platform['status']; @endphp
<div class="grid">
  <div class="card">
    <div class="label">{{ __('owner.health.status') }}</div>
    <div class="kpi">@if ($status['ok'])<span class="pill good">{{ __('owner.health.up') }}</span>@else<span class="pill bad">{{ __('owner.health.down') }}</span>@endif</div>
    <div class="small muted">{{ __('owner.health.database') }}: {{ $status['database'] ? __('owner.yes') : __('owner.no') }} · {{ __('owner.health.scheduler') }}: {{ Format::time($status['last_tick_at']) }}</div>
  </div>
  <div class="card"><div class="label">{{ __('owner.health.requests') }}</div><div class="kpi">{{ number_format($traffic['count']) }}</div></div>
  <div class="card"><div class="label">{{ __('owner.health.error_rate') }}</div><div class="kpi">{{ $traffic['error_pct'] === null ? '—' : $traffic['error_pct'].' %' }}</div>
    <div class="small muted">5xx: {{ number_format($traffic['count_5xx']) }} · 4xx: {{ number_format($traffic['count_4xx']) }}</div></div>
  <div class="card"><div class="label">{{ __('owner.health.times') }}</div><div class="kpi">{{ $traffic['p50'] ?? '—' }}</div>
    <div class="small muted">p95 {{ $traffic['p95'] ?? '—' }} ms · {{ __('owner.health.average') }} {{ $traffic['avg_ms'] ?? '—' }} ms · max {{ $traffic['max_ms'] }} ms</div></div>
</div>

<nav class="tabs" aria-label="{{ __('owner.health.range') }}">
  @foreach (['hour', 'day', 'month'] as $r)
    <a href="/?range={{ $r }}" @if ($range === $r) aria-current="true" @endif>{{ __("owner.health.range_{$r}") }}</a>
  @endforeach
</nav>

<div class="card">
  <h2>{{ __('owner.health.traffic') }}</h2>
  {!! Svg::line($traffic['series']['count'], $traffic['series']['errors'], __('owner.health.traffic')) !!}
  <div class="legend"><span class="one">{{ __('owner.health.requests') }}</span><span class="two">{{ __('owner.health.errors') }}</span></div>
  <h3>{{ __('owner.health.average_time') }}</h3>
  {!! Svg::line($traffic['series']['avg_ms'], null, __('owner.health.average_time')) !!}
  <p class="small muted">{{ $traffic['series']['labels'][0] ?? '' }} – {{ end($traffic['series']['labels']) ?: '' }} (UTC)</p>
</div>

<div class="grid">
  <div class="table-wrap">
    <table><caption class="label">{{ __('owner.health.busiest') }}</caption>
      <thead><tr><th>{{ __('owner.route') }}</th><th class="num">{{ __('owner.health.requests') }}</th><th class="num">5xx</th></tr></thead>
      <tbody>
      @forelse ($traffic['busiest'] as $r)
        <tr><td class="mono">{{ $r->method }} {{ $r->route }}</td><td class="num">{{ number_format($r->count) }}</td><td class="num">{{ number_format($r->count_5xx) }}</td></tr>
      @empty
        <tr><td colspan="3" class="muted">{{ __('owner.none') }}</td></tr>
      @endforelse
      </tbody>
    </table>
  </div>
  <div class="table-wrap">
    <table><caption class="label">{{ __('owner.health.slowest') }}</caption>
      <thead><tr><th>{{ __('owner.route') }}</th><th class="num">{{ __('owner.health.average') }} ms</th><th class="num">max ms</th></tr></thead>
      <tbody>
      @forelse ($traffic['slowest'] as $r)
        <tr><td class="mono">{{ $r->method }} {{ $r->route }}</td><td class="num">{{ (int) round($r->total_ms / max(1, $r->count)) }}</td><td class="num">{{ $r->max_ms }}</td></tr>
      @empty
        <tr><td colspan="3" class="muted">{{ __('owner.none') }}</td></tr>
      @endforelse
      </tbody>
    </table>
  </div>
</div>

<h2>{{ __('owner.health.server') }}</h2>
@php $s = $server['latest']; @endphp
<div class="grid">
  <div class="card"><div class="label">{{ __('owner.health.load') }}</div>
    <div class="kpi">{{ $s?->load_1 === null ? __('owner.not_available') : $s->load_1 }}</div>
    <div class="small muted">5 min {{ Format::value($s?->load_5) }} · 15 min {{ Format::value($s?->load_15) }}</div>
    @if ($server['load'] !== []) {!! Svg::line($server['load'], null, __('owner.health.load')) !!} @endif
  </div>
  <div class="card"><div class="label">{{ __('owner.health.memory') }}</div>
    <div class="kpi">{{ $s?->memory_available_mb === null ? __('owner.not_available') : number_format($s->memory_available_mb).' MB' }}</div>
    <div class="small muted">{{ __('owner.health.memory_total') }} {{ $s?->memory_total_mb === null ? __('owner.not_available') : number_format($s->memory_total_mb).' MB' }}</div>
  </div>
  @foreach ((array) ($s?->disks ?? []) as $disk)
    <div class="card"><div class="label">{{ __('owner.health.disk', ['name' => $disk['name'] ?? '?']) }}</div>
      <div class="kpi">{{ ($disk['used_pct'] ?? null) === null ? __('owner.not_available') : $disk['used_pct'].' %' }}</div>
      <div class="small muted">{{ __('owner.health.free') }} {{ Format::bytes($disk['free_bytes'] ?? null) }} / {{ Format::bytes($disk['total_bytes'] ?? null) }}</div>
    </div>
  @endforeach
  <div class="card"><div class="label">{{ __('owner.health.database_size') }}</div><div class="kpi">{{ Format::bytes($server['sizes']['database'] ?? $database['size_bytes']) }}</div>
    <div class="small muted">{{ __('owner.health.pending_migrations') }}: {{ Format::value($database['pending_migrations']) }}</div></div>
  <div class="card"><div class="label">{{ __('owner.health.storage_app') }}</div><div class="kpi">{{ Format::bytes($server['sizes']['storage_app']) }}</div></div>
  <div class="card"><div class="label">{{ __('owner.health.queue') }}</div><div class="kpi">{{ number_format($platform['queue']['pending']) }}</div>
    <div class="small muted">{{ __('owner.health.failed_jobs') }}: <a href="/jobs">{{ number_format($platform['queue']['failed']) }}</a></div></div>
  <div class="card"><div class="label">{{ __('owner.health.last_backup') }}</div><div class="kpi">{{ $platform['backup']['last_status'] ?? '—' }}</div>
    <div class="small muted">{{ __('owner.health.last_success') }}: {{ Format::time($platform['backup']['last_success_at']) }}</div></div>
</div>
@if ($s === null)<p class="muted">{{ __('owner.health.no_samples') }}</p>@endif

<h2>{{ __('owner.health.tasks') }}</h2>
<div class="table-wrap"><table>
  <thead><tr><th>{{ __('owner.health.task') }}</th><th>{{ __('owner.health.schedule') }}</th><th>{{ __('owner.health.last_run') }}</th><th>{{ __('owner.health.result') }}</th><th class="num">ms</th></tr></thead>
  <tbody>
  @foreach ($platform['tasks'] as $t)
    <tr><td class="mono">{{ $t['command'] }}</td><td class="mono">{{ $t['schedule'] }}</td><td>{{ Format::time($t['last_started_at']) }}</td>
      <td>@if ($t['last_result'] === 'success')<span class="pill good">{{ $t['last_result'] }}</span>@elseif ($t['last_result'])<span class="pill bad">{{ $t['last_result'] }}</span>@else — @endif</td>
      <td class="num">{{ $t['last_duration_ms'] ?? '—' }}</td></tr>
  @endforeach
  </tbody>
</table></div>

<h2>{{ __('owner.health.slow_queries') }}</h2>
<div class="table-wrap"><table>
  <thead><tr><th>{{ __('owner.time') }}</th><th class="num">ms</th><th>{{ __('owner.route') }}</th><th>{{ __('owner.request_id') }}</th><th>SQL</th></tr></thead>
  <tbody>
  @forelse ($slow as $q)
    <tr><td>{{ Format::time($q['time'] ?? null) }}</td><td class="num">{{ $q['ms'] ?? '' }}</td><td class="mono">{{ $q['route'] ?? '' }}</td><td class="mono">{{ $q['request_id'] ?? '' }}</td>
      <td><details><summary>{{ \Illuminate\Support\Str::limit((string) ($q['sql'] ?? ''), 60) }}</summary><pre>{{ $q['sql'] ?? '' }}</pre></details></td></tr>
  @empty
    <tr><td colspan="5" class="muted">{{ __('owner.none') }}</td></tr>
  @endforelse
  </tbody>
</table></div>

<h2>{{ __('owner.health.last_alerts') }}</h2>
<div class="table-wrap"><table>
  <thead><tr><th>{{ __('owner.time') }}</th><th>{{ __('owner.alerts.kind') }}</th><th>{{ __('owner.alerts.level') }}</th></tr></thead>
  <tbody>
  @forelse ($platform['alerts'] as $a)
    <tr><td>{{ Format::time($a->sent_at) }}</td><td>{{ __('owner.alerts.kinds.'.$a->kind) }}</td><td>{{ __('owner.alerts.levels.'.$a->level) }}</td></tr>
  @empty
    <tr><td colspan="3" class="muted">{{ __('owner.none') }}</td></tr>
  @endforelse
  </tbody>
</table></div>
@endsection
