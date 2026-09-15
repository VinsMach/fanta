import test from "node:test";
import assert from "node:assert/strict";
import { fallbackBuyTargets, liveBuyTargets } from "./auction-targets.js";

const player = (id, ruolo, value, cost, name = `P${id}`) => ({
  id,
  ruolo,
  nome: name,
  squadra: "Roma",
  value,
  cost,
});
const contribution = (item) => item.value;
const costFor = (item) => item.cost;

test("names the best remaining players for open roster slots", () => {
  const targets = liveBuyTargets({
    pool: [
      player(1, "P", 80, 20, "Primo"),
      player(2, "P", 50, 8, "Secondo"),
      player(3, "A", 90, 40, "Punta"),
      player(4, "A", 40, 10, "Riserva"),
    ],
    needs: { P: 1, A: 1 },
    roleOrder: ["P", "A"],
    contribution,
    costFor,
    credits: 100,
    reserve: 1,
    minPrice: 1,
    bidCaps: { P: 80, A: 80 },
  });

  assert.deepEqual(
    targets.map((item) => item.name),
    ["Primo", "Punta"],
  );
  assert.equal(targets[0].role, "P");
  assert.equal(targets[1].affordable, true);
});

test("stays inside the active nomination role", () => {
  const targets = liveBuyTargets({
    pool: [
      player(1, "P", 10, 4, "Portiere"),
      player(3, "A", 90, 4, "Punta"),
    ],
    needs: { P: 1, A: 1 },
    roleOrder: ["P"],
    contribution,
    costFor,
    credits: 20,
    reserve: 1,
  });

  assert.deepEqual(
    targets.map((item) => item.name),
    ["Portiere"],
  );
});

test("still names a stretch target when the estimate exceeds the current cap", () => {
  const targets = liveBuyTargets({
    pool: [player(1, "A", 90, 80, "Caro")],
    needs: { A: 1 },
    roleOrder: ["A"],
    contribution,
    costFor,
    credits: 20,
    reserve: 1,
    minPrice: 1,
    bidCaps: { A: 10 },
  });

  assert.equal(targets[0].name, "Caro");
  assert.equal(targets[0].affordable, false);
  assert.match(targets[0].reason, /supera/);
});

test("returns no names when the roster is already complete", () => {
  const targets = liveBuyTargets({
    pool: [player(1, "A", 90, 10, "Punta")],
    needs: { P: 0, A: 0 },
    roleOrder: ["P", "A"],
    contribution,
    costFor,
    credits: 100,
  });

  assert.deepEqual(targets, []);
});

test("fallback names players scaled onto a 500-credit budget", () => {
  const targets = fallbackBuyTargets({
    pool: [
      { id: 1, ruolo: "A", nome: "Punta", squadra: "Roma", fvm: 80 },
      { id: 2, ruolo: "P", nome: "Portiere", squadra: "Roma", fvm: 20 },
    ],
    needs: { P: 1, A: 1 },
    contribution: (item) => (item.ruolo === "A" ? 90 : 40),
    sourceFvm: (item) => item.fvm,
    credits: 500,
    startingCredits: 500,
    reserve: 1,
    minPrice: 1,
    roleBudgetPercentages: { P: 7, A: 50 },
  });

  assert.ok(targets.length >= 1);
  assert.equal(targets.some((item) => item.name === "Portiere" || item.name === "Punta"), true);
});
