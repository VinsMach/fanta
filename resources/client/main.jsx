import { render } from "preact";
import { useEffect, useRef, useState } from "preact/hooks";
import RandomAuctionView from "./random-auction.jsx";
import { LeagueSettings } from "./league-settings.jsx";
import { FormationUpdates } from "./updates.jsx";
import { normalizeRules } from "./league-rules.js";
import { activeNominationRole } from "./auction-nomination.js";
import {
  auctionStorageKey,
  emptyAuction,
  hydrateAuctionBoard,
  isValidBid,
  legacyAuctionStorageKeys,
  legalMaxBid,
  playerIdKey,
  playerIdentity,
  serializeAuction,
  slotsLeft,
} from "./auction-state.js";
import {
  apiUrl,
  auctionDatasetPath,
  loadAuctionState,
  loadDatasetUrl,
  rulesFor,
  applyAuctionEvent,
  saveAuctionState,
  seasonSimulationPath,
} from "./profile-client.js";
import { fallbackBuyTargets } from "./auction-targets.js";
import { createRoleValuation, projectedContribution, sourceFvm } from "./player-valuation.js";
import {
  auctionSimulationInput,
  emptyAuctionInput,
  simulationFreshness,
} from "./auction-simulation.js";
import {
  isPlayerInjured,
  loadPlayerInjuries,
  savePlayerInjuries,
  withPlayerInjury,
} from "./player-injuries.js";

const ROLE_LABELS = {
  P: "Portieri",
  D: "Difensori",
  C: "Centrocampisti",
  A: "Attaccanti",
};
const AVAILABILITY_LABELS = {
  TITOLARE: "Titolare",
  BALLOTTAGGIO: "Ballottaggio",
  RISERVA: "Riserva",
  NON_CLASSIFICATO: "Non classificato",
};
const formatTier = (tier) =>
  tier && tier !== "INFORTUNATO" ? tier.replaceAll("_", " ") : "NON CLASSIFICATO";
const formatKeeperHierarchy = (value) =>
  value
    ? value
        .split("/")
        .map((part) => part.charAt(0) + part.slice(1).toLowerCase())
        .join(" / ")
    : null;
const statusClass = (status) =>
  ({ TITOLARE: "good", BALLOTTAGGIO: "caution", RISERVA: "muted" })[status] ||
  "muted";

const RECOMMENDATION_LABELS = {
  STRONG_BUY: "Compra",
  BID: "Conviene",
  VALUE_ONLY: "Solo al prezzo giusto",
  PASS: "Lascia andare",
  INELIGIBLE: "Non acquistabile",
};

function App() {
  const [data, setData] = useState(null);
  const [season, setSeason] = useState(null);
  const [profile, setProfile] = useState(null);
  const [profileError, setProfileError] = useState("");
  const [isGenerating, setIsGenerating] = useState(false);
  const [generationStatus, setGenerationStatus] = useState("");
  const [isSimulating, setIsSimulating] = useState(false);
  const [simulationStatus, setSimulationStatus] = useState("");
  const [auctionInput, setAuctionInput] = useState(emptyAuctionInput);
  const [assignedPlayerIds, setAssignedPlayerIds] = useState(() => new Set());
  const apiBase = window.APP_API_BASE || "";
  const [view, setView] = useState("overview");
  const [selectedPlayer, setSelectedPlayer] = useState(null);
  const [selectedTeam, setSelectedTeam] = useState(null);
  const [viewHistory, setViewHistory] = useState([
    { view: "overview", player: null, team: null },
  ]);
  const [historyIndex, setHistoryIndex] = useState(0);
  useEffect(() => {
    fetch(apiUrl("/api/default-profile", apiBase))
      .then((response) => (response.ok ? response.json() : null))
      .then(setProfile)
      .catch(() => setProfile(null));
  }, [apiBase]);
  useEffect(() => {
    if (!profile) return;
    const datasetPath = auctionDatasetPath(profile);
    loadDatasetUrl(apiUrl(`/api/datasets/${datasetPath}`, apiBase), { profile })
      .then((nextData) => {
        setData(nextData);
        setSelectedTeam((team) => team || nextData.teams[0]?.squadra || null);
      })
      .catch(() => setData(null));
    fetch(apiUrl(`/api/datasets/${seasonSimulationPath(profile)}`, apiBase))
      .then((response) => (response.ok ? response.json() : null))
      .then(setSeason)
      .catch(() => setSeason(null));
  }, [apiBase, profile]);
  useEffect(() => {
    if (!profile || !data) {
      setAuctionInput(emptyAuctionInput);
      setAssignedPlayerIds(new Set());
      return undefined;
    }
    const controller = new AbortController();
    loadAuctionState(profile.profile_id, { apiBase, signal: controller.signal })
      .then((payload) => {
        const rules = rulesFor(profile, data);
        const board = hydrateAuctionBoard(payload.state, data.players, rules);
        setAssignedPlayerIds(
          new Set(Object.keys(board.state.assigned || {}).map(String)),
        );
        setAuctionInput(
          auctionSimulationInput(
            {
              storageReadOk: true,
              auctionStatus: board.status,
              teams: board.state.teams,
            },
            data.calendario_lega,
            rules,
          ),
        );
      })
      .catch(() => {
        setAssignedPlayerIds(new Set());
        setAuctionInput({
          ...emptyAuctionInput,
          reason: "Impossibile leggere l'asta salvata.",
        });
      });
    return () => controller.abort();
  }, [apiBase, profile, data, view]);
  useEffect(() => {
    const initialRoute = { view: "overview", player: null, team: null };
    window.history.replaceState(
      { fantaRoute: initialRoute, fantaIndex: 0 },
      "",
    );
    const restoreRoute = (event) => {
      const route = event.state?.fantaRoute;
      if (!route) return;
      setHistoryIndex(event.state.fantaIndex ?? 0);
      applyRoute(route);
    };
    window.addEventListener("popstate", restoreRoute);
    return () => window.removeEventListener("popstate", restoreRoute);
  }, []);
  const applyRoute = (route) => {
    setView(route.view);
    setSelectedPlayer(route.player);
    setSelectedTeam(route.team);
  };
  const navigate = (
    nextView,
    { player = selectedPlayer, team = selectedTeam } = {},
  ) => {
    const route = { view: nextView, player, team };
    setViewHistory((routes) => [...routes.slice(0, historyIndex + 1), route]);
    setHistoryIndex((index) => index + 1);
    window.history.pushState(
      { fantaRoute: route, fantaIndex: historyIndex + 1 },
      "",
    );
    applyRoute(route);
  };
  const moveThroughHistory = (direction) => {
    const nextIndex = historyIndex + direction;
    if (!viewHistory[nextIndex]) return;
    window.history.go(direction);
  };
  const openPlayer = (player) => navigate("players", { player });
  const activeRules = rulesFor(profile, data || {});
  const activeProfileId =
    profile?.profile_id || data?.meta?.profile?.profile_id || "default";
  const updateProfile = async (nextProfile, generate = false) => {
    setProfileError("");
    const persist = await fetch(
      `${apiBase}/api/profiles/${encodeURIComponent(nextProfile.profile_id)}`,
      {
        method: "PUT",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(nextProfile),
      },
    );
    const saved = await persist.json();
    if (!persist.ok)
      throw new Error(saved.error?.message || "Il profilo non è stato salvato.");
    setProfile(saved);
    if (!generate) return;
    try {
      const response = await fetch(`${apiBase}/api/generate`, {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ profile: saved }),
      });
      const payload = await response.json();
      if (!response.ok || !payload.dataset_path)
        throw new Error(
          payload.error?.message || "Generazione non completata.",
        );
      if (payload.profile_hash)
        setProfile((current) => ({
          ...current,
          configuration_hash: payload.profile_hash,
        }));
      setData(
        await loadDatasetUrl(
          apiUrl(`/api/datasets/${payload.dataset_path}`, apiBase),
          { profile: saved },
        ),
      );
      setSeason(null);
      navigate("overview");
    } catch (error) {
      setProfileError(
        error instanceof Error
          ? error.message
          : "Impossibile generare il dataset del profilo.",
      );
      throw error;
    }
  };
  const regenerateData = async () => {
    if (!profile || isGenerating) return;
    setIsGenerating(true);
    setGenerationStatus("Rigenerazione in corso...");
    try {
      await updateProfile(profile, true);
      setGenerationStatus("Dati rigenerati.");
    } catch (error) {
      setGenerationStatus("Rigenerazione non riuscita.");
    } finally {
      setIsGenerating(false);
    }
  };
  const rerunSimulation = async ({ rosterMode = "sample", rosters = null } = {}) => {
    if (isSimulating) return;
    setIsSimulating(true);
    setSimulationStatus("Simulazione in corso...");
    try {
      const response = await fetch(`${apiBase}/api/simulate`, {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({
          profile,
          iterations: 1000,
          seed: 202627,
          roster_mode: rosterMode,
          ...(rosterMode === "auction" ? { rosters } : {}),
        }),
      });
      const result = await response.json();
      if (!response.ok) throw new Error(result.error?.message || "Simulazione non completata.");
      setSeason(result);
      setSimulationStatus("Simulazione aggiornata.");
    } catch (error) {
      setSimulationStatus(
        error instanceof Error ? error.message : "Simulazione non riuscita.",
      );
    } finally {
      setIsSimulating(false);
    }
  };
  const nav = [
    ["overview", "Sintesi"],
    ["players", "Giocatori"],
    ["teams", "Squadre"],
    ["setpieces", "Piazzati"],
    ["updates", "Formazioni"],
    ["simulation", "Simulazione"],
    ["auction", "Asta live"],
    ["settings", "Impostazioni"],
  ];
  if (!profile)
    return <main className="loading">Caricamento profilo locale...</main>;
  if (!data)
    return (
      <main className="app-shell">
        <section className="data-view">
          <LeagueSettings
            mode="setup"
            initialProfile={profile}
            leagueCalendar={null}
            apiBase={apiBase}
            onSave={(nextProfile) => updateProfile(nextProfile)}
            onGenerate={(nextProfile) => updateProfile(nextProfile, true)}
          />
          {profileError && <p className="profile-error" role="alert">{profileError}</p>}
        </section>
      </main>
    );
  const datasetProfileHash = data.meta?.profile?.profile_hash;
  const datasetState =
    !data.meta?.profile?.dataset_input_hash
      ? "dataset da rigenerare"
      : datasetProfileHash &&
          profile.configuration_hash &&
          datasetProfileHash !== profile.configuration_hash
        ? "dataset da rigenerare"
        : data.meta?.profile?.source_fingerprints?.some(
              (source) => source.exists === false,
            )
          ? "fonti cambiate"
          : "dataset corrente";
  const simulationState = simulationFreshness(data, season, auctionInput);
  return (
    <main className="app-shell">
      <header className="app-header">
        <button className="brand" onClick={() => navigate("overview")}>
          <span>{profile?.season?.season || "SALA D'ASTA"}</span>
          <strong>Astario</strong>
        </button>
        <div
          className="history-controls"
          aria-label="Cronologia di navigazione"
        >
          <button
            onClick={() => moveThroughHistory(-1)}
            disabled={historyIndex === 0}
            aria-label="Vista precedente"
            title="Indietro"
          >
            &larr;
          </button>
          <button
            onClick={() => moveThroughHistory(1)}
            disabled={historyIndex === viewHistory.length - 1}
            aria-label="Vista successiva"
            title="Avanti"
          >
            &rarr;
          </button>
        </div>
        <nav>
          {nav.map(([id, label]) => (
            <button
              key={id}
              className={view === id ? "active" : ""}
              onClick={() => navigate(id)}
            >
              {label}
            </button>
          ))}
        </nav>
        <div className={`data-status ${datasetState === "dataset corrente" ? "current" : "stale"}`}>
          <i />
          {datasetState}
          <br />
          <small>
            {generationStatus ||
              `${simulationState} · ${data.meta?.generato_il?.slice(0, 10) || "profilo locale"}`}
          </small>
          <button
            className="regenerate-data"
            onClick={regenerateData}
            disabled={!profile || isGenerating}
          >
            {isGenerating ? "Rigenerazione..." : "Rigenera dati"}
          </button>
        </div>
      </header>
      {view === "overview" && (
        <Overview
          data={data}
          profileId={profile?.profile_id}
          openPlayer={openPlayer}
          openTeam={(team) => navigate("teams", { team })}
        />
      )}
      {view === "players" && (
        <PlayersView
          data={data}
          rules={activeRules}
          selected={selectedPlayer}
          setSelected={setSelectedPlayer}
          assignedIds={assignedPlayerIds}
        />
      )}
      {view === "teams" && (
        <TeamsView
          data={data}
          selectedTeam={selectedTeam}
          setSelectedTeam={setSelectedTeam}
          openPlayer={openPlayer}
        />
      )}
      {view === "setpieces" && (
        <SetPiecesView data={data} openPlayer={openPlayer} />
      )}
      {view === "updates" && (
        <FormationUpdates profile={profile} apiBase={apiBase} />
      )}
      {view === "simulation" && (
          <SeasonView
            season={season}
            data={data}
            openPlayer={openPlayer}
            rules={activeRules}
            profileId={activeProfileId}
            onRerun={rerunSimulation}
            isSimulating={isSimulating}
            simulationStatus={simulationStatus}
            auctionInput={auctionInput}
        />
      )}
      {view === "auction" && (
        <Auction
          data={data}
          openPlayer={openPlayer}
          rules={activeRules}
          profileId={activeProfileId}
        />
      )}
      {view === "settings" && (
        <>
          <LeagueSettings
            mode="settings"
            initialProfile={profile}
            leagueCalendar={data.calendario_lega || data.calendar}
            apiBase={apiBase}
            onSave={(nextProfile) => updateProfile(nextProfile)}
            onGenerate={(nextProfile) => updateProfile(nextProfile, true)}
          />
          {profileError && (
            <p className="profile-error" role="alert">
              {profileError}
            </p>
          )}
        </>
      )}
    </main>
  );
}

