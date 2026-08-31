export const PLAYER_INJURIES_VERSION = 1;

export const playerInjuriesStorageKey = (profileId, workspaceId) =>
  `astario-player-injuries-v${PLAYER_INJURIES_VERSION}:${workspaceId || "sala"}:${encodeURIComponent(profileId || "default")}`;

export const normalizePlayerInjuries = (raw) => {
  if (!raw || typeof raw !== "object" || Array.isArray(raw)) return {};
  return Object.fromEntries(
    Object.entries(raw).filter(([id, injured]) => /^\d+$/.test(id) && injured === true),
  );
};

export const isPlayerInjured = (injuries, playerId) =>
  injuries?.[String(playerId)] === true;

export const withPlayerInjury = (injuries, playerId, injured) => {
  const key = String(playerId);
  if (!/^\d+$/.test(key)) return normalizePlayerInjuries(injuries);
  const next = { ...normalizePlayerInjuries(injuries) };
  if (injured === true) next[key] = true;
  else delete next[key];
  return next;
};

export const loadPlayerInjuries = (profileId, workspaceId) => {
  try {
    return normalizePlayerInjuries(
      JSON.parse(localStorage.getItem(playerInjuriesStorageKey(profileId, workspaceId)) || "null"),
    );
  } catch {
    return {};
  }
};

export const savePlayerInjuries = (profileId, injuries, workspaceId) => {
  try {
    localStorage.setItem(
      playerInjuriesStorageKey(profileId, workspaceId),
      JSON.stringify(normalizePlayerInjuries(injuries)),
    );
    return true;
  } catch {
    return false;
  }
};
