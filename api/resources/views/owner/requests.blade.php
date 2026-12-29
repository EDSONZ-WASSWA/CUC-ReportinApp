@use('App\Support\Owner\Format')
@extends('owner.layout')

@section('content')
<h1>{{ __('owner.nav.requests') }}</h1>
<p class="muted">{{ __('owner.requests.intro') }}</p>
<form method="get" action="/requests" class="filters">
  <label>{{ __('owner.requests.kind') }}<select name="status"><option value="">{{ __('owner.any') }}</option>
    @foreach (\App\Models\RequestSample::REASONS as $r)<option value="{{ $r }}" @selected(($query['status'] ?? '') === $r)>{{ __("owner.requests.reasons.{$r}") }}</option>@endforeach</select></label>
  <label>{{ __('owner.route') }}<input type="text" name="route" value="{{ $query['route'] ?? '' }}"></label>
  <label>{{ __('owner.user_id') }}<input type="text" name="user_id" value="{{ $query['user_id'] ?? '' }}" inputmode="numeric" size="6"></label>
  <label>{{ __('owner.request_id') }}<input type="text" name="request_id" value="{{ $query['request_id'] ?? '' }}" size="13"></label>
  <label>{{ __('owner.client') }}<select name="client"><option value="">{{ __('owner.any') }}</option>
    @foreach (['web', 'ios', 'android'] as $c)<option value="{{ $c }}" @selected(($query['client'] ?? '') === $c)>{{ $c }}</option>@endforeach</select></label>
  <label>{{ __('owner.from') }}<input type="date" name="from" value="{{ $query['from'] ?? '' }}"></label>
  <label>{{ __('owner.to') }}<input type="date" name="to" value="{{ $query['to'] ?? '' }}"></label>
  <button type="submit">{{ __('owner.filter') }}</button>
</form>
@include('owner.partials.samples', ['rows' => $rows])
@if ($older)
  <div class="pager"><a href="/requests?{{ http_build_query(array_merge(array_filter($query, 'is_string'), ['before' => $older])) }}">{{ __('owner.older') }}</a></div>
@endif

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
@endsection
