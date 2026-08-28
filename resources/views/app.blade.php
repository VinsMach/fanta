<!DOCTYPE html>
<html lang="it">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <meta name="csrf-token" content="{{ csrf_token() }}" />
    <title>{{ $currentWorkspace->name }} · Astario</title>
    <link rel="icon" href="{{ asset('favicon.svg') }}?v=2" type="image/svg+xml" />
    <link rel="apple-touch-icon" href="{{ asset('img/logo.png') }}?v=2" />
    <link rel="stylesheet" href="{{ asset('css/app.css') }}?{{ filemtime(public_path('css/app.css')) }}" />
    <link rel="stylesheet" href="{{ asset('css/shell.css') }}" />
  </head>
  <body>
    <header class="account-bar">
      <x-brand href="{{ route('home') }}" />
      <strong>{{ auth()->user()->name }}</strong>
      @if ($userWorkspaces->count() > 1)
        <form method="post" action="{{ route('sala.switch') }}" class="workspace-switch">
          @csrf
          <label class="visually-hidden" for="workspace_id">Lega</label>
          <select id="workspace_id" name="workspace_id" onchange="this.form.submit()">
            @foreach ($userWorkspaces as $workspace)
              <option value="{{ $workspace->id }}" @selected($workspace->id === $currentWorkspace->id)>{{ $workspace->name }}</option>
            @endforeach
          </select>
        </form>
      @else
        <span class="workspace">{{ $currentWorkspace->name }}</span>
      @endif
      <span id="team-activity" class="activity">Caricamento attività…</span>
      @if (auth()->user()->is_host)
        <a class="account-admin" href="{{ url('/admin') }}">Leghe</a>
      @endif
      <form method="post" action="{{ route('logout') }}">
        @csrf
        <button type="submit">Esci</button>
      </form>
    </header>
    <div id="root"></div>
    <script>
      window.APP_API_BASE = "";
      window.APP_CSRF = document.querySelector('meta[name="csrf-token"]').content;
      window.APP_WORKSPACE_ID = {{ (int) $currentWorkspace->id }};
      const originalFetch = window.fetch.bind(window);
      window.fetch = (input, init = {}) => {
        const headers = new Headers(init.headers || {});
        headers.set("X-CSRF-TOKEN", window.APP_CSRF);
        headers.set("X-Requested-With", "XMLHttpRequest");
        const next = { ...init, headers, credentials: init.credentials || "same-origin" };
        return originalFetch(input, next).then((response) => {
          if (response.status === 401) {
            window.location.href = "/login";
            return response;
          }
          const url = typeof input === "string" ? input : input.url;
          if (/\/api\/(generate|simulate|profiles\/|uploads\/|auction-state\/)/.test(url)) {
            refreshActivity();
          }
          return response;
        });
      };
      function formatActivity(item) {
        if (!item) return "Nessuna attività recente.";
        const when = item.created_at
          ? new Date(item.created_at).toLocaleString("it-IT", { dateStyle: "short", timeStyle: "short" })
          : "";
        const who = item.user || "sistema";
        return `${item.message} · ${who}${when ? " · " + when : ""}`;
      }
      function refreshActivity() {
        const target = document.getElementById("team-activity");
        if (!target) return;
        originalFetch("/api/activity", {
          headers: { "X-Requested-With": "XMLHttpRequest", "X-CSRF-TOKEN": window.APP_CSRF },
          credentials: "same-origin",
        })
          .then((response) => (response.ok ? response.json() : null))
          .then((payload) => {
            target.textContent = formatActivity(payload?.activities?.[0]);
          })
          .catch(() => {
            target.textContent = "";
          });
      }
      refreshActivity();
    </script>
    <script type="module" src="{{ asset('js/app.js') }}?{{ filemtime(public_path('js/app.js')) }}"></script>
  </body>
</html>
