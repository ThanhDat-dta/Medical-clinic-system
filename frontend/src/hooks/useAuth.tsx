import { useCallback, useEffect, useRef, useState, type ReactNode } from "react";
import { useQueryClient } from "@tanstack/react-query";
import {
  api,
  clearStoredSession,
  invalidatePendingRefresh,
  isAccessTokenExpired,
  isRefreshSessionRejected,
  observeSessionRefresh,
  readSession,
  refreshStoredSession,
  requireSessionLocks,
  sameSnapshot,
  sessionLocksAvailable,
  withSessionLock,
  type SessionSnapshot,
} from "../services/api";
import type { AuthUser } from "../types";
import { AuthContext } from "./authContext";
import { matchesPatientIdentity } from "./useClinicReviewIdentity";

function storedIdentity(value: string | null): { id: unknown; role: unknown } | null {
  if (!value) return null;
  try {
    const user: unknown = JSON.parse(value);
    if (typeof user !== "object" || user === null || !("id" in user) || !("role" in user)) return null;
    return { id: user.id, role: user.role };
  } catch {
    return null;
  }
}

function positiveIdentifier(value: unknown): string | null {
  if (typeof value === "number") {
    return Number.isSafeInteger(value) && value > 0 ? String(value) : null;
  }
  return typeof value === "string" && /^[1-9]\d*$/.test(value) ? value : null;
}

function tokenSession(token: string | null): { id: string; role: string; sid: string } | null {
  if (!token) return null;
  try {
    const part = token.split(".")[1];
    if (!part) return null;
    const base64 = part.replace(/-/g, "+").replace(/_/g, "/");
    const payload: unknown = JSON.parse(window.atob(base64.padEnd(Math.ceil(base64.length / 4) * 4, "=")));
    if (typeof payload !== "object" || payload === null || !("sub" in payload) || !("role" in payload)
      || !("sid" in payload) || typeof payload.role !== "string") return null;
    const id = positiveIdentifier(payload.sub);
    const sid = positiveIdentifier(payload.sid);
    return id && sid ? { id, role: payload.role, sid } : null;
  } catch {
    return null;
  }
}

function sameOwnedSession(owned: SessionSnapshot, current: SessionSnapshot): boolean {
  if (sameSnapshot(owned, current)) return true;
  const before = tokenSession(owned.accessToken);
  const after = tokenSession(current.accessToken);
  const previousUser = storedIdentity(owned.storedUser);
  const currentUser = storedIdentity(current.storedUser);
  return Boolean(
    before && after && previousUser && currentUser && owned.refreshToken && current.refreshToken
    && before.id === after.id && before.role === after.role && before.sid === after.sid
    && positiveIdentifier(previousUser.id) === before.id && previousUser.role === before.role
    && positiveIdentifier(currentUser.id) === after.id && currentUser.role === after.role
  );
}

