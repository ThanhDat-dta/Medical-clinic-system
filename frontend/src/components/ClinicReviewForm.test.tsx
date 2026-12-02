import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { act, fireEvent, render, screen, waitFor } from "@testing-library/react";
import type { AxiosResponse, GenericAbortSignal } from "axios";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { AuthContext, useAuth } from "../hooks/authContext";
import { AuthProvider } from "../hooks/useAuth";
import { api, clearStoredSession, isRefreshSessionRejected, readSession, refreshStoredSession } from "../services/api";
import type { Appointment, AuthUser } from "../types";
import ClinicReviewForm from "./ClinicReviewForm";

vi.mock("../services/api", async (importOriginal) => {
  const original = await importOriginal<typeof import("../services/api")>();
  return {
    ...original,
    api: { get: vi.fn(), post: vi.fn() },
    clearStoredSession: vi.fn().mockResolvedValue(undefined),
    isAccessTokenExpired: (token: string | null) => !token || token.startsWith("expired."),
    isRefreshSessionRejected: vi.fn(),
    refreshStoredSession: vi.fn(),
    requireSessionLocks: vi.fn(),
    sessionLocksAvailable: () => true,
    withSessionLock: async function <T,>(callback: () => T) { return callback(); },
  };
});

const userA: AuthUser = { id: 101, role: "patient" };
const userB: AuthUser = { id: 202, role: "patient" };

function fakeToken(user: AuthUser, prefix = "synthetic") {
  return `${prefix}.${btoa(JSON.stringify({ sub: user.id, role: user.role, sid: user.id }))}.synthetic`;
}

function appointment(id: number, doctorName: string): Appointment {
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
      doctor_profile: { display_name: doctorName, years_of_experience: 1, consultation_fee: 0 },
    },
  };
}

function response<T>(data: T): AxiosResponse<T> {
  return { data, status: 200 } as AxiosResponse<T>;
}

function deferred<T>() {
  let resolve!: (value: T) => void;
  let reject!: (reason: unknown) => void;
  const promise = new Promise<T>((resolvePromise, rejectPromise) => {
    resolve = resolvePromise;
    reject = rejectPromise;
  });
  return { promise, resolve, reject };
}

function Harness() {
  const { user, login, logout, isLoading } = useAuth();
  return (
    <>
      <output data-testid="session">{user?.id ?? "none"}:{String(isLoading)}</output>
      <button onClick={() => void login("A", "synthetic")}>Login A</button>
      <button onClick={() => void login("B", "synthetic")}>Login B</button>
      <button onClick={logout}>Logout</button>
      {user?.role === "patient" && <ClinicReviewForm />}
    </>
  );
}

function setup() {
  const client = new QueryClient({
    defaultOptions: { queries: { retry: false, gcTime: Infinity, staleTime: Infinity } },
  });
  client.setQueryData(["appointments", "unrelated"], "unchanged");
  client.setQueryData(["clinic-reviews", "public"], "public");
  const cancel = vi.spyOn(client, "cancelQueries");
  const remove = vi.spyOn(client, "removeQueries");
  render(<QueryClientProvider client={client}><AuthProvider><Harness /></AuthProvider></QueryClientProvider>);
  return { client, cancel, remove };
}

