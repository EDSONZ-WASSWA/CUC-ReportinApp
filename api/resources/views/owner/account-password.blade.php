@use('App\Support\Owner\Format')
@extends('owner.layout')

@section('content')
<h1>{{ $title }}</h1>
<div class="card">
  <p>{{ __('owner.accounts.password_for', ['name' => $account->name, 'id' => $account->id]) }}</p>
  <p class="kpi mono">{{ $password }}</p>
  <p class="warning">{{ __('owner.accounts.password_once', ['expires' => Format::time($account->password_temporary_until)]) }}</p>
  <p><a href="/accounts/{{ $account->id }}">{{ __('owner.accounts.back') }}</a></p>
</div>
@endsection
