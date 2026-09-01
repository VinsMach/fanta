import {
  exactTiePolicies,
  incompleteLineupPolicies,
  nominationPolicies,
  sourceFormats,
  supportedValues,
  tieBreakers,
} from "./league-settings-policies.js";

export const SETUP_STEPS = [
  {
    id: "league",
    title: "Lega",
    heading: "Configura la lega",
    copy: "Nome, stagione, squadre e soldi della competizione. Qui definisci chi gioca, non come spendi i crediti.",
  },
  {
    id: "rules",
    title: "Regolamento",
    heading: "Regole di gioco",
    copy: "Rosa, moduli, punteggi, classifica e meccaniche d'asta. I valori predefiniti vanno bene per molte leghe Classic: cambiali solo se il regolamento dice altrimenti.",
  },
  {
    id: "team",
    title: "La tua squadra",
    heading: "La tua squadra",
    copy: "Scegli quale squadra sei tu e come vuoi ripartire i crediti in asta. È una scelta tua, distinta dalle regole della lega.",
  },
  {
    id: "data",
    title: "Dati",
    heading: "File e generazione",
    copy: "Verifica i file della stagione. Quando sono a posto, genera il dataset e puoi partire.",
  },
];

const roles = ["P", "D", "C", "A"];

const issue = (errors, step, message) => {
  errors.push({ step, message });
};

