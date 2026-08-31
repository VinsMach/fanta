import { apiUrl } from "./profile-client.js";

export class UpdateClientError extends Error {
  constructor(code, message, { status, cause } = {}) {
    super(message, cause ? { cause } : undefined);
    this.name = "UpdateClientError";
    this.code = code;
    this.status = status;
  }
}

export const sosFantaFormationsUrl = (season) => {
  const match = String(season || "").trim().match(/^(\d{4})\/(\d{2}|\d{4})$/);
  if (!match) return "";
  const start = Number(match[1]);
  const end = Number(match[2].length === 2 ? `${match[1].slice(0, 2)}${match[2]}` : match[2]);
  if (end !== start + 1) return "";
  return `https://www.sosfanta.com/asta-fantacalcio/seriea-tutte-formazioni-tipo-fantacalcio-${start}-${end}-asta-consigli-chi-prendere/`;
};

const updateRequest = async (action, profile, { apiBase = "", fetchImpl = globalThis.fetch, contentHash = "" } = {}) => {
  if (typeof fetchImpl !== "function") throw new UpdateClientError("fetch_unavailable", "Fetch non è disponibile.");
  let response;
  try {
    response = await fetchImpl(apiUrl(`/api/updates/sosfanta-formations/${action}`, apiBase), {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ profile, content_hash: contentHash }),
    });
  } catch (cause) {
    throw new UpdateClientError("network_error", "La richiesta non è andata a buon fine.", { cause });
  }
  let payload;
  try {
    payload = await response.json();
  } catch (cause) {
    throw new UpdateClientError("invalid_response", "Il server ha restituito un JSON non valido.", { status: response.status, cause });
  }
  if (!response.ok) {
    throw new UpdateClientError(
      payload.error?.code || "request_failed",
      payload.error?.message || `Richiesta fallita con stato ${response.status}.`,
      { status: response.status },
    );
  }
  return payload;
};

export const checkSosFantaFormations = (profile, options) => updateRequest("check", profile, options);
export const getSosFantaFormationStatus = (profile, options) => updateRequest("status", profile, options);
export const acceptSosFantaFormations = (profile, options) =>
  updateRequest("accept", profile, options);

export const updateStateLabel = (state) =>
  ({
    never_checked: "Non ancora verificato",
    baseline_missing: "Riferimento iniziale da salvare",
    unchanged: "Nessun aggiornamento",
    changed: "Aggiornamenti disponibili",
  })[state] || "Non ancora verificato";
