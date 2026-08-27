<!DOCTYPE html>
<html lang="it">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Astario — L'asta del fantacalcio, sulla tua lega</title>
    <meta name="description" content="Astario sta con te all'asta Classic di Serie A: listone, prezzo e tabellone, con le regole della tua lega. Accesso su invito." />
    <meta property="og:title" content="Astario — Prepara l'asta. Esci con la rosa." />
    <meta property="og:description" content="Listone, consiglio sul prezzo e tabellone live, con le regole della tua lega." />
    <meta property="og:image" content="{{ asset('img/og.png') }}" />
    <meta property="og:type" content="website" />
    <link rel="icon" href="{{ asset('favicon.svg') }}?v=2" type="image/svg+xml" />
    <link rel="apple-touch-icon" href="{{ asset('img/logo.png') }}?v=2" />
    <link rel="stylesheet" href="{{ asset('css/shell.css') }}" />
    <link rel="stylesheet" href="{{ asset('css/home.css') }}" />
  </head>
  <body class="home-body">
    <header class="home-nav">
      <x-brand href="{{ route('home') }}" />
      <nav>
        <a href="#prodotto">Cos'è</a>
        <a href="#metodo">Come si usa</a>
        <a href="#leghe">Leghe</a>
        @auth
          <a class="home-cta" href="{{ route('app') }}">Apri la tua lega</a>
        @else
          <a class="home-cta" href="{{ route('login') }}">Accedi</a>
        @endauth
      </nav>
    </header>

    <main>
      <section class="home-hero">
        <div>
          <h1>Prepara l'asta.<br />Esci con la rosa.</h1>
          <p class="lede">
            Avete chiuso i dieci e trovato una data. Manca un posto dove
            chiamare senza cinque fogli aperti. Astario è quello: listone,
            prezzo e tabellone, con le regole della tua lega.
            Accesso su invito.
          </p>
          <div class="home-actions">
            @auth
              <a class="home-cta" href="{{ route('app') }}">Apri la tua lega</a>
            @else
              <a class="home-cta" href="{{ route('login') }}">Accedi</a>
            @endauth
            <a class="home-ghost" href="#prodotto">Scopri di più</a>
          </div>
        </div>
        <figure class="home-hero-visual">
          <img src="{{ asset('img/og.png') }}" alt="Astario, asta del fantacalcio Classic" />
        </figure>
      </section>

      <section id="prodotto" class="home-section">
        <h2>Cosa fa, in pratica</h2>
        <p class="home-intro">
          Prima dell'asta prepari il listone. Durante, vedi quanto puoi
          spendere. Dopo, capisci se la rosa regge. Tutto nella stessa
          schermata, sulla tua lega.
        </p>
        <ul class="home-features">
          <li>
            <strong>Listone</strong>
            Titolari, ballottaggi, rigoristi e quanto vale ciascuno, nello stesso elenco.
          </li>
          <li>
            <strong>Asta live</strong>
            Chiami, assegni, annulli. Il tabellone si aggiorna sui telefoni di chi sta in lega.
          </li>
          <li>
            <strong>Prezzo</strong>
            Il massimo da offrire arriva mentre sei in chiamata, con crediti e buchi in rosa sotto gli occhi.
          </li>
          <li>
            <strong>Regole</strong>
            Calendario, crediti, moduli, panchina, modificatore. Li carichi una volta.
          </li>
          <li>
            <strong>Prova</strong>
            Prima del giorno vero puoi rifare aste a caso, per scaldare la mano.
          </li>
          <li>
            <strong>Stagione</strong>
            Fai girare la rosa su tanti campionati, con calendario e regole vere.
          </li>
        </ul>
      </section>

      <section id="metodo" class="home-section">
        <h2>Come si usa</h2>
        <ol class="home-steps">
          <li>
            <span>1</span>
            <div>
              <h3>Ti invitano</h3>
              <p>Arrivano email e password. Entri nella tua lega, non in quella degli altri.</p>
            </div>
          </li>
          <li>
            <span>2</span>
            <div>
              <h3>Metti le regole</h3>
              <p>In Impostazioni carichi calendario, partecipanti, crediti e file della stagione.</p>
            </div>
          </li>
          <li>
            <span>3</span>
            <div>
              <h3>Genera i dati</h3>
              <p>Astario costruisce le proiezioni sul listone. Senza questo passo non si apre l'asta.</p>
            </div>
          </li>
          <li>
            <span>4</span>
            <div>
              <h3>Si chiama</h3>
              <p>Tabellone in diretta, una prova se vuoi scaldarti, la stagione simulata se vuoi stressare la rosa.</p>
            </div>
          </li>
        </ol>
      </section>

      <section id="leghe" class="home-section home-leghe">
        <h2>Ogni campionato ha la sua lega</h2>
        <p>
          Gli amici giocano in gironi diversi. Non servono cinque siti:
          ognuno entra nella propria lega. Listone e asta si vedono in due,
          se siete sulla stessa. L'altra rosa non la tocca nessuno.
        </p>
      </section>

      <section class="home-banner">
        <div>
          <h2>Ti hanno già invitato?</h2>
          <p>Astario non è un elenco pubblico. Se sei dentro, trovi solo la tua lega.</p>
        </div>
        @guest
          <a class="home-cta" href="{{ route('login') }}">Accedi</a>
        @else
          <a class="home-cta" href="{{ route('app') }}">Apri la tua lega</a>
        @endguest
      </section>
    </main>

    <footer class="home-foot">
      <x-brand href="{{ route('home') }}" />
      <p>Fantacalcio Classic di Serie A. Accesso su invito.</p>
    </footer>
  </body>
</html>
