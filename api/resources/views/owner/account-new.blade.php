@extends('owner.layout')

@section('content')
<h1>{{ __('owner.accounts.new') }}</h1>
<p class="muted">{{ __('owner.accounts.new_intro') }}</p>
<form method="post" action="/accounts" class="stack">
  @csrf
  <label>{{ __('owner.accounts.role') }}<select name="role" required>
    @foreach ($roles as $r)<option value="{{ $r }}" @selected(old('role') === $r)>{{ __('owner.accounts.roles.'.$r) }}</option>@endforeach</select></label>
  <label>{{ __('owner.users.conference') }}<select name="conference_id" required>
    @foreach ($conferences as $c)<option value="{{ $c->id }}" @selected((string) old('conference_id') === (string) $c->id)>{{ $c->name }}</option>@endforeach</select></label>
  <label>{{ __('owner.users.name') }}<input type="text" name="name" value="{{ old('name') }}" required minlength="2" maxlength="200"></label>
  <label>{{ __('owner.users.email') }}<input type="email" name="email" value="{{ old('email') }}" required maxlength="200"></label>
  <label>{{ __('owner.users.phone') }}<input type="tel" name="phone" value="{{ old('phone') }}" maxlength="32"></label>
  <div class="actions"><button type="submit">{{ __('owner.accounts.create') }}</button><a href="/accounts">{{ __('owner.cancel') }}</a></div>
</form>
@endsection
