<!DOCTYPE html>
<html lang="it">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Accedi · Astario</title>
    <link rel="icon" href="{{ asset('favicon.svg') }}?v=2" type="image/svg+xml" />
    <link rel="apple-touch-icon" href="{{ asset('img/logo.png') }}?v=2" />
    <link rel="stylesheet" href="{{ asset('css/shell.css') }}" />
  </head>
  <body>
    <main class="login-shell">
      <form class="login-card" method="post" action="{{ route('login') }}">
        @csrf
        <x-brand href="{{ route('home') }}" />
        <span class="eyebrow">FANTACALCIO CLASSIC</span>
        <h1>Accedi</h1>
        <p>Accesso su invito. Entri nella tua lega: listone, regole e asta. Le altre non le vedi.</p>
        @if ($errors->any())
          <p class="login-error" role="alert">{{ $errors->first() }}</p>
        @endif
        <label for="email">Email</label>
        <input id="email" type="email" name="email" value="{{ old('email') }}" required autofocus autocomplete="username" />
        <label for="password">Password</label>
        <input id="password" type="password" name="password" required autocomplete="current-password" />
        <label class="remember">
          <input type="checkbox" name="remember" value="1" />
          Resta collegato su questo dispositivo
        </label>
        <button type="submit">Entra</button>
      </form>
    </main>
  </body>
</html>
