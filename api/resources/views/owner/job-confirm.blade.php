@extends('owner.layout')

@section('content')
<h1>{{ __('owner.jobs.confirm_title') }}</h1>
<div class="card">
  <p>{{ __('owner.jobs.confirm_'.$action, ['name' => $job['name'], 'id' => $job['uuid']]) }}</p>
  <p class="small muted">{{ $job['error'] }}</p>
  <form method="post" action="/jobs/{{ $job['uuid'] }}/{{ $action }}" class="actions">
    @csrf
    <button type="submit" @class(['danger' => $action === 'forget'])>{{ __('owner.jobs.'.$action) }}</button>
    <a href="/jobs">{{ __('owner.cancel') }}</a>
  </form>
</div>
@endsection
