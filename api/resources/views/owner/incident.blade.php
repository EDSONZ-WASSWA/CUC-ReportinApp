@use('App\Support\Owner\Format')
@extends('owner.layout')

@section('content')
<h1>{{ __('owner.incidents.title', ['id' => $incident->id]) }}</h1>
<p class="warning">{{ __('owner.incidents.law') }} {{ __('owner.incidents.hours_since', ['hours' => Format::hoursSince($incident->found_at)]) }}</p>
<div class="card"><dl class="facts">
  <dt>{{ __('owner.incidents.found_at') }}</dt><dd>{{ Format::time($incident->found_at) }}</dd>
  <dt>{{ __('owner.incidents.categories') }}</dt><dd>{{ implode(', ', array_map(fn ($c) => __('owner.incidents.category.'.$c), (array) $incident->categories)) }}</dd>
  <dt>{{ __('owner.incidents.summary') }}</dt><dd>{{ $incident->summary }}</dd>
  <dt>{{ __('owner.incidents.handled_by') }}</dt><dd>{{ $incident->handler?->name ?? '—' }}</dd>
  <dt>{{ __('owner.incidents.recorded_by') }}</dt><dd>{{ $incident->creator?->name ?? '—' }}</dd>
  <dt>{{ __('owner.status') }}</dt><dd>{{ $incident->status === 'open' ? __('owner.incidents.open') : __('owner.incidents.closed_on', ['at' => Format::time($incident->closed_at), 'name' => $incident->closer?->name ?? '—']) }}</dd>
</dl></div>
<h2>{{ __('owner.incidents.steps') }}</h2>
@foreach ($incident->steps->sortBy('position') as $step)
  <div class="card">
    <h3>{{ $step->position }}. {{ $step->label }} @if ($step->done_on)<span class="pill good">{{ __('owner.incidents.done_on', ['date' => $step->done_on->toDateString()]) }}</span>@endif</h3>
    @if ($step->note)<p>{{ $step->note }}</p>@endif
    @if ($step->doer)<p class="small muted">{{ $step->doer->name }}</p>@endif
    @if ($incident->status === 'open')
      <form method="post" action="/incidents/{{ $incident->id }}/steps/{{ $step->position }}" class="filters">
        @csrf
        <label>{{ __('owner.incidents.done_date') }}<input type="date" name="done_on" value="{{ $step->done_on?->toDateString() }}" required></label>
        <label>{{ __('owner.incidents.note') }}<input type="text" name="note" value="{{ $step->note }}" maxlength="1000"></label>
        <button type="submit" class="secondary">{{ __('owner.save') }}</button>
      </form>
    @endif
  </div>
@endforeach
@if ($incident->status === 'open')
  <form method="post" action="/incidents/{{ $incident->id }}/close">@csrf<button type="submit" class="secondary">{{ __('owner.incidents.close') }}</button></form>
@endif
@endsection
