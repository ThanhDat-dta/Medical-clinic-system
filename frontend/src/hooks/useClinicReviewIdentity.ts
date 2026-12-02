import { useAuth } from "./authContext";
import type { AuthUser } from "../types";

export function matchesPatientIdentity(user: AuthUser | null, token: string | null): boolean {
  if (user?.role !== "patient" || !Number.isSafeInteger(user.id) || user.id <= 0 || !token) {
    return false;
  }

  try {
    const payloadPart = token.split(".")[1];
    if (!payloadPart) return false;
    const base64 = payloadPart.replace(/-/g, "+").replace(/_/g, "/");
    const payload: unknown = JSON.parse(window.atob(base64.padEnd(Math.ceil(base64.length / 4) * 4, "=")));
    if (typeof payload !== "object" || payload === null || !("sub" in payload) || !("role" in payload)) {
      return false;
    }
    return String(payload.sub) === String(user.id) && payload.role === "patient";
  } catch {
    return false;
  }
}

export function useClinicReviewIdentity(): number | null {
  const { user, isLoading } = useAuth();
  if (isLoading || !user || !matchesPatientIdentity(user, localStorage.getItem("auth_token"))) return null;
  return user.id;
}
