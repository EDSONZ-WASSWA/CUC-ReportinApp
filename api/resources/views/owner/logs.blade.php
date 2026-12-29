@use('App\Support\Owner\Format')
@extends('owner.layout')

@section('content')
<h1>{{ __('owner.nav.logs') }}</h1>
<form method="get" action="/logs" class="filters">
  <label>{{ __('owner.from') }}<input type="date" name="from" value="{{ $filters['from'] }}"></label>
  <label>{{ __('owner.to') }}<input type="date" name="to" value="{{ $filters['to'] }}"></label>
  <label>{{ __('owner.logs.level') }}<select name="level"><option value="">{{ __('owner.any') }}</option>
    @foreach ($levels as $l)<option value="{{ $l }}" @selected($filters['level'] === $l)>{{ $l }}</option>@endforeach</select></label>
  <label>{{ __('owner.user_id') }}<input type="text" name="user_id" value="{{ $filters['user_id'] }}" inputmode="numeric" size="6"></label>
  <label>{{ __('owner.route') }}<input type="text" name="route" value="{{ $filters['route'] }}"></label>
  <label>{{ __('owner.request_id') }}<input type="text" name="request_id" value="{{ $filters['request_id'] }}" size="13"></label>
  <label>{{ __('owner.screen') }}<input type="text" name="screen" value="{{ $filters['screen'] }}"></label>
  <label>{{ __('owner.logs.text') }}<input type="search" name="q" value="{{ $filters['q'] }}"></label>
  <button type="submit">{{ __('owner.filter') }}</button>
</form>
<div class="table-wrap"><table>
  <thead><tr><th>{{ __('owner.time') }}</th><th>{{ __('owner.logs.level') }}</th><th>{{ __('owner.logs.message') }}</th><th>{{ __('owner.request_id') }}</th><th>{{ __('owner.route') }}</th><th>{{ __('owner.user_id') }}</th></tr></thead>
  <tbody>
  @forelse ($lines as $line)
    <tr>
      <td>{{ Format::time($line['time']) }}</td>
      <td>@if (in_array($line['level'], ['error', 'critical', 'alert', 'emergency'], true))<span class="pill bad">{{ $line['level'] }}</span>@elseif ($line['level'] === 'warning')<span class="pill warn">{{ $line['level'] }}</span>@else{{ $line['level'] ?? '—' }}@endif</td>
      <td>
        @if ($line['context'] !== [] || $line['extra'] !== [])
          <details><summary>{{ $line['message'] }}</summary>
            @if ($line['context'] !== [])<pre>{{ Format::json($line['context']) }}</pre>@endif
            @if ($line['extra'] !== [])<pre>{{ Format::json($line['extra']) }}</pre>@endif
          </details>
        @else
          {{ $line['message'] }}
        @endif
      </td>
      <td class="mono">{{ $line['extra']['request_id'] ?? '' }}</td>
      <td class="mono">{{ $line['extra']['route'] ?? '' }}</td>
      <td>{{ $line['extra']['user_id'] ?? '' }}</td>
    </tr>
  @empty
    <tr><td colspan="6" class="muted">{{ __('owner.none') }}</td></tr>
  @endforelse
  </tbody>
</table></div>
@if ($older)
  <div class="pager"><a href="/logs?{{ http_build_query(array_filter($filters + ['before' => $older], fn ($v) => $v !== null && $v !== '')) }}">{{ __('owner.older') }}</a></div>
@endif
@endsection
