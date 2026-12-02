import axios from "axios";

interface ApiErrorPayload {
  status?: number;
  error?: string;
  requires_verification?: boolean;
  can_resend_verification?: boolean;
  errors?: unknown;
}

export function getApiErrorPayload(error: unknown): ApiErrorPayload | undefined {
  if (!axios.isAxiosError<ApiErrorPayload>(error)) return undefined;
  return error.response?.data;
}

export function getApiErrorMessage(error: unknown, fallback: string): string {
  return getApiErrorPayload(error)?.error ?? (error instanceof Error ? error.message : fallback);
}
