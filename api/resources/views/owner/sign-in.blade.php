@extends('owner.layout', ['title' => __('owner.sign_in.title'), 'signedIn' => false])

@section('content')
<div class="card">
  <h1>{{ __('owner.sign_in.title') }}</h1>
  @if ($step === 'password')
    <p class="muted">{{ __('owner.sign_in.intro') }}</p>
    <form method="post" action="/sign-in" class="stack" autocomplete="on">
      @csrf
      <label>{{ __('owner.sign_in.identifier') }}
        <input type="text" name="identifier" value="{{ old('identifier') }}" required maxlength="191" autocomplete="username" autofocus>
      </label>
      <label>{{ __('owner.sign_in.password') }}
        <input type="password" name="password" required maxlength="200" autocomplete="current-password">
      </label>
      <div class="actions"><button type="submit">{{ __('owner.sign_in.continue') }}</button></div>
    </form>
  @else
    <p class="muted">{{ __('owner.sign_in.code_intro') }}</p>
    <form method="post" action="/sign-in/code" class="stack" autocomplete="off">
      @csrf
      <label>{{ __('owner.sign_in.code') }}
        <span class="hint">{{ __('owner.sign_in.code_hint') }}</span>
        <input type="text" name="code" required maxlength="64" inputmode="text" autocomplete="one-time-code" autofocus>
      </label>
      <div class="actions">
        <button type="submit">{{ __('owner.sign_in.submit') }}</button>
        <a href="/sign-in">{{ __('owner.sign_in.start_again') }}</a>
      </div>
    </form>
  @endif
</div>
@endsection
