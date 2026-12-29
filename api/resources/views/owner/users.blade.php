@use('App\Support\Owner\Format')
@extends('owner.layout')

@section('content')
<h1>{{ __('owner.nav.users') }}</h1>
<form method="get" action="/users" class="filters">
  <label>{{ __('owner.users.find') }}<input type="search" name="q" value="{{ $q }}" required maxlength="191"></label>
  <button type="submit">{{ __('owner.users.search') }}</button>
</form>
<p class="small muted">{{ __('owner.users.hint') }}</p>
@if ($q !== null)
<div class="table-wrap"><table>
  <thead><tr><th>#</th><th>{{ __('owner.users.name') }}</th><th>{{ __('owner.users.email') }}</th><th>{{ __('owner.status') }}</th></tr></thead>
  <tbody>
  @forelse ($found as $u)
    <tr><td><a href="/users/{{ $u->id }}">{{ $u->id }}</a></td><td><a href="/users/{{ $u->id }}">{{ $u->name }}</a></td><td>{{ $u->email }}</td><td>{{ $u->deleted_at ? __('owner.users.deleted') : Format::status($u->status) }}</td></tr>
  @empty
    <tr><td colspan="4" class="muted">{{ __('owner.users.not_found') }}</td></tr>
  @endforelse
  </tbody>
</table></div>
@endif
@endsection
