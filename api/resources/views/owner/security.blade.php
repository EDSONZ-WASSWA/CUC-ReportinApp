@use('App\Support\Owner\Format')
@extends('owner.layout')

@section('content')
<h1>{{ __('owner.nav.security') }}</h1>
<p class="muted">{{ __('owner.security.intro') }}</p>
<nav class="tabs">
  <a href="/security" @if ($state === null) aria-current="true" @endif>{{ __('owner.audit.all') }}</a>
  <a href="/security?state=open" @if ($state === 'open') aria-current="true" @endif>{{ __('owner.security.open') }}</a>
  <a href="/security?state=reviewed" @if ($state === 'reviewed') aria-current="true" @endif>{{ __('owner.security.reviewed_tab') }}</a>
</nav>
<div class="table-wrap"><table>
  <thead><tr><th>{{ __('owner.security.found') }}</th><th>{{ __('owner.security.rule') }}</th><th>{{ __('owner.account') }}</th><th>{{ __('owner.security.address') }}</th><th>{{ __('owner.security.counts') }}</th><th>{{ __('owner.security.review') }}</th></tr></thead>
  <tbody>
  @forelse ($rows as $f)
    <tr><td>{{ Format::time($f->found_at) }}</td><td>{{ __('owner.security.rules.'.$f->rule) }}</td>
      <td>@if ($f->user)<a href="/users/{{ $f->user->id }}">{{ $f->user->name }}</a> <span class="muted">#{{ $f->user->id }}</span>@else — @endif</td>
      <td class="mono">{{ $f->ip_hint ?? '—' }}</td>
      <td class="small">@foreach ((array) $f->details as $k => $v){{ __('owner.security.detail.'.$k) }}: {{ $v }}@if (! $loop->last) · @endif @endforeach</td>
      <td>
        @if ($f->reviewed_at)
          <span class="pill good">{{ __('owner.security.reviewed_by', ['name' => $f->reviewer?->name ?? '—', 'at' => Format::time($f->reviewed_at)]) }}</span>
          <div class="small">{{ $f->review_note }}</div>
        @else
          <form method="post" action="/security/{{ $f->id }}/review" class="stack">
            @csrf
            <label class="small">{{ __('owner.security.note') }}<textarea name="note" required minlength="3" maxlength="1000"></textarea></label>
            <button type="submit" class="secondary">{{ __('owner.security.mark') }}</button>
          </form>
        @endif
      </td></tr>
  @empty
    <tr><td colspan="6" class="muted">{{ __('owner.none') }}</td></tr>
  @endforelse
  </tbody>
</table></div>
@endsection
