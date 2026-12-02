import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { act, fireEvent, render, screen, waitFor } from "@testing-library/react";
import axios, { AxiosError, type AxiosResponse, type InternalAxiosRequestConfig } from "axios";
import { StrictMode, useState } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { api } from "../services/api";
import type { AuthUser } from "../types";
import { useAuth } from "./authContext";
import { AuthProvider } from "./useAuth";

const userA: AuthUser = { id: 101, role: "patient" };
const userB: AuthUser = { id: 202, role: "patient" };
const axiosAdapter = axios.defaults.adapter;
const apiAdapter = api.defaults.adapter;

function token(user: AuthUser, expired = false, includeSid = true, sid = user.id) {
  const exp = expired ? 1 : Math.floor(Date.now() / 1000) + 3600;
  return `synthetic.${btoa(JSON.stringify({
    sub: user.id, role: user.role, ...(includeSid ? { sid } : {}), exp,
  }))}.synthetic`;
}

function installLocks() {
  const tails = new Map<string, Promise<void>>();
  Object.defineProperty(navigator, "locks", {
    configurable: true,
    value: {
      request(name: string, callback: () => unknown) {
        const previous = tails.get(name) ?? Promise.resolve();
        const result = previous.then(callback);
        tails.set(name, result.then(() => undefined, () => undefined));
        return result;
      },
    },
  });
}

function deferred<T>() {
  let resolve!: (value: T) => void;
  let reject!: (reason: unknown) => void;
  const promise = new Promise<T>((done, fail) => { resolve = done; reject = fail; });
  return { promise, resolve, reject };
}

function response<T>(data: T, config: InternalAxiosRequestConfig, status = 200): AxiosResponse<T> {
  return { data, config, status, statusText: "synthetic", headers: {} };
}

function Harness() {
  const { user, login, logout, isLoading } = useAuth();
  const [error, setError] = useState("");
  return (
    <>
      <output data-testid="session">{user?.id ?? "none"}:{String(isLoading)}</output>
      <button onClick={() => void login("A", "synthetic").catch((reason: unknown) => setError(String(reason)))}>Login A</button>
      <button onClick={() => void login("B", "synthetic").catch((reason: unknown) => setError(String(reason)))}>Login B</button>
      <button onClick={logout}>Logout</button>
      {error && <p role="alert">{error}</p>}
    </>
  );
}

