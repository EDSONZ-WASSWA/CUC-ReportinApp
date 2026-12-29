@use('App\Support\Owner\Format')
@extends('owner.layout')

@section('content')
<h1>{{ __('owner.nav.platform') }}</h1>
@if ($check)
  <p class="{{ $check['ok'] ? 'notice' : 'error' }}" role="status">{{ __('owner.platform.check_result', ['service' => __('owner.platform.services.'.$check['service']), 'result' => $check['ok'] ? __('owner.platform.ok') : __('owner.platform.failed'), 'ms' => $check['ms']]) }}</p>
@endif
<h2>{{ __('owner.platform.versions') }}</h2>
<div class="card"><dl class="facts">
  <dt>PHP</dt><dd>{{ $versions['php'] }}</dd>
  <dt>Laravel</dt><dd>{{ $versions['laravel'] }}</dd>
  <dt>{{ __('owner.platform.database') }}</dt><dd>{{ Format::value($versions['database']) }}</dd>
  <dt>{{ __('owner.platform.release') }}</dt><dd>{{ $versions['release']['version'] ?? '—' }} <span class="mono">{{ $versions['release']['commit'] ?? '' }}</span> {{ Format::time($versions['release']['built_at'] ?? null) }}</dd>
  <dt>Expo SDK</dt><dd>{{ $versions['expo_sdk'] ?? '—' }}</dd>
  <dt>{{ __('owner.platform.builds') }}</dt><dd>@forelse ($versions['builds'] as $b)<span class="mono">{{ $b->client }} {{ $b->app_version }}{{ $b->app_build ? '+'.$b->app_build : '' }}</span> ({{ $b->sessions }})@if (! $loop->last), @endif @empty — @endforelse</dd>
</dl></div>

<h2>{{ __('owner.platform.checks') }}</h2>
<div class="actions">
  @foreach (['mail', 'pdf', 'excel'] as $service)
    <form method="post" action="/platform/checks/{{ $service }}">@csrf<button type="submit" class="secondary">{{ __('owner.platform.run', ['service' => __('owner.platform.services.'.$service)]) }}</button></form>
  @endforeach
</div>
<p class="small muted">{{ __('owner.platform.mail_hint') }}</p>

<h2>{{ __('owner.platform.drivers') }}</h2>
<div class="card"><dl class="facts">@foreach ($drivers as $k => $v)<dt>{{ $k }}</dt><dd class="mono">{{ $v }}</dd>@endforeach</dl></div>

<h2>{{ __('owner.platform.environment') }}</h2>
<div class="table-wrap"><table>
  <thead><tr><th>{{ __('owner.platform.key') }}</th><th>{{ __('owner.platform.value') }}</th></tr></thead>
  <tbody>
  @foreach ($environment as $e)
    <tr><td class="mono">{{ $e['key'] }}</td><td class="mono">@if ($e['shown']){{ $e['value'] ?? '—' }}@else{{ $e['set'] ? __('owner.platform.set') : __('owner.platform.not_set') }}@endif</td></tr>
  @endforeach
  </tbody>
</table></div>

<h2>{{ __('owner.platform.migrations') }}</h2>
<div class="table-wrap"><table>
  <thead><tr><th>{{ __('owner.platform.migration') }}</th><th>{{ __('owner.platform.batch') }}</th></tr></thead>
  <tbody>
  @foreach ($migrations as $m)
    <tr><td class="mono">{{ $m['migration'] }}</td><td>@if ($m['batch'] === null)<span class="pill warn">{{ __('owner.platform.pending') }}</span>@else{{ $m['batch'] }}@endif</td></tr>
  @endforeach
  </tbody>
</table></div>

<h2>{{ __('owner.platform.releases') }}</h2>
<div class="table-wrap"><table>
  <thead><tr><th>{{ __('owner.platform.release') }}</th><th>{{ __('owner.platform.commit') }}</th><th>{{ __('owner.platform.built') }}</th><th>{{ __('owner.platform.deployed') }}</th></tr></thead>
  <tbody>
  @forelse ($releases as $r)
    <tr><td>{{ $r['version'] ?? '—' }}</td><td class="mono">{{ $r['commit'] ?? '' }}</td><td>{{ Format::time($r['built_at']) }}</td><td>{{ Format::time($r['deployed_at']) }}</td></tr>
  @empty
    <tr><td colspan="4" class="muted">{{ __('owner.none') }}</td></tr>
  @endforelse
  </tbody>
</table></div>
@endsection
