{{-- L283.14: an error before any session (the allow-list could not be read); plain, as the blocked page. --}}
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">
<title>{{ $status }}</title><link rel="stylesheet" href="/owner.css"></head>
<body><main class="main single"><div class="card"><h1>{{ $status }}</h1><p>{{ $message }}</p>
<p class="small muted">{{ __('owner.reference') }}: <span class="mono">{{ $requestId }}</span></p></div></main></body>
</html>
