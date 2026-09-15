import { useEffect, useRef, useState } from "preact/hooks";
import {
  acceptSosFantaFormations,
  checkSosFantaFormations,
  getSosFantaFormationStatus,
  sosFantaFormationsUrl,
  updateStateLabel,
} from "./updates-client.js";

const FORMATION_AUDIT_LABELS = {
  candidates: "Candidati",
  corroborated: "Confermati",
  status_mismatch: "Stato diverso",
  missing_row: "Righe mancanti",
  unresolved_identity: "Identità irrisolte",
  duplicate_row: "Righe duplicate",
  invalid_status: "Stati non validi",
  source_structure: "Struttura fonte",
  issue_count: "Problemi",
};

const displayFormationSnapshot = (change, prefix) => {
  const formation = change?.[`${prefix}_formation`];
  const value = change?.[`${prefix}_text`];
  const text = Array.isArray(value) ? value : value == null ? [] : [String(value)];
  return [formation, ...text].filter(Boolean).join("\n\n") || "-";
};

export function FormationUpdates({ profile, apiBase = "" }) {
  const [result, setResult] = useState(null);
  const [busy, setBusy] = useState("");
  const [message, setMessage] = useState("");
  const [problem, setProblem] = useState("");
  const sequence = useRef(0);
  const season = profile?.season?.season;
  const auditSourceSignature = ["starters", "player_list"]
    .map((name) => profile?.current_sources?.find((source) => source.name === name)?.path || "")
    .join("|");
  const sourceUrl = result?.source_url || sosFantaFormationsUrl(season);
  const auditSummary = result?.audit?.summary;
  const auditSources = result?.audit?.sources || {};
  const findings = result?.audit?.findings || [];

  useEffect(() => {
    let active = true;
    const request = ++sequence.current;
    setResult(null);
    setBusy("");
    setMessage("");
    setProblem("");
    getSosFantaFormationStatus(profile, { apiBase })
      .then((next) => {
        if (active && request === sequence.current) setResult(next);
      })
      .catch(() => {});
    return () => {
      active = false;
    };
  }, [apiBase, profile?.profile_id, season, auditSourceSignature]);

  const run = async (action) => {
    const request = ++sequence.current;
    setBusy(action);
    setMessage("");
    setProblem("");
    try {
      if (action === "check") {
        const next = await checkSosFantaFormations(profile, { apiBase });
        if (request !== sequence.current) return;
        setResult(next);
        setMessage(
          next.state === "changed"
            ? `${next.change_count} formazioni modificate.`
            : "Fonte e audit CSV verificati.",
        );
      } else {
        const next = await acceptSosFantaFormations(profile, {
          apiBase,
          contentHash: result?.content_hash,
        });
        if (request !== sequence.current) return;
        setResult((current) => ({ ...current, ...next, changes: [], change_count: 0 }));
        setMessage("La versione della fonte è stata salvata come riferimento. titolari.csv non è stato modificato.");
      }
    } catch (error) {
      if (request !== sequence.current) return;
      setProblem(error?.code || "request_failed");
      setMessage(error instanceof Error ? error.message : "Operazione non completata.");
    } finally {
      if (request === sequence.current) setBusy("");
    }
  };

  return (
    <section className="data-view updates">
      <div className="view-heading">
        <span className="eyebrow">FONTI ESTERNE</span>
        <h1>Formazioni SOS Fanta</h1>
        <p>
          Confronta l'articolo delle formazioni-tipo con il tuo titolari.csv. Il controllo non modifica i file:
          rivedi le differenze e aggiorna i titolari a mano, poi rigenera il dataset.
        </p>
      </div>
      <article className="panel updates-card">
        <div className="panel-title">
          <div>
            <span className="eyebrow">SOS FANTA</span>
            <h2>Formazioni tipo</h2>
          </div>
          <span className={`status ${result?.state === "changed" ? "caution" : result?.state === "unchanged" ? "good" : "muted"}`}>
            {updateStateLabel(result?.state)}
          </span>
        </div>
        <dl className="updates-meta">
          <div>
            <dt>Stagione</dt>
            <dd>{season || "-"}</dd>
          </div>
          <div>
            <dt>Ambito</dt>
            <dd>Formazioni tipo e audit titolari.csv</dd>
          </div>
          <div>
            <dt>Ultimo controllo</dt>
            <dd>{result?.checked_at?.slice(0, 16).replace("T", " ") || "Mai"}</dd>
          </div>
        </dl>
        {sourceUrl && (
          <p className="updates-source">
            <a href={sourceUrl} target="_blank" rel="noreferrer">
              {sourceUrl}
            </a>
          </p>
        )}
        <div className="updates-actions">
          <button onClick={() => run("check")} disabled={Boolean(busy)}>
            {busy === "check" ? "Controllo in corso..." : "Controlla formazioni"}
          </button>
          {(result?.state === "baseline_missing" || result?.state === "changed") && (
            <button onClick={() => run("accept")} disabled={Boolean(busy)}>
              {result.state === "baseline_missing" ? "Salva riferimento iniziale" : "Segna fonte come acquisita"}
            </button>
          )}
        </div>
        <p className="updates-note">
          L'accettazione riconosce solo lo stato della fonte remota. titolari.csv non viene modificato automaticamente.
        </p>
        {message && (
          <p className={`auction-status ${problem ? "error" : "info"}`} role="status">
            {message}
          </p>
        )}
      </article>

      {result && result.state !== "never_checked" && (
        <article className="panel">
          <div className="panel-title">
            <h2>Stato fonte remota</h2>
            <small>{result.change_count || 0} modifiche semantiche</small>
          </div>
        </article>
      )}

      {result?.changes?.length > 0 && (
        <article className="panel">
          <div className="panel-title">
            <h2>Differenze</h2>
            <small>{result.change_count} squadre</small>
          </div>
          {result.changes.map((change, index) => (
            <div className="updates-diff" key={`${change.team}-${index}`}>
              <header>
                <strong>{change.team || "Formazione"}</strong>
                <span className="status caution">{change.change || "modificata"}</span>
              </header>
              <pre>PRIMA{"\n"}{displayFormationSnapshot(change, "old")}</pre>
              <pre>DOPO{"\n"}{displayFormationSnapshot(change, "new")}</pre>
            </div>
          ))}
        </article>
      )}

      {auditSummary && (
        <article className="panel">
          <div className="panel-title">
            <h2>Audit CSV</h2>
            <small>{auditSummary.issue_count || 0} problemi</small>
          </div>
          <div className="updates-source-meta">
            <div>
              <span>Titolari attivi</span>
              <strong>
                <code>{auditSources.starters?.path || "-"}</code>
              </strong>
            </div>
            <div>
              <span>Listone attivo</span>
              <strong>
                <code>{auditSources.player_list?.path || "-"}</code>
              </strong>
            </div>
            <div>
              <span>Versioni</span>
              <strong>
                <code>
                  {auditSources.starters?.sha256?.slice(0, 8) || "-"} /{" "}
                  {auditSources.player_list?.sha256?.slice(0, 8) || "-"}
                </code>
              </strong>
            </div>
          </div>
          <p className="updates-note">
            L'audit usa esclusivamente queste fonti attive del profilo. Per
            sostituirle carica i file in Impostazioni e salva o rigenera il
            profilo; modificare una copia con un percorso diverso non aggiorna
            l'audit.
          </p>
          <p className="updates-note">
            Nomi irrisolti (cambio squadra, estero, ceduti) non si correggono da
            questa pagina: aggiorna titolari.csv oppure identity_overrides.json,
            poi rigenera i dati.
          </p>
          <div className="metric-grid updates-metrics">
            {Object.entries(FORMATION_AUDIT_LABELS).map(([key, label]) => (
              <div className="metric" key={key}>
                <small>{label}</small>
                <strong>{auditSummary[key] || 0}</strong>
              </div>
            ))}
          </div>
          {findings.map((finding, index) => (
            <div className="updates-finding" key={`${finding.team}-${finding.issue}-${index}`}>
              <header>
                <strong>{finding.team || "Squadra non risolta"}</strong>
                <span className="status caution">{finding.issue || "problema"}</span>
              </header>
              <p>
                Stato {finding.current_status || "-"} → {finding.expected_status || "-"}
              </p>
              <p>
                Articolo {finding.source === "article" ? finding.name : "-"}
                {finding.id_fantacalcio ? ` · ID ${finding.id_fantacalcio}` : ""}
              </p>
              {(finding.current_name || finding.source === "current_csv") && (
                <p>Nome CSV {finding.current_name || finding.name}</p>
              )}
              {finding.diagnostic && <p>Diagnostica {finding.diagnostic}</p>}
              {finding.formation_text && <p>Formazione {finding.formation_text}</p>}
              {finding.ballot_text && <p>Ballottaggio {finding.ballot_text}</p>}
            </div>
          ))}
        </article>
      )}
    </section>
  );
}
