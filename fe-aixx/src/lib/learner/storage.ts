// Learner (student) session storage for the bearer-token learner APIs.
// Separate from the admin session (`auth_token`, see src/lib/api.ts).

export const LEARNER_TOKEN_KEY = "aixx_learner_token";

// Keys written by the old uuid-based student / certificate flow.
const LEGACY_KEYS = ["aixx_student_token", "aixx_certificate_token"];
const LEGACY_PREFIX = "aixx_candidate_";

// localStorage is missing during server rendering and can throw (e.g. blocked storage).
function storage(): Storage | null {
  if (typeof window === "undefined") return null;
  try {
    return window.localStorage;
  } catch {
    return null;
  }
}

export function getLearnerToken(): string | null {
  return storage()?.getItem(LEARNER_TOKEN_KEY) || null;
}

export function setLearnerToken(token: string): void {
  storage()?.setItem(LEARNER_TOKEN_KEY, token);
}

export function clearLearnerToken(): void {
  storage()?.removeItem(LEARNER_TOKEN_KEY);
}

/** Removes aixx_student_token, aixx_certificate_token and every aixx_candidate_* key. */
export function clearLegacyLearnerKeys(): void {
  const store = storage();
  if (!store) return;

  const keys: string[] = [];
  for (let i = 0; i < store.length; i++) {
    const key = store.key(i);
    if (key && (LEGACY_KEYS.includes(key) || key.startsWith(LEGACY_PREFIX))) {
      keys.push(key);
    }
  }
  keys.forEach((key) => store.removeItem(key));
}
