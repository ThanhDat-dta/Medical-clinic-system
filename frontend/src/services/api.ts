import axios, { type AxiosResponse, type InternalAxiosRequestConfig } from "axios";
import type { AuthUser } from "../types";

const configuredApiBaseUrl = import.meta.env.VITE_API_BASE_URL;
const defaultApiHost = typeof window !== "undefined" ? window.location.hostname : "localhost";
const API_BASE_URL = configuredApiBaseUrl || (typeof window !== "undefined"
  ? `${window.location.origin}/api`
  : `http://${defaultApiHost}:8080/api`);
const bookingKeyPrefix = "clinic:appointment-idempotency:";
const doctorOperationKeyPrefix = "clinic:doctor-operation-idempotency:";
const bookingKeys = new Map<string, string>();
const doctorOperationKeys = new Map<string, string>();
type RetryableRequestConfig = InternalAxiosRequestConfig & { _authRetry?: boolean };
export type SessionSnapshot = {
  accessToken: string | null;
  refreshToken: string | null;
  storedUser: string | null;
};
type RefreshResult = { token: string; user: AuthUser; snapshot: SessionSnapshot; source: SessionSnapshot };
let refreshGeneration = 0;
let refreshRequest: { generation: number; snapshot: SessionSnapshot; promise: Promise<RefreshResult> } | null = null;
const refreshObservers = new Set<(source: SessionSnapshot, committed: SessionSnapshot) => void>();

export function observeSessionRefresh(observer: (source: SessionSnapshot, committed: SessionSnapshot) => void): () => void {
  refreshObservers.add(observer);
  return () => { refreshObservers.delete(observer); };
}

export function invalidatePendingRefresh(): void {
  refreshGeneration += 1;
}

export function sessionLocksAvailable(): boolean {
  return typeof navigator !== "undefined" && typeof navigator.locks?.request === "function";
}

export function requireSessionLocks(): void {
  if (!sessionLocksAvailable()) throw new Error("Trình duyệt không hỗ trợ đồng bộ phiên an toàn.");
}

export function readSession(): SessionSnapshot {
  return {
    accessToken: localStorage.getItem("auth_token"),
    refreshToken: localStorage.getItem("auth_refresh_token"),
    storedUser: localStorage.getItem("auth_user"),
  };
}

export function sameSnapshot(a: SessionSnapshot, b: SessionSnapshot): boolean {
  return a.accessToken === b.accessToken && a.refreshToken === b.refreshToken && a.storedUser === b.storedUser;
}

export async function withSessionLock<T>(callback: () => T): Promise<T> {
  requireSessionLocks();
  return navigator.locks.request("clinic-auth-session", callback);
}

export async function clearStoredSession(expected: SessionSnapshot, isCurrent: () => boolean = () => true): Promise<void> {
  await withSessionLock(() => {
    if (!isCurrent() || !sameSnapshot(expected, readSession())) return;
    localStorage.removeItem("auth_token");
    localStorage.removeItem("auth_refresh_token");
    localStorage.removeItem("auth_user");
    window.dispatchEvent(new Event("auth:session-expired"));

    if (window.location.pathname !== "/login") {
      window.location.assign("/login");
    }
  });
}
async function performRefresh(source: SessionSnapshot, isCurrent: () => boolean): Promise<RefreshResult> {
  const { refreshToken } = source;

  if (!refreshToken) {
    throw new Error("Missing refresh token");
  }

  const { data } = await axios.post<{ token: string; refresh_token: string; user: AuthUser }>(
    `${API_BASE_URL}/auth/refresh`,
    { refresh_token: refreshToken },
    { headers: { "Content-Type": "application/json" } }
  );

  return withSessionLock(() => {
    if (!isCurrent() || !sameSnapshot(source, readSession())) {
      throw new Error("Session changed while refresh was in progress");
    }
    localStorage.setItem("auth_token", data.token);
    localStorage.setItem("auth_refresh_token", data.refresh_token);
    localStorage.setItem("auth_user", JSON.stringify(data.user));
    const snapshot = readSession();
    refreshObservers.forEach((observer) => observer(source, snapshot));
    return { token: data.token, user: data.user, snapshot, source };
  });
}

