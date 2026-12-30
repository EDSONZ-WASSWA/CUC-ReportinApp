@use('App\Support\Owner\Format')
@use('App\Support\Owner\PortalPlaces')
@extends('owner.layout')

@section('content')
<h1>{{ $account->name }} <span class="muted">#{{ $account->id }}</span></h1>
<div class="card"><dl class="facts">
  <dt>{{ __('owner.status') }}</dt><dd>{{ Format::status($account->status) }}@if ($account->status === 'suspended') ({{ __('owner.users.until', ['date' => $account->suspended_until?->toDateString()]) }})@endif</dd>
  <dt>{{ __('owner.users.email') }}</dt><dd>{{ $account->email ?? '—' }}</dd>
  <dt>{{ __('owner.users.conference') }}</dt><dd>{{ $account->conference?->name ?? __('owner.users.global') }}</dd>
  <dt>{{ __('owner.users.roles') }}</dt><dd>{{ Format::roles($roles, $account->conference_id) }}</dd>
  <dt>{{ __('owner.users.second_step') }}</dt><dd>{{ $secondStep ? __('owner.on') : __('owner.off') }}</dd>
  <dt>{{ __('owner.accounts.deletion') }}</dt><dd>{{ $deletion ? __('owner.accounts.deletion_pending', ['at' => Format::time($deletion->created_at)]) : '—' }}</dd>
</dl></div>

@if ($self)
  <p class="notice">{{ __('owner.accounts.self') }}</p>
@else
  <h2>{{ __('owner.accounts.actions') }}</h2>
  {{-- L283.16: only the actions that apply to the account's state. --}}
  @if ($actions === [])
    <p class="muted">{{ __('owner.accounts.no_actions') }}</p>
  @else
  <ul>
    @foreach ($actions as $action)
      <li><a href="/accounts/{{ $account->id }}/confirm/{{ $action }}">{{ __("owner.accounts.action.{$action}") }}</a></li>
    @endforeach
  </ul>
  @endif
@endif

<h2>{{ __('owner.users.postings') }}</h2>
<div class="table-wrap"><table>
  <thead><tr><th>{{ __('owner.users.place') }}</th><th>{{ __('owner.users.position') }}</th><th>{{ __('owner.status') }}</th><th>{{ __('owner.from') }}</th><th>{{ __('owner.to') }}</th><th></th></tr></thead>
  <tbody>
  @forelse ($postings as $p)
    <tr><td>{{ PortalPlaces::placeOf($p) }} <span class="muted">({{ Format::postType($p->post_type, $p->conference_id) }})</span></td><td>{{ Format::position($p->position, $p->conference_id) }}</td><td>{{ Format::postingStatus($p->status) }}</td><td>{{ $p->starts_on?->toDateString() }}</td><td>{{ $p->ends_on?->toDateString() ?? '—' }}</td>
      <td>@if (! $self && in_array($p->status, ['active', 'pending'], true))
        <form method="post" action="/accounts/{{ $account->id }}/postings/{{ $p->id }}/end" class="filters">@csrf
          <label>{{ __('owner.accounts.ends_on') }}<input type="date" name="ends_on"></label>
          <button type="submit" class="secondary">{{ __('owner.accounts.end_posting') }}</button></form>
      @endif</td></tr>
  @empty
    <tr><td colspan="6" class="muted">{{ __('owner.none') }}</td></tr>
  @endforelse
  </tbody>
</table></div>
@endsection