export function validateIssues(profile) {
  const errors = [];
  const required = (value, step, label) => {
    if (!String(value ?? "").trim()) issue(errors, step, `${label} è obbligatorio.`);
  };
  const positive = (value, step, label, zero = false) => {
    if (!Number.isFinite(value) || (zero ? value < 0 : value <= 0))
      issue(
        errors,
        step,
        `${label} deve essere ${zero ? "maggiore o uguale a zero" : "maggiore di zero"}.`,
      );
  };
  required(profile.profile_id, "league", "ID profilo");
  required(profile.name, "league", "Nome del profilo");
  required(profile.season.season, "league", "Stagione");
  positive(profile.season.serie_a_matchdays, "league", "Giornate di Serie A");
  if (
    !Number.isInteger(profile.season.fantasy_start_matchday) ||
    !Number.isInteger(profile.season.fantasy_end_matchday) ||
    profile.season.fantasy_start_matchday < 1 ||
    profile.season.fantasy_start_matchday >
      profile.season.fantasy_end_matchday ||
    profile.season.fantasy_end_matchday > profile.season.serie_a_matchdays
  )
    issue(
      errors,
      "league",
      "Il calendario fantasy deve rientrare nelle giornate di Serie A.",
    );
  ["current_sources", "history_sources"].forEach((key) => {
    if (!profile[key].length)
      issue(
        errors,
        "data",
        `I dati ${key === "current_sources" ? "correnti" : "storici"} richiedono almeno una fonte.`,
      );
    profile[key].forEach((source, index) => {
      required(source.name, "data", `Nome della fonte ${index + 1}`);
      required(source.path, "data", `Percorso della fonte ${index + 1}`);
      if (!supportedValues(sourceFormats).has(source.format))
        issue(
          errors,
          "data",
          `Seleziona un formato supportato per la fonte ${index + 1}.`,
        );
    });
  });
  const teams = profile.participants.team_names.map((team) => team.trim());
  if (teams.length < 2) issue(errors, "league", "Aggiungi almeno due squadre.");
  if (teams.some((team) => !team))
    issue(errors, "league", "I nomi delle squadre non possono essere vuoti.");
  if (new Set(teams).size !== teams.length)
    issue(errors, "league", "I nomi delle squadre devono essere univoci.");
  if (!teams.includes(profile.participants.user_team))
    issue(errors, "team", "Scegli una delle squadre come tua squadra.");
  positive(profile.credits.starting, "league", "Crediti iniziali");
  positive(profile.credits.entry_fee_eur, "league", "Quota di iscrizione", true);
  roles.forEach((role) =>
    positive(profile.roster_slots[role], "rules", `Posti in rosa ${role}`),
  );
  if (!profile.formations.allowed.length)
    issue(errors, "rules", "Seleziona almeno un modulo.");
  const maximumStarters = profile.formations.allowed.reduce(
    (maximum, formation) => {
      const [D, C, A] = formation.split("-").map(Number);
      return {
        P: 1,
        D: Math.max(maximum.D, D),
        C: Math.max(maximum.C, C),
        A: Math.max(maximum.A, A),
      };
    },
    { P: 1, D: 0, C: 0, A: 0 },
  );
  roles.forEach((role) => {
    const benchSlots = profile.bench_switch.bench_roles.filter(
      (benchRole) => benchRole === role,
    ).length;
    if (profile.roster_slots[role] < maximumStarters[role] + benchSlots)
      issue(
        errors,
        "rules",
        `La rosa richiede almeno ${maximumStarters[role] + benchSlots} giocatori ${role}: ${maximumStarters[role]} titolari e ${benchSlots} riserve.`,
      );
  });
  if (
    profile.bench_switch.max_substitutions >
    profile.bench_switch.bench_roles.length
  )
    issue(
      errors,
      "rules",
      "Le sostituzioni massime non possono superare i posti in panchina.",
    );
  positive(profile.scoring.goal, "rules", "Valore del gol");
  positive(profile.scoring.assist, "rules", "Valore dell'assist", true);
  Object.entries({
    yellow_card: "L'ammonizione",
    red_card: "L'espulsione",
    own_goal: "L'autogol",
    goalkeeper_conceded_goal: "Il gol subito dal portiere",
  }).forEach(([key, label]) => {
    if (profile.scoring[key] > 0)
      issue(errors, "rules", `${label} deve essere zero o negativo.`);
  });
  positive(profile.virtual_goals.threshold, "rules", "Soglia dei gol virtuali");
  positive(profile.virtual_goals.step, "rules", "Incremento dei gol virtuali");
  positive(
    profile.defense_modifier.required_defenders,
    "rules",
    "Difensori richiesti",
  );
  const tiers = profile.defense_modifier.tiers;
  if (
    !tiers.length ||
    tiers.some((tier) => tier.minimum_average <= 0 || tier.bonus < 0) ||
    tiers.some(
      (tier, index) =>
        index && tier.minimum_average <= tiers[index - 1].minimum_average,
    )
  )
    issue(
      errors,
      "rules",
      "Le fasce difensive richiedono medie positive, univoche e crescenti, e bonus non negativi.",
    );
  if (
    profile.standings.win_points <= profile.standings.draw_points ||
    profile.standings.draw_points < profile.standings.loss_points ||
    !profile.standings.tie_breakers.length
  )
    issue(
      errors,
      "rules",
      "La classifica richiede vittoria > pareggio >= sconfitta e almeno un criterio di spareggio.",
    );
  const unsupported = (value, choices, step, label) => {
    if (!supportedValues(choices).has(value))
      issue(
        errors,
        step,
        `${label} non è supportata: seleziona una scelta disponibile.`,
      );
  };
  if (
    profile.standings.tie_breakers.some(
      (criterion) => !supportedValues(tieBreakers).has(criterion),
    ) ||
    new Set(profile.standings.tie_breakers).size !==
      profile.standings.tie_breakers.length
  )
    issue(
      errors,
      "rules",
      "I criteri di spareggio devono essere supportati e senza duplicati.",
    );
  unsupported(
    profile.standings.exact_tie_policy,
    exactTiePolicies,
    "rules",
    "La politica per la parità esatta",
  );
  unsupported(
    profile.incomplete_lineup.policy,
    incompleteLineupPolicies,
    "rules",
    "La politica per la formazione incompleta",
  );
  unsupported(
    profile.auction.nomination_policy,
    nominationPolicies,
    "rules",
    "La politica di chiamata",
  );
  if (
    !profile.payouts.prizes.length ||
    profile.payouts.prizes.some(
      (prize, index) => prize.rank !== index + 1 || prize.amount_eur < 0,
    ) ||
    profile.payouts.prizes.length > teams.length
  )
    issue(
      errors,
      "league",
      "I premi devono coprire posizioni consecutive, essere non negativi e non superare il numero di squadre.",
    );
  if (
    profile.incomplete_lineup.policy === "zero_score" &&
    profile.incomplete_lineup.score !== 0
  )
    issue(
      errors,
      "rules",
      "Le formazioni a punteggio zero devono avere punteggio 0.",
    );
  positive(profile.auction.minimum_bid, "rules", "L'offerta minima");
  positive(profile.auction.bid_increment, "rules", "Il rilancio minimo");
  positive(
    profile.auction.reserve_credits_per_open_slot,
    "rules",
    "Crediti riservati per posto libero",
    true,
  );
  const roleBudgetValues = roles.map(
    (role) => profile.auction.role_budget_percentages[role],
  );
  if (
    roleBudgetValues.some((value) => !Number.isFinite(value) || value < 0) ||
    Math.abs(roleBudgetValues.reduce((sum, value) => sum + value, 0) - 100) >
      0.001
  )
    issue(
      errors,
      "team",
      "Le percentuali di budget per ruolo devono sommare a 100%.",
    );
  if (
    !Number.isFinite(profile.auction.role_budget_flexibility_percent) ||
    profile.auction.role_budget_flexibility_percent < 0 ||
    profile.auction.role_budget_flexibility_percent > 100
  )
    issue(
      errors,
      "team",
      "La flessibilità del budget deve essere compresa tra 0% e 100%.",
    );
  return errors;
}

export const validate = (profile) =>
  validateIssues(profile).map((item) => item.message);

export const validateStep = (profile, stepId) =>
  validateIssues(profile)
    .filter((item) => item.step === stepId)
    .map((item) => item.message);

export const firstInvalidStepIndex = (profile) => {
  const issues = validateIssues(profile);
  if (!issues.length) return -1;
  return SETUP_STEPS.findIndex((step) =>
    issues.some((issueItem) => issueItem.step === step.id),
  );
};
