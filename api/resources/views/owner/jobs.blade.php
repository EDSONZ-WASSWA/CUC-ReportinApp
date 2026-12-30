@use('App\Support\Owner\Format')
@extends('owner.layout')

@section('content')
<h1>{{ __('owner.nav.jobs') }}</h1>
<p class="muted">{{ __('owner.jobs.intro') }}</p>
<div class="table-wrap"><table>
  <thead><tr><th>{{ __('owner.jobs.id') }}</th><th>{{ __('owner.jobs.queue') }}</th><th>{{ __('owner.jobs.name') }}</th><th>{{ __('owner.time') }}</th><th>{{ __('owner.jobs.error') }}</th><th></th></tr></thead>
  <tbody>
  @forelse ($rows as $j)
    <tr><td class="mono small">{{ $j['uuid'] }}</td><td>{{ $j['queue'] }}</td><td class="mono">{{ $j['name'] }}</td><td>{{ Format::time($j['failed_at']) }}</td><td class="small">{{ $j['error'] }}</td>
      <td><a href="/jobs/{{ $j['uuid'] }}/confirm?action=retry">{{ __('owner.jobs.retry') }}</a> · <a href="/jobs/{{ $j['uuid'] }}/confirm?action=forget">{{ __('owner.jobs.forget') }}</a></td></tr>
  @empty
    <tr><td colspan="6" class="muted">{{ __('owner.none') }}</td></tr>
  @endforelse
  </tbody>
</table></div>
@endsection
