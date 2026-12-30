@use('App\Support\Owner\Format')
@extends('owner.layout')

@section('content')
<h1>{{ __('owner.nav.alerts') }}</h1>
<p class="muted">{{ __('owner.alerts.intro') }}</p>
<div class="table-wrap"><table>
  <thead><tr><th>{{ __('owner.time') }}</th><th>{{ __('owner.alerts.kind') }}</th><th>{{ __('owner.alerts.level') }}</th></tr></thead>
  <tbody>
  @forelse ($rows as $a)
    <tr><td>{{ Format::time($a->sent_at) }}</td><td>{{ __('owner.alerts.kinds.'.$a->kind) }}</td><td>{{ __('owner.alerts.levels.'.$a->level) }}</td></tr>
  @empty
    <tr><td colspan="3" class="muted">{{ __('owner.none') }}</td></tr>
  @endforelse
  </tbody>
</table></div>
@endsection