async function refreshAccessToken(isCurrent: () => boolean = () => true): Promise<RefreshResult> {
  requireSessionLocks();
  const snapshot = readSession();
  const generation = refreshGeneration;
  if (!refreshRequest || refreshRequest.generation !== generation || !sameSnapshot(refreshRequest.snapshot, snapshot)) {
    const canCommit = () => refreshGeneration === generation && isCurrent();

    const refreshOperation = async (): Promise<RefreshResult> => {
      const runRefresh = async (): Promise<RefreshResult> => {
        if (!sameSnapshot(snapshot, readSession()) || !canCommit()) {
          throw new Error("Session changed while refresh was in progress");
        }
        if (!snapshot.refreshToken) {
          throw new Error("Missing refresh token");
        }
        return performRefresh(snapshot, canCommit);
      };

      return navigator.locks.request("clinic-auth-refresh", runRefresh);
    };

    const operation = { generation, snapshot, promise: refreshOperation() };
    operation.promise = operation.promise.finally(() => {
      if (refreshRequest === operation) refreshRequest = null;
    });
    refreshRequest = operation;
  }

  return refreshRequest.promise;
}
export async function refreshStoredSession(
  onCommitted: (snapshot: SessionSnapshot) => void,
  isCurrent: () => boolean,
): Promise<AuthUser> {
  const result = await refreshAccessToken(isCurrent);
  onCommitted(result.snapshot);
  return result.user;
}

export function isRefreshSessionRejected(error: unknown): boolean {
  return axios.isAxiosError(error) && error.response?.status === 401;
}

export function isAccessTokenExpired(token: string | null): boolean {
  if (!token) return true;
  try {
    const payloadPart = token.split(".")[1];
    if (!payloadPart) return true;
    const base64 = payloadPart.replace(/-/g, "+").replace(/_/g, "/");
    const payload = JSON.parse(window.atob(base64.padEnd(Math.ceil(base64.length / 4) * 4, "="))) as { exp?: number | string };
    const expiresAt = typeof payload.exp === "number"
      ? payload.exp
      : typeof payload.exp === "string" && /^\d+$/.test(payload.exp)
        ? Number(payload.exp)
        : Number.NaN;
    return !Number.isFinite(expiresAt) || expiresAt <= Math.floor(Date.now() / 1000) + 30;
  } catch {
    return true;
  }
}

async function bookingFingerprint(body: unknown): Promise<string> {
  const serialized = typeof body === "string" ? body : JSON.stringify(body ?? null);
  const digest = await window.crypto.subtle.digest(
    "SHA-256",
    new TextEncoder().encode(serialized)
  );
  return Array.from(new Uint8Array(digest), (byte) => byte.toString(16).padStart(2, "0")).join("");
}

function createIdempotencyKey(): string {
  if (window.crypto.randomUUID) {
    return window.crypto.randomUUID();
  }

  const bytes = window.crypto.getRandomValues(new Uint8Array(16));
  bytes[6] = (bytes[6] & 0x0f) | 0x40;
  bytes[8] = (bytes[8] & 0x3f) | 0x80;
  const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, "0")).join("");
  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

async function getBookingIdempotencyKey(body: unknown): Promise<{ key: string; storageKey: string }> {
  const fingerprint = await bookingFingerprint(body);
  const storageKey = `${bookingKeyPrefix}${fingerprint}`;
  let key = bookingKeys.get(storageKey);

  try {
    key ||= sessionStorage.getItem(storageKey) ?? undefined;
  } catch {
    // Keep the key in memory when browser storage is disabled.
  }

  if (!key) {
    key = createIdempotencyKey();
    try {
      sessionStorage.setItem(storageKey, key);
    } catch {
      // The in-memory key still protects duplicate submissions in this page.
    }
    bookingKeys.set(storageKey, key);
  }

  return { key, storageKey };
}

export const api = axios.create({
  baseURL: API_BASE_URL,
  headers: { "Content-Type": "application/json" },
});