function SeasonView({ season, data, openPlayer, rules, profileId, onRerun, isSimulating, simulationStatus, auctionInput = emptyAuctionInput }) {
  const [mode, setMode] = useState("report");
  return (
    <>
      <div
        className="simulation-mode"
        role="group"
        aria-label="Modalità simulazione"
      >
        <button
          className={mode === "report" ? "active" : ""}
          onClick={() => setMode("report")}
          aria-pressed={mode === "report"}
        >
          Report rose
        </button>
        <button
          className={mode === "auction" ? "active" : ""}
          onClick={() => setMode("auction")}
          aria-pressed={mode === "auction"}
        >
          Asta casuale
        </button>
      </div>
      {mode === "auction" ? (
        <RandomAuctionView data={data} rules={rules} profileId={profileId} />
      ) : (
        <SeasonReport season={season} data={data} openPlayer={openPlayer} onRerun={onRerun} isSimulating={isSimulating} simulationStatus={simulationStatus} auctionInput={auctionInput} />
      )}
    </>
  );
}

function SeasonReport({
  season,
  data,
  openPlayer,
  onRerun,
  isSimulating,
  simulationStatus,
  auctionInput = emptyAuctionInput,
}) {
  const [selected, setSelected] = useState(null);
  const [rosterMode, setRosterMode] = useState("sample");
  const realAuction = rosterMode === "auction";
  const run = () =>
    onRerun(
      realAuction
        ? { rosterMode: "auction", rosters: auctionInput.rosters }
        : undefined,
    );
  const teamLabel = (team) => auctionInput.aliases?.[team] || team;
  if (!data.calendario_lega)
    return (
      <section className="data-view">
        <div className="view-heading">
          <span className="eyebrow">MONTE CARLO OFFLINE</span>
          <h1>Calendario della lega richiesto</h1>
          <p>Puoi usare dashboard, proiezioni e asta. Carica il calendario della lega nelle Impostazioni, usando il modello se ti serve, e rigenera i dati per simulare la stagione.</p>
        </div>
      </section>
    );
  if (!season)
    return (
      <section className="data-view">
        <div className="view-heading">
          <span className="eyebrow">MONTE CARLO OFFLINE</span>
          <h1>Simulazione non generata</h1>
          <p>Scegli rose di esempio oppure l'asta reale salvata in questa lega.</p>
          <RosterMode value={rosterMode} onChange={setRosterMode} auctionInput={auctionInput} />
          <SimulationRunButton onRerun={run} isSimulating={isSimulating} status={simulationStatus} disabled={realAuction && !auctionInput.complete} />
        </div>
      </section>
    );
  const rows = Object.entries(season.teams).sort(
    ([, a], [, b]) => b.expected_utility - a.expected_utility,
  );
  const activeTeam = selected || rows[0][0];
  const roster = (season.rosters[activeTeam] || [])
    .map((id) => data.players.find((p) => p.id === id))
    .filter(Boolean)
    .sort(
      (a, b) => a.ruolo.localeCompare(b.ruolo) || b.fvm_scaled - a.fvm_scaled,
    );
  const scenario = season.scenarios?.[activeTeam];
  const reportIsAuction = season.meta?.roster_mode === "auction";
  return (
    <section className="data-view">
      <div className="view-heading">
        <span className="eyebrow">MONTE CARLO OFFLINE</span>
        <h1>{reportIsAuction ? "Esiti dell'asta reale" : "Esiti delle rose esempio"}</h1>
        <p>
          {season.iterations.toLocaleString("it-IT")} stagioni simulate · seed{" "}
          {season.diagnostics.seed} · {data.calendario_lega?.matchdays?.length || "n/d"} giornate di lega
        </p>
        <RosterMode value={rosterMode} onChange={setRosterMode} auctionInput={auctionInput} />
        <SimulationRunButton onRerun={run} isSimulating={isSimulating} status={simulationStatus} disabled={realAuction && !auctionInput.complete} />
      </div>
      <section className="panel simulation-report">
        <div className="sim-header">
          <span>Rosa esempio</span>
          <span>Utilità attesa</span>
          <span>Top 3</span>
          <span>Punti attesi</span>
          <span>Punteggio stagionale</span>
        </div>
        {rows.map(([team, result], index) => (
          <button
            className={activeTeam === team ? "selected" : ""}
            onClick={() => setSelected(team)}
            key={team}
          >
            <b>{index + 1}</b>
            <strong>{teamLabel(team)}</strong>
            <span className={result.expected_utility >= 0 ? "up" : "down"}>
              {result.expected_utility >= 0 ? "+" : ""}
              {result.expected_utility.toFixed(0)} EUR
            </span>
            <span>{(result.top3_probability * 100).toFixed(1)}%</span>
            <span>{result.expected_points.toFixed(1)}</span>
            <span>
              {result.expected_score.toFixed(0)}{" "}
              <small>
                P05 {result.score_p05.toFixed(0)} · P95{" "}
                {result.score_p95.toFixed(0)}
              </small>
            </span>
          </button>
        ))}
      </section>
      <section className="scenario-grid">
        <div className="panel simulated-roster">
          <div className="panel-title">
            <div>
              <span className="eyebrow">ROSA SELEZIONATA</span>
              <h2>{teamLabel(activeTeam)}</h2>
            </div>
            <span className="count">{roster.length} giocatori</span>
          </div>
          <div>
            {roster.map((player) => (
              <button key={player.id} onClick={() => openPlayer(player)}>
                <i className={"role " + player.ruolo}>{player.ruolo}</i>
                <span>
                  <b>{player.nome}</b>
                  <small>
                    {player.squadra} · {formatTier(player.guida_asta_fascia)}
                  </small>
                </span>
                <em>{player.fvm_scaled}</em>
              </button>
            ))}
          </div>
        </div>
        <div className="panel extremes">
          <span className="eyebrow">ESTREMI OSSERVATI</span>
          <h2>Range della stessa rosa</h2>
          <div className="best">
            <span>Migliore stagione estratta</span>
            <strong>{scenario?.best_score}</strong>
            <p>
              {scenario?.best_points} punti · {scenario?.best_rank}° posto
            </p>
          </div>
          <div className="worst">
            <span>Peggiore stagione estratta</span>
            <strong>{scenario?.worst_score}</strong>
            <p>
              {scenario?.worst_points} punti · {scenario?.worst_rank}° posto
            </p>
          </div>
          <p className="micro">
            Sono gli estremi realizzati nelle{" "}
            {season.iterations.toLocaleString("it-IT")} simulazioni: mostrano la
            variabilità, non una previsione puntuale.
          </p>
        </div>
      </section>
      <section className="panel simulation-note">
        <b>Come leggere questo report</b>
        <p>
          {reportIsAuction
            ? "Il report usa le rose complete salvate nell'asta di questa lega."
            : "Le rose sono generate con uno snake draft bilanciato sulle proiezioni: non sono ancora le rose della tua lega."}{" "}
          Gli estremi mostrano la variabilità della stessa rosa nelle{" "}
          {season.iterations.toLocaleString("it-IT")} simulazioni.
        </p>
      </section>
    </section>
  );
}

