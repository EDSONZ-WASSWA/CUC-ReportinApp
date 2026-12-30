@extends('owner.layout')

@section('content')
<h1>{{ __('owner.incidents.new') }}</h1>
<p class="warning">{{ __('owner.incidents.law') }}</p>
<form method="post" action="/incidents" class="stack">
  @csrf
  <label>{{ __('owner.incidents.found_at') }}<span class="hint">{{ __('owner.incidents.found_hint', ['timezone' => $timezone]) }}</span><input type="datetime-local" name="found_at" value="{{ old('found_at') }}" required></label>
  <fieldset class="checks"><legend>{{ __('owner.incidents.categories') }}</legend>
    <span class="hint">{{ __('owner.incidents.categories_hint') }}</span>
    @foreach ($categories as $c)
      <label><input type="checkbox" name="categories[]" value="{{ $c }}" @checked(in_array($c, (array) old('categories', []), true))> {{ __('owner.incidents.category.'.$c) }}</label>
    @endforeach
  </fieldset>
  <label>{{ __('owner.incidents.summary') }}<span class="hint">{{ __('owner.incidents.summary_hint') }}</span>
    <textarea name="summary" required minlength="3" maxlength="500">{{ old('summary') }}</textarea></label>
  <label>{{ __('owner.incidents.handled_by') }}<select name="handled_by"><option value="">—</option>
    @foreach ($owners as $o)<option value="{{ $o->id }}" @selected((string) old('handled_by') === (string) $o->id)>{{ $o->name }}</option>@endforeach</select></label>
  <p class="small muted">{{ __('owner.incidents.steps_follow') }}</p>
  <ol class="small">@foreach ($steps as $s)<li>{{ $s }}</li>@endforeach</ol>
  <div class="actions"><button type="submit">{{ __('owner.incidents.record') }}</button><a href="/incidents">{{ __('owner.cancel') }}</a></div>
</form>
@endsection
