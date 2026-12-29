@extends('owner.layout', ['title' => (string) $status, 'signedIn' => false])

@section('content')
<div class="card">
  <h1>{{ $status }}</h1>
  <p>{{ $message }}</p>
  <p><a href="/">{{ __('owner.errors.home') }}</a></p>
</div>
@endsection
