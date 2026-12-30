@use('App\Support\Owner\Format')
@extends('owner.layout')

@section('content')
<h1>{{ __('owner.nav.accounts') }}</h1>
<p class="muted">{{ __('owner.accounts.intro') }}</p>
<div class="actions"><a class="button" href="/accounts/new">{{ __('owner.accounts.new') }}</a></div>
<div class="table-wrap"><table>
  <thead><tr><th>#</th><th>{{ __('owner.users.name') }}</th><th>{{ __('owner.users.roles') }}</th><th>{{ __('owner.users.conference') }}</th><th>{{ __('owner.status') }}</th></tr></thead>
  <tbody>
  @forelse ($users as $u)
    <tr><td>{{ $u->id }}</td><td><a href="/accounts/{{ $u->id }}">{{ $u->name }}</a></td><td>{{ Format::roles($roles[$u->id] ?? [], $u->conference_id) }}</td><td>{{ $u->conference?->name ?? __('owner.users.global') }}</td>
      <td>@if ($u->status === 'approved')<span class="pill good">{{ Format::status($u->status) }}</span>@else<span class="pill warn">{{ Format::status($u->status) }}</span>@endif</td></tr>
  @empty
    <tr><td colspan="5" class="muted">{{ __('owner.none') }}</td></tr>
  @endforelse
  </tbody>
</table></div>
@endsection
