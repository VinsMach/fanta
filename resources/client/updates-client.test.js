import test from "node:test";
import assert from "node:assert/strict";
import {
  checkSosFantaFormations,
  sosFantaFormationsUrl,
  updateStateLabel,
} from "./updates-client.js";

test("builds the exact season-aware SOS Fanta formations URL", () => {
  assert.equal(
    sosFantaFormationsUrl("2026/27"),
    "https://www.sosfanta.com/asta-fantacalcio/seriea-tutte-formazioni-tipo-fantacalcio-2026-2027-asta-consigli-chi-prendere/",
  );
  assert.equal(sosFantaFormationsUrl("2026/2027"), sosFantaFormationsUrl("2026/27"));
  assert.equal(sosFantaFormationsUrl("2026/28"), "");
  assert.equal(sosFantaFormationsUrl("invalid"), "");
});

test("uses the SOS Fanta formations provider endpoint", async () => {
  let requestUrl;
  const fetchImpl = async (url) => {
    requestUrl = url;
    return { ok: true, status: 200, json: async () => ({ state: "unchanged" }) };
  };
  await checkSosFantaFormations({ profile_id: "league" }, { fetchImpl });
  assert.equal(requestUrl, "/api/updates/sosfanta-formations/check");
});

test("labels formation update states in Italian", () => {
  assert.equal(updateStateLabel("changed"), "Aggiornamenti disponibili");
  assert.equal(updateStateLabel("never_checked"), "Non ancora verificato");
});
