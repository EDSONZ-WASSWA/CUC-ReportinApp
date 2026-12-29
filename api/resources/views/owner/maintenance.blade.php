@use('App\Support\Owner\Format')
@extends('owner.layout')

@section('content')
<h1>{{ __('owner.nav.maintenance') }}</h1>
<p class="muted">{{ __('owner.maintenance.intro') }}</p>
@if ($current)
  <div class="card">
    <p><span class="pill warn">{{ __('owner.maintenance.is_on') }}</span></p>
    <dl class="facts">
      <dt>{{ __('owner.maintenance.message_en') }}</dt><dd>{{ $current['message']['en'] }}</dd>
      <dt>{{ __('owner.maintenance.message_lg') }}</dt><dd>{{ $current['message']['lg'] ?? '—' }}</dd>
      <dt>{{ __('owner.maintenance.started') }}</dt><dd>{{ Format::time($current['started_at']) }}</dd>
      <dt>{{ __('owner.maintenance.expected_end') }}</dt><dd>{{ Format::time($current['expected_end_at']) }}</dd>
    </dl>
    <div class="actions"><a class="button" href="/maintenance/confirm?off=1">{{ __('owner.maintenance.turn_off') }}</a></div>
  </div>
@else
  <div class="card">
    <p><span class="pill good">{{ __('owner.maintenance.is_off') }}</span></p>
    <form method="get" action="/maintenance/confirm" class="stack">
      <label>{{ __('owner.maintenance.message_en') }}<input type="text" name="message_en" value="{{ old('message_en') }}" required minlength="3" maxlength="300"></label>
      <label>{{ __('owner.maintenance.message_lg') }}<span class="hint">{{ __('owner.maintenance.lg_hint') }}</span><input type="text" name="message_lg" value="{{ old('message_lg') }}" maxlength="300"></label>
      <label>{{ __('owner.maintenance.expected_end') }}<span class="hint">{{ __('owner.maintenance.end_hint', ['timezone' => $timezone]) }}</span><input type="datetime-local" name="expected_end_at" value="{{ old('expected_end_at') }}"></label>
      <div class="actions"><button type="submit">{{ __('owner.continue') }}</button></div>
    </form>
  </div>
@endif
<h2>{{ __('owner.maintenance.past') }}</h2>
<div class="table-wrap"><table>
  <thead><tr><th>{{ __('owner.maintenance.started') }}</th><th>{{ __('owner.maintenance.ended') }}</th><th>{{ __('owner.maintenance.message_en') }}</th><th>{{ __('owner.maintenance.by') }}</th></tr></thead>
  <tbody>
  @forelse ($past as $w)
    <tr><td>{{ Format::time($w->starts_at) }}</td><td>{{ Format::time($w->ended_at) }}</td><td>{{ $w->message['en'] ?? '' }}</td><td>{{ $w->starter?->name ?? '—' }} / {{ $w->ender?->name ?? '—' }}</td></tr>
  @empty
    <tr><td colspan="4" class="muted">{{ __('owner.none') }}</td></tr>
  @endforelse
  </tbody>
</table></div>
@endsection
