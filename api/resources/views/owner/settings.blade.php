@extends('owner.layout')

@section('content')
<h1>{{ __('owner.nav.settings') }}</h1>
<p class="muted">{{ __('owner.settings.intro') }}</p>
<form method="post" action="/settings" class="stack">
  @csrf
  @foreach ($groups as $group => $items)
    <fieldset><legend>{{ __("owner.settings.groups.{$group}") }}</legend>
      <div class="stack">
      @foreach ($items as $item)
        @php
          $shown = is_array($item['value']) ? implode("\n", $item['value']) : (string) $item['value'];
          $default = is_array($item['default']) ? implode(' / ', $item['default']) : (string) $item['default'];
        @endphp
        <label>{{ __('owner.settings.keys.'.$item['key']) }}
          <span class="hint mono">{{ $item['key'] }} · {{ __('owner.settings.default', ['value' => $default === '' ? '—' : $default]) }}</span>
          @if (in_array($item['type'], ['ip_list', 'lines'], true))
            <textarea name="{{ $item['field'] }}">{{ old($item['field'], $shown) }}</textarea>
            @if ($item['type'] === 'ip_list')<span class="hint">{{ __('owner.settings.ip_hint', ['ip' => $address]) }}</span>@endif
          @elseif ($item['type'] === 'integer')
            <input type="number" name="{{ $item['field'] }}" value="{{ old($item['field'], $shown) }}" required>
          @else
            <input type="{{ $item['type'] === 'url' ? 'url' : 'text' }}" name="{{ $item['field'] }}" value="{{ old($item['field'], $shown) }}" maxlength="500">
          @endif
        </label>
      @endforeach
      </div>
    </fieldset>
  @endforeach
  <div class="actions"><button type="submit">{{ __('owner.save') }}</button></div>
</form>
@endsection