function SimulationRunButton({ onRerun, isSimulating, status, disabled = false }) {
  return (
    <div className="simulation-run">
      <button onClick={onRerun} disabled={isSimulating || disabled}>
        {isSimulating ? "Simulazione in corso..." : "Riesegui Monte Carlo"}
      </button>
      {status && <small role="status">{status}</small>}
    </div>
  );
}

function RosterMode({ value, onChange, auctionInput }) {
  return (
    <div className="roster-mode">
      <div className="simulation-mode" role="group" aria-label="Origine rose">
        <button
          type="button"
          className={value === "sample" ? "active" : ""}
          aria-pressed={value === "sample"}
          onClick={() => onChange("sample")}
        >
          Rose di esempio
        </button>
        <button
          type="button"
          className={value === "auction" ? "active" : ""}
          aria-pressed={value === "auction"}
          onClick={() => onChange("auction")}
        >
          Asta reale
        </button>
      </div>
      {value === "auction" ? (
        <p className="micro" role={auctionInput.complete ? "status" : "alert"}>
          {auctionInput.complete
            ? "Rose complete: la simulazione userà l'asta salvata in questa lega."
            : auctionInput.reason}
        </p>
      ) : null}
    </div>
  );
}

function Overview({ data, profileId, openPlayer, openTeam }) {
  const workspaceId = Number(window.APP_WORKSPACE_ID) || "sala";
  const [injuries, setInjuries] = useState(() =>
    loadPlayerInjuries(profileId, workspaceId),
  );
  const [injuryManagerOpen, setInjuryManagerOpen] = useState(false);
  const [injuryQuery, setInjuryQuery] = useState("");
  const [injuryWarning, setInjuryWarning] = useState("");

  useEffect(() => {
    setInjuries(loadPlayerInjuries(profileId, workspaceId));
    setInjuryManagerOpen(false);
    setInjuryQuery("");
    setInjuryWarning("");
  }, [profileId, workspaceId]);

  const roleCounts = Object.keys(ROLE_LABELS).map((role) => ({
    role,
    count: data.players.filter((p) => p.ruolo === role).length,
  }));
  const top = data.players
    .filter((p) =>
      ["SUPER TOP", "TOP", "SEMITOP"].includes(formatTier(p.guida_asta_fascia)),
    )
    .sort((a, b) => b.fvm_scaled - a.fvm_scaled)
    .slice(0, 8);
  const injury = data.players.filter((p) => isPlayerInjured(injuries, p.id));
  const setPlayerInjured = (playerId, value) => {
    const next = withPlayerInjury(injuries, playerId, value);
    setInjuries(next);
    setInjuryWarning(
      savePlayerInjuries(profileId, next, workspaceId)
        ? ""
        : "Stato non salvato: la memoria del browser non è disponibile.",
    );
  };
  return (
    <>
      <section className="hero">
        <div>
          <span className="eyebrow">DATABASE OFFLINE</span>
          <h1>
            Tutto il tuo fanta,
            <br />
            in una sola vista.
          </h1>
          <p>
            Proiezioni, storico, guide editoriali, calendario e gerarchie sui
            piazzati. Nessuna connessione richiesta durante l’asta.
          </p>
        </div>
        <div className="hero-card">
          <span>Copertura dati</span>
          <strong>
            {data.players.length}
            <small> giocatori</small>
          </strong>
          <p>{data.teams.length} squadre Serie A · {data.calendario_serie_a?.length / 10 || "n/d"} giornate · {data.set_pieces.length} gerarchie piazzati</p>
        </div>
      </section>
      <section className="metric-grid">
        {roleCounts.map((item) => (
          <button
            className="metric"
            key={item.role}
            onClick={() =>
              openPlayer(data.players.find((p) => p.ruolo === item.role))
            }
          >
            <span className={"role " + item.role}>{item.role}</span>
            <strong>{item.count}</strong>
            <small>{ROLE_LABELS[item.role]}</small>
          </button>
        ))}
        <div className="metric accent">
          <span>Fasce SOS</span>
          <strong>
            {data.players.filter((p) => p.guida_asta_fascia).length}
          </strong>
          <small>profili classificati</small>
        </div>
      </section>
      <section className="split-layout">
        <div className="panel">
          <div className="panel-title">
            <div>
              <span className="eyebrow">PRIME SCELTE</span>
              <h2>Valore e proiezione</h2>
            </div>
            <button onClick={() => openPlayer(top[0])}>
              Tutti i giocatori
            </button>
          </div>
          <div className="rank-list">
            {top.map((player, index) => (
              <button key={player.id} onClick={() => openPlayer(player)}>
                <b>{String(index + 1).padStart(2, "0")}</b>
                <span className={"role " + player.ruolo}>{player.ruolo}</span>
                <div>
                  <strong>{player.nome}</strong>
                  <small>
                    {player.squadra} · {formatTier(player.guida_asta_fascia)}
                  </small>
                </div>
                <em>{player.fvm_scaled}</em>
              </button>
            ))}
          </div>
        </div>
        <div className="panel">
          <div className="panel-title">
            <div>
              <span className="eyebrow">DA MONITORARE</span>
              <h2>Infortunati</h2>
            </div>
            <div className="overview-card-actions">
              <span className="count">{injury.length}</span>
              <button type="button" onClick={() => setInjuryManagerOpen(true)}>
                Gestisci
              </button>
            </div>
          </div>
          <div className="watch-list">
            {injury.length ? (
              injury.map((player) => (
                <button key={player.id} onClick={() => openPlayer(player)}>
                  <span className={"role " + player.ruolo}>{player.ruolo}</span>
                  <div>
                    <strong>{player.nome}</strong>
                    <small>{player.squadra}</small>
                  </div>
                  <span className="status muted">RECUPERO</span>
                </button>
              ))
            ) : (
              <p>
                Usa Gestisci per aggiungere un avviso senza modificare valori o
                consigli d'asta.
              </p>
            )}
          </div>
        </div>
      </section>
      <section className="panel team-directory">
        <div className="panel-title">
          <div>
            <span className="eyebrow">SERIE A</span>
            <h2>Esplora le squadre</h2>
          </div>
          <button onClick={() => openTeam(data.teams[0]?.squadra)}>Calendari e rose</button>
        </div>
        <div>
          {data.teams.map((team) => (
            <button key={team.squadra} onClick={() => openTeam(team.squadra)}>
              <strong>{team.squadra}</strong>
              <small>
                ATT {team.rating_att}/10 · DIF {team.rating_dif}/10
              </small>
              {team.coppa_europea && <span>{team.coppa_europea}</span>}
            </button>
          ))}
        </div>
      </section>
      <InjuryManager
        open={injuryManagerOpen}
        onClose={() => setInjuryManagerOpen(false)}
        players={data.players}
        injured={injury}
        injuries={injuries}
        query={injuryQuery}
        setQuery={setInjuryQuery}
        setPlayerInjured={setPlayerInjured}
        warning={injuryWarning}
      />
    </>
  );
}

