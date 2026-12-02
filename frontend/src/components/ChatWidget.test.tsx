import axios, {
  AxiosError,
  type AxiosAdapter,
  type AxiosResponse,
  type InternalAxiosRequestConfig,
} from "axios";
import { act, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { api, invalidatePendingRefresh, postWithStableIdempotencyKey } from "../services/api";
import ChatWidget from "./ChatWidget";

type MockChatResponse = {
  reply?: unknown;
  request_status?: unknown;
  error?: unknown;
  automatic_retry?: unknown;
};

const firstKey = "11111111-1111-4111-8111-111111111111";
const secondKey = "22222222-2222-4222-8222-222222222222";
const thirdKey = "33333333-3333-4333-8333-333333333333";
const originalAdapter = api.defaults.adapter;
const originalScrollTo = Object.getOwnPropertyDescriptor(HTMLElement.prototype, "scrollTo");
let originalNavigatorLocks: PropertyDescriptor | undefined;
let generatedKeys: string[];

type RecordedApiCall = [url: unknown, data?: unknown, config?: unknown];
type ApiPostSpy = { mock: { calls: RecordedApiCall[] } };

function response<T>(
  data: T,
  status = 200,
  config: InternalAxiosRequestConfig = {} as InternalAxiosRequestConfig,
): AxiosResponse<T> {
  return { data, status, statusText: "", headers: {}, config };
}

function axiosFailure(status: number, error: string): Error {
  return Object.assign(new Error(error), {
    isAxiosError: true,
    response: { status, data: { error } },
  });
}

function networkFailure(): Error {
  return Object.assign(new Error("Network Error"), { isAxiosError: true });
}

function mockChatApi(outcomes: Array<AxiosResponse<MockChatResponse> | Error>) {
  const post = vi.spyOn(api, "post");
  post.mockImplementation(async (url) => {
    if (url === "/chat/conversations") {
      return response({ conversation: { id: 42 } }, 201) as never;
    }

    const outcome = outcomes.shift();
    if (!outcome) throw new Error(`Unexpected chat request: ${String(url)}`);
    if (outcome instanceof Error) throw outcome;
    return outcome as never;
  });
  return post;
}

async function renderOpenWidget() {
  render(<ChatWidget />);
  fireEvent.click(screen.getByRole("button", { name: "Mở chatbot tư vấn AI" }));

  await waitFor(() => {
    expect(screen.getByRole("textbox")).not.toBeDisabled();
  });
}

function submitMessage(message: string) {
  fireEvent.change(screen.getByRole("textbox"), { target: { value: message } });
  const form = screen.getByRole("textbox").closest("form");
  if (!form) throw new Error("Chat form was not rendered.");
  fireEvent.submit(form);
}

function messageCalls(post: ApiPostSpy): RecordedApiCall[] {
  return post.mock.calls.filter(([url]) => String(url).includes("/messages"));
}

function callKey(call: RecordedApiCall): unknown {
  const config = call[2] as { headers?: Record<string, unknown> } | undefined;
  return config?.headers?.["Idempotency-Key"];
}

function callBody(call: RecordedApiCall): unknown {
  return call[1];
}

beforeEach(() => {
  generatedKeys = [firstKey, secondKey, thirdKey];
  vi.stubGlobal("crypto", {
    randomUUID: vi.fn(() => generatedKeys.shift() ?? thirdKey),
    getRandomValues: vi.fn((bytes: Uint8Array) => bytes),
    subtle: { digest: vi.fn(async () => new Uint8Array(32).buffer) },
  });
  Object.defineProperty(HTMLElement.prototype, "scrollTo", {
    configurable: true,
    value: vi.fn(),
  });
  api.defaults.adapter = originalAdapter;
  const get = vi.spyOn(api, "get");

  get.mockImplementation(async (url) => {
    if (url === "/chat/conversations/latest") {
      return response({ conversation: null }) as never;
    }

    if (/^\/chat\/conversations\/\d+$/.test(String(url))) {
      return response({ messages: [] }) as never;
    }

    throw new Error(`Unexpected chat GET request: ${String(url)}`);
  });
  localStorage.clear();
  sessionStorage.clear();
});

afterEach(() => {
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
  api.defaults.adapter = originalAdapter;
  localStorage.clear();
  sessionStorage.clear();

  if (originalScrollTo) {
    Object.defineProperty(HTMLElement.prototype, "scrollTo", originalScrollTo);
  } else {
    Reflect.deleteProperty(HTMLElement.prototype, "scrollTo");
  }

  if (originalNavigatorLocks) {
    Object.defineProperty(navigator, "locks", originalNavigatorLocks);
  } else {
    Reflect.deleteProperty(navigator, "locks");
  }
  originalNavigatorLocks = undefined;
});

describe("ChatWidget idempotency", () => {
  it("sends a new UUID Idempotency-Key with the frozen message payload", async () => {
    const post = mockChatApi([
      response({ reply: "Completed reply", request_status: "completed" }),
    ]);
    await renderOpenWidget();

    submitMessage("  My question  ");
    await screen.findByText("Completed reply");

    const [call] = messageCalls(post);
    expect(callKey(call)).toBe(firstKey);
    expect(callBody(call)).toEqual({ message: "My question" });
    expect(sessionStorage.length).toBe(0);
    expect(localStorage.length).toBe(0);
  });

  it("retries the same operation with the same key and payload", async () => {
    const post = mockChatApi([
      networkFailure(),
      response({ reply: "Recovered reply", request_status: "completed" }),
    ]);
    await renderOpenWidget();

    submitMessage("Keep this exact message");
    fireEvent.click(await screen.findByRole("button", { name: "Thử lại cùng yêu cầu" }));
    await screen.findByText("Recovered reply");

    const calls = messageCalls(post);
    expect(calls).toHaveLength(2);
    expect(callKey(calls[1])).toBe(callKey(calls[0]));
    expect(callBody(calls[1])).toEqual(callBody(calls[0]));
  });

  it("creates a fresh key for a new operation with identical text", async () => {
    const post = mockChatApi([
      response({ reply: "First completed", request_status: "completed" }),
      response({ reply: "Second completed", request_status: "completed" }),
    ]);
    await renderOpenWidget();

    submitMessage("Same question");
    await screen.findByText("First completed");
    submitMessage("Same question");
    await screen.findByText("Second completed");

    const calls = messageCalls(post);
    expect(callKey(calls[0])).toBe(firstKey);
    expect(callKey(calls[1])).toBe(secondKey);
  });

  it("blocks double-submit while conversation creation is in flight", async () => {
    let resolveConversation!: (value: AxiosResponse<{ conversation: { id: number } }>) => void;
    const conversationPromise = new Promise<AxiosResponse<{ conversation: { id: number } }>>(
      (resolve) => {
        resolveConversation = resolve;
      },
    );
    const post = vi.spyOn(api, "post");
    post.mockImplementation(async (url) => {
      if (url === "/chat/conversations") return conversationPromise as never;
      return response({ reply: "One operation", request_status: "completed" }) as never;
    });
    await renderOpenWidget();

    submitMessage("Only once");
    submitMessage("Only once");
    expect(post.mock.calls.filter(([url]) => url === "/chat/conversations")).toHaveLength(1);

    await act(async () => {
      resolveConversation(response({ conversation: { id: 42 } }, 201));
    });
    await screen.findByText("One operation");
    expect(messageCalls(post)).toHaveLength(1);
    expect(generatedKeys).toHaveLength(2);
  });

  it("keeps a 202 response pending without treating it as a reply or retrying", async () => {
    const post = mockChatApi([
      response({ error: "CHAT_REQUEST_PENDING", automatic_retry: false }, 202),
    ]);
    await renderOpenWidget();

    submitMessage("Still processing");
    await screen.findByText(/Yêu cầu đang được xử lý/);

    expect(messageCalls(post)).toHaveLength(1);
    expect(screen.queryByText("undefined")).not.toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Kiểm tra trạng thái" })).toBeInTheDocument();
  });

  it("keeps a 503 unknown operation and does not retry automatically", async () => {
    const post = mockChatApi([axiosFailure(503, "CHAT_REQUEST_UNKNOWN")]);
    await renderOpenWidget();

    submitMessage("Unknown outcome");
    await screen.findByText(/Chưa xác định được kết quả/);

    expect(messageCalls(post)).toHaveLength(1);
    expect(screen.queryByRole("button", { name: "Thử lại cùng yêu cầu" })).not.toBeInTheDocument();
    expect(callKey(messageCalls(post)[0])).toBe(firstKey);
  });

  it("shows a 409 mismatch without creating a replacement key or retrying", async () => {
    const post = mockChatApi([axiosFailure(409, "CHAT_IDEMPOTENCY_CONFLICT")]);
    await renderOpenWidget();

    submitMessage("Conflicting operation");
    await screen.findByText(/Khóa yêu cầu đã gắn với nội dung khác/);

    expect(messageCalls(post)).toHaveLength(1);
    expect(generatedKeys).toHaveLength(2);
    expect(screen.queryByRole("button", { name: "Thử lại cùng yêu cầu" })).not.toBeInTheDocument();
  });

  it("offers a manual same-key retry after a network failure", async () => {
    const post = mockChatApi([
      networkFailure(),
      response({ reply: "Manual retry completed", request_status: "completed" }),
    ]);
    await renderOpenWidget();

    submitMessage("Network interrupted");
    const retry = await screen.findByRole("button", { name: "Thử lại cùng yêu cầu" });
    expect(messageCalls(post)).toHaveLength(1);

    fireEvent.click(retry);
    await screen.findByText("Manual retry completed");
    expect(messageCalls(post)).toHaveLength(2);
    expect(callKey(messageCalls(post)[1])).toBe(callKey(messageCalls(post)[0]));
  });

  it("ends an operation only after a valid completed response", async () => {
    const post = mockChatApi([
      response({ reply: "Valid final reply", request_status: "completed" }),
    ]);
    await renderOpenWidget();

    submitMessage("Complete me");
    await screen.findByText("Valid final reply");

    expect(messageCalls(post)).toHaveLength(1);
    expect(screen.queryByText(/đang được xử lý/)).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Kiểm tra trạng thái" })).not.toBeInTheDocument();
  });

  it("retains the operation after an invalid response and checks status with the same key", async () => {
    const post = mockChatApi([
      response({ reply: "Not a completed response" }),
      response({ reply: "Confirmed reply", request_status: "completed" }),
    ]);
    await renderOpenWidget();

    submitMessage("Check the response");
    await screen.findByText(/chưa được xác nhận hoàn tất/);
    expect(screen.queryByText("Not a completed response")).not.toBeInTheDocument();

    fireEvent.click(screen.getByRole("button", { name: "Kiểm tra trạng thái" }));
    await screen.findByText("Confirmed reply");

    const calls = messageCalls(post);
    expect(callKey(calls[1])).toBe(callKey(calls[0]));
    expect(callBody(calls[1])).toEqual(callBody(calls[0]));
  });

  it("retries the frozen payload even after the input changes", async () => {
    const post = mockChatApi([
      networkFailure(),
      response({ reply: "Original operation completed", request_status: "completed" }),
    ]);
    await renderOpenWidget();

    submitMessage("Original payload");
    const retry = await screen.findByRole("button", { name: "Thử lại cùng yêu cầu" });
    fireEvent.change(screen.getByRole("textbox"), { target: { value: "Edited input" } });
    fireEvent.click(retry);
    await screen.findByText("Original operation completed");

    const calls = messageCalls(post);
    expect(callBody(calls[1])).toEqual({ message: "Original payload" });
    expect(callKey(calls[1])).toBe(callKey(calls[0]));
    expect(screen.getByRole("textbox")).toHaveValue("Edited input");
  });

  it("preserves the key and payload through the Axios auth-refresh replay", async () => {
    invalidatePendingRefresh();
    localStorage.setItem("auth_token", "synthetic-expired-access");
    localStorage.setItem("auth_refresh_token", "synthetic-refresh-token");
    localStorage.setItem("auth_user", JSON.stringify({ id: 7, role: "patient" }));
    originalNavigatorLocks = Object.getOwnPropertyDescriptor(navigator, "locks");
    Object.defineProperty(navigator, "locks", {
      configurable: true,
      value: {
        request: async (_name: string, callback: () => unknown) => callback(),
      },
    });

    const messageRequests: Array<{ data: unknown; key: unknown }> = [];
    const adapter: AxiosAdapter = async (config) => {
      if (config.url === "/chat/conversations") {
        return response({ conversation: { id: 42 } }, 201, config);
      }

      messageRequests.push({
        data: config.data,
        key: config.headers.get("Idempotency-Key"),
      });
      if (messageRequests.length === 1) {
        throw new AxiosError(
          "Unauthorized",
          "ERR_BAD_REQUEST",
          config,
          undefined,
          response({ error: "UNAUTHORIZED" }, 401, config),
        );
      }
      return response({ reply: "Authentication recovered", request_status: "completed" }, 200, config);
    };
    api.defaults.adapter = adapter;
    vi.spyOn(axios, "post").mockResolvedValue(
      response({
        token: "synthetic-new-access",
        refresh_token: "synthetic-new-refresh",
        user: { id: 7, role: "patient" },
      }) as never,
    );
    await renderOpenWidget();

    submitMessage("Preserve through refresh");
    await screen.findByText("Authentication recovered");

    expect(messageRequests).toHaveLength(2);
    expect(messageRequests[0].key).toBe(firstKey);
    expect(messageRequests[1].key).toBe(messageRequests[0].key);
    expect(messageRequests[1].data).toBe(messageRequests[0].data);
  });

  it("leaves the shared stable-key helper retry contract intact", async () => {
    const request = vi.spyOn(api, "request")
      .mockRejectedValueOnce(networkFailure())
      .mockResolvedValueOnce(response({}) as never);

    await expect(
      postWithStableIdempotencyKey("/doctor/queue-entries/801/accept", {}, "doctor-queue-test"),
    ).rejects.toBeInstanceOf(Error);
    await postWithStableIdempotencyKey(
      "/doctor/queue-entries/801/accept",
      {},
      "doctor-queue-test",
    );

    const first = request.mock.calls[0][0]?.headers?.["Idempotency-Key"];
    const second = request.mock.calls[1][0]?.headers?.["Idempotency-Key"];
    expect(first).toEqual(expect.any(String));
    expect(second).toBe(first);
  });
});

describe("ChatWidget conversation restoration", () => {
  it("restores the latest conversation and its messages", async () => {
    vi.spyOn(api, "get").mockImplementation(async (url) => {
      if (url === "/chat/conversations/latest") {
        return response({
          conversation: { id: 77, language: "vi" },
        }) as never;
      }

      if (url === "/chat/conversations/77") {
        return response({
          messages: [
            {
              id: 101,
              role: "user",
              content: "Tôi muốn hỏi về lịch khám",
            },
            {
              id: 102,
              role: "assistant",
              content: "Bạn muốn tìm lịch khám chuyên khoa nào?",
            },
          ],
        }) as never;
      }

      throw new Error(`Unexpected GET: ${String(url)}`);
    });

    render(<ChatWidget />);
    fireEvent.click(
      screen.getByRole("button", { name: "Mở chatbot tư vấn AI" }),
    );

    expect(
      await screen.findByText("Tôi muốn hỏi về lịch khám"),
    ).toBeInTheDocument();

    expect(
      screen.getByText("Bạn muốn tìm lịch khám chuyên khoa nào?"),
    ).toBeInTheDocument();
  });

  it("does not create a new conversation when history restoration fails", async () => {
    const get = vi.spyOn(api, "get");

    get.mockImplementation(async (url) => {
      if (url === "/chat/conversations/latest") {
        return response({
          conversation: { id: 77, language: "vi" },
        }) as never;
      }

      if (url === "/chat/conversations/77") {
        throw new Error("History unavailable");
      }

      throw new Error(`Unexpected GET: ${String(url)}`);
    });

    const post = vi.spyOn(api, "post");

    render(<ChatWidget />);
    fireEvent.click(
      screen.getByRole("button", { name: "Mở chatbot tư vấn AI" }),
    );

    expect(
      await screen.findByRole("alert"),
    ).toBeInTheDocument();

    expect(post).not.toHaveBeenCalled();
  });
});