@use('App\Support\Owner\Format')
@use('Illuminate\Support\Str')
@extends('owner.layout')

@section('content')
<h1>{{ __('owner.nav.incidents') }}</h1>
<p class="warning">{{ __('owner.incidents.law') }}</p>
<div class="actions"><a class="button" href="/incidents/new">{{ __('owner.incidents.new') }}</a></div>
<div class="table-wrap"><table>
  <thead><tr><th>#</th><th>{{ __('owner.incidents.summary') }}</th><th>{{ __('owner.incidents.found_at') }}</th><th>{{ __('owner.incidents.hours') }}</th><th>{{ __('owner.incidents.categories') }}</th><th>{{ __('owner.incidents.handled_by') }}</th><th>{{ __('owner.incidents.steps_done') }}</th><th>{{ __('owner.status') }}</th></tr></thead>
  <tbody>
  @forelse ($rows as $i)
    <tr><td><a href="/incidents/{{ $i->id }}">{{ $i->id }}</a></td><td>{{ Str::limit($i->summary, 80) }}</td><td>{{ Format::time($i->found_at) }}</td><td class="num">{{ Format::hoursSince($i->found_at) }}</td>
      <td>{{ implode(', ', array_map(fn ($c) => __('owner.incidents.category.'.$c), (array) $i->categories)) }}</td>
      <td>{{ $i->handler?->name ?? '—' }}</td><td class="num">{{ $i->steps->whereNotNull('done_on')->count() }} / {{ $i->steps->count() }}</td>
      <td>@if ($i->status === 'open')<span class="pill warn">{{ __('owner.incidents.open') }}</span>@else<span class="pill good">{{ __('owner.incidents.closed_label') }}</span>@endif</td></tr>
  @empty
    <tr><td colspan="8" class="muted">{{ __('owner.none') }}</td></tr>
  @endforelse
  </tbody>
</table></div>
@endsection
