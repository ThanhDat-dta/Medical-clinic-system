import { act, renderHook } from "@testing-library/react";
import type { AxiosResponse, InternalAxiosRequestConfig } from "axios";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { api } from "../services/api";
import { usePrivateFilePreview } from "./usePrivateFilePreview";

const originalAdapter = api.defaults.adapter;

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

function makePreview() {
  const preview = {
    closed: false,
    opener: window,
    location: { href: "about:blank" },
    close: vi.fn(() => {
      preview.closed = true;
    }),
  };

  return preview as unknown as Window;
}

function makeResponse(
  data: Blob,
  config: InternalAxiosRequestConfig,
): AxiosResponse<Blob> {
  return {
    data,
    status: 200,
    statusText: "OK",
    headers: {},
    config,
  };
}

describe("usePrivateFilePreview", () => {
  let preview: Window;
  let setError: (message: string | null) => void;
  let createObjectURL: ReturnType<typeof vi.fn>;
  let revokeObjectURL: ReturnType<typeof vi.fn>;

  beforeEach(() => {
    installLocks();
    
    localStorage.clear();
    localStorage.setItem("auth_token", "synthetic-access-token");

    preview = makePreview();
    setError = vi.fn<(message: string | null) => void>();

    vi.spyOn(window, "open").mockReturnValue(preview);

    createObjectURL = vi.fn(() => "blob:private-preview");
    revokeObjectURL = vi.fn();

    Object.defineProperty(URL, "createObjectURL", {
      configurable: true,
      value: createObjectURL,
    });

    Object.defineProperty(URL, "revokeObjectURL", {
      configurable: true,
      value: revokeObjectURL,
    });
  });

  afterEach(() => {
    api.defaults.adapter = originalAdapter;
    vi.restoreAllMocks();
    vi.useRealTimers();
    localStorage.clear();
    Reflect.deleteProperty(navigator, "locks");
  });

  it("opens the authenticated private file and accepts an allowed MIME type", async () => {
    let requestConfig: InternalAxiosRequestConfig | undefined;

    api.defaults.adapter = async (config) => {
      requestConfig = config;

      return makeResponse(
        new Blob(["synthetic image"], { type: "image/png" }),
        config,
      );
    };

    const { result, unmount } = renderHook(() =>
      usePrivateFilePreview(setError),
    );

    await act(async () => {
      await result.current(
        "/medical-images/123/content",
        ["image/png", "image/jpeg"],
        "Không thể mở tệp.",
      );
    });

    expect(window.open).toHaveBeenCalledWith("about:blank", "_blank");
    expect(preview.opener).toBeNull();
    expect(requestConfig?.url).toContain("/medical-images/123/content");
    expect(requestConfig?.headers.Authorization).toBe(
      "Bearer synthetic-access-token",
    );
    expect(requestConfig?.responseType).toBe("blob");
    expect(createObjectURL).toHaveBeenCalledOnce();
    expect(preview.location.href).toBe("blob:private-preview");
    expect(setError).toHaveBeenCalledWith(null);

    unmount();

    expect(revokeObjectURL).toHaveBeenCalledWith("blob:private-preview");
    expect(preview.close).toHaveBeenCalled();
  });

  it("reports an error when the browser blocks the popup", async () => {
    vi.mocked(window.open).mockReturnValueOnce(null);

    const { result } = renderHook(() =>
      usePrivateFilePreview(setError),
    );

    await act(async () => {
      await result.current(
        "/medical-images/123/content",
        ["image/png"],
        "Không thể mở tệp.",
      );
    });

    expect(setError).toHaveBeenCalledWith(
      expect.stringContaining("Trình duyệt đã chặn"),
    );
    expect(createObjectURL).not.toHaveBeenCalled();
  });

  it("rejects a MIME type that is not in the allowlist", async () => {
    api.defaults.adapter = async (config) =>
      makeResponse(
        new Blob(["synthetic document"], { type: "text/html" }),
        config,
      );

    const { result } = renderHook(() =>
      usePrivateFilePreview(setError),
    );

    await act(async () => {
      await result.current(
        "/medical-images/123/content",
        ["image/png", "application/pdf"],
        "Không thể mở tệp.",
      );
    });

    expect(createObjectURL).not.toHaveBeenCalled();
    expect(preview.close).toHaveBeenCalled();
    expect(setError).toHaveBeenCalled();
  });

  it("closes the popup and reports the fallback error when the API fails", async () => {
    api.defaults.adapter = async () => {
      throw new Error("Synthetic API failure");
    };

    const { result } = renderHook(() =>
      usePrivateFilePreview(setError),
    );

    await act(async () => {
      await result.current(
        "/medical-images/123/content",
        ["image/png"],
        "Không thể mở tệp y tế.",
      );
    });

    expect(preview.close).toHaveBeenCalled();
    expect(setError).toHaveBeenCalled();
    expect(createObjectURL).not.toHaveBeenCalled();
  });

  it("revokes the object URL after the preview window is closed", async () => {
    vi.useFakeTimers();

    api.defaults.adapter = async (config) =>
      makeResponse(
        new Blob(["synthetic image"], { type: "image/png" }),
        config,
      );

    const { result } = renderHook(() =>
      usePrivateFilePreview(setError),
    );

    await act(async () => {
      await result.current(
        "/medical-images/123/content",
        ["image/png"],
        "Không thể mở tệp.",
      );
    });

    expect(revokeObjectURL).not.toHaveBeenCalled();

    (preview as unknown as { closed: boolean }).closed = true;

    await act(async () => {
      vi.advanceTimersByTime(1000);
    });

    expect(revokeObjectURL).toHaveBeenCalledWith("blob:private-preview");

    vi.useRealTimers();
  });
});
