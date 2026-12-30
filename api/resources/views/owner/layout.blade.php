{{-- The owner portal's frame (L266.2): no script, one stylesheet, light and dark by the system. --}}
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>{{ $title ?? __('owner.app') }} · {{ __('owner.app') }}</title>
<link rel="stylesheet" href="/owner.css">
</head>
<body>
<a class="skip" href="#main">{{ __('owner.skip') }}</a>
<header class="top">
  <span class="brand">{{ __('owner.app') }}</span>
  @if (auth('owner')->check() && ($signedIn ?? true))
    <span class="who">{{ auth('owner')->user()->name }}</span>
    <form method="post" action="/sign-out">@csrf<button type="submit">{{ __('owner.nav.sign_out') }}</button></form>
  @endif
</header>
@if (auth('owner')->check() && ($signedIn ?? true))
<div class="layout">
  <nav class="nav" aria-label="{{ __('owner.nav.label') }}">
    <ul>
      @foreach (\App\Support\Owner\PortalNav::ITEMS as $key => $href)
        <li><a href="{{ $href }}" @if (($page ?? null) === $key) aria-current="page" @endif>{{ __("owner.nav.{$key}") }}</a></li>
      @endforeach
    </ul>
  </nav>
  <main class="main" id="main">
    @include('owner.partials.messages')
    @yield('content')
  </main>
</div>
@else
<main class="main single" id="main">
  @include('owner.partials.messages')
  @yield('content')
</main>
@endif
<footer class="foot">{{ __('owner.reference') }}: <span class="mono">{{ \App\Support\Observability\RequestId::current() }}</span></footer>
</body>
</html>
