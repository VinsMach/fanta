<!DOCTYPE html>
<html lang="it">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>In attesa · Astario</title>
    <link rel="icon" href="{{ asset('favicon.svg') }}?v=2" type="image/svg+xml" />
    <link rel="apple-touch-icon" href="{{ asset('img/logo.png') }}?v=2" />
    <link rel="stylesheet" href="{{ asset('css/shell.css') }}" />
  </head>
  <body>
    <header class="account-bar">
      <x-brand href="{{ route('home') }}" />
      <strong>{{ auth()->user()->name }}</strong>
      <form method="post" action="{{ route('logout') }}">
        @csrf
        <button type="submit">Esci</button>
      </form>
    </header>
    <main class="login-shell">
      <div class="login-card">
        <span class="eyebrow">LEGA</span>
        <h1>Non sei ancora in una lega</h1>
        <p>L'account c'è, manca l'invito. Chiedi a chi gestisce Astario di aggiungerti.</p>
      </div>
    </main>
  </body>
</html>
