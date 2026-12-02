import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { act, fireEvent, render, screen, waitFor } from "@testing-library/react";
import type { AxiosResponse } from "axios";
import { MemoryRouter } from "react-router-dom";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { useAuth } from "../../hooks/authContext";
import { AuthProvider } from "../../hooks/useAuth";
import { api } from "../../services/api";
import type { Appointment, AuthUser } from "../../types";
import Profile from "./Profile";

vi.mock("../../services/api", async (importOriginal) => {
  const original = await importOriginal<typeof import("../../services/api")>();
  return {
    ...original,
    api: { defaults: { baseURL: "http://localhost/api" }, get: vi.fn(), post: vi.fn(), patch: vi.fn() },
    clearStoredSession: vi.fn().mockResolvedValue(undefined),
    isAccessTokenExpired: (token: string | null) => !token,
    isRefreshSessionRejected: vi.fn(),
    refreshStoredSession: vi.fn(),
    requireSessionLocks: vi.fn(),
    sessionLocksAvailable: () => true,
    withSessionLock: async function <T,>(callback: () => T) { return callback(); },
  };
});
vi.mock("../../components/PublicNavbar", () => ({ default: () => null }));

const userA: AuthUser = { id: 101, role: "patient" };
const userB: AuthUser = { id: 202, role: "patient" };

function token(user: AuthUser) {
  return `synthetic.${btoa(JSON.stringify({ sub: user.id, role: user.role, sid: user.id }))}.synthetic`;
}

function response<T>(data: T): AxiosResponse<T> {
  return { data, status: 200 } as AxiosResponse<T>;
}

function appointment(id: number, name: string): Appointment {
  return {
    id,
    patient_id: id + 1000,
    doctor_id: id + 2000,
    scheduled_at: "2030-01-03T08:00:00Z",
    duration_minutes: 20,
    status: "completed",
    doctor: {
      id: id + 2000,
      license_number: "synthetic",
      primary_specialty_id: 1,
      doctor_profile: { display_name: name, years_of_experience: 1, consultation_fee: 0 },
    },
  };
}

function deferred<T>() {
  let resolve!: (value: T) => void;
  const promise = new Promise<T>((done) => { resolve = done; });
  return { promise, resolve };
}

function Harness() {
  const { login } = useAuth();
  return (
    <>
      <button onClick={() => void login("A", "synthetic")}>Login A</button>
      <button onClick={() => void login("B", "synthetic")}>Login B</button>
      <Profile />
    </>
  );
}

function setup(eligible: Array<Promise<AxiosResponse<{ appointments: Appointment[] }>>>) {
  let request = 0;
  vi.mocked(api.get).mockImplementation((url) => {
    if (url === "/reviews/eligible") return eligible[request++];
    if (url === "/patients/me") return Promise.resolve(response({ patient: null, stats: {} }));
    if (url === "/appointments") return Promise.resolve(response({ appointments: [] }));
    if (url === "/medical-records") return Promise.resolve(response({ medical_records: [] }));
    if (url === "/notifications") return Promise.resolve(response({ notifications: [] }));
    throw new Error(`Unexpected GET: ${url}`);
  });
  const client = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: Infinity, gcTime: Infinity } } });
  render(
    <MemoryRouter>
      <QueryClientProvider client={client}>
        <AuthProvider><Harness /></AuthProvider>
      </QueryClientProvider>
    </MemoryRouter>,
  );
  return client;
}

describe("Profile review eligibility across sessions", () => {
  beforeEach(() => {
    localStorage.clear();
    vi.mocked(api.get).mockReset();
    vi.mocked(api.post).mockImplementation(async (_url, body) => {
      const user = (body as { phone: string }).phone === "A" ? userA : userB;
      return response({ user, token: token(user), refresh_token: `synthetic-${user.id}` });
    });
  });

  it("does not display A's eligible appointment while B's request is pending", async () => {
    const b = deferred<AxiosResponse<{ appointments: Appointment[] }>>();
    const client = setup([
      Promise.resolve(response({ appointments: [appointment(1, "Synthetic doctor A")] })),
      b.promise,
    ]);
    fireEvent.click(screen.getByText("Login A"));
    expect(await screen.findByText(/Synthetic doctor A/)).toBeInTheDocument();

    fireEvent.click(screen.getByText("Login B"));
    await waitFor(() => expect(client.getQueryState(["clinic-reviews", "eligible", 202])?.fetchStatus).toBe("fetching"));
    expect(screen.queryByText(/Synthetic doctor A/)).not.toBeInTheDocument();
    expect(client.getQueryData(["clinic-reviews", "eligible", 101])).toBeUndefined();
    expect(client.getQueryData(["clinic-reviews", "eligible", 202])).toBeUndefined();

    await act(async () => b.resolve(response({ appointments: [appointment(2, "Synthetic doctor B")] })));
    expect(await screen.findByText(/Synthetic doctor B/)).toBeInTheDocument();
  });

  it("discards A's late eligible response after Profile switches to B", async () => {
    const a = deferred<AxiosResponse<{ appointments: Appointment[] }>>();
    const b = deferred<AxiosResponse<{ appointments: Appointment[] }>>();
    const client = setup([a.promise, b.promise]);
    fireEvent.click(screen.getByText("Login A"));
    await waitFor(() => expect(client.getQueryState(["clinic-reviews", "eligible", 101])?.fetchStatus).toBe("fetching"));
    fireEvent.click(screen.getByText("Login B"));
    await waitFor(() => expect(client.getQueryState(["clinic-reviews", "eligible", 202])?.fetchStatus).toBe("fetching"));

    await act(async () => a.resolve(response({ appointments: [appointment(1, "Synthetic doctor A")] })));
    expect(screen.queryByText(/Synthetic doctor A/)).not.toBeInTheDocument();
    expect(client.getQueryData(["clinic-reviews", "eligible", 101])).toBeUndefined();
    expect(client.getQueryData(["clinic-reviews", "eligible", 202])).toBeUndefined();

    await act(async () => b.resolve(response({ appointments: [appointment(2, "Synthetic doctor B")] })));
    expect(await screen.findByText(/Synthetic doctor B/)).toBeInTheDocument();
    expect(screen.queryByText(/Synthetic doctor A/)).not.toBeInTheDocument();
  });
});