function InjuryManager({
  open,
  onClose,
  players,
  injured,
  injuries,
  query,
  setQuery,
  setPlayerInjured,
  warning,
}) {
  useEffect(() => {
    if (!open) return undefined;
    const onKey = (event) => {
      if (event.key === "Escape") onClose();
    };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, [open, onClose]);

  if (!open) return null;
  const normalizedQuery = query.trim().toLocaleLowerCase("it");
  const matches = normalizedQuery
    ? players
        .filter((player) =>
          `${player.nome} ${player.squadra}`
            .toLocaleLowerCase("it")
            .includes(normalizedQuery),
        )
        .sort((a, b) => a.nome.localeCompare(b.nome, "it"))
        .slice(0, 30)
    : [];

  return (
    <div className="injury-overlay" onClick={onClose}>
      <div
        className="injury-sheet"
        role="dialog"
        aria-modal="true"
        aria-labelledby="injury-manager-title"
        onClick={(event) => event.stopPropagation()}
      >
        <div className="injury-sheet-title">
          <div>
            <span className="eyebrow">DA MONITORARE</span>
            <h2 id="injury-manager-title">Infortunati</h2>
          </div>
          <button type="button" onClick={onClose}>
            Chiudi
          </button>
        </div>
        <div className="injury-manager-note">
          <strong>Solo promemoria</strong>
          <p>
            Questo stato appare nella Home e non modifica valori, fasce o
            consigli d'asta. Viene salvato solo in questo browser.
          </p>
        </div>
        <label className="injury-search">
          <span>Cerca giocatore</span>
          <input
            type="search"
            value={query}
            placeholder="Nome o squadra"
            onChange={(event) => setQuery(event.currentTarget.value)}
          />
        </label>
        {warning ? <p className="injury-manager-warning">{warning}</p> : null}
        {normalizedQuery ? (
          <InjuryPlayerList
            title="Risultati"
            players={matches}
            injuries={injuries}
            setPlayerInjured={setPlayerInjured}
            empty="Nessun giocatore trovato."
          />
        ) : null}
        <InjuryPlayerList
          title={`Segnalati (${injured.length})`}
          players={injured}
          injuries={injuries}
          setPlayerInjured={setPlayerInjured}
          empty="Nessun giocatore segnalato. Cerca un giocatore per iniziare."
        />
      </div>
    </div>
  );
}

function InjuryPlayerList({ title, players, injuries, setPlayerInjured, empty }) {
  return (
    <div className="injury-list">
      <div className="injury-list-title">
        <h3>{title}</h3>
      </div>
      {players.length ? (
        <div className="injury-list-rows">
          {players.map((player) => {
            const marked = isPlayerInjured(injuries, player.id);
            return (
              <div className="injury-manager-row" key={player.id}>
                <span className={"role " + player.ruolo}>{player.ruolo}</span>
                <span>
                  <strong>{player.nome}</strong>
                  <small>{player.squadra}</small>
                </span>
                <button
                  type="button"
                  className={`btn${marked ? " danger" : ""}`}
                  aria-pressed={marked}
                  onClick={() => setPlayerInjured(player.id, !marked)}
                >
                  {marked ? "Segna disponibile" : "Segna infortunato"}
                </button>
              </div>
            );
          })}
        </div>
      ) : (
        <p className="injury-list-empty">{empty}</p>
      )}
    </div>
  );
}

function PlayersView({ data, rules, selected, setSelected, assignedIds = new Set() }) {
  const [query, setQuery] = useState("");
  const [role, setRole] = useState("TUTTI");
  const [team, setTeam] = useState("TUTTE");
  const [availability, setAvailability] = useState("TUTTE");
  const [auctionFilter, setAuctionFilter] = useState("LIBERI");
  const [hideAssigned, setHideAssigned] = useState(true);
  const valuation = createRoleValuation(data.players, rules);
  const rows = data.players
    .filter((p) => {
      if (role !== "TUTTI" && p.ruolo !== role) return false;
      if (team !== "TUTTE" && p.squadra !== team) return false;
      if (availability !== "TUTTE" && p.disponibilita?.status !== availability) return false;
      if (!p.nome.toLowerCase().includes(query.toLowerCase())) return false;
      const taken = assignedIds.has(playerIdKey(p.id));
      if (auctionFilter === "ASSEGNATI") return taken;
      if (auctionFilter === "LIBERI" || hideAssigned) return !taken;
      return true;
    })
    .sort((a, b) => valuation.normalizedFvm(b) - valuation.normalizedFvm(a));
  const player = selected || rows[0];
  return (
    <section className="data-view">
      <div className="view-heading">
        <span className="eyebrow">DATABASE GIOCATORI</span>
        <h1>Profili, storico e proiezioni</h1>
      </div>
      <div className="filters">
        <input
          value={query}
          onChange={(e) => setQuery(e.target.value)}
          placeholder="Cerca un giocatore"
        />
        <select
          value={role}
          onChange={(e) => setRole(e.target.value)}
          aria-label="Ruolo"
        >
          <option>TUTTI</option>
          {Object.keys(ROLE_LABELS).map((r) => (
            <option key={r}>{r}</option>
          ))}
        </select>
        <select
          value={team}
          onChange={(e) => setTeam(e.target.value)}
          aria-label="Squadra"
        >
          <option>TUTTE</option>
          {data.teams.map((t) => (
            <option key={t.squadra}>{t.squadra}</option>
          ))}
        </select>
        <select
          value={availability}
          onChange={(e) => setAvailability(e.target.value)}
          aria-label="Disponibilità"
        >
          <option value="TUTTE">Disponibilità</option>
          {Object.entries(AVAILABILITY_LABELS).map(([value, label]) => (
            <option key={value} value={value}>
              {label}
            </option>
          ))}
        </select>
        <select
          value={auctionFilter}
          onChange={(e) => {
            const next = e.target.value;
            setAuctionFilter(next);
            if (next === "ASSEGNATI") setHideAssigned(false);
            if (next === "LIBERI") setHideAssigned(true);
          }}
          aria-label="Stato in asta"
        >
          <option value="TUTTI">In asta: tutti</option>
          <option value="LIBERI">In asta: liberi</option>
          <option value="ASSEGNATI">In asta: già assegnati</option>
        </select>
        <label className="filter-check">
          <input
            type="checkbox"
            checked={hideAssigned && auctionFilter !== "ASSEGNATI"}
            onChange={(e) => {
              const next = e.target.checked;
              setHideAssigned(next);
              setAuctionFilter(next ? "LIBERI" : "TUTTI");
            }}
          />
          Nascondi già assegnati
        </label>
        <span>{rows.length} risultati</span>
      </div>
      <div className="player-layout">
        <div className="player-table">
          <div className="table-head">
            <span>Giocatore</span>
            <span>Disponibilita</span>
            <span>Valore ruolo</span>
            <span>Proiezione FV</span>
          </div>
          {rows.map((p) => (
            <button
              className={player?.id === p.id ? "selected" : ""}
              key={p.id}
              onClick={() => setSelected(p)}
            >
              <span>
                <i className={"role " + p.ruolo}>{p.ruolo}</i>
                <b>{p.nome}</b>
                <small>
                  {p.squadra} · {formatTier(p.guida_asta_fascia)}
                  {assignedIds.has(playerIdKey(p.id)) ? " · già assegnato" : ""}
                </small>
              </span>
              <span className={"status " + statusClass(p.disponibilita.status)}>
                {p.disponibilita.status.replace("_", " ")}
              </span>
              <strong>{valuation.normalizedFvm(p).toFixed(1)}</strong>
              <span>{p.proiezione.fantavoto.toFixed(2)}</span>
            </button>
          ))}
        </div>
        {player && (
          <PlayerDetail player={player} valuation={valuation} />
        )}
      </div>
    </section>
  );
}

function PlayerDetail({ player, valuation }) {
  const history = Object.entries(player.storico);
  const outliers = valuation.outliersFor(player);
  return (
    <aside className="player-detail">
      <div className="detail-top">
        <span className={"role " + player.ruolo}>{player.ruolo}</span>
        <span className="tier">{formatTier(player.guida_asta_fascia)}</span>
      </div>
      {player.ruolo === "P" && formatKeeperHierarchy(player.gerarchia_portiere) ? (
        <p className="keeper-hierarchy">
          Gerarchia {formatKeeperHierarchy(player.gerarchia_portiere)}
        </p>
      ) : null}
      <h2>{player.nome}</h2>
      <p>
        {player.squadra} · Mantra {player.ruoli_mantra || "n/d"}
      </p>
      <div className="projection">
        <div>
          <span>FVM fonte</span>
          <b>{sourceFvm(player).toFixed(2)}</b>
        </div>
        <div>
          <span>Valore ruolo</span>
          <b>{valuation.normalizedFvm(player).toFixed(2)}</b>
        </div>
        <div>
          <span>Prob. voto</span>
          <b>{Math.round(player.proiezione.p_gioca * 100)}%</b>
        </div>
        <div>
          <span>Fanta voto</span>
          <b>{player.proiezione.fantavoto.toFixed(2)}</b>
        </div>
      </div>
      <p className="valuation-source-note">
        FVM fonte: colonna FVM del listone Fantacalcio su base 1000. Il valore
        ruolo lo normalizza sul budget configurato per il reparto.
      </p>
      {outliers.length > 0 && (
        <div className="valuation-warning" role="note">
          <b>Valore da verificare</b>
          {outliers.map((outlier) => (
            <span key={outlier.code}>{outlier.label}</span>
          ))}
        </div>
      )}
      <div className="quote-row">
        <span>
          Qt. attuale <b>{player.quotazioni.attuale}</b>
        </span>
        <span>
          Iniziale <b>{player.quotazioni.iniziale}</b>
        </span>
        <span className={player.quotazioni.differenza >= 0 ? "up" : "down"}>
          {player.quotazioni.differenza >= 0 ? "+" : ""}
          {player.quotazioni.differenza}
        </span>
      </div>
      <h3>Storico</h3>
      <div className="history">
        {history.length ? (
          history.map(([season, stat]) => (
            <div key={season}>
              <b>{season}</b>
              <span>
                PV {stat.Pv} · MV {stat.Mv ?? "—"} · FM {stat.Fm ?? "—"}
              </span>
              <small>
                G {stat.Gf} · A {stat.Ass} · Amm {stat.Amm}
              </small>
            </div>
          ))
        ) : (
          <p>Nessuno storico nel listone.</p>
        )}
      </div>
      <div className="note">
        <b>{player.disponibilita.status.replace("_", " ")}</b>
        <p>{player.disponibilita.nota || "Stima ricavata dallo storico."}</p>
      </div>
    </aside>
  );
}

function TeamsView({ data, selectedTeam, setSelectedTeam, openPlayer }) {
  const team =
    data.teams.find((t) => t.squadra === selectedTeam) || data.teams[0];
  const players = team.player_ids
    .map((id) => data.players.find((p) => p.id === id))
    .filter(Boolean)
    .sort(
      (a, b) => a.ruolo.localeCompare(b.ruolo) || b.fvm_scaled - a.fvm_scaled,
    );
  const pieces = data.set_pieces.filter((p) => p.squadra === team.squadra);
  return (
    <section className="data-view">
      <div className="view-heading">
        <span className="eyebrow">SQUADRE SERIE A</span>
        <h1>Calendario, rosa e piazzati</h1>
      </div>
      <div className="team-picker">
        {data.teams.map((t) => (
          <button
            className={t.squadra === team.squadra ? "active" : ""}
            key={t.squadra}
            onClick={() => setSelectedTeam(t.squadra)}
          >
            {t.squadra}
          </button>
        ))}
      </div>
      <section className="team-hero">
        <div>
          <span className="eyebrow">
            {team.coppa_europea || "NESSUNA COPPA"}
          </span>
          <h2>{team.squadra}</h2>
          <p>
            {team.promossa ? "Neopromossa" : "Serie A"} · Rating attacco{" "}
            {team.rating_att}/10 · difesa {team.rating_dif}/10
          </p>
        </div>
        <div className="team-stats">
          <span>
            Punti prec.<b>{team.punti_prec}</b>
          </span>
          <span>
            GF / GS
            <b>
              {team.gf_prec} / {team.gs_prec}
            </b>
          </span>
          <span>
            xG / xGA
            <b>
              {team.xg_prec ?? "—"} / {team.xga_prec ?? "—"}
            </b>
          </span>
        </div>
      </section>
      <div className="team-grid">
        <section className="panel fixtures">
          <div className="panel-title">
            <div>
              <span className="eyebrow">CALENDARIO</span>
              <h2>Alternanza casa / trasferta</h2>
            </div>
            <span className="legend">
              <i className="home" />
              Casa <i className="away" />
              Trasferta
            </span>
          </div>
          <div className="fixture-grid">
            {team.fixtures.map((f) => (
              <div
                className={f.venue === "CASA" ? "home" : "away"}
                key={f.matchday}
              >
                <small>G{f.matchday}</small>
                <b>
                  {f.venue === "CASA" ? "vs" : "@"} {f.opponent}
                </b>
              </div>
            ))}
          </div>
        </section>
        <section className="panel setpiece-mini">
          <div className="panel-title">
            <div>
              <span className="eyebrow">PIAZZATI</span>
              <h2>Gerarchie</h2>
            </div>
          </div>
          {pieces.map((piece) => (
            <div key={piece.tipo}>
              <b>{piece.tipo}</b>
              {piece.takers.map((taker) => (
                <button
                  onClick={() =>
                    openPlayer(
                      data.players.find((p) => p.id === taker.player_id),
                    )
                  }
                  key={taker.player_id}
                >
                  {taker.nome}
                  <span>P{taker.priorita}</span>
                </button>
              ))}
            </div>
          ))}
        </section>
      </div>
      <section className="panel roster">
        <div className="panel-title">
          <div>
            <span className="eyebrow">ROSA LISTONE</span>
            <h2>{players.length} giocatori</h2>
          </div>
        </div>
        <div>
          {players.map((player) => (
            <button key={player.id} onClick={() => openPlayer(player)}>
              <i className={"role " + player.ruolo}>{player.ruolo}</i>
              <b>{player.nome}</b>
              <span
                className={"status " + statusClass(player.disponibilita.status)}
              >
                {player.disponibilita.status.replace("_", " ")}
              </span>
              <em>{player.fvm_scaled}</em>
            </button>
          ))}
        </div>
      </section>
    </section>
  );
}

function SetPiecesView({ data, openPlayer }) {
  const types = ["RIGORI", "PUNIZIONI", "CORNER"];
  return (
    <section className="data-view">
      <div className="view-heading">
        <span className="eyebrow">SPECIALISTI</span>
        <h1>Rigoristi, punizioni e corner</h1>
        <p>
          Le gerarchie aperte non hanno un primo designato: il modello evita di
          assegnare loro un bonus artificiale.
        </p>
      </div>
      <div className="setpiece-board">
        {data.teams.map((team) => (
          <article key={team.squadra}>
            <h2>{team.squadra}</h2>
            {types.map((type) => {
              const item = data.set_pieces.find(
                (p) => p.squadra === team.squadra && p.tipo === type,
              );
              return (
                <div key={type}>
                  <span>{type}</span>
                  {item?.takers.length ? (
                    item.takers.map((taker) => (
                      <button
                        key={taker.player_id}
                        onClick={() =>
                          openPlayer(
                            data.players.find((p) => p.id === taker.player_id),
                          )
                        }
                      >
                        {taker.nome}
                        <b>P{taker.priorita}</b>
                      </button>
                    ))
                  ) : (
                    <em>Da definire</em>
                  )}
                </div>
              );
            })}
          </article>
        ))}
      </div>
    </section>
  );
}

function AuctionStrategy({ advice }) {
  const recommendation =
    RECOMMENDATION_LABELS[advice.recommendation] || "Valuta";
  return (
    <section
      className={`strategy-panel ${advice.recommendation.toLowerCase()}`}
      aria-label="Consiglio strategico per la mia squadra"
    >
      <div className="strategy-verdict">
        <span className="strategy-kicker">CONSIGLIO PER LA MIA SQUADRA</span>
        <strong>{recommendation}</strong>
        <small>Confidenza {Math.round(advice.confidence * 100)}%</small>
      </div>
      <div className="strategy-prices">
        <div>
          <span>Fascia ideale</span>
          <strong>
            {advice.idealMin}-{advice.idealMax}
          </strong>
          <small>crediti</small>
        </div>
        <div>
          <span>Non superare</span>
          <strong>{advice.maxBid}</strong>
          <small>limite di valore</small>
        </div>
        <div>
          <span>Mercato stimato</span>
          <strong>{advice.summary.estimatedMarketPrice ?? "-"}</strong>
          <small>
            FVM {advice.summary.sourceFvm ?? "-"} · normalizzato{" "}
            {advice.summary.normalizedFvm ?? "-"}
          </small>
        </div>
      </div>
      <div className="strategy-explanation">
        <div>
          <h3>Perche</h3>
          {advice.reasons.slice(0, 3).map((reason) => (
            <p key={reason}>{reason}</p>
          ))}
        </div>
        <div>
          <h3>Attenzione</h3>
          {advice.risks.length ? (
            advice.risks.slice(0, 3).map((risk) => <p key={risk}>{risk}</p>)
          ) : (
            <p>Nessun rischio specifico rilevato.</p>
          )}
        </div>
      </div>
      <div className="strategy-bottom">
        <div className="role-plan">
          <h3>Piano rosa</h3>
          {Object.entries(advice.rolePlan).map(([role, plan]) => (
            <div key={role}>
              <span className={`role ${role}`}>{role}</span>
              <b>{plan.open ? `${plan.open} posti` : "Completo"}</b>
              <small>
                {plan.open
                  ? `Target ${plan.budgetTarget} · residuo ${plan.budgetRemaining}`
                  : `${plan.owned} acquistati`}
              </small>
            </div>
          ))}
        </div>
        <div className="strategy-alternatives">
          <h3>Alternative</h3>
          {advice.alternatives.length ? (
            advice.alternatives.map((alternative) => (
              <div key={alternative.id}>
                <b>{alternative.name}</b>
                <span>stima {alternative.estimatedCost} cr.</span>
              </div>
            ))
          ) : (
            <p>Nessuna alternativa comparabile disponibile.</p>
          )}
        </div>
      </div>
    </section>
  );
}

function AuctionOverview({ overview, onSelectPlayer, players }) {
  if (!overview) return null;
  const targets = overview.targets || [];
  const phaseRole = overview.phaseRole;
  const slotsOpen = overview.summary?.slotsOpen ?? 0;
  return (
    <section
      className="strategy-overview"
      aria-label="Piano strategico della mia squadra"
    >
      <div className="overview-heading">
        <div>
          <span className="eyebrow">PIANO AGGIORNATO</span>
          <h2>Prossime mosse</h2>
        </div>
        <div className="spendable">
          <span>Budget spendibile</span>
          <strong>{overview.summary.spendableCredits}</strong>
          <small>
            + {overview.summary.reservedCredits} riservati agli slot
          </small>
        </div>
      </div>
      <div className="buy-targets">
        <div className="buy-targets-heading">
          <h3>Chi comprare ora</h3>
          <p>
            {phaseRole
              ? `In questa fase puoi chiamare solo ${ROLE_LABELS[phaseRole].toLowerCase()}.`
              : "Nomi sulla tua rosa attuale. Si aggiornano dopo ogni assegnazione."}
          </p>
        </div>
        {targets.length ? (
          <ul>
            {targets.map((target) => (
              <li key={target.id}>
                <button
                  type="button"
                  className={target.affordable ? "" : "stretch"}
                  onClick={() => {
                    const next = players.find(
                      (player) => String(player.id) === String(target.id),
                    );
                    if (next) onSelectPlayer?.(next);
                  }}
                >
                  <i className={"role " + target.role}>{target.role}</i>
                  <span>
                    <b>{target.name}</b>
                    <small>
                      {target.team} · stima {target.estimatedCost} cr.
                    </small>
                  </span>
                  <em>{target.affordable ? "Chiama" : "Fuori budget"}</em>
                </button>
                <p>{target.reason}</p>
              </li>
            ))}
          </ul>
        ) : (
          <p className="buy-targets-empty">
            {slotsOpen < 1
              ? "Rosa completa. Nessun acquisto da suggerire."
              : phaseRole
                ? `I tuoi ${ROLE_LABELS[phaseRole].toLowerCase()} sono completi. Aspetta il resto della lega.`
                : "Nessun nominativo utile con i posti e i crediti rimasti."}
          </p>
        )}
      </div>
      <div className="priority-grid">
        {overview.priorities.map((priority) => {
          const plan = overview.rolePlan[priority.role];
          return (
            <article
              className={`priority ${priority.urgency.toLowerCase()}`}
              key={priority.role}
            >
              <div>
                <span className={`role ${priority.role}`}>{priority.role}</span>
                <b>{ROLE_LABELS[priority.role]}</b>
                <em>{priority.urgency}</em>
              </div>
              <strong>
                {plan.budgetTarget}
                <small> crediti obiettivo</small>
              </strong>
              <p>{priority.reason}</p>
            </article>
          );
        })}
      </div>
      <p className="market-line">
        Mercato rilevato: <b>{overview.summary.marketInflation.toFixed(2)}x</b>{" "}
        rispetto ai valori base. Il piano si aggiorna dopo ogni assegnazione.
      </p>
    </section>
  );
}

function Auction({ data, openPlayer, rules, profileId }) {
  const activeRules = normalizeRules(
    rules ?? data.league_rules ?? { startingCredits: 750 },
  );
  const activeProfileId = String(
    profileId ?? data.profileId ?? data.profile_id ?? "default",
  );
  const workspaceId = Number(window.APP_WORKSPACE_ID) || "sala";
  const storageKey = auctionStorageKey(activeProfileId, workspaceId);
  const rulesSignature = JSON.stringify(activeRules);
  const lastRemoteAt = useRef("");
  const lastRemoteRevision = useRef(0);
  const [lastEditor, setLastEditor] = useState("");
  const configuredUserIndex = Number(activeRules.userTeam);
  const defaultUserTeamIndex = Math.max(
    0,
    Number.isInteger(configuredUserIndex) &&
      configuredUserIndex >= 0 &&
      configuredUserIndex < activeRules.participants
      ? configuredUserIndex
      : (activeRules.teamNames?.indexOf(activeRules.userTeam) ?? -1),
  );
  const loadAuctionBoard = () => {
    try {
      const keys = [storageKey, ...legacyAuctionStorageKeys(activeProfileId, workspaceId)];
      let fallback = {
        state: emptyAuction(activeRules),
        status: "missing",
        unresolved: [],
        rebased: false,
      };
      for (const key of keys) {
        const saved = JSON.parse(localStorage.getItem(key) || "null");
        if (!saved) continue;
        const board = hydrateAuctionBoard(saved, data.players, activeRules);
        if (board.status === "valid" || board.status === "recovered") return board;
        fallback = board;
      }
      return fallback;
    } catch {
      return {
        state: emptyAuction(activeRules),
        status: "missing",
        unresolved: [],
        rebased: false,
      };
    }
  };
  const initialBoard = loadAuctionBoard();
  const [state, setState] = useState(initialBoard.state);
  const [auctionStatus, setAuctionStatus] = useState(initialBoard.status);
  const [unresolved, setUnresolved] = useState(initialBoard.unresolved);
  const [userTeamIndex, setUserTeamIndex] = useState(defaultUserTeamIndex);
  const [query, setQuery] = useState("");
  const [player, setPlayer] = useState(null);
  const [owner, setOwner] = useState(userTeamIndex);
  const [price, setPrice] = useState("");
  const [advice, setAdvice] = useState(null);
  const [overviewAdvice, setOverviewAdvice] = useState(null);
  const [message, setMessage] = useState(
    "Cerca un giocatore e assegna il suo prezzo.",
  );
  const [messageType, setMessageType] = useState("info");
  const [suggestionsOpen, setSuggestionsOpen] = useState(false);
  const worker = useRef();
  const skipPersist = useRef(false);
  const applyAuctionBoard = (board, payload) => {
    lastRemoteAt.current = payload?.updated_at || lastRemoteAt.current;
    if (payload?.revision != null) lastRemoteRevision.current = Number(payload.revision) || 0;
    if (payload?.user) setLastEditor(payload.user);
    skipPersist.current = board.status === "recovered" || !board.rebased;
    setAuctionStatus(board.status);
    setUnresolved(board.unresolved);
    setState(board.state);
  };
  const applyServerAuction = (payload) => {
    if (!payload?.state) return false;
    applyAuctionBoard(
      hydrateAuctionBoard(payload.state, data.players, activeRules),
      payload,
    );
    return true;
  };
  const rememberRevision = (payload) => {
    if (!payload) return;
    if (payload.updated_at) lastRemoteAt.current = payload.updated_at;
    if (payload.revision != null) lastRemoteRevision.current = Number(payload.revision) || 0;
    if (payload.user) setLastEditor(payload.user);
  };
  const handleAuctionConflict = (error) => {
    if (error?.status === 409 && applyServerAuction(error.details)) {
      setMessage(error.message || "Lo stato dell'asta è cambiato su un altro schermo.");
      setMessageType("error");
      return true;
    }
    return false;
  };
  const workerHistory = state.history.flatMap((transaction) => {
    const transactionPlayer = data.players.find(
      (candidate) =>
        playerIdKey(candidate.id) === playerIdKey(transaction.playerId),
    );
    return transactionPlayer
      ? [{ ...transaction, player: transactionPlayer }]
      : [];
  });
  useEffect(() => {
    const board = loadAuctionBoard();
    skipPersist.current = board.status === "recovered" || !board.rebased;
    setAuctionStatus(board.status);
    setUnresolved(board.unresolved);
    setState(board.state);
    setUserTeamIndex(defaultUserTeamIndex);
    setOwner(defaultUserTeamIndex);
    setPlayer(null);
    setQuery("");
    setPrice("");
  }, [storageKey, rulesSignature, defaultUserTeamIndex]);
  useEffect(() => {
    let cancelled = false;
    (async () => {
      try {
        const remote = await loadAuctionState(activeProfileId);
        if (cancelled) return;
        if (remote?.state) {
          applyServerAuction(remote);
          return;
        }
        const local = loadAuctionBoard();
        if (local.status === "recovered" || local.status === "incompatible") {
          applyAuctionBoard(local);
          return;
        }
        const saved = await saveAuctionState(activeProfileId, serializeAuction(local.state), {
          revision: lastRemoteRevision.current,
        });
        if (!cancelled) rememberRevision(saved);
      } catch (error) {
        if (!cancelled) handleAuctionConflict(error);
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [storageKey, rulesSignature]);
  useEffect(() => {
    if (auctionStatus === "recovered" || auctionStatus === "incompatible") {
      if (skipPersist.current) skipPersist.current = false;
      return;
    }
    const serialized = serializeAuction(state);
    localStorage.setItem(storageKey, JSON.stringify(serialized));
    if (skipPersist.current) {
      skipPersist.current = false;
      return;
    }
    const handle = setTimeout(() => {
      saveAuctionState(activeProfileId, serialized, {
        revision: lastRemoteRevision.current,
      })
        .then(rememberRevision)
        .catch((error) => handleAuctionConflict(error));
    }, 400);
    return () => clearTimeout(handle);
  }, [state, storageKey, activeProfileId, auctionStatus]);
  useEffect(() => {
    let inFlight = false;
    const pull = async () => {
      if (document.hidden || inFlight) return;
      inFlight = true;
      try {
        const remote = await loadAuctionState(activeProfileId);
        if (!remote?.state) return;
        const remoteRevision = Number(remote.revision) || 0;
        if (remoteRevision > 0 && remoteRevision <= lastRemoteRevision.current) return;
        if (remoteRevision === 0 && (!remote.updated_at || remote.updated_at <= lastRemoteAt.current)) return;
        applyServerAuction(remote);
      } catch {
        /* keep the local board if polling fails */
      } finally {
        inFlight = false;
      }
    };
    const poll = window.setInterval(pull, 1500);
    document.addEventListener("visibilitychange", pull);
    window.addEventListener("focus", pull);
    return () => {
      window.clearInterval(poll);
      document.removeEventListener("visibilitychange", pull);
      window.removeEventListener("focus", pull);
    };
  }, [storageKey, rulesSignature, activeProfileId]);
  useEffect(() => {
    worker.current = new Worker("/js/simulation.worker.js", { type: "module" });
    worker.current.onmessage = (e) =>
      e.data.kind === "overview"
        ? setOverviewAdvice(e.data)
        : setAdvice(e.data);
    return () => worker.current.terminate();
  }, []);
  useEffect(() => {
    if (!player) return setAdvice(null);
    worker.current.postMessage({
      player,
      owner: userTeamIndex,
      mine: state.teams[userTeamIndex],
      teams: state.teams,
      remaining: data.players.filter((p) => !state.assigned[playerIdKey(p.id)]),
      assigned: state.assigned,
      history: workerHistory,
      rules: activeRules,
    });
  }, [player, state, data, rulesSignature, userTeamIndex]);
  useEffect(() => {
    worker.current.postMessage({
      mode: "overview",
      owner: userTeamIndex,
      mine: state.teams[userTeamIndex],
      teams: state.teams,
      remaining: data.players.filter((p) => !state.assigned[playerIdKey(p.id)]),
      assigned: state.assigned,
      history: workerHistory,
      rules: activeRules,
    });
  }, [state, data, rulesSignature, userTeamIndex]);
  const activeRole = activeNominationRole(state.teams, activeRules);
  const choices = data.players
    .filter(
      (p) =>
        !state.assigned[playerIdKey(p.id)] &&
        (!activeRole || p.ruolo === activeRole) &&
        query.length >= 2 &&
        p.nome.toLowerCase().includes(query.toLowerCase()),
    )
    .slice(0, 7);
  const selectPlayer = (candidate) => {
    if (activeRole && candidate.ruolo !== activeRole) {
      setMessage(`In questa fase puoi chiamare solo ${ROLE_LABELS[activeRole].toLowerCase()}.`);
      return setMessageType("error");
    }
    setPlayer(candidate);
    setQuery(candidate.nome);
    setPrice("");
    setSuggestionsOpen(false);
    setMessage(`Hai selezionato ${candidate.nome}. Scegli squadra e prezzo.`);
    setMessageType("info");
  };
  const remainingPlayers = data.players.filter(
    (candidate) => !state.assigned[playerIdKey(candidate.id)],
  );
  const mine = state.teams[userTeamIndex];
  const liveTargets =
    overviewAdvice?.targets?.length > 0
      ? overviewAdvice.targets
      : fallbackBuyTargets({
          pool: remainingPlayers,
          needs: slotsLeft(mine, activeRules),
          phaseRole: activeRole,
          contribution: projectedContribution,
          sourceFvm,
          credits: mine.credits,
          startingCredits: activeRules.startingCredits,
          reserve: activeRules.auction.reserve,
          minPrice: activeRules.auction.minPrice,
          roleBudgetPercentages: activeRules.auction.roleBudgetPercentages,
        });
  const overviewForUi = overviewAdvice
    ? { ...overviewAdvice, targets: liveTargets }
    : null;
  const assign = () => {
    const value = Number(price),
      team = state.teams[owner];
    if (!player) return;
    if (state.assigned[playerIdKey(player.id)]) {
      setMessage(`${player.nome} risulta già assegnato.`);
      return setMessageType("error");
    }
    if (activeRole && player.ruolo !== activeRole) {
      setMessage(`In questa fase puoi assegnare solo ${ROLE_LABELS[activeRole].toLowerCase()}.`);
      return setMessageType("error");
    }
    if (!Number.isInteger(value) || value < activeRules.auction.minPrice) {
      setMessage(
        `Inserisci un prezzo intero di almeno ${activeRules.auction.minPrice} crediti.`,
      );
      return setMessageType("error");
    }
    if (
      (value - activeRules.auction.minPrice) %
      activeRules.auction.increment
    ) {
      setMessage(
        `Il prezzo deve salire di ${activeRules.auction.increment} crediti a partire da ${activeRules.auction.minPrice}.`,
      );
      return setMessageType("error");
    }
    const legalMax = legalMaxBid(team, activeRules);
    if (value > legalMax) {
      setMessage(
        `${team.name} può spendere al massimo ${legalMax} crediti: deve conservarne ${Math.max(0, Object.values(slotsLeft(team, activeRules)).reduce((sum, count) => sum + count, 0) - 1) * activeRules.auction.reserve} per completare la rosa.`,
      );
      return setMessageType("error");
    }
    if (slotsLeft(team, activeRules)[player.ruolo] < 1) {
      setMessage(
        `${team.name} non ha piu posti per ${(ROLE_LABELS[player.ruolo] || player.ruolo).toLowerCase()}.`,
      );
      return setMessageType("error");
    }
    skipPersist.current = true;
    setState((s) => ({
      ...s,
      teams: s.teams.map((t, i) =>
        i === owner
          ? { ...t, credits: t.credits - value, roster: [...t.roster, player] }
          : t,
      ),
      assigned: {
        ...s.assigned,
        [playerIdKey(player.id)]: { owner, price: value },
      },
      history: [...s.history, { playerId: player.id, owner, price: value, identity: playerIdentity(player) }],
      undone: [],
    }));
    applyAuctionEvent(activeProfileId, {
      type: "assign",
      playerId: player.id,
      owner,
      price: value,
      player_name: player.nome,
      identity: playerIdentity(player),
    })
      .then((payload) => {
        if (!applyServerAuction(payload)) rememberRevision(payload);
      })
      .catch((error) => {
        if (!handleAuctionConflict(error)) {
          setMessage(error.message || "Non sono riuscito a salvare l'assegnazione.");
          setMessageType("error");
        }
      });
    setMessage(`${player.nome} assegnato a ${team.name} per ${value} crediti.`);
    setMessageType("success");
    setPlayer(null);
    setQuery("");
    setPrice("");
  };
  const undo = () => {
    const last = state.history.at(-1);
    if (!last) return;
    skipPersist.current = true;
    setState((s) => {
      const assigned = { ...s.assigned };
      delete assigned[playerIdKey(last.playerId)];
      return {
        ...s,
        assigned,
        history: s.history.slice(0, -1),
        undone: [...(s.undone || []), last],
        teams: s.teams.map((t, i) =>
          i === last.owner
            ? {
                ...t,
                credits: t.credits + last.price,
                roster: t.roster.filter(
                  (p) => playerIdKey(p.id) !== playerIdKey(last.playerId),
                ),
              }
            : t,
        ),
      };
    });
    applyAuctionEvent(activeProfileId, { type: "undo" })
      .then((payload) => {
        if (!applyServerAuction(payload)) rememberRevision(payload);
      })
      .catch((error) => {
        if (!handleAuctionConflict(error)) {
          setMessage(error.message || "Non sono riuscito ad annullare l'assegnazione.");
          setMessageType("error");
        }
      });
    setMessage(
      `Annullata l'assegnazione di ${data.players.find((p) => playerIdKey(p.id) === playerIdKey(last.playerId))?.nome || "giocatore"}.`,
    );
    setMessageType("info");
  };
  const redo = () => {
    const last = state.undone?.at(-1);
    if (!last) return;
    const team = state.teams[last.owner];
    const restoredPlayer = data.players.find(
      (p) => playerIdKey(p.id) === playerIdKey(last.playerId),
    );
    if (
      !restoredPlayer ||
      state.assigned[playerIdKey(last.playerId)] ||
      slotsLeft(team, activeRules)[restoredPlayer.ruolo] < 1 ||
      !isValidBid(last.price, team, activeRules)
    ) {
      setMessage(
        "Non posso ripristinare l'operazione: budget o slot sono cambiati.",
      );
      return setMessageType("error");
    }
    skipPersist.current = true;
    setState((s) => ({
      ...s,
      teams: s.teams.map((t, i) =>
        i === last.owner
          ? {
              ...t,
              credits: t.credits - last.price,
              roster: [...t.roster, restoredPlayer],
            }
          : t,
      ),
      assigned: {
        ...s.assigned,
        [playerIdKey(last.playerId)]: { owner: last.owner, price: last.price },
      },
      history: [...s.history, last],
      undone: s.undone.slice(0, -1),
    }));
    applyAuctionEvent(activeProfileId, { type: "redo" })
      .then((payload) => {
        if (!applyServerAuction(payload)) rememberRevision(payload);
      })
      .catch((error) => {
        if (!handleAuctionConflict(error)) {
          setMessage(error.message || "Non sono riuscito a ripristinare l'assegnazione.");
          setMessageType("error");
        }
      });
    setMessage(`Ripristinata l'assegnazione di ${restoredPlayer.nome}.`);
    setMessageType("success");
  };
  const flushAuction = () => {
    if (
      !window.confirm(
        "Vuoi cancellare tutta l'asta salvata? L'operazione non può essere annullata.",
      )
    )
      return;
    setAuctionStatus("valid");
    setUnresolved([]);
    setState(emptyAuction(activeRules));
    setPlayer(null);
    setQuery("");
    setPrice("");
    setSuggestionsOpen(false);
    setMessage("Asta azzerata. Puoi impostare di nuovo i crediti iniziali.");
    setMessageType("success");
  };
  const canSetStartingCredits =
    state.history.length === 0 && !state.undone?.length;
  const selectedLegalMax = legalMaxBid(state.teams[owner], activeRules);
  const updateStartingCredits = (teamIndex, value) => {
    const credits = Number(value);
    if (!Number.isInteger(credits) || credits < 25) return;
    setState((s) => ({
      ...s,
      teams: s.teams.map((team, index) =>
        index === teamIndex
          ? { ...team, startingCredits: credits, credits }
          : team,
      ),
    }));
  };
  return (
    <section className="data-view auction">
      <div className="view-heading">
        <span className="eyebrow">ASTA</span>
        <h1>Asta live</h1>
        <p>
          Un passaggio alla volta: scegli il giocatore, indica chi lo compra e
          conferma il prezzo. L'asta è condivisa con chi sta in questa lega: si aggiorna
          da sola su entrambi i dispositivi.
        </p>
      </div>
      <div className="auction-owner">
        <label htmlFor="auction-user-team">La mia squadra</label>
        <select
          id="auction-user-team"
          value={userTeamIndex}
          onChange={(e) => {
            const nextIndex = Number(e.target.value);
            setUserTeamIndex(nextIndex);
            setOwner(nextIndex);
          }}
        >
          {state.teams.map((team, index) => (
            <option value={index} key={index}>
              {team.name}
            </option>
          ))}
        </select>
        <small>Usata per consigli, budget e riepilogo.</small>
      </div>
      <section className="auction-summary" aria-label="Stato della mia squadra">
        <div>
          <span>Crediti rimasti</span>
          <strong>{state.teams[userTeamIndex].credits}</strong>
          <small>per la tua squadra</small>
        </div>
        <div>
          <span>Giocatori presi</span>
          <strong>
            {state.teams[userTeamIndex].roster.length} /{" "}
            {Object.values(activeRules.rosterSlots).reduce(
              (sum, count) => sum + count,
              0,
            )}
          </strong>
          <small>
            {Object.entries(slotsLeft(state.teams[userTeamIndex], activeRules))
              .map(([role, count]) => `${role}${count}`)
              .join(" ")}{" "}
            posti
          </small>
        </div>
        <div>
          <span>Ultima azione</span>
          <strong>
            {state.history.length
              ? data.players.find(
                  (p) =>
                    playerIdKey(p.id) ===
                    playerIdKey(state.history.at(-1).playerId),
                )?.nome || "Giocatore"
              : "Nessuna"}
          </strong>
          <small>
            {state.history.length
              ? `${state.history.at(-1).price} crediti${lastEditor ? ` · ${lastEditor}` : ""}`
              : "Pronto per iniziare"}
          </small>
        </div>
      </section>
      <AuctionOverview
        overview={overviewForUi}
        onSelectPlayer={selectPlayer}
        players={data.players}
      />
      {auctionStatus === "recovered" ? (
        <section className="auction-status auction-recovery" role="status">
          <strong>Asta ripristinata con verifiche</strong>
          <p>
            {unresolved.length} assegnazion
            {unresolved.length === 1 ? "e richiede" : "i richiedono"} una verifica
            dopo l'aggiornamento del listone. Le altre sono state mantenute
            {unresolved[0]?.name ? `: ${unresolved.map((item) => item.name).join(", ")}` : ""}.
          </p>
        </section>
      ) : null}
      {auctionStatus === "incompatible" ? (
        <section className="auction-status error" role="status">
          <strong>Asta non compatibile</strong>
          <p>
            Lo stato salvato non è compatibile con il dataset o le regole correnti.
            Le assegnazioni non sono state caricate.
          </p>
        </section>
      ) : null}
      <p
        className={`auction-status ${messageType}`}
        role="status"
        aria-live="polite"
      >
        {message}
      </p>
      {activeRole && (
        <p className="auction-status info" role="status">
          Fase attiva: {ROLE_LABELS[activeRole]}. Completa i posti di questo ruolo in tutte le rose per passare al successivo.
        </p>
      )}
      <div className="auction-bar">
        <div
          className="auction-search"
          onBlur={(e) => {
            if (!e.currentTarget.contains(e.relatedTarget))
              setSuggestionsOpen(false);
          }}
        >
          <label htmlFor="auction-player">Giocatore in asta</label>
          <input
            id="auction-player"
            value={query}
            onChange={(e) => {
              setQuery(e.target.value);
              if (player && activeRole && player.ruolo !== activeRole) setPlayer(null);
              setSuggestionsOpen(true);
            }}
            onFocus={() => setSuggestionsOpen(true)}
            onKeyDown={(e) => e.key === "Escape" && setSuggestionsOpen(false)}
            placeholder="Scrivi almeno 2 lettere"
            autoComplete="off"
            aria-describedby="auction-results"
          />
          {suggestionsOpen && query.length >= 2 && (
            <div className="auction-results" id="auction-results">
              <span>
                {choices.length
                  ? `${choices.length} giocatori trovati`
                  : "Nessun giocatore disponibile"}
              </span>
              {choices.map((p) => (
                <button
                  key={p.id}
                  onClick={() => selectPlayer(p)}
                  aria-label={`Seleziona ${p.nome}, ${p.ruolo}, ${p.squadra}`}
                >
                  <i className={"role " + p.ruolo}>{p.ruolo}</i>
                  <b>{p.nome}</b>
                  <small>
                    {p.squadra} · {p.fvm_scaled}
                  </small>
                </button>
              ))}
            </div>
          )}
        </div>
        <div className="auction-history">
          <button onClick={undo} disabled={!state.history.length}>
            Annulla ultima
          </button>
          <button onClick={redo} disabled={!state.undone?.length}>
            Ripristina
          </button>
          <button className="flush" onClick={flushAuction}>
            Flush asta
          </button>
        </div>
      </div>
      {player && (
        <section className="auction-advice">
          <div>
            <span className={"role " + player.ruolo}>{player.ruolo}</span>
            <h2>{player.nome}</h2>
            <p>
              {player.squadra} · {formatTier(player.guida_asta_fascia)}
            </p>
          </div>
          <div>
            <span>Prezzo max consigliato</span>
            <strong>{advice?.maxBid ?? "..."}</strong>
            <small>{advice?.utility || "Calcolo in corso"}</small>
          </div>
          <label className="auction-field auction-field--reserved-help">
            Squadra acquirente
            <select value={owner} onChange={(e) => setOwner(+e.target.value)}>
              {state.teams.map((t, i) => (
                <option value={i} key={i}>
                  {t.name} · {t.credits} cr.
                </option>
              ))}
            </select>
          </label>
          <label className="auction-field">
            Prezzo di acquisto (crediti)
            <input
              value={price}
              type="number"
              min={activeRules.auction.minPrice}
              max={selectedLegalMax}
              step={activeRules.auction.increment}
              onChange={(e) => setPrice(e.target.value)}
              onKeyDown={(e) => e.key === "Enter" && assign()}
              placeholder="Prezzo"
              inputMode="numeric"
            />
            <small className="field-help">
              Massimo consentito: {selectedLegalMax}
            </small>
          </label>
          <div className="auction-actions">
            <button onClick={assign}>Conferma assegnazione</button>
            <button className="secondary" onClick={() => openPlayer(player)}>
              Vedi scheda
            </button>
            <button
              className="secondary"
              onClick={() => {
                setPlayer(null);
                setQuery("");
                setPrice("");
                setSuggestionsOpen(false);
                setMessage("Selezione annullata.");
                setMessageType("info");
              }}
            >
              Annulla
            </button>
          </div>
        </section>
      )}
      {player && advice && <AuctionStrategy advice={advice} />}
      <div className="auction-teams">
        {state.teams.map((team, i) => {
          const left = slotsLeft(team, activeRules),
            max = legalMaxBid(team, activeRules);
          return (
            <article key={i}>
              <label>
                Nome squadra
                <input
                  aria-label={`Nome squadra ${i + 1}`}
                  value={team.name}
                  onChange={(e) =>
                    setState((s) => ({
                      ...s,
                      teams: s.teams.map((t, j) =>
                        j === i ? { ...t, name: e.target.value } : t,
                      ),
                    }))
                  }
                />
              </label>
              {canSetStartingCredits ? (
                <label className="starting-credits">
                  Crediti iniziali
                  <input
                    type="number"
                    min="25"
                    step="1"
                    value={team.credits}
                    onChange={(e) => updateStartingCredits(i, e.target.value)}
                  />
                </label>
              ) : (
                <strong>
                  {team.credits}
                  <small> crediti rimasti</small>
                </strong>
              )}
              <p>
                Max bid {max} · P{left.P} D{left.D} C{left.C} A{left.A}
              </p>
              {team.roster.length ? (
                team.roster.map((p) => (
                  <button key={p.id} onClick={() => openPlayer(p)}>
                    <i className={"role " + p.ruolo}>{p.ruolo}</i>
                    {p.nome}
                    <em>{state.assigned[playerIdKey(p.id)]?.price}</em>
                  </button>
                ))
              ) : (
                <span className="empty-roster">Nessun giocatore</span>
              )}
            </article>
          );
        })}
      </div>
    </section>
  );
}

render(<App />, document.getElementById("root"));