export function AuthProvider({ children }: { children: ReactNode }) {
  const queryClient = useQueryClient();
  const [user, setUser] = useState<AuthUser | null>(() => {
    if (!sessionLocksAvailable()) return null;
    if (!localStorage.getItem("auth_token") && !localStorage.getItem("auth_refresh_token")) return null;
    const stored = localStorage.getItem("auth_user");
    if (!stored) return null;

    try {
      return JSON.parse(stored) as AuthUser;
    } catch {
      return null;
    }
  });

  const [isLoading, setIsLoading] = useState(() => {
    return Boolean(
      sessionLocksAvailable() && localStorage.getItem("auth_refresh_token")
      && isAccessTokenExpired(localStorage.getItem("auth_token"))
    );
  });

  const userRef = useRef(user);
  const ownedSession = useRef(readSession());
  const sessionGeneration = useRef(0);
  const removeEligible = useCallback((previous: AuthUser | null) => {
    if (previous?.role !== "patient" || !Number.isSafeInteger(previous.id) || previous.id <= 0) return;
    const queryKey = ["clinic-reviews", "eligible", previous.id];
    void queryClient.cancelQueries({ queryKey, exact: true });
    queryClient.removeQueries({ queryKey, exact: true });
  }, [queryClient]);
  const replaceUser = useCallback((next: AuthUser | null) => {
    const previous = userRef.current;
    if (previous?.id !== next?.id || previous?.role !== next?.role) {
      removeEligible(previous);
    }
    userRef.current = next;
    setUser(next);
  }, [removeEligible]);

  useEffect(() => observeSessionRefresh((source, committed) => {
    if (sameOwnedSession(ownedSession.current, source)) {
      ownedSession.current = committed;
    }
  }), []);

  useEffect(() => {
    function handleSessionExpired() {
      sessionGeneration.current += 1;
      invalidatePendingRefresh();
      ownedSession.current = readSession();
      replaceUser(null);
      setIsLoading(false);
    }

    function handleStorage(event: StorageEvent) {
      if (
        event.key !== null
        && event.key !== "auth_token"
        && event.key !== "auth_refresh_token"
        && event.key !== "auth_user"
      ) {
        return;
      }

      if (event.storageArea && event.storageArea !== localStorage) return;
      if (event.key !== null && event.oldValue === event.newValue) return;

      sessionGeneration.current += 1;
      invalidatePendingRefresh();
      if (!sessionLocksAvailable()) {
        replaceUser(null);
        setIsLoading(false);
        return;
      }

      const current = readSession();
      ownedSession.current = current;
      const { accessToken, refreshToken } = current;

      if (userRef.current?.role === "patient" && !matchesPatientIdentity(userRef.current, accessToken)) {
        removeEligible(userRef.current);
      }

      if (!accessToken && !refreshToken) {
        replaceUser(null);
        setIsLoading(false);
        return;
      }

      const storedUser = current.storedUser;

      if (storedUser) {
        try {
          replaceUser(JSON.parse(storedUser) as AuthUser);
        } catch {
          replaceUser(null);
        }
      } else {
        replaceUser(null);
      }
      setIsLoading(false);
    }

    window.addEventListener("auth:session-expired", handleSessionExpired);
    window.addEventListener("storage", handleStorage);

    return () => {
      window.removeEventListener("auth:session-expired", handleSessionExpired);
      window.removeEventListener("storage", handleStorage);
    };
  }, [removeEligible, replaceUser]);

  useEffect(() => {
    if (!sessionLocksAvailable()) return;
    const snapshot = readSession();
    const { accessToken, refreshToken } = snapshot;
    const generation = sessionGeneration.current;

    if (!isAccessTokenExpired(accessToken)) return;

    if (!refreshToken) {
      if (accessToken || localStorage.getItem("auth_user")) {
        void clearStoredSession(snapshot, () => sessionGeneration.current === generation).catch((error: unknown) => {
          console.error("Could not clear the expired session.", error);
        });
      }
      return;
    }

    let active = true;
    let completionSnapshot = snapshot;
    const isCurrent = (expected: typeof snapshot) => active
      && sessionGeneration.current === generation
      && sameSnapshot(expected, readSession());

    refreshStoredSession(
      (committed) => { completionSnapshot = committed; },
      () => sessionGeneration.current === generation,
    )
      .then((restoredUser) => {
        const current = readSession();
        const currentUser = storedIdentity(current.storedUser);
        if (!isCurrent(completionSnapshot)
          || !currentUser || currentUser.id !== restoredUser.id || currentUser.role !== restoredUser.role) return;
        completionSnapshot = current;
        ownedSession.current = current;
        replaceUser(restoredUser);
      })
      .catch(async (restoreError: unknown) => {
        if (!isCurrent(snapshot)) return;

        // Clear the session only when the server explicitly rejects the refresh token.
        if (isRefreshSessionRejected(restoreError)) {
          await clearStoredSession(snapshot, () => isCurrent(snapshot)).catch((error: unknown) => {
            console.error("Could not clear the rejected session.", error);
          });
          return;
        }

        // Network/server errors should not force the user to log in again.
        const currentUser = localStorage.getItem("auth_user");

        try {
          replaceUser(currentUser ? JSON.parse(currentUser) as AuthUser : null);
        } catch {
          replaceUser(null);
        }
      })
      .finally(() => {
        if (isCurrent(completionSnapshot)) setIsLoading(false);
      });

    return () => {
      active = false;
    };
  }, [replaceUser]);

  async function login(identifier: string, password: string) {
    requireSessionLocks();
    const generation = ++sessionGeneration.current;
    invalidatePendingRefresh();
    const snapshot = readSession();
    let completionSnapshot = snapshot;
    setIsLoading(true);

    try {
      const isEmail = identifier.includes("@");
      const payload = isEmail
        ? { email: identifier, password }
        : { phone: identifier, password };

      const { data } = await api.post<{
        token: string;
        refresh_token: string;
        user: AuthUser;
      }>("/auth/login", payload);

      await withSessionLock(() => {
        if (sessionGeneration.current !== generation || !sameSnapshot(snapshot, readSession())) {
          throw new Error("Session changed while login was in progress");
        }
        localStorage.setItem("auth_token", data.token);
        localStorage.setItem("auth_refresh_token", data.refresh_token);
        localStorage.setItem("auth_user", JSON.stringify(data.user));
        completionSnapshot = readSession();
        ownedSession.current = completionSnapshot;
        replaceUser(data.user);
      });
      return data.user;
    } finally {
      if (sessionGeneration.current === generation && sameSnapshot(completionSnapshot, readSession())) {
        setIsLoading(false);
      }
    }
  }

  function logout() {
    sessionGeneration.current += 1;
    invalidatePendingRefresh();
    const snapshot = ownedSession.current;
    replaceUser(null);
    setIsLoading(false);

    void withSessionLock(() => {
      const current = readSession();
      if (!sameOwnedSession(snapshot, current)) throw new Error("Session changed while logging out");
      localStorage.removeItem("auth_token");
      localStorage.removeItem("auth_refresh_token");
      localStorage.removeItem("auth_user");
      return current.refreshToken;
    }).then((refreshToken) => {
      if (refreshToken) {
        void api.post("/auth/logout", { refresh_token: refreshToken }).catch((error: unknown) => {
          console.error("Could not revoke refresh session during logout.", error);
        });
      }
    }).catch((error: unknown) => {
      console.error("Could not clear the session during logout.", error);
    });
  }

  return (
    <AuthContext.Provider value={{ user, login, logout, isLoading }}>
      {children}
    </AuthContext.Provider>
  );
}
