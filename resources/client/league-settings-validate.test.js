import test from "node:test";
import assert from "node:assert/strict";
import {
  SETUP_STEPS,
  firstInvalidStepIndex,
  validate,
  validateIssues,
  validateStep,
} from "./league-settings-validate.js";

const validProfile = (overrides = {}) => {
  const profile = {
    profile_id: "league-profile",
    name: "Lega di prova",
    season: {
      season: "2026/27",
      serie_a_matchdays: 38,
      fantasy_matchdays: 38,
      fantasy_start_matchday: 1,
      fantasy_end_matchday: 38,
    },
    current_sources: [
      { name: "player_list", path: "data/raw/listone.xlsx", format: "xlsx" },
    ],
    history_sources: [
      { name: "stats_2025_26", path: "data/raw/stats.xlsx", format: "xlsx" },
    ],
    participants: {
      team_names: ["La mia squadra", "Squadra 2"],
      user_team: "La mia squadra",
    },
    credits: { starting: 500, entry_fee_eur: 0 },
    roster_slots: { P: 3, D: 8, C: 8, A: 6 },
    formations: { allowed: ["3-4-3", "3-5-2", "4-3-3"] },
    bench_switch: {
      bench_roles: ["P", "P", "D", "D", "D", "C", "C", "C", "A", "A", "A"],
      mode: "Basic",
      max_substitutions: 3,
    },
    scoring: {
      goal: 3,
      assist: 1,
      yellow_card: -0.5,
      red_card: -1,
      own_goal: -2,
      goalkeeper_conceded_goal: -1,
    },
    virtual_goals: { threshold: 66, step: 5 },
    defense_modifier: {
      enabled: false,
      required_defenders: 4,
      tiers: [
        { minimum_average: 6, bonus: 0 },
        { minimum_average: 6.5, bonus: 1 },
        { minimum_average: 7, bonus: 3 },
      ],
    },
    standings: {
      win_points: 3,
      draw_points: 1,
      loss_points: 0,
      tie_breakers: ["goal_difference", "head_to_head", "season_fantasy_score"],
      exact_tie_policy: "shared_rank",
    },
    payouts: {
      prizes: [{ rank: 1, amount_eur: 0 }],
    },
    incomplete_lineup: { policy: "zero_score", score: 0 },
    auction: {
      minimum_bid: 1,
      bid_increment: 1,
      reserve_credits_per_open_slot: 1,
      nomination_policy: "call",
      role_budget_percentages: { P: 7, D: 18, C: 25, A: 50 },
      role_budget_flexibility_percent: 5,
    },
    ...overrides,
  };
  if (overrides.participants) {
    profile.participants = {
      team_names: ["La mia squadra", "Squadra 2"],
      user_team: "La mia squadra",
      ...overrides.participants,
    };
  }
  if (overrides.auction) {
    profile.auction = {
      minimum_bid: 1,
      bid_increment: 1,
      reserve_credits_per_open_slot: 1,
      nomination_policy: "call",
      role_budget_percentages: { P: 7, D: 18, C: 25, A: 50 },
      role_budget_flexibility_percent: 5,
      ...overrides.auction,
    };
  }
  return profile;
};

test("wizard steps keep league configuration separate from the user team", () => {
  assert.deepEqual(
    SETUP_STEPS.map((step) => step.id),
    ["league", "rules", "team", "data"],
  );
  assert.equal(validate(validProfile()).length, 0);
  assert.equal(firstInvalidStepIndex(validProfile()), -1);
});

test("an unnamed league fails the league step only", () => {
  const profile = validProfile({ name: "" });
  assert.deepEqual(validateStep(profile, "league"), [
    "Nome del profilo è obbligatorio.",
  ]);
  assert.equal(validateStep(profile, "team").length, 0);
  assert.equal(firstInvalidStepIndex(profile), 0);
});

test("choosing your team is a squad step, not a league step", () => {
  const profile = validProfile({
    participants: { user_team: "Squadra inesistente" },
  });
  assert.equal(validateStep(profile, "league").length, 0);
  assert.deepEqual(validateStep(profile, "team"), [
    "Scegli una delle squadre come tua squadra.",
  ]);
  assert.equal(SETUP_STEPS[firstInvalidStepIndex(profile)].id, "team");
});

test("role budget strategy stays on the team step", () => {
  const profile = validProfile({
    auction: { role_budget_percentages: { P: 10, D: 10, C: 10, A: 10 } },
  });
  assert.equal(validateStep(profile, "rules").length, 0);
  assert.deepEqual(validateStep(profile, "team"), [
    "Le percentuali di budget per ruolo devono sommare a 100%.",
  ]);
});

test("roster rules stay on the regolamento step", () => {
  const profile = validProfile({ formations: { allowed: [] } });
  assert.deepEqual(validateStep(profile, "rules"), [
    "Seleziona almeno un modulo.",
  ]);
  assert.equal(validateStep(profile, "league").length, 0);
  assert.equal(validateIssues(profile).every((issue) => issue.step === "rules"), true);
});