describe("session restoration with the API refresh implementation", () => {
  beforeEach(() => {
    installLocks();
    localStorage.clear();
    localStorage.setItem("auth_token", token(userA, true));
    localStorage.setItem("auth_refresh_token", "synthetic-refresh-A");
    localStorage.setItem("auth_user", JSON.stringify(userA));
  });

  afterEach(() => {
    axios.defaults.adapter = axiosAdapter;
    api.defaults.adapter = apiAdapter;
    Reflect.deleteProperty(navigator, "locks");
  });

  it("restores the same session when the real refresh rotates its credentials", async () => {
    axios.defaults.adapter = async (config) => {
      if (!config.url?.endsWith("/auth/refresh")) throw new Error("Unexpected axios request");
      return response({ user: userA, token: token(userA), refresh_token: "synthetic-rotated-A" }, config);
    };
    const client = new QueryClient();
    render(<QueryClientProvider client={client}><AuthProvider><Harness /></AuthProvider></QueryClientProvider>);

    await waitFor(() => expect(screen.getByTestId("session")).toHaveTextContent("101:false"));
    expect(localStorage.getItem("auth_refresh_token")).toBe("synthetic-rotated-A");
  });

  it("restores and ends loading when the initial access token is missing", async () => {
    localStorage.removeItem("auth_token");
    localStorage.removeItem("auth_user");
    const refresh = deferred<AxiosResponse>();
    let refreshConfig: InternalAxiosRequestConfig | undefined;
    axios.defaults.adapter = (config) => {
      if (!config.url?.endsWith("/auth/refresh")) throw new Error("Unexpected axios request");
      refreshConfig = config;
      return refresh.promise;
    };
    const client = new QueryClient();
    render(<QueryClientProvider client={client}><AuthProvider><Harness /></AuthProvider></QueryClientProvider>);
    await waitFor(() => expect(refreshConfig).toBeDefined());
    const config = refreshConfig;
    if (!config) throw new Error("Refresh request did not start");

    await act(async () => refresh.resolve(response({
      user: userA, token: token(userA), refresh_token: "synthetic-rotated-A",
    }, config)));

    expect(screen.getByTestId("session")).toHaveTextContent("101:false");
    expect(localStorage.getItem("auth_refresh_token")).toBe("synthetic-rotated-A");
  });

  it("restores a token without the sid claim", async () => {
    localStorage.setItem("auth_token", token(userA, true, false));
    const restoredToken = token(userA, false, false);
    axios.defaults.adapter = async (config) => {
      if (!config.url?.endsWith("/auth/refresh")) throw new Error("Unexpected axios request");
      return response({ user: userA, token: restoredToken, refresh_token: "synthetic-rotated-A" }, config);
    };
    const client = new QueryClient();
    client.setQueryData(["clinic-reviews", "eligible", 101], ["A"]);
    render(<QueryClientProvider client={client}><AuthProvider><Harness /></AuthProvider></QueryClientProvider>);
    await waitFor(() => expect(screen.getByTestId("session")).toHaveTextContent("101:false"));
    expect(localStorage.getItem("auth_token")).toBe(restoredToken);
    expect(client.getQueryData(["clinic-reviews", "eligible", 101])).toEqual(["A"]);
  });

  it("shares the restore safely across StrictMode effect replay", async () => {
    const refresh = deferred<AxiosResponse>();
    let refreshConfig: InternalAxiosRequestConfig | undefined;
    let calls = 0;
    axios.defaults.adapter = (config) => {
      if (!config.url?.endsWith("/auth/refresh")) throw new Error("Unexpected axios request");
      calls += 1;
      refreshConfig = config;
      return refresh.promise;
    };
    const client = new QueryClient();
    render(<StrictMode><QueryClientProvider client={client}><AuthProvider><Harness /></AuthProvider></QueryClientProvider></StrictMode>);
    await waitFor(() => expect(refreshConfig).toBeDefined());
    const config = refreshConfig;
    if (!config) throw new Error("Refresh request did not start");
    await act(async () => refresh.resolve(response({
      user: userA, token: token(userA), refresh_token: "synthetic-rotated-A",
    }, config)));
    await waitFor(() => expect(screen.getByTestId("session")).toHaveTextContent("101:false"));
    expect(calls).toBe(1);
  });

  it("fails closed without Web Locks and reports a login error", async () => {
    Reflect.deleteProperty(navigator, "locks");
    axios.defaults.adapter = () => { throw new Error("Unexpected network request"); };
    api.defaults.adapter = () => { throw new Error("Unexpected network request"); };
    const client = new QueryClient();
    render(<QueryClientProvider client={client}><AuthProvider><Harness /></AuthProvider></QueryClientProvider>);
    expect(screen.getByTestId("session")).toHaveTextContent("none:false");
    fireEvent.click(screen.getByText("Login B"));
    expect(await screen.findByRole("alert")).toHaveTextContent("Trình duyệt không hỗ trợ đồng bộ phiên an toàn.");
    const requestError: unknown = await api.get("/synthetic-private").catch((error: unknown) => error);
    expect(requestError).toBeInstanceOf(Error);
    expect(requestError).toHaveProperty("message", "Trình duyệt không hỗ trợ đồng bộ phiên an toàn.");
    expect(localStorage.getItem("auth_refresh_token")).toBe("synthetic-refresh-A");
  });

  it("does not commit A over another tab's B session before the storage event", async () => {
    const refresh = deferred<AxiosResponse>();
    let refreshConfig: InternalAxiosRequestConfig | undefined;
    axios.defaults.adapter = (config) => {
      if (!config.url?.endsWith("/auth/refresh")) throw new Error("Unexpected axios request");
      refreshConfig = config;
      return refresh.promise;
    };
    const client = new QueryClient();
    render(<QueryClientProvider client={client}><AuthProvider><Harness /></AuthProvider></QueryClientProvider>);
    await waitFor(() => expect(refreshConfig).toBeDefined());
    const config = refreshConfig;
    if (!config) throw new Error("Refresh request did not start");

    await navigator.locks.request("clinic-auth-session", () => {
      localStorage.setItem("auth_token", token(userB));
      localStorage.setItem("auth_refresh_token", "synthetic-refresh-B");
      localStorage.setItem("auth_user", JSON.stringify(userB));
    });
    const bToken = localStorage.getItem("auth_token");
    await act(async () => refresh.resolve(response({
      user: userA, token: token(userA), refresh_token: "synthetic-rotated-A",
    }, config)));

    expect(localStorage.getItem("auth_token")).toBe(bToken);
    expect(localStorage.getItem("auth_refresh_token")).toBe("synthetic-refresh-B");
    expect(localStorage.getItem("auth_user")).toBe(JSON.stringify(userB));
    act(() => window.dispatchEvent(new StorageEvent("storage", {
      key: "auth_user", oldValue: JSON.stringify(userA), newValue: JSON.stringify(userB),
      storageArea: localStorage,
    })));
    expect(screen.getByTestId("session")).toHaveTextContent("202:false");
  });

  it("invalidates an interceptor refresh when B starts login", async () => {
    localStorage.setItem("auth_token", token(userA));
    const refresh = deferred<AxiosResponse>();
    const login = deferred<AxiosResponse>();
    let refreshConfig: InternalAxiosRequestConfig | undefined;
    let loginConfig: InternalAxiosRequestConfig | undefined;
    axios.defaults.adapter = (config) => {
      if (!config.url?.endsWith("/auth/refresh")) throw new Error("Unexpected axios request");
      refreshConfig = config;
      return refresh.promise;
    };
    api.defaults.adapter = (config) => {
      if (config.url === "/auth/login") {
        loginConfig = config;
        return login.promise;
      }
      if (config.url === "/synthetic-private") {
        return Promise.reject(new AxiosError("synthetic 401", "ERR_BAD_REQUEST", config, undefined, response({}, config, 401)));
      }
      throw new Error("Unexpected API request");
    };
    const client = new QueryClient();
    render(<QueryClientProvider client={client}><AuthProvider><Harness /></AuthProvider></QueryClientProvider>);
    const request = api.get("/synthetic-private").catch((error: unknown) => error);
    await waitFor(() => expect(refreshConfig).toBeDefined());

    fireEvent.click(screen.getByText("Login B"));
    await waitFor(() => expect(loginConfig).toBeDefined());
    const refreshRequestConfig = refreshConfig;
    const loginRequestConfig = loginConfig;
    if (!refreshRequestConfig || !loginRequestConfig) throw new Error("Synthetic requests did not start");
    await act(async () => {
      refresh.resolve(response({
        user: userA, token: token(userA), refresh_token: "synthetic-rotated-A",
      }, refreshRequestConfig));
      await request;
    });
    expect(localStorage.getItem("auth_refresh_token")).toBe("synthetic-refresh-A");
    expect(screen.getByTestId("session")).toHaveTextContent("101:true");

    await act(async () => login.resolve(response({
      user: userB, token: token(userB), refresh_token: "synthetic-refresh-B",
    }, loginRequestConfig)));
    expect(screen.getByTestId("session")).toHaveTextContent("202:false");
    expect(localStorage.getItem("auth_refresh_token")).toBe("synthetic-refresh-B");
  });

  it("does not clear B when an interceptor refresh for A is rejected", async () => {
    localStorage.setItem("auth_token", token(userA));
    const refresh = deferred<AxiosResponse>();
    let refreshConfig: InternalAxiosRequestConfig | undefined;
    axios.defaults.adapter = (config) => {
      if (!config.url?.endsWith("/auth/refresh")) throw new Error("Unexpected axios request");
      refreshConfig = config;
      return refresh.promise;
    };
    api.defaults.adapter = async (config) => {
      if (config.url === "/auth/login") {
        return response({ user: userB, token: token(userB), refresh_token: "synthetic-refresh-B" }, config);
      }
      if (config.url === "/synthetic-private") {
        throw new AxiosError("synthetic 401", "ERR_BAD_REQUEST", config, undefined, response({}, config, 401));
      }
      throw new Error("Unexpected API request");
    };
    const client = new QueryClient();
    render(<QueryClientProvider client={client}><AuthProvider><Harness /></AuthProvider></QueryClientProvider>);
    const request = api.get("/synthetic-private").catch((error: unknown) => error);
    await waitFor(() => expect(refreshConfig).toBeDefined());
    fireEvent.click(screen.getByText("Login B"));
    await waitFor(() => expect(screen.getByTestId("session")).toHaveTextContent("202:false"));
    const config = refreshConfig;
    if (!config) throw new Error("Refresh request did not start");
    await act(async () => {
      refresh.reject(new AxiosError("synthetic 401", "ERR_BAD_REQUEST", config, undefined, response({}, config, 401)));
      await request;
    });

    expect(screen.getByTestId("session")).toHaveTextContent("202:false");
    expect(localStorage.getItem("auth_refresh_token")).toBe("synthetic-refresh-B");
    expect(localStorage.getItem("auth_user")).toBe(JSON.stringify(userB));
  });

  it("does not let a stale logout remove another account before its storage event", async () => {
    localStorage.setItem("auth_token", token(userA));
    const log = vi.spyOn(console, "error").mockImplementation(() => undefined);
    const client = new QueryClient();
    render(<QueryClientProvider client={client}><AuthProvider><Harness /></AuthProvider></QueryClientProvider>);
    await navigator.locks.request("clinic-auth-session", () => {
      localStorage.setItem("auth_token", token(userB));
      localStorage.setItem("auth_refresh_token", "synthetic-refresh-B");
      localStorage.setItem("auth_user", JSON.stringify(userB));
    });
    fireEvent.click(screen.getByText("Logout"));
    expect(localStorage.getItem("auth_refresh_token")).toBe("synthetic-refresh-B");
    expect(localStorage.getItem("auth_user")).toBe(JSON.stringify(userB));
    await waitFor(() => expect(log).toHaveBeenCalled());
  });

  it.each([true, false])(
    "does not delete or revoke a newer login of the same account before a storage event (sid: %s)",
    async (includeSid) => {
      localStorage.setItem("auth_token", token(userA, false, includeSid, 111));
      const newToken = token(userA, false, includeSid, 222);
      const log = vi.spyOn(console, "error").mockImplementation(() => undefined);
      const requests = vi.fn(async (config: InternalAxiosRequestConfig) => response({}, config));
      api.defaults.adapter = requests;
      const client = new QueryClient();
      render(<QueryClientProvider client={client}><AuthProvider><Harness /></AuthProvider></QueryClientProvider>);
      await navigator.locks.request("clinic-auth-session", () => {
        localStorage.setItem("auth_token", newToken);
        localStorage.setItem("auth_refresh_token", "synthetic-new-session");
        localStorage.setItem("auth_user", JSON.stringify(userA));
      });

      fireEvent.click(screen.getByText("Logout"));
      await waitFor(() => expect(log).toHaveBeenCalled());
      expect(localStorage.getItem("auth_token")).toBe(newToken);
      expect(localStorage.getItem("auth_refresh_token")).toBe("synthetic-new-session");
      expect(localStorage.getItem("auth_user")).toBe(JSON.stringify(userA));
      expect(requests).not.toHaveBeenCalled();
    },
  );

  it("checks session ownership after acquiring the session lock", async () => {
    localStorage.setItem("auth_token", token(userA, false, true, 111));
    const newToken = token(userA, false, true, 222);
    const entered = deferred<void>();
    const release = deferred<void>();
    const log = vi.spyOn(console, "error").mockImplementation(() => undefined);
    const requests = vi.fn(async (config: InternalAxiosRequestConfig) => response({}, config));
    api.defaults.adapter = requests;
    const client = new QueryClient();
    render(<QueryClientProvider client={client}><AuthProvider><Harness /></AuthProvider></QueryClientProvider>);

    const otherTab = navigator.locks.request("clinic-auth-session", async () => {
      entered.resolve();
      await release.promise;
      localStorage.setItem("auth_token", newToken);
      localStorage.setItem("auth_refresh_token", "synthetic-new-session");
      localStorage.setItem("auth_user", JSON.stringify(userA));
    });
    await entered.promise;
    fireEvent.click(screen.getByText("Logout"));
    await act(async () => { release.resolve(); await otherTab; });
    await waitFor(() => expect(log).toHaveBeenCalled());
    expect(localStorage.getItem("auth_token")).toBe(newToken);
    expect(localStorage.getItem("auth_refresh_token")).toBe("synthetic-new-session");
    expect(requests).not.toHaveBeenCalled();
  });

  it("fails closed when a numeric sid cannot be represented safely", async () => {
    const unsafeSid = Number.MAX_SAFE_INTEGER + 1;
    localStorage.setItem("auth_token", token(userA, false, true, unsafeSid));
    const log = vi.spyOn(console, "error").mockImplementation(() => undefined);
    const requests = vi.fn(async (config: InternalAxiosRequestConfig) => response({}, config));
    api.defaults.adapter = requests;
    const client = new QueryClient();
    render(<QueryClientProvider client={client}><AuthProvider><Harness /></AuthProvider></QueryClientProvider>);
    await navigator.locks.request("clinic-auth-session", () => {
      localStorage.setItem("auth_token", token(userA, false, true, unsafeSid));
      localStorage.setItem("auth_refresh_token", "synthetic-new-session");
    });

    fireEvent.click(screen.getByText("Logout"));
    await waitFor(() => expect(log).toHaveBeenCalled());
    expect(localStorage.getItem("auth_refresh_token")).toBe("synthetic-new-session");
    expect(requests).not.toHaveBeenCalled();
  });

  it("logs out and revokes the currently owned session", async () => {
    localStorage.setItem("auth_token", token(userA));
    const requests = vi.fn(async (config: InternalAxiosRequestConfig) => {
      if (config.url !== "/auth/logout") throw new Error("Unexpected API request");
      return response({}, config);
    });
    api.defaults.adapter = requests;
    const client = new QueryClient();
    render(<QueryClientProvider client={client}><AuthProvider><Harness /></AuthProvider></QueryClientProvider>);

    fireEvent.click(screen.getByText("Logout"));
    await waitFor(() => expect(requests).toHaveBeenCalledTimes(1));
    expect(localStorage.getItem("auth_token")).toBeNull();
    expect(localStorage.getItem("auth_refresh_token")).toBeNull();
    expect(localStorage.getItem("auth_user")).toBeNull();
    expect(JSON.parse(String(requests.mock.calls[0][0].data))).toEqual({ refresh_token: "synthetic-refresh-A" });
  });

  it.each([true, false])("logs out a same-account session after its storage event (sid: %s)", async (includeSid) => {
    const oldToken = token(userA, false, includeSid, 111);
    const newToken = token(userA, false, includeSid, 222);
    localStorage.setItem("auth_token", oldToken);
    const requests = vi.fn(async (config: InternalAxiosRequestConfig) => {
      if (config.url !== "/auth/logout") throw new Error("Unexpected API request");
      return response({}, config);
    });
    api.defaults.adapter = requests;
    const client = new QueryClient();
    render(<QueryClientProvider client={client}><AuthProvider><Harness /></AuthProvider></QueryClientProvider>);
    await navigator.locks.request("clinic-auth-session", () => {
      localStorage.setItem("auth_token", newToken);
      localStorage.setItem("auth_refresh_token", "synthetic-new-session");
      localStorage.setItem("auth_user", JSON.stringify(userA));
    });
    act(() => window.dispatchEvent(new StorageEvent("storage", {
      key: "auth_refresh_token", oldValue: "synthetic-refresh-A", newValue: "synthetic-new-session",
      storageArea: localStorage,
    })));

    fireEvent.click(screen.getByText("Logout"));
    await waitFor(() => expect(requests).toHaveBeenCalledTimes(1));
    expect(localStorage.getItem("auth_refresh_token")).toBeNull();
    expect(JSON.parse(String(requests.mock.calls[0][0].data))).toEqual({ refresh_token: "synthetic-new-session" });
  });

  it("logs out a same-account login performed in this tab", async () => {
    localStorage.setItem("auth_token", token(userA, false, true, 111));
    const requests = vi.fn(async (config: InternalAxiosRequestConfig) => {
      if (config.url === "/auth/login") {
        return response({ user: userA, token: token(userA, false, true, 222), refresh_token: "synthetic-new-session" }, config);
      }
      if (config.url === "/auth/logout") return response({}, config);
      throw new Error("Unexpected API request");
    });
    api.defaults.adapter = requests;
    const client = new QueryClient();
    render(<QueryClientProvider client={client}><AuthProvider><Harness /></AuthProvider></QueryClientProvider>);

    fireEvent.click(screen.getByText("Login A"));
    await waitFor(() => expect(localStorage.getItem("auth_refresh_token")).toBe("synthetic-new-session"));
    fireEvent.click(screen.getByText("Logout"));
    await waitFor(() => expect(requests).toHaveBeenCalledTimes(2));
    expect(localStorage.getItem("auth_refresh_token")).toBeNull();
    expect(JSON.parse(String(requests.mock.calls[1][0].data))).toEqual({ refresh_token: "synthetic-new-session" });
  });

  it("accepts a same-session refresh rotation before the storage event", async () => {
    const oldToken = token(userA, false, true, 111);
    localStorage.setItem("auth_token", oldToken);
    const requests = vi.fn(async (config: InternalAxiosRequestConfig) => {
      if (config.url !== "/auth/logout") throw new Error("Unexpected API request");
      return response({}, config);
    });
    api.defaults.adapter = requests;
    const client = new QueryClient();
    render(<QueryClientProvider client={client}><AuthProvider><Harness /></AuthProvider></QueryClientProvider>);
    await navigator.locks.request("clinic-auth-session", () => {
      localStorage.setItem("auth_token", token(userA, false, true, 111));
      localStorage.setItem("auth_refresh_token", "synthetic-rotated-A");
    });

    fireEvent.click(screen.getByText("Logout"));
    await waitFor(() => expect(requests).toHaveBeenCalledTimes(1));
    expect(localStorage.getItem("auth_refresh_token")).toBeNull();
    expect(JSON.parse(String(requests.mock.calls[0][0].data))).toEqual({ refresh_token: "synthetic-rotated-A" });
  });

  it("can logout after a same-tab interceptor refresh without sid", async () => {
    localStorage.setItem("auth_token", token(userA, false, false));
    axios.defaults.adapter = async (config) => {
      if (!config.url?.endsWith("/auth/refresh")) throw new Error("Unexpected axios request");
      return response({ user: userA, token: token(userA, false, false), refresh_token: "synthetic-rotated-A" }, config);
    };
    let attempts = 0;
    const requests = vi.fn(async (config: InternalAxiosRequestConfig) => {
      if (config.url === "/auth/logout") return response({}, config);
      if (config.url !== "/synthetic-private") throw new Error("Unexpected API request");
      attempts += 1;
      if (attempts === 1) {
        throw new AxiosError("synthetic 401", "ERR_BAD_REQUEST", config, undefined, response({}, config, 401));
      }
      return response({}, config);
    });
    api.defaults.adapter = requests;
    const client = new QueryClient();
    render(<QueryClientProvider client={client}><AuthProvider><Harness /></AuthProvider></QueryClientProvider>);

    await api.get("/synthetic-private");
    expect(localStorage.getItem("auth_refresh_token")).toBe("synthetic-rotated-A");
    fireEvent.click(screen.getByText("Logout"));
    await waitFor(() => expect(requests).toHaveBeenCalledTimes(3));
    expect(localStorage.getItem("auth_refresh_token")).toBeNull();
    expect(JSON.parse(String(requests.mock.calls[2][0].data))).toEqual({ refresh_token: "synthetic-rotated-A" });
  });

  it("shares one refresh between concurrent requests in the same session", async () => {
    localStorage.setItem("auth_token", token(userA));
    const refresh = deferred<AxiosResponse>();
    let refreshConfig: InternalAxiosRequestConfig | undefined;
    let refreshCalls = 0;
    axios.defaults.adapter = (config) => {
      if (!config.url?.endsWith("/auth/refresh")) throw new Error("Unexpected axios request");
      refreshCalls += 1;
      refreshConfig = config;
      return refresh.promise;
    };
    const attempts = new Map<string, number>();
    api.defaults.adapter = async (config) => {
      const url = config.url ?? "";
      if (url !== "/synthetic-one" && url !== "/synthetic-two") throw new Error("Unexpected API request");
      const count = (attempts.get(url) ?? 0) + 1;
      attempts.set(url, count);
      if (count === 1) {
        throw new AxiosError("synthetic 401", "ERR_BAD_REQUEST", config, undefined, response({}, config, 401));
      }
      return response({ ok: true }, config);
    };

    const requests = Promise.all([api.get("/synthetic-one"), api.get("/synthetic-two")]);
    await waitFor(() => expect(refreshConfig).toBeDefined());
    const config = refreshConfig;
    if (!config) throw new Error("Refresh request did not start");
    refresh.resolve(response({ user: userA, token: token(userA), refresh_token: "synthetic-rotated-A" }, config));
    const results = await requests;
    expect(results).toHaveLength(2);
    expect(refreshCalls).toBe(1);
    expect(localStorage.getItem("auth_refresh_token")).toBe("synthetic-rotated-A");
  });

  it.each(["success", "failure"] as const)(
    "keeps B's credentials and state when the real refresh path for A ends with %s",
    async (outcome) => {
      const refresh = deferred<AxiosResponse>();
      let refreshConfig: InternalAxiosRequestConfig | undefined;
      axios.defaults.adapter = (config) => {
        if (!config.url?.endsWith("/auth/refresh")) throw new Error("Unexpected axios request");
        refreshConfig = config;
        return refresh.promise;
      };
      api.defaults.adapter = async (config) => {
        if (config.url !== "/auth/login") throw new Error("Unexpected API request");
        return response({ user: userB, token: token(userB), refresh_token: "synthetic-refresh-B" }, config);
      };
      const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
      render(<QueryClientProvider client={client}><AuthProvider><Harness /></AuthProvider></QueryClientProvider>);
      await waitFor(() => expect(refreshConfig).toBeDefined());

      fireEvent.click(screen.getByText("Login B"));
      await waitFor(() => expect(screen.getByTestId("session")).toHaveTextContent("202:false"));
      client.setQueryData(["clinic-reviews", "eligible", 202], ["B"]);
      const bToken = localStorage.getItem("auth_token");
      const config = refreshConfig;
      if (!config) throw new Error("Refresh request did not start");

      await act(async () => {
        if (outcome === "success") {
          refresh.resolve(response({
            user: userA, token: token(userA), refresh_token: "synthetic-rotated-A",
          }, config));
        } else {
          refresh.reject(new AxiosError("synthetic rejection", "ERR_BAD_REQUEST", config, undefined, response({}, config, 401)));
        }
      });

      expect(screen.getByTestId("session")).toHaveTextContent("202:false");
      expect(localStorage.getItem("auth_token")).toBe(bToken);
      expect(localStorage.getItem("auth_refresh_token")).toBe("synthetic-refresh-B");
      expect(localStorage.getItem("auth_user")).toBe(JSON.stringify(userB));
      expect(client.getQueryData(["clinic-reviews", "eligible", 202])).toEqual(["B"]);
    },
  );
});
