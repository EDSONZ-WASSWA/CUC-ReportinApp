@extends('owner.layout')

@section('content')
<h1>{{ __("owner.accounts.action.{$action}") }}</h1>
<div class="card">
  <p>{{ __("owner.accounts.confirm.{$action}", ['name' => $account->name, 'id' => $account->id]) }}</p>
  <form method="post" action="/accounts/{{ $account->id }}/{{ $action }}" class="stack">
    @csrf
    @if ($action === 'reset-second-step')
      <label>{{ __('owner.accounts.reason') }}<textarea name="reason" required minlength="5" maxlength="500">{{ old('reason') }}</textarea></label>
    @elseif ($action === 'suspend')
      <label>{{ __('owner.accounts.until') }}<input type="date" name="until" value="{{ old('until') }}" required></label>
      <label>{{ __('owner.accounts.reason') }}<textarea name="reason" required minlength="3" maxlength="500">{{ old('reason') }}</textarea></label>
    @elseif ($action === 'post')
      <label>{{ __('owner.accounts.office') }}<select name="office" required>
        @foreach ($offices as $o)<option value="{{ $o }}" @selected(old('office') === $o)>{{ __('owner.accounts.roles.'.$o) }}</option>@endforeach</select></label>
      <label>{{ __('owner.accounts.starts_on') }}<input type="date" name="starts_on" value="{{ old('starts_on') }}"></label>
    @elseif ($action === 'email')
      <label>{{ __('owner.accounts.new_email') }}<input type="email" name="email" value="{{ old('email') }}" required maxlength="200"></label>
    @endif
    <div class="actions">
      <button type="submit" @class(['danger' => in_array($action, ['deactivate', 'close', 'suspend', 'reset-password', 'reset-second-step'], true)])>{{ __("owner.accounts.action.{$action}") }}</button>
      <a href="/accounts/{{ $account->id }}">{{ __('owner.cancel') }}</a>
    </div>
  </form>
</div>
@endsection
