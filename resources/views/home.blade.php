<!DOCTYPE html>
<html lang="it">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Astario — L'asta è imprevedibile. Tu arrivaci preparato.</title>
    <meta name="description" content="Listone, valutazioni, budget e tabellone live nella stessa schermata, calibrati sulle regole della tua lega. Accesso su invito." />
    <meta property="og:title" content="Astario — L'asta è imprevedibile. Tu arrivaci preparato." />
    <meta property="og:description" content="Listone, valutazioni, budget e tabellone live, con le regole della tua lega. Accesso su invito." />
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
          <h1>L'asta è imprevedibile.<br />Tu arrivaci preparato.</h1>
          <p class="lede">
            Astario mette nella stessa schermata tutto quello che ti serve per
            affrontare l'asta: listone, valutazioni, budget e tabellone live.
            Tutto calibrato sulle regole della tua lega.
            Accesso su invito.
          </p>
          <div class="home-actions">
            @auth
              <a class="home-cta" href="{{ route('app') }}">Apri la tua lega</a>
            @else
              <a class="home-cta" href="{{ route('login') }}">Accedi</a>
            @endauth
            <a class="home-ghost" href="#prodotto">Scopri Astario</a>
          </div>
        </div>
        <figure class="home-hero-visual">
          <img src="{{ asset('img/og.png') }}" alt="Astario, asta del fantacalcio Classic" />
        </figure>
      </section>

      <section id="prodotto" class="home-section">
        <h2>Tutto quello che ti serve, prima e durante l'asta.</h2>
        <p class="home-intro">
          Prepari la strategia. Tieni sotto controllo i crediti. Sai fin dove
          puoi spingerti per un giocatore. E quando l'asta finisce, puoi mettere
          alla prova la rosa che hai costruito.
        </p>
        <ul class="home-features">
          <li>
            <strong>Listone</strong>
            Non solo nomi e quotazioni. Hai sott'occhio titolari, ballottaggi, rigoristi e valutazioni per capire subito chi vale davvero un rilancio.
          </li>
          <li>
            <strong>Asta live</strong>
            Chiama, assegna, annulla. Il tabellone si aggiorna in tempo reale per tutti i partecipanti della lega.
          </li>
          <li>
            <strong>Quanto offrire</strong>
            Quando parte la chiamata, Astario ti aiuta a capire fin dove puoi arrivare tenendo conto dei crediti rimasti e dei posti ancora da coprire.
          </li>
          <li>
            <strong>Le regole della tua lega</strong>
            Crediti, calendario, moduli, panchina, modificatore: imposti tutto una volta e Astario ragiona sulle regole con cui giocate davvero.
          </li>
          <li>
            <strong>Simula un'asta</strong>
            Non aspettare la serata decisiva per capire se la strategia funziona. Fai qualche asta di prova e scopri come cambia la rosa scelta dopo scelta.
          </li>
          <li>
            <strong>Metti alla prova la rosa</strong>
            L'asta è finita, ma le domande no. Simula la stagione con calendario e regole reali per capire quanto può reggere la squadra che hai costruito.
          </li>
        </ul>
      </section>

      <section id="metodo" class="home-section">
        <h2>Dall'invito alla prima chiamata.</h2>
        <ol class="home-steps">
          <li>
            <span>01</span>
            <div>
              <h3>Entra nella tua lega</h3>
              <p>Ricevi le credenziali e accedi direttamente al tuo spazio. Ogni lega ha dati, partecipanti e impostazioni proprie.</p>
            </div>
          </li>
          <li>
            <span>02</span>
            <div>
              <h3>Imposta le regole</h3>
              <p>Carica partecipanti, crediti, calendario e file della stagione. Astario parte dalle regole con cui giocate voi.</p>
            </div>
          </li>
          <li>
            <span>03</span>
            <div>
              <h3>Prepara le proiezioni</h3>
              <p>Genera valutazioni e dati sul listone prima dell'asta, così quando iniziano le chiamate hai già una strategia da cui partire.</p>
            </div>
          </li>
          <li>
            <span>04</span>
            <div>
              <h3>Fai l'asta</h3>
              <p>Apri il tabellone e comincia a chiamare. E se vuoi arrivare più preparato, prima puoi simulare un'asta o mettere alla prova diverse composizioni della rosa.</p>
            </div>
          </li>
        </ol>
      </section>

      <section id="leghe" class="home-section home-leghe">
        <h2>La tua lega resta la tua lega.</h2>
        <p>
          Ogni campionato ha partecipanti, regole e dinamiche diverse. Per questo su Astario ogni lega ha il suo spazio.
        </p>
        <p>
          Chi gioca nella stessa lega condivide listone e asta in tempo reale. Chi gioca altrove vede soltanto la propria.
        </p>
        <p>
          Niente dati mischiati. Niente cinque strumenti aperti contemporaneamente.
        </p>
      </section>

      <section class="home-banner">
        <div>
          <h2>Hai già ricevuto l'invito?</h2>
          <p>Astario è uno spazio riservato alla tua lega. Accedi e ritrova tutto pronto per la prossima asta.</p>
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
      <p>
        L'asta del Fantacalcio Classic, costruita intorno alla tua lega.<br />
        Accesso su invito.
      </p>
    </footer>
  </body>
</html>
