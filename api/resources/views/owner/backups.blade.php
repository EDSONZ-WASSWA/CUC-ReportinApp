@use('App\Support\Owner\Format')
@extends('owner.layout')

@section('content')
<h1>{{ __('owner.nav.backups') }}</h1>
<p class="muted">{{ __('owner.backups.intro') }}</p>
<div class="table-wrap"><table>
  <thead><tr><th>#</th><th>{{ __('owner.backups.started') }}</th><th>{{ __('owner.status') }}</th><th class="num">{{ __('owner.backups.size') }}</th><th>{{ __('owner.backups.encrypted') }}</th><th>{{ __('owner.error_code') }}</th><th>{{ __('owner.backups.checksum') }}</th><th>{{ __('owner.backups.last_test') }}</th></tr></thead>
  <tbody>
  @forelse ($rows as $b)
    @php $test = $b->restoreTests->first(); @endphp
    <tr><td><a href="/backups/{{ $b->id }}">{{ $b->id }}</a></td><td>{{ Format::time($b->started_at ?? $b->created_at) }}</td>
      <td>@if ($b->status === 'succeeded')<span class="pill good">{{ $b->status }}</span>@elseif ($b->status === 'failed')<span class="pill bad">{{ $b->status }}</span>@else{{ $b->status }}@endif</td>
      <td class="num">{{ Format::bytes((int) $b->size) }}</td><td>{{ $b->encrypted ? __('owner.yes') : __('owner.no') }}</td><td class="mono">{{ $b->error_code }}</td>
      <td class="mono small">{{ $b->sha256 ? substr($b->sha256, 0, 16).'…' : '' }}</td>
      <td>{{ $test ? $test->tested_on?->toDateString().' · '.$test->result : '—' }}</td></tr>
  @empty
    <tr><td colspan="8" class="muted">{{ __('owner.none') }}</td></tr>
  @endforelse
  </tbody>
</table></div>
@endsection