api.interceptors.request.use(async (config) => {
  const token = localStorage.getItem("auth_token");
  if ((token || localStorage.getItem("auth_refresh_token")) && !sessionLocksAvailable()) {
    requireSessionLocks();
  }
  if (token) {
    config.headers.Authorization = `Bearer ${token}`;
  }
  if (config.method?.toLowerCase() === "post" && config.url?.replace(/^\//, "") === "appointments") {
    const { key } = await getBookingIdempotencyKey(config.data);
    config.headers["Idempotency-Key"] = key;
  }
  return config;
});

api.interceptors.response.use(
  async (response) => {
    const config = response.config;
    if (config.method?.toLowerCase() === "post" && config.url?.replace(/^\//, "") === "appointments") {
      const key = config.headers["Idempotency-Key"];
      const storageKey = `${bookingKeyPrefix}${await bookingFingerprint(config.data)}`;
      if (typeof key === "string" && bookingKeys.get(storageKey) === key) {
        bookingKeys.delete(storageKey);
        try {
          sessionStorage.removeItem(storageKey);
        } catch {
          // A storage cleanup failure does not invalidate a successful booking.
        }
      }
    }
    return response;
  },
  async (error: unknown) => {
    if (!axios.isAxiosError(error) || error.response?.status !== 401) {
      return Promise.reject(error);
    }

    const config = error.config as RetryableRequestConfig | undefined;
    if (!config || config._authRetry || config.url?.includes("/auth/")) {
      return Promise.reject(error);
    }

    config._authRetry = true;

    const snapshotBefore = readSession();
    let refreshed: RefreshResult;

    try {
      refreshed = await refreshAccessToken();
    } catch (refreshError) {
      const refreshWasRejected = axios.isAxiosError(refreshError)
        && refreshError.response?.status === 401;
      const refreshTokenMissing = !localStorage.getItem("auth_refresh_token");

      if (refreshWasRejected || refreshTokenMissing) {
        await clearStoredSession(snapshotBefore);
      }

      return Promise.reject(refreshError);
    }

    if (!sameSnapshot(snapshotBefore, refreshed.source) || !sameSnapshot(refreshed.snapshot, readSession())) {
      return Promise.reject(new Error("Session changed while refresh was in progress"));
    }
    config.headers.Authorization = `Bearer ${refreshed.token}`;
    return api.request(config);
  }
);

export async function postWithStableIdempotencyKey<T>(
  url: string,
  body: unknown,
  operation: string
): Promise<AxiosResponse<T>> {
  return requestWithStableIdempotencyKey<T>("post", url, body, operation);
}

export async function patchWithStableIdempotencyKey<T>(
  url: string,
  body: unknown,
  operation: string
): Promise<AxiosResponse<T>> {
  return requestWithStableIdempotencyKey<T>("patch", url, body, operation);
}

async function requestWithStableIdempotencyKey<T>(
  method: "post" | "patch",
  url: string,
  body: unknown,
  operation: string
): Promise<AxiosResponse<T>> {
  const fingerprint = await bookingFingerprint({ url, body });
  const storageKey = `${doctorOperationKeyPrefix}${encodeURIComponent(operation)}:${fingerprint}`;
  let key = doctorOperationKeys.get(storageKey);

  try {
    key ||= sessionStorage.getItem(storageKey) ?? undefined;
  } catch {
    // Keep the key in memory when browser storage is disabled.
  }

  if (!key) {
    key = createIdempotencyKey();
    doctorOperationKeys.set(storageKey, key);
    try {
      sessionStorage.setItem(storageKey, key);
    } catch {
      // The in-memory key still protects retries in this page.
    }
  }

  try {
    const response = await api.request<T>({
      method,
      url,
      data: body,
      headers: { "Idempotency-Key": key },
    });
    clearDoctorOperationKey(storageKey);
    return response;
  } catch (error) {
    if (axios.isAxiosError(error) && error.response && error.response.status < 500) {
      clearDoctorOperationKey(storageKey);
    }
    throw error;
  }
}

function clearDoctorOperationKey(storageKey: string) {
  doctorOperationKeys.delete(storageKey);
  try {
    sessionStorage.removeItem(storageKey);
  } catch {
    // A storage cleanup failure does not invalidate the completed request.
  }
}
