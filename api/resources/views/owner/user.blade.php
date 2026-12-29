@use('App\Support\Owner\Format')
@use('App\Support\Owner\PortalPlaces')
@extends('owner.layout')

@section('content')
<h1>{{ $account->name }} <span class="muted">#{{ $account->id }}</span></h1>
<div class="card"><dl class="facts">
  <dt>{{ __('owner.status') }}</dt><dd>{{ $account->deleted_at ? __('owner.users.deleted') : Format::status($account->status) }}@if ($account->status === 'suspended') ({{ __('owner.users.until', ['date' => $account->suspended_until?->toDateString()]) }})@endif</dd>
  <dt>{{ __('owner.users.email') }}</dt><dd>{{ $account->email ?? '—' }}</dd>
  <dt>{{ __('owner.users.phone') }}</dt><dd>{{ $account->phone ?? '—' }}</dd>
  <dt>{{ __('owner.users.conference') }}</dt><dd>{{ $account->conference?->name ?? __('owner.users.global') }}</dd>
  <dt>{{ __('owner.users.roles') }}</dt><dd>{{ Format::roles($roles, $account->conference_id) }}</dd>
  <dt>{{ __('owner.users.second_step') }}</dt><dd>{{ $secondStep ? __('owner.on') : __('owner.off') }}</dd>
  <dt>{{ __('owner.users.last_sign_in') }}</dt><dd>{{ Format::time($account->last_login_at) }}</dd>
</dl></div>

<h2>{{ __('owner.users.postings') }}</h2>
<div class="table-wrap"><table>
  <thead><tr><th>{{ __('owner.users.place') }}</th><th>{{ __('owner.users.position') }}</th><th>{{ __('owner.status') }}</th><th>{{ __('owner.from') }}</th><th>{{ __('owner.to') }}</th></tr></thead>
  <tbody>
  @forelse ($postings as $p)
    <tr><td>{{ PortalPlaces::placeOf($p) }} <span class="muted">({{ Format::postType($p->post_type, $p->conference_id) }})</span></td><td>{{ Format::position($p->position, $p->conference_id) }}</td><td>{{ Format::postingStatus($p->status) }}</td><td>{{ $p->starts_on?->toDateString() }}</td><td>{{ $p->ends_on?->toDateString() ?? '—' }}</td></tr>
  @empty
    <tr><td colspan="5" class="muted">{{ __('owner.none') }}</td></tr>
  @endforelse
  </tbody>
</table></div>

<h2>{{ __('owner.users.devices') }}</h2>
<div class="table-wrap"><table>
  <thead><tr><th>{{ __('owner.users.device') }}</th><th>{{ __('owner.client') }}</th><th>{{ __('owner.app_version') }}</th><th>{{ __('owner.users.last_seen') }}</th></tr></thead>
  <tbody>
  @forelse ($tokens as $t)
    <tr><td>{{ $t->label ?? $t->name }}</td><td>{{ $t->client ?? 'web' }}</td><td class="mono">{{ $t->app_version }}{{ $t->app_build ? '+'.$t->app_build : '' }}</td><td>{{ Format::time($t->last_used_at ?? $t->created_at) }}</td></tr>
  @empty
    <tr><td colspan="4" class="muted">{{ __('owner.none') }}</td></tr>
  @endforelse
  </tbody>
</table></div>

<h2>{{ __('owner.users.sync') }}</h2>
<div class="table-wrap"><table>
  <thead><tr><th>{{ __('owner.client') }}</th><th>{{ __('owner.app_version') }}</th><th class="num">{{ __('owner.app_health.queued') }}</th><th>{{ __('owner.app_health.oldest') }}</th><th class="num">{{ __('owner.app_health.failed') }}</th><th>{{ __('owner.error_code') }}</th><th>{{ __('owner.app_health.last_success') }}</th><th>{{ __('owner.app_health.reported') }}</th></tr></thead>
  <tbody>
  @forelse ($sync as $d)
    <tr><td>{{ $d->client }}</td><td class="mono">{{ $d->app_version }}</td><td class="num">{{ $d->queued }}</td><td>{{ Format::time($d->oldest_queued_at) }}</td><td class="num">{{ $d->failed }}</td><td class="mono">{{ $d->last_error_code }}</td><td>{{ Format::time($d->last_success_at) }}</td><td>{{ Format::time($d->reported_at) }}</td></tr>
  @empty
    <tr><td colspan="8" class="muted">{{ __('owner.none') }}</td></tr>
  @endforelse
  </tbody>
</table></div>

<h2>{{ __('owner.users.failed_requests') }}</h2>
@include('owner.partials.samples', ['rows' => $failed])
@endsection
