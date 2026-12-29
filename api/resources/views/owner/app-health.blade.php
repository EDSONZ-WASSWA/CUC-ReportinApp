@use('App\Support\Owner\Format')
@extends('owner.layout')

@section('content')
<h1>{{ __('owner.nav.app_health') }}</h1>
<div class="card">
  <h2>{{ __('owner.app_health.sentry') }}</h2>
  @if ($sentryUrl !== '')
    <p><a href="{{ $sentryUrl }}" rel="noreferrer noopener">{{ __('owner.app_health.open_sentry') }}</a></p>
  @else
    <p class="muted">{{ __('owner.app_health.no_sentry') }} <a href="/settings">{{ __('owner.nav.settings') }}</a></p>
  @endif
</div>

<h2>{{ __('owner.app_health.devices') }}</h2>
<p class="muted">{{ __('owner.app_health.devices_intro') }}</p>
<div class="table-wrap"><table>
  <thead><tr><th>{{ __('owner.account') }}</th><th>{{ __('owner.client') }}</th><th>{{ __('owner.app_version') }}</th><th class="num">{{ __('owner.app_health.queued') }}</th>
    <th>{{ __('owner.app_health.oldest') }}</th><th class="num">{{ __('owner.app_health.failed') }}</th><th>{{ __('owner.error_code') }}</th><th>{{ __('owner.app_health.last_success') }}</th><th>{{ __('owner.app_health.reported') }}</th></tr></thead>
  <tbody>
  @forelse ($devices as $d)
    <tr><td><a href="/users/{{ $d->user_id }}">{{ $d->user_id }}</a></td><td>{{ $d->client }}</td><td class="mono">{{ $d->app_version }}{{ $d->app_build ? '+'.$d->app_build : '' }}</td>
      <td class="num">{{ $d->queued }}</td><td>{{ Format::time($d->oldest_queued_at) }}</td><td class="num">{{ $d->failed }}</td><td class="mono">{{ $d->last_error_code }}</td>
      <td>{{ Format::time($d->last_success_at) }}</td><td>{{ Format::time($d->reported_at) }}</td></tr>
  @empty
    <tr><td colspan="9" class="muted">{{ __('owner.none') }}</td></tr>
  @endforelse
  </tbody>
</table></div>

<h2>{{ __('owner.app_health.failed_sends') }}</h2>
@include('owner.partials.samples', ['rows' => $failed])
@endsection