describe("Clinic review eligible session isolation", () => {
  beforeEach(() => {
    localStorage.clear();
    vi.mocked(api.get).mockReset();
    vi.mocked(refreshStoredSession).mockReset();
    vi.mocked(isRefreshSessionRejected).mockReset();
    vi.mocked(api.post).mockImplementation(async (url, body) => {
      if (url === "/auth/login") {
        const user = (body as { phone: string }).phone === "A" ? userA : userB;
        return response({ user, token: fakeToken(user), refresh_token: `synthetic-refresh-${user.id}` });
      }
      if (url === "/auth/logout") return response({});
      throw new Error(`Unexpected POST: ${url}`);
    });
  });

  it("isolates A after logout while B's eligible request is pending", async () => {
    const b = deferred<AxiosResponse<{ appointments: Appointment[] }>>();
    vi.mocked(api.get)
      .mockResolvedValueOnce(response({ appointments: [appointment(1, "Synthetic doctor A")] }))
      .mockReturnValueOnce(b.promise);
    const { client, cancel, remove } = setup();

    fireEvent.click(screen.getByText("Login A"));
    expect(await screen.findAllByText(/Synthetic doctor A/)).not.toHaveLength(0);
    expect(client.getQueryData(["clinic-reviews", "eligible", 101])).toBeDefined();
    fireEvent.click(screen.getByText("Logout"));
    expect(cancel).toHaveBeenCalledWith({ queryKey: ["clinic-reviews", "eligible", 101], exact: true });
    expect(remove).toHaveBeenCalledWith({ queryKey: ["clinic-reviews", "eligible", 101], exact: true });
    expect(client.getQueryData(["clinic-reviews", "eligible", 101])).toBeUndefined();

    fireEvent.click(screen.getByText("Login B"));
    await waitFor(() => expect(api.get).toHaveBeenCalledTimes(2));
    expect(screen.queryByText(/Synthetic doctor A/)).not.toBeInTheDocument();
    expect(client.getQueryData(["appointments", "unrelated"])).toBe("unchanged");
    expect(client.getQueryData(["clinic-reviews", "public"])).toBe("public");
    await act(async () => b.resolve(response({ appointments: [appointment(2, "Synthetic doctor B")] })));
    expect(await screen.findAllByText(/Synthetic doctor B/)).not.toHaveLength(0);
  });

  it("discards an A response that finishes after B logs in", async () => {
    const a = deferred<AxiosResponse<{ appointments: Appointment[] }>>();
    const b = deferred<AxiosResponse<{ appointments: Appointment[] }>>();
    let aSignal: GenericAbortSignal | undefined;
    vi.mocked(api.get).mockImplementationOnce((_url, config) => {
      aSignal = config?.signal;
      return a.promise;
    }).mockReturnValueOnce(b.promise);
    const { client } = setup();
    fireEvent.click(screen.getByText("Login A"));
    await waitFor(() => expect(api.get).toHaveBeenCalledTimes(1));
    fireEvent.click(screen.getByText("Logout"));
    expect(aSignal?.aborted).toBe(true);
    fireEvent.click(screen.getByText("Login B"));
    await waitFor(() => expect(api.get).toHaveBeenCalledTimes(2));

    await act(async () => a.resolve(response({ appointments: [appointment(1, "Synthetic doctor A")] })));
    expect(screen.queryByText(/Synthetic doctor A/)).not.toBeInTheDocument();
    expect(client.getQueryData(["clinic-reviews", "eligible", 101])).toBeUndefined();
    await act(async () => b.resolve(response({ appointments: [appointment(2, "Synthetic doctor B")] })));
    expect(await screen.findAllByText(/Synthetic doctor B/)).not.toHaveLength(0);
  });

  it("removes A's eligible cache on a direct account change", async () => {
    const b = deferred<AxiosResponse<{ appointments: Appointment[] }>>();
    vi.mocked(api.get)
      .mockResolvedValueOnce(response({ appointments: [appointment(1, "Synthetic doctor A")] }))
      .mockReturnValueOnce(b.promise);
    const { client, cancel, remove } = setup();
    fireEvent.click(screen.getByText("Login A"));
    expect(await screen.findAllByText(/Synthetic doctor A/)).not.toHaveLength(0);
    fireEvent.click(screen.getByText("Login B"));
    await waitFor(() => expect(api.get).toHaveBeenCalledTimes(2));
    expect(cancel).toHaveBeenCalledWith({ queryKey: ["clinic-reviews", "eligible", 101], exact: true });
    expect(remove).toHaveBeenCalledWith({ queryKey: ["clinic-reviews", "eligible", 101], exact: true });
    expect(client.getQueryData(["clinic-reviews", "eligible", 101])).toBeUndefined();
    expect(screen.queryByText(/Synthetic doctor A/)).not.toBeInTheDocument();
    await act(async () => b.resolve(response({ appointments: [appointment(2, "Synthetic doctor B")] })));
    expect(await screen.findAllByText(/Synthetic doctor B/)).not.toHaveLength(0);
  });

  it("fails closed during a cross-tab identity switch and then loads B", async () => {
    const b = deferred<AxiosResponse<{ appointments: Appointment[] }>>();
    vi.mocked(api.get)
      .mockResolvedValueOnce(response({ appointments: [appointment(1, "Synthetic doctor A")] }))
      .mockReturnValueOnce(b.promise);
    const { client } = setup();
    fireEvent.click(screen.getByText("Login A"));
    expect(await screen.findAllByText(/Synthetic doctor A/)).not.toHaveLength(0);

    act(() => {
      localStorage.setItem("auth_token", fakeToken(userB));
      window.dispatchEvent(new StorageEvent("storage", {
        key: "auth_token", oldValue: fakeToken(userA), newValue: fakeToken(userB),
      }));
    });
    expect(screen.queryByText(/Synthetic doctor A/)).not.toBeInTheDocument();
    expect(api.get).toHaveBeenCalledTimes(1);
    expect(client.getQueryData(["clinic-reviews", "eligible", 101])).toBeUndefined();

    act(() => {
      localStorage.setItem("auth_user", JSON.stringify(userB));
      window.dispatchEvent(new StorageEvent("storage", {
        key: "auth_user", oldValue: JSON.stringify(userA), newValue: JSON.stringify(userB),
      }));
    });
    await waitFor(() => expect(api.get).toHaveBeenCalledTimes(2));
    expect(screen.queryByText(/Synthetic doctor A/)).not.toBeInTheDocument();
    await act(async () => b.resolve(response({ appointments: [appointment(2, "Synthetic doctor B")] })));
    expect(await screen.findAllByText(/Synthetic doctor B/)).not.toHaveLength(0);
  });

  it.each(["success", "failure"] as const)(
    "keeps B's session when A's pending restoration ends with %s",
    async (outcome) => {
      localStorage.setItem("auth_token", fakeToken(userA, "expired"));
      localStorage.setItem("auth_refresh_token", "synthetic-refresh-A");
      localStorage.setItem("auth_user", JSON.stringify(userA));
      const restore = deferred<AuthUser>();
      vi.mocked(refreshStoredSession).mockReturnValue(restore.promise);
      vi.mocked(isRefreshSessionRejected).mockReturnValue(true);
      vi.mocked(api.get).mockResolvedValue(response({ appointments: [appointment(2, "Synthetic doctor B")] }));
      const { client } = setup();
      expect(refreshStoredSession).toHaveBeenCalledTimes(1);

      fireEvent.click(screen.getByText("Login B"));
      expect(await screen.findByTestId("session")).toHaveTextContent("202:false");
      expect(await screen.findAllByText(/Synthetic doctor B/)).not.toHaveLength(0);
      const bCache = client.getQueryData(["clinic-reviews", "eligible", 202]);
      const bToken = localStorage.getItem("auth_token");
      const bRefreshToken = localStorage.getItem("auth_refresh_token");
      const bUser = localStorage.getItem("auth_user");

      await act(async () => {
        if (outcome === "success") restore.resolve(userA);
        else restore.reject(new Error("synthetic rejected refresh"));
      });

      expect(screen.getByTestId("session")).toHaveTextContent("202:false");
      expect(localStorage.getItem("auth_token")).toBe(bToken);
      expect(localStorage.getItem("auth_refresh_token")).toBe(bRefreshToken);
      expect(localStorage.getItem("auth_user")).toBe(bUser);
      expect(clearStoredSession).not.toHaveBeenCalled();
      expect(client.getQueryData(["clinic-reviews", "eligible", 202])).toEqual(bCache);
    },
  );

  it("does not end B's loading while an invalidated A restoration finishes", async () => {
    localStorage.setItem("auth_token", fakeToken(userA, "expired"));
    localStorage.setItem("auth_refresh_token", "synthetic-refresh-A");
    localStorage.setItem("auth_user", JSON.stringify(userA));
    const restore = deferred<AuthUser>();
    const login = deferred<AxiosResponse<{ user: AuthUser; token: string; refresh_token: string }>>();
    vi.mocked(refreshStoredSession).mockReturnValue(restore.promise);
    vi.mocked(api.post).mockReturnValueOnce(login.promise);
    vi.mocked(api.get).mockResolvedValue(response({ appointments: [] }));
    setup();

    fireEvent.click(screen.getByText("Login B"));
    expect(screen.getByTestId("session")).toHaveTextContent("101:true");
    await act(async () => restore.resolve(userA));
    expect(screen.getByTestId("session")).toHaveTextContent("101:true");
    await act(async () => login.resolve(response({
      user: userB, token: fakeToken(userB), refresh_token: "synthetic-refresh-B",
    })));
    expect(screen.getByTestId("session")).toHaveTextContent("202:false");
  });

  it("accepts a restoration that rotates credentials for the same session", async () => {
    localStorage.setItem("auth_token", fakeToken(userA, "expired"));
    localStorage.setItem("auth_refresh_token", "synthetic-refresh-A");
    localStorage.setItem("auth_user", JSON.stringify(userA));
    const restore = deferred<AuthUser>();
    vi.mocked(refreshStoredSession).mockReturnValue(restore.promise);
    vi.mocked(api.get).mockResolvedValue(response({ appointments: [appointment(1, "Synthetic doctor A")] }));
    setup();

    await act(async () => {
      localStorage.setItem("auth_token", fakeToken(userA));
      localStorage.setItem("auth_refresh_token", "synthetic-rotated-A");
      vi.mocked(refreshStoredSession).mock.calls[0][0](readSession());
      restore.resolve(userA);
    });

    expect(screen.getByTestId("session")).toHaveTextContent("101:false");
    expect(await screen.findAllByText(/Synthetic doctor A/)).not.toHaveLength(0);
  });

  it("ignores A's result if storage already contains B before its storage event arrives", async () => {
    localStorage.setItem("auth_token", fakeToken(userA, "expired"));
    localStorage.setItem("auth_refresh_token", "synthetic-refresh-A");
    localStorage.setItem("auth_user", JSON.stringify(userA));
    const restore = deferred<AuthUser>();
    vi.mocked(refreshStoredSession).mockReturnValue(restore.promise);
    vi.mocked(api.get).mockResolvedValue(response({ appointments: [appointment(2, "Synthetic doctor B")] }));
    setup();

    await act(async () => {
      localStorage.setItem("auth_token", fakeToken(userB));
      localStorage.setItem("auth_refresh_token", "synthetic-refresh-B");
      localStorage.setItem("auth_user", JSON.stringify(userB));
      restore.resolve(userA);
    });
    expect(screen.getByTestId("session")).toHaveTextContent("101:true");
    expect(localStorage.getItem("auth_user")).toBe(JSON.stringify(userB));

    act(() => window.dispatchEvent(new StorageEvent("storage", {
      key: "auth_user", oldValue: JSON.stringify(userA), newValue: JSON.stringify(userB),
      storageArea: localStorage,
    })));
    expect(screen.getByTestId("session")).toHaveTextContent("202:false");
    expect(await screen.findAllByText(/Synthetic doctor B/)).not.toHaveLength(0);
  });

  it("handles a cross-tab localStorage.clear event and removes only A's eligible cache", async () => {
    vi.mocked(api.get).mockResolvedValue(response({ appointments: [appointment(1, "Synthetic doctor A")] }));
    const { client } = setup();
    fireEvent.click(screen.getByText("Login A"));
    expect(await screen.findAllByText(/Synthetic doctor A/)).not.toHaveLength(0);

    act(() => {
      localStorage.clear();
      window.dispatchEvent(new StorageEvent("storage", { key: null, storageArea: localStorage }));
    });

    expect(screen.getByTestId("session")).toHaveTextContent("none:false");
    expect(screen.queryByText(/Synthetic doctor A/)).not.toBeInTheDocument();
    expect(client.getQueryData(["clinic-reviews", "eligible", 101])).toBeUndefined();
    expect(client.getQueryData(["appointments", "unrelated"])).toBe("unchanged");
  });

  it("preserves eligible cache on a same-patient refresh token rotation from another tab", async () => {
    vi.mocked(api.get).mockResolvedValue(response({ appointments: [appointment(1, "Synthetic doctor A")] }));
    const { client, remove } = setup();
    fireEvent.click(screen.getByText("Login A"));
    expect(await screen.findAllByText(/Synthetic doctor A/)).not.toHaveLength(0);
    const cached = client.getQueryData(["clinic-reviews", "eligible", 101]);
    remove.mockClear();

    act(() => {
      localStorage.setItem("auth_refresh_token", "synthetic-rotated");
      window.dispatchEvent(new StorageEvent("storage", {
        key: "auth_refresh_token",
        oldValue: "synthetic-refresh-101",
        newValue: "synthetic-rotated",
        storageArea: localStorage,
      }));
    });

    expect(client.getQueryData(["clinic-reviews", "eligible", 101])).toBe(cached);
    expect(remove).not.toHaveBeenCalled();
    expect(screen.getAllByText(/Synthetic doctor A/)).not.toHaveLength(0);
    expect(api.get).toHaveBeenCalledTimes(1);
  });

  it.each([
    ["missing user", null],
    ["missing patient account ID", { id: 0, role: "patient" }],
    ["credential and user mismatch", userB],
  ] as const)("does not fetch with %s", (_label, user) => {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    localStorage.setItem("auth_token", fakeToken(userA));
    render(
      <QueryClientProvider client={client}>
        <AuthContext.Provider value={{ user, isLoading: false, login: vi.fn(), logout: vi.fn() }}>
          <ClinicReviewForm />
        </AuthContext.Provider>
      </QueryClientProvider>,
    );
    expect(api.get).not.toHaveBeenCalled();
    expect(screen.getByRole("alert")).toBeInTheDocument();
  });
});
