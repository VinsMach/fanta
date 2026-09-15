const playerId = (player) =>
  player?.id == null ? null : String(player.id);

const openSlots = (needs) =>
  Object.values(needs).reduce((sum, count) => sum + Math.max(0, count), 0);

const nextRole = (order, needs) =>
  order.find((role) => (needs[role] || 0) > 0) || null;

/**
 * Named live buys for the roster still being built.
 * Fills remaining slots in role-priority order, preferring affordable names.
 */
export const liveBuyTargets = ({
  pool,
  needs,
  roleOrder,
  contribution,
  costFor,
  credits,
  reserve = 1,
  minPrice = 1,
  bidCaps = {},
  limit = 8,
} = {}) => {
  const remainingNeeds = Object.fromEntries(
    Object.entries(needs || {}).map(([role, count]) => [
      role,
      Math.max(0, Number(count) || 0),
    ]),
  );
  const remainingPool = Array.isArray(pool) ? pool.slice() : [];
  const taken = new Set();
  let remainingCredits = Math.max(0, Math.floor(Number(credits) || 0));
  const targets = [];
  const order = (roleOrder || []).filter((role) => remainingNeeds[role] > 0);

  while (targets.length < limit) {
    const role = nextRole(order, remainingNeeds);
    if (!role) break;
    const slotsAfter = openSlots(remainingNeeds) - 1;
    const legalMax = Math.max(0, remainingCredits - Math.max(0, slotsAfter) * reserve);
    const cap = Math.max(
      0,
      Math.min(legalMax, Number(bidCaps[role] ?? legalMax)),
    );
    const ranked = remainingPool
      .filter((player) => player?.ruolo === role && !taken.has(playerId(player)))
      .sort(
        (left, right) =>
          contribution(right) - contribution(left) ||
          costFor(left) - costFor(right),
      );
    const affordable = ranked.find(
      (player) => cap >= minPrice && costFor(player) <= cap,
    );
    const pick = affordable || ranked[0];
    if (!pick) {
      remainingNeeds[role] = 0;
      continue;
    }
    const id = playerId(pick);
    taken.add(id);
    remainingNeeds[role] -= 1;
    const estimatedCost = Math.max(1, Math.round(Number(costFor(pick)) || 1));
    const canBuy = Boolean(affordable);
    if (canBuy) remainingCredits = Math.max(0, remainingCredits - estimatedCost);
    targets.push({
      id: pick.id,
      name: pick.nome,
      team: pick.squadra || pick.team_id || "",
      role,
      estimatedCost,
      projectedValue: Math.round(Number(contribution(pick)) || 0),
      affordable: canBuy,
      reason: canBuy
        ? `Copre uno slot ${role} rimasto.`
        : `Priorità ${role}, ma la stima supera il massimo attuale (${cap}).`,
    });
  }
  return targets;
};

/**
 * Named live buys when the worker list is missing or empty.
 * Costs are scaled from listone FVM onto the league budget.
 */
export const fallbackBuyTargets = ({
  pool,
  needs,
  phaseRole,
  contribution,
  sourceFvm,
  credits,
  startingCredits,
  reserve = 1,
  minPrice = 1,
  roleBudgetPercentages = {},
} = {}) => {
  const budget = Math.max(1, Number(startingCredits) || Number(credits) || 1);
  const roleOrder = (phaseRole ? [phaseRole] : Object.keys(needs || {})).filter(
    (role) => (needs?.[role] || 0) > 0,
  );
  const bidCaps = Object.fromEntries(
    Object.keys(needs || {}).map((role) => [
      role,
      Math.max(
        minPrice,
        Math.floor((budget * Number(roleBudgetPercentages[role] || 0)) / 100),
      ),
    ]),
  );
  return liveBuyTargets({
    pool,
    needs,
    roleOrder,
    contribution,
    costFor: (player) =>
      Math.max(1, Math.round((Number(sourceFvm(player)) || 1) * (budget / 1000))),
    credits,
    reserve,
    minPrice,
    bidCaps,
  });
};
