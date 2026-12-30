@if (session('status'))
  <p class="notice" role="status">{{ session('status') }}</p>
@endif
@if (isset($errors) && $errors->any())
  <div class="error" role="alert">
    <ul>
      @foreach ($errors->all() as $message)
        <li>{{ $message }}</li>
      @endforeach
    </ul>
  </div>
@endif
