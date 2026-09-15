import test from "node:test";
import assert from "node:assert/strict";
import {
  alignAuctionCredits,
  emptyAuction,
  hydrateAuctionBoard,
  legalMaxBid,
  recoverAuction,
  rehydrateAuction,
  serializeAuction,
} from "./auction-state.js";

const rules = {
  participants: 2,
  teamNames: ["Mine", "Other"],
  startingCredits: 20,
  rosterSlots: { P: 1, A: 1 },
  auction: { minPrice: 2, increment: 2, reserve: 2 },
};
const players = [
  { id: 1, ruolo: "P" },
  { id: 2, ruolo: "A" },
];

test("rehydrates compact transactions and preserves player references", () => {
  const saved = {
    version: 2,
    teams: [
      { name: "Mine", startingCredits: 20 },
      { name: "Other", startingCredits: 20 },
    ],
    history: [{ playerId: 1, owner: 0, price: 4 }],
    undone: [],
  };
  const state = rehydrateAuction(saved, players, rules);
  assert.equal(state.teams[0].roster[0], players[0]);
  assert.deepEqual(serializeAuction(state).history[0], {
    ...saved.history[0],
    identity: { name: "", team: "", role: "P" },
  });
});

test("rejects corrupt or incompatible auction state", () => {
  assert.equal(rehydrateAuction({ version: 1 }, players, rules), null);
  assert.equal(
    rehydrateAuction(
      {
        version: 2,
        teams: [
          { name: "Mine", startingCredits: 20 },
          { name: "Other", startingCredits: 20 },
        ],
        history: [{ playerId: 99, owner: 0, price: 4 }],
      },
      players,
      rules,
    ),
    null,
  );
});

test("rehydrates an assignment when a regenerated listone changes its player ID", () => {
  const saved = {
    version: 2,
    teams: [
      { name: "Mine", startingCredits: 20 },
      { name: "Other", startingCredits: 20 },
    ],
    history: [
      {
        playerId: 1,
        owner: 0,
        price: 4,
        identity: { name: "portiere", team: "roma", role: "P" },
      },
    ],
    undone: [],
  };
  const refreshed = [
    { id: 99, nome: "Portière", squadra: "Roma", ruolo: "P" },
    players[1],
  ];
  const state = rehydrateAuction(saved, refreshed, rules);
  assert.equal(state.history[0].playerId, 99);
  assert.equal(state.teams[0].roster[0], refreshed[0]);
});

test("recovery preserves compatible assignments and reports only unresolved ones", () => {
  const saved = {
    version: 2,
    teams: [
      { name: "Mine", startingCredits: 20 },
      { name: "Other", startingCredits: 20 },
    ],
    history: [
      {
        playerId: 1,
        owner: 0,
        price: 4,
        identity: { name: "portiere", team: "roma", role: "P" },
      },
      {
        playerId: 99,
        owner: 1,
        price: 4,
        identity: { name: "ceduto", team: "torino", role: "A" },
      },
    ],
    undone: [],
  };
  const recovered = recoverAuction(saved, players, rules);
  assert.equal(rehydrateAuction(saved, players, rules), null);
  assert.equal(recovered.state.history.length, 1);
  assert.equal(recovered.unresolved.length, 1);
  const board = hydrateAuctionBoard(saved, players, rules);
  assert.equal(board.status, "recovered");
  assert.equal(board.state.history[0].playerId, 1);
  assert.equal(board.unresolved[0].name, "ceduto");
});

test("reserves credits for remaining configured slots", () => {
  assert.equal(legalMaxBid(emptyAuction(rules).teams[0], rules), 18);
});

test("rebases leftover credits when the league budget changes", () => {
  const saved = {
    version: 2,
    teams: [
      { name: "Mine", startingCredits: 1000 },
      { name: "Other", startingCredits: 1000 },
    ],
    history: [{ playerId: 1, owner: 0, price: 40 }],
    undone: [],
  };
  const board = hydrateAuctionBoard(saved, players, { ...rules, startingCredits: 500 });
  assert.equal(board.rebased, true);
  assert.equal(board.state.teams[0].startingCredits, 500);
  assert.equal(board.state.teams[0].credits, 460);
  assert.equal(board.state.teams[1].credits, 500);
  const alreadyAligned = alignAuctionCredits(board.state, { startingCredits: 500 });
  assert.equal(alreadyAligned.teams[0].credits, 460);
});
