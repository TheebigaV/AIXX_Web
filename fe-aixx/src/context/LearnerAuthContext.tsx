"use client";

import axios from "axios";
import { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState } from "react";
import type { ReactNode } from "react";
import * as learnerAuth from "@/lib/learner/auth";
import { clearLearnerToken, getLearnerToken, LEARNER_TOKEN_KEY, setLearnerToken } from "@/lib/learner/storage";
import type { AuthSuccessResponse, LearnerProfile, LoginPayload, MeResponse } from "@/types/learner";

// Holds the signed-in learner (student) for the learner APIs. Separate from the admin
// AuthContext. Not mounted yet: wrap the learner pages in <LearnerAuthProvider> to use it.

interface LearnerAuthContextValue {
  /** The signed-in learner's profile, or null when signed out. */
  learner: LearnerProfile | null;
  /** Full GET /api/me response (profile, entitlements, aiks), or null. */
  me: MeResponse | null;
  /** True until the first session check finishes, and while refresh() runs without a learner. */
  loading: boolean;
  isAuthenticated: boolean;
  /** Signs in with email + password. Throws the API error (use parseApiError / verificationRequired). */
  login: (payload: LoginPayload) => Promise<AuthSuccessResponse>;
  /** Revokes the token on the server (best effort) and clears the session in every tab. */
  logout: () => Promise<void>;
  /** Reloads GET /api/me. Returns the profile, or null when signed out / the token is invalid. */
  refresh: () => Promise<LearnerProfile | null>;
  /** Stores a token from login / verify-otp and loads the learner. */
  startSession: (token: string, learner?: LearnerProfile) => Promise<LearnerProfile | null>;
  /** Replaces the learner in memory, e.g. after PUT /api/me. */
  setLearner: (learner: LearnerProfile | null) => void;
}

const LearnerAuthContext = createContext<LearnerAuthContextValue | null>(null);

export function LearnerAuthProvider({ children }: { children: ReactNode }) {
  const [learner, setLearnerState] = useState<LearnerProfile | null>(null);
  const [me, setMe] = useState<MeResponse | null>(null);
  const [loading, setLoading] = useState(true);
  // Only the latest refresh() may update state (a slower, older one must not overwrite it).
  const requestId = useRef(0);

  const clearSession = useCallback(() => {
    requestId.current++;
    setLearnerState(null);
    setMe(null);
    setLoading(false);
  }, []);

  const refresh = useCallback(async (): Promise<LearnerProfile | null> => {
    const id = ++requestId.current;

    if (!getLearnerToken()) {
      setLearnerState(null);
      setMe(null);
      setLoading(false);
      return null;
    }

    setLoading(true);
    try {
      // A stale token clears itself (api.ts) without sending a visitor on a public page to /signin.
      const data = await learnerAuth.getMe({ skipAuthRedirect: true });
      if (id !== requestId.current) return data.profile;
      setMe(data);
      setLearnerState(data.profile);
      return data.profile;
    } catch (error) {
      if (id !== requestId.current) return null;
      if (axios.isAxiosError(error) && error.response?.status === 401) {
        setLearnerState(null);
        setMe(null);
        return null;
      }
      // Network / server error: keep whatever we had rather than signing the learner out.
      return null;
    } finally {
      if (id === requestId.current) setLoading(false);
    }
  }, []);

  const startSession = useCallback(
    async (token: string, profile?: LearnerProfile) => {
      setLearnerToken(token);
      if (profile) setLearnerState(profile);
      return refresh();
    },
    [refresh]
  );

  const login = useCallback(
    async (payload: LoginPayload) => {
      const response = await learnerAuth.login(payload);
      await startSession(response.token, response.student);
      return response;
    },
    [startSession]
  );

  const logout = useCallback(async () => {
    try {
      if (getLearnerToken()) await learnerAuth.logout();
    } catch {
      // Already invalid or offline: the local session is cleared anyway.
    } finally {
      clearLearnerToken();
      clearSession();
    }
  }, [clearSession]);

  const setLearner = useCallback((profile: LearnerProfile | null) => {
    setLearnerState(profile);
    setMe((current) => (current && profile ? { ...current, profile } : profile ? current : null));
  }, []);

  // Load the learner once on mount when a token exists.
  useEffect(() => {
    refresh();
  }, [refresh]);

  // Keep tabs in sync: login, logout or an expired token in another tab updates this one.
  useEffect(() => {
    const onStorage = (event: StorageEvent) => {
      if (event.key !== null && event.key !== LEARNER_TOKEN_KEY) return;
      if (getLearnerToken()) {
        refresh();
      } else {
        clearSession();
      }
    };
    window.addEventListener("storage", onStorage);
    return () => window.removeEventListener("storage", onStorage);
  }, [refresh, clearSession]);

  const value = useMemo<LearnerAuthContextValue>(
    () => ({
      learner,
      me,
      loading,
      isAuthenticated: learner !== null,
      login,
      logout,
      refresh,
      startSession,
      setLearner,
    }),
    [learner, me, loading, login, logout, refresh, startSession, setLearner]
  );

  return <LearnerAuthContext.Provider value={value}>{children}</LearnerAuthContext.Provider>;
}

/** The signed-in learner and auth actions. Must be used inside <LearnerAuthProvider>. */
export function useLearnerAuth(): LearnerAuthContextValue {
  const context = useContext(LearnerAuthContext);
  if (!context) {
    throw new Error("useLearnerAuth must be used inside <LearnerAuthProvider>.");
  }
  return context;
}
