@extends('owner.layout')

@section('content')
<h1>{{ __('owner.nav.app_versions') }}</h1>
<p class="muted">{{ __('owner.app_versions.intro') }}</p>
<div class="table-wrap"><table>
  <thead><tr><th>{{ __('owner.client') }}</th><th>{{ __('owner.app_version') }}</th><th>{{ __('owner.app_versions.build') }}</th><th class="num">{{ __('owner.app_versions.people') }}</th></tr></thead>
  <tbody>
  @forelse ($inUse as $v)
    <tr><td>{{ $v->client ?? '—' }}</td><td class="mono">{{ $v->app_version ?? __('owner.app_versions.unknown') }}</td><td class="mono">{{ $v->app_build ?? '' }}</td><td class="num">{{ $v->people }}</td></tr>
  @empty
    <tr><td colspan="4" class="muted">{{ __('owner.none') }}</td></tr>
  @endforelse
  </tbody>
</table></div>

<h2>{{ __('owner.app_versions.update') }}</h2>
<form method="post" action="/app-versions" class="stack">
  @csrf
  <label>{{ __('owner.app_versions.min_android') }}<span class="hint">{{ __('owner.app_versions.min_hint') }}</span>
    <input type="text" name="app_min_version_android" value="{{ old('app_min_version_android', $values['app.min_version.android']) }}" maxlength="29"></label>
  <label>{{ __('owner.app_versions.min_ios') }}
    <input type="text" name="app_min_version_ios" value="{{ old('app_min_version_ios', $values['app.min_version.ios']) }}" maxlength="29"></label>
  <label>{{ __('owner.app_versions.store_android') }}
    <input type="url" name="app_store_url_android" value="{{ old('app_store_url_android', $values['app.store_url.android']) }}" maxlength="500"></label>
  <label>{{ __('owner.app_versions.store_ios') }}
    <input type="url" name="app_store_url_ios" value="{{ old('app_store_url_ios', $values['app.store_url.ios']) }}" maxlength="500"></label>
  <div class="actions"><button type="submit">{{ __('owner.save') }}</button></div>
</form>
@endsection
