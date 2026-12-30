@use('App\Support\Owner\Format')
@extends('owner.layout')

@section('content')
<h1>{{ __('owner.nav.audit') }}</h1>
<nav class="tabs" aria-label="{{ __('owner.audit.presets') }}">
  <a href="/audit" @if (! isset($query['preset'])) aria-current="true" @endif>{{ __('owner.audit.all') }}</a>
  @foreach ($presets as $p)
    <a href="/audit?preset={{ $p }}" @if (($query['preset'] ?? null) === $p) aria-current="true" @endif>{{ __("owner.audit.preset.{$p}") }}</a>
  @endforeach
</nav>
<form method="get" action="/audit" class="filters">
  <label>{{ __('owner.audit.conference') }}<select name="conference_id"><option value="">{{ __('owner.any') }}</option>
    @foreach ($conferences as $c)<option value="{{ $c->id }}" @selected((string) ($query['conference_id'] ?? '') === (string) $c->id)>{{ $c->name }}</option>@endforeach</select></label>
  <label>{{ __('owner.user_id') }}<input type="text" name="user_id" value="{{ $query['user_id'] ?? '' }}" size="6"></label>
  <label>{{ __('owner.audit.action') }}<input type="text" name="action" value="{{ $query['action'] ?? '' }}"></label>
  <label>{{ __('owner.audit.category') }}<select name="category"><option value="">{{ __('owner.any') }}</option>
    @foreach ($categories as $c)<option value="{{ $c }}" @selected(($query['category'] ?? '') === $c)>{{ $c }}</option>@endforeach</select></label>
  <label>{{ __('owner.audit.subject_type') }}<input type="text" name="subject_type" value="{{ $query['subject_type'] ?? '' }}" size="10"></label>
  <label>{{ __('owner.audit.subject_id') }}<input type="text" name="subject_id" value="{{ $query['subject_id'] ?? '' }}" size="6"></label>
  <label>{{ __('owner.audit.ip') }}<input type="text" name="ip" value="{{ $query['ip'] ?? '' }}" size="15"></label>
  <label>{{ __('owner.from') }}<input type="date" name="from" value="{{ $query['from'] ?? '' }}"></label>
  <label>{{ __('owner.to') }}<input type="date" name="to" value="{{ $query['to'] ?? '' }}"></label>
  <button type="submit">{{ __('owner.filter') }}</button>
</form>
<div class="table-wrap"><table>
  <thead><tr><th>{{ __('owner.time') }}</th><th>{{ __('owner.audit.action') }}</th><th>{{ __('owner.account') }}</th><th>{{ __('owner.audit.subject') }}</th><th>{{ __('owner.audit.ip') }}</th><th>{{ __('owner.audit.details') }}</th></tr></thead>
  <tbody>
  @forelse ($rows as $r)
    <tr><td>{{ Format::time($r['at']) }}</td><td class="mono">{{ $r['action'] }}</td>
      <td>@if ($r['user'])<a href="/users/{{ $r['user']['id'] }}">{{ $r['user']['name'] }}</a>@else — @endif</td>
      <td class="mono">{{ $r['subject']['type'] }} {{ $r['subject']['id'] }}</td><td class="mono">{{ $r['ip'] }}</td>
      <td>@if (! empty($r['meta']))<details><summary>{{ __('owner.audit.show') }}</summary><pre>{{ Format::json($r['meta']) }}</pre>
        @if ($r['redacted'] !== [])<p class="small muted">{{ __('owner.audit.redacted', ['keys' => implode(', ', $r['redacted'])]) }}</p>@endif</details>@endif</td></tr>
  @empty
    <tr><td colspan="6" class="muted">{{ __('owner.none') }}</td></tr>
  @endforelse
  </tbody>
</table></div>
<div class="pager">
  @if ($pageNumber > 1)<a href="/audit?{{ http_build_query(array_merge(array_filter($query, 'is_string'), ['page' => $pageNumber - 1])) }}">{{ __('owner.newer') }}</a>@endif
  @if ($more)<a href="/audit?{{ http_build_query(array_merge(array_filter($query, 'is_string'), ['page' => $pageNumber + 1])) }}">{{ __('owner.older') }}</a>@endif
</div>
@endsection
