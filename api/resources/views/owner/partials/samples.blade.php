@use('App\Support\Owner\Format')
<div class="table-wrap"><table>
  <thead><tr><th>{{ __('owner.time') }}</th><th>{{ __('owner.route') }}</th><th class="num">{{ __('owner.status') }}</th><th>{{ __('owner.error_code') }}</th>
    <th class="num">ms</th><th>{{ __('owner.user_id') }}</th><th>{{ __('owner.client') }}</th><th>{{ __('owner.app_version') }}</th><th>{{ __('owner.screen') }}</th><th>{{ __('owner.request_id') }}</th></tr></thead>
  <tbody>
  @forelse ($rows as $r)
    <tr><td>{{ Format::time($r->at) }}</td><td class="mono">{{ $r->method }} {{ $r->route }}</td>
      <td class="num">@if ($r->status >= 500)<span class="pill bad">{{ $r->status }}</span>@elseif ($r->status >= 400)<span class="pill warn">{{ $r->status }}</span>@else{{ $r->status }}@endif</td>
      <td class="mono">{{ $r->error_code }}</td><td class="num">{{ $r->duration_ms }}</td>
      <td>@if ($r->user_id)<a href="/users/{{ $r->user_id }}">{{ $r->user_id }}</a>@endif</td>
      <td>{{ $r->client }}</td><td class="mono">{{ $r->app_version }}{{ $r->app_build ? '+'.$r->app_build : '' }}</td><td class="mono">{{ $r->screen }}</td><td class="mono">{{ $r->request_id }}</td></tr>
  @empty
    <tr><td colspan="10" class="muted">{{ __('owner.none') }}</td></tr>
  @endforelse
  </tbody>
</table></div>
