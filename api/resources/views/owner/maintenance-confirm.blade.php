@extends('owner.layout')

@section('content')
<h1>{{ $title }}</h1>
<div class="card">
  @if ($off)
    <p>{{ __('owner.maintenance.confirm_off_text') }}</p>
    <form method="post" action="/maintenance/off" class="actions">@csrf<button type="submit">{{ __('owner.maintenance.turn_off') }}</button><a href="/maintenance">{{ __('owner.cancel') }}</a></form>
  @else
    <p>{{ __('owner.maintenance.confirm_on_text') }}</p>
    <dl class="facts">
      <dt>{{ __('owner.maintenance.message_en') }}</dt><dd>{{ $values['message_en'] }}</dd>
      <dt>{{ __('owner.maintenance.message_lg') }}</dt><dd>{{ $values['message_lg'] ?? '—' }}</dd>
      <dt>{{ __('owner.maintenance.expected_end') }}</dt><dd>{{ $values['expected_end_at'] ?? '—' }}</dd>
    </dl>
    <form method="post" action="/maintenance" class="actions">
      @csrf
      <input type="hidden" name="message_en" value="{{ $values['message_en'] }}">
      <input type="hidden" name="message_lg" value="{{ $values['message_lg'] ?? '' }}">
      <input type="hidden" name="expected_end_at" value="{{ $values['expected_end_at'] ?? '' }}">
      <button type="submit" class="danger">{{ __('owner.maintenance.turn_on') }}</button>
      <a href="/maintenance">{{ __('owner.cancel') }}</a>
    </form>
  @endif
</div>
@endsection
