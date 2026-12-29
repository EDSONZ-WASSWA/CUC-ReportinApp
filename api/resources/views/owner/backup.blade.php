@use('App\Support\Owner\Format')
@extends('owner.layout')

@section('content')
<h1>{{ __('owner.backups.title', ['id' => $backup->id]) }}</h1>
<div class="card"><dl class="facts">
  <dt>{{ __('owner.status') }}</dt><dd>{{ $backup->status }}</dd>
  <dt>{{ __('owner.backups.file') }}</dt><dd class="mono">{{ $backup->file_name }}</dd>
  <dt>{{ __('owner.backups.started') }}</dt><dd>{{ Format::time($backup->started_at) }}</dd>
  <dt>{{ __('owner.backups.finished') }}</dt><dd>{{ Format::time($backup->finished_at) }}</dd>
  <dt>{{ __('owner.backups.size') }}</dt><dd>{{ Format::bytes((int) $backup->size) }}</dd>
  <dt>{{ __('owner.backups.checksum') }}</dt><dd class="mono small">{{ $backup->sha256 }}</dd>
  <dt>{{ __('owner.backups.encrypted') }}</dt><dd>{{ $backup->encrypted ? __('owner.yes') : __('owner.no') }}</dd>
  <dt>{{ __('owner.error_code') }}</dt><dd class="mono">{{ $backup->error_code ?? '—' }}</dd>
</dl>
@if ($backup->status === 'succeeded' && $backup->encrypted)
  <div class="actions"><a class="button secondary" href="/backups/{{ $backup->id }}/download">{{ __('owner.backups.download') }}</a></div>
@endif
</div>

<h2>{{ __('owner.backups.tests') }}</h2>
<div class="table-wrap"><table>
  <thead><tr><th>{{ __('owner.backups.tested_on') }}</th><th>{{ __('owner.backups.result') }}</th><th>{{ __('owner.backups.tester') }}</th><th>{{ __('owner.backups.notes') }}</th></tr></thead>
  <tbody>
  @forelse ($backup->restoreTests as $t)
    <tr><td>{{ $t->tested_on?->toDateString() }}</td><td>{{ $t->result }}</td><td>{{ $t->tester?->name ?? '—' }}</td><td>{{ $t->notes }}</td></tr>
  @empty
    <tr><td colspan="4" class="muted">{{ __('owner.none') }}</td></tr>
  @endforelse
  </tbody>
</table></div>

@if ($backup->status === 'succeeded')
<h2>{{ __('owner.backups.record') }}</h2>
<form method="post" action="/backups/{{ $backup->id }}/restore-tests" class="stack">
  @csrf
  <label>{{ __('owner.backups.tested_on') }}<input type="date" name="tested_on" value="{{ old('tested_on', $today) }}" max="{{ $today }}" required></label>
  <label>{{ __('owner.backups.result') }}<select name="result" required>
    <option value="passed">{{ __('owner.backups.passed') }}</option><option value="failed">{{ __('owner.backups.failed') }}</option></select></label>
  <label>{{ __('owner.backups.notes') }}<textarea name="notes" maxlength="2000">{{ old('notes') }}</textarea></label>
  <div class="actions"><button type="submit">{{ __('owner.backups.record') }}</button></div>
</form>
@endif
@endsection
