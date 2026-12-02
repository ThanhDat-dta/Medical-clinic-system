import { useState, useRef, useEffect, type FormEvent } from "react";
import { MessageCircle, X, Send, Loader2, AlertTriangle } from "lucide-react";
import axios from "axios";
import { api } from "../services/api";
import { getApiErrorPayload } from "../utils/apiError";
import type { ChatMessage } from "../types";
import ReactMarkdown from "react-markdown";

type ChatOperationStatus =
  | "sending"
  | "pending"
  | "unknown"
  | "network-error"
  | "conflict"
  | "invalid-response"
  | "error";

type ChatWidgetMessage = ChatMessage & { operationKey?: string };

type ChatOperation = {
  key: string;
  conversationId: number;
  message: string;
  status: ChatOperationStatus;
  error?: string;
};

type ChatResponse = {
  reply?: unknown;
  request_status?: unknown;
  error?: unknown;
};

function createChatIdempotencyKey(): string {
  const cryptoApi = globalThis.crypto;

  if (typeof cryptoApi.randomUUID === "function") {
    return cryptoApi.randomUUID();
  }

  const bytes = cryptoApi.getRandomValues(new Uint8Array(16));
  bytes[6] = (bytes[6] & 0x0f) | 0x40;
  bytes[8] = (bytes[8] & 0x3f) | 0x80;
  const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, "0")).join("");

  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

/**
 * ChatWidget - Chatbot AI hỗ trợ tư vấn/hỏi đáp cho bệnh nhân.
 * Hỗ trợ song ngữ Việt/Anh, luôn hiển thị disclaimer y tế nhận từ backend.
 * Không bắt buộc realtime (theo yêu cầu nghiệp vụ) - dùng request/response đơn giản.
 */
export default function ChatWidget() {
  const [isOpen, setIsOpen] = useState(false);
  const [conversationId, setConversationId] = useState<number | null>(null);
  const [messages, setMessages] = useState<ChatWidgetMessage[]>([]);
  const [operations, setOperations] = useState<ChatOperation[]>([]);
  const [input, setInput] = useState("");
  const [isSending, setIsSending] = useState(false);
  const [language, setLanguage] = useState<"vi" | "en">("vi");
  const scrollRef = useRef<HTMLDivElement>(null);
  const sendingRef = useRef(false);
  const operationsRef = useRef(new Map<string, ChatOperation>());
  const [restoreStatus, setRestoreStatus] = useState<
    "idle" | "loading" | "ready" | "error"
  >("idle");

  const restorePromiseRef = useRef<Promise<void> | null>(null);
  const restoreCompletedRef = useRef(false);

  useEffect(() => {
    scrollRef.current?.scrollTo({ top: scrollRef.current.scrollHeight, behavior: "smooth" });
  }, [messages]);

  async function ensureConversation() {
    if (conversationId) return conversationId;
    const { data } = await api.post("/chat/conversations", { language });
    setConversationId(data.conversation.id);
    return data.conversation.id;
  }

  function restoreConversation(): Promise<void> {
    if (restoreCompletedRef.current) {
      return Promise.resolve();
    }

    if (restorePromiseRef.current) {
      return restorePromiseRef.current;
    }

    setRestoreStatus("loading");

    const request = (async () => {
      try {
        const latestResponse = await api.get("/chat/conversations/latest");
        const conversation = latestResponse.data?.conversation;

        if (conversation === null || conversation === undefined) {
          setConversationId(null);
          setMessages([
            {
              role: "assistant",
              content:
                language === "vi"
                  ? "Xin chào! Tôi là trợ lý AI của phòng khám. Tôi có thể giúp bạn tìm hiểu thông tin sức khỏe, hướng dẫn đặt lịch khám, hoặc gợi ý chuyên khoa phù hợp. Tôi không thể chẩn đoán hay kê đơn. Bạn cần hỗ trợ gì?"
                  : "Hi! I'm the clinic's AI assistant. I can explain health information, guide you through booking, or suggest a relevant specialty. I cannot diagnose or prescribe. How can I help?",
            },
          ]);

          restoreCompletedRef.current = true;
          setRestoreStatus("ready");
          return;
        }

        const conversationId = conversation.id;

        if (
          !Number.isSafeInteger(conversationId) ||
          conversationId <= 0
        ) {
          throw new Error("Invalid conversation response.");
        }

        const historyResponse = await api.get(
          `/chat/conversations/${conversationId}`,
        );

        const history = historyResponse.data?.messages;

        if (!Array.isArray(history)) {
          throw new Error("Invalid conversation history response.");
        }

        const validMessages = history.every((message: unknown) => {
          if (typeof message !== "object" || message === null) {
            return false;
          }

          const item = message as ChatMessage;

          return (
            ["user", "assistant", "system"].includes(item.role) &&
            typeof item.content === "string" &&
            (
              item.id === undefined ||
              (Number.isSafeInteger(item.id) && item.id > 0)
            )
          );
        });

        if (!validMessages) {
          throw new Error("Invalid message in conversation history.");
        }

        setConversationId(conversationId);

        if (conversation.language === "vi" || conversation.language === "en") {
          setLanguage(conversation.language);
        }

        setMessages(history as ChatWidgetMessage[]);

        restoreCompletedRef.current = true;
        setRestoreStatus("ready");
      } catch {
        setRestoreStatus("error");
      }
    })();

    restorePromiseRef.current = request.finally(() => {
      restorePromiseRef.current = null;
    });

    return restorePromiseRef.current;
  }

  function saveOperation(operation: ChatOperation) {
    operationsRef.current.set(operation.key, operation);
    setOperations(Array.from(operationsRef.current.values()));
  }

  function removeOperation(key: string) {
    operationsRef.current.delete(key);
    setOperations(Array.from(operationsRef.current.values()));
  }

  function operationStatusText(operation: ChatOperation): string {
    if (operation.status === "sending") {
      return language === "vi" ? "Đang gửi yêu cầu..." : "Sending request...";
    }
    if (operation.status === "pending") {
      return language === "vi"
        ? "Yêu cầu đang được xử lý; chưa có phản hồi cuối cùng."
        : "The request is still processing; no final reply is available.";
    }
    if (operation.status === "unknown") {
      return language === "vi"
        ? "Chưa xác định được kết quả. Hệ thống sẽ không tự gửi lại yêu cầu."
        : "The outcome is unknown. The request will not be retried automatically.";
    }
    if (operation.status === "network-error") {
      return language === "vi"
        ? "Mất kết nối trước khi nhận được kết quả. Có thể thử lại cùng yêu cầu."
        : "The connection failed before a result was received. You can retry this request.";
    }
    if (operation.status === "conflict") {
      return language === "vi"
        ? "Khóa yêu cầu đã gắn với nội dung khác. Không gửi lại bằng khóa mới."
        : "This request key is already associated with different content. It was not resent with a new key.";
    }
    if (operation.status === "invalid-response") {
      return language === "vi"
        ? "Phản hồi không hợp lệ; yêu cầu chưa được xác nhận hoàn tất."
        : "The response was invalid; completion has not been confirmed.";
    }

    return operation.error
      ?? (language === "vi" ? "Không thể hoàn tất yêu cầu." : "The request could not be completed.");
  }

  async function sendOperation(operation: ChatOperation) {
    saveOperation({ ...operation, status: "sending", error: undefined });

    try {
      const response = await api.post<ChatResponse>(
        `/chat/conversations/${operation.conversationId}/messages`,
        { message: operation.message },
        { headers: { "Idempotency-Key": operation.key } },
      );
      const errorCode = typeof response.data?.error === "string"
        ? response.data.error
        : undefined;

      if (response.status === 202 || errorCode === "CHAT_REQUEST_PENDING") {
        saveOperation({ ...operation, status: "pending" });
        return;
      }

      if (response.status === 409 || errorCode === "CHAT_IDEMPOTENCY_CONFLICT") {
        saveOperation({ ...operation, status: "conflict" });
        return;
      }

      if (errorCode === "CHAT_REQUEST_UNKNOWN") {
        saveOperation({ ...operation, status: "unknown" });
        return;
      }

      const reply = response.data?.reply;
      if (
        response.status >= 200
        && response.status < 300
        && response.data?.request_status === "completed"
        && typeof reply === "string"
        && reply.trim() !== ""
      ) {
        setMessages((current) => [...current, { role: "assistant", content: reply }]);
        removeOperation(operation.key);
        return;
      }

      saveOperation({
        ...operation,
        status: "invalid-response",
        error: language === "vi"
          ? "Phản hồi từ máy chủ không đúng định dạng."
          : "The server response did not match the expected format.",
      });
    } catch (error: unknown) {
      const payload = getApiErrorPayload(error);
      const errorCode = payload?.error;
      const status = axios.isAxiosError(error)
        ? error.response?.status
        : payload?.status;

      if (status === 409 || errorCode === "CHAT_IDEMPOTENCY_CONFLICT") {
        saveOperation({ ...operation, status: "conflict" });
        return;
      }

      if (status === 503 && errorCode === "CHAT_REQUEST_UNKNOWN") {
        saveOperation({ ...operation, status: "unknown" });
        return;
      }

      if (axios.isAxiosError(error) && !error.response) {
        saveOperation({ ...operation, status: "network-error" });
        return;
      }

      saveOperation({
        ...operation,
        status: "error",
        error: typeof errorCode === "string"
          ? errorCode
          : language === "vi"
            ? "Xin lỗi, hiện tôi chưa thể phản hồi. Vui lòng thử lại sau hoặc liên hệ trực tiếp phòng khám."
            : "Sorry, I cannot respond right now. Please try again later or contact the clinic.",
      });
    }
  }

  async function runOperationAction(action: () => Promise<void>) {
    if (sendingRef.current) return;

    sendingRef.current = true;
    setIsSending(true);
    try {
      await action();
    } finally {
      sendingRef.current = false;
      setIsSending(false);
    }
  }

  async function retryOperation(key: string) {
    const operation = operationsRef.current.get(key);
    if (!operation || operation.status !== "network-error") return;

    await runOperationAction(() => sendOperation(operation));
  }

  async function checkOperationStatus(key: string) {
    const operation = operationsRef.current.get(key);
    if (
      !operation
      || (operation.status !== "pending" && operation.status !== "invalid-response")
    ) {
      return;
    }

    await runOperationAction(() => sendOperation(operation));
  }

  async function handleOpen() {
    setIsOpen(true);
    await restoreConversation();
  }

  async function handleSend(e: FormEvent) {
    e.preventDefault();
    const userMessage = input.trim();
    if (
      !userMessage ||
      sendingRef.current ||
      restoreStatus !== "ready"
    ) {
      return;
    }

    await runOperationAction(async () => {
      try {
        const convId = await ensureConversation();
        const operation: ChatOperation = {
          key: createChatIdempotencyKey(),
          conversationId: convId,
          message: userMessage,
          status: "sending",
        };

        saveOperation(operation);
        setMessages((current) => [
          ...current,
          { role: "user", content: userMessage, operationKey: operation.key },
        ]);
        setInput("");
        await sendOperation(operation);
      } catch (error: unknown) {
        const serverMessage = getApiErrorPayload(error)?.error;
        setMessages((current) => [
          ...current,
          {
            role: "assistant",
            content: typeof serverMessage === "string"
              ? serverMessage
              : language === "vi"
                ? "Không thể bắt đầu cuộc trò chuyện. Nội dung vẫn được giữ lại để bạn thử lại."
                : "Could not start the conversation. Your message is still available to try again.",
          },
        ]);
      }
    });
  }

  const operationsByKey = new Map(operations.map((operation) => [operation.key, operation]));

  if (!isOpen) {
    return (
      <button
        onClick={handleOpen}
        className="fixed bottom-6 right-6 w-14 h-14 rounded-full bg-primary text-white shadow-lg flex items-center justify-center hover:scale-105 transition-transform z-40"
        aria-label="Mở chatbot tư vấn AI"
      >
        <MessageCircle className="w-6 h-6" />
      </button>
    );
  }

  return (
    <div className="fixed bottom-6 right-6 w-full max-w-sm h-[32rem] bg-white dark:bg-darksurface rounded-2xl shadow-2xl border border-gray-200 dark:border-gray-800 flex flex-col z-40">
      <div className="flex items-center justify-between px-4 py-3 border-b border-gray-200 dark:border-gray-800">
        <div>
          <p className="font-semibold text-sm text-gray-900 dark:text-white">Trợ lý AI tư vấn sức khỏe</p>
          <p className="text-xs text-gray-400">Chỉ mang tính tham khảo, không thay thế bác sĩ</p>
        </div>
        <div className="flex items-center gap-2">
          <select
            value={language}
            onChange={(e) => setLanguage(e.target.value as "vi" | "en")}
            className="text-xs bg-transparent border border-gray-200 dark:border-gray-700 rounded px-1.5 py-0.5"
          >
            <option value="vi">VI</option>
            <option value="en">EN</option>
          </select>
          <button onClick={() => setIsOpen(false)} aria-label="Đóng chatbot">
            <X className="w-4 h-4 text-gray-400" />
          </button>
        </div>
      </div>
      <div className="mx-4 mt-3 rounded-lg bg-amber-50 dark:bg-amber-950/30 border border-amber-200 dark:border-amber-800 px-3 py-2 text-xs text-amber-800 dark:text-amber-200 flex gap-2">
        <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" />
        <span>
          {language === "vi"
            ? "AI chỉ cung cấp thông tin tham khảo, không thay thế bác sĩ. Nếu đau ngực, khó thở, yếu liệt, bất tỉnh hoặc chảy máu nhiều, hãy gọi 115 ngay."
            : "AI provides general information only and does not replace a doctor. For chest pain, breathing difficulty, weakness, unconsciousness, or heavy bleeding, call emergency services now."}
        </span>
      </div>

      <div ref={scrollRef} className="flex-1 overflow-y-auto px-4 py-3 space-y-3">
        {restoreStatus === "loading" && (
          <div role="status" className="text-center text-sm text-gray-500">
            {language === "vi"
              ? "Đang tải cuộc trò chuyện..."
              : "Loading conversation..."}
          </div>
        )}

        {restoreStatus === "error" && (
          <div role="alert" className="text-center text-sm text-red-600">
            <p>
              {language === "vi"
                ? "Không thể tải lịch sử trò chuyện. Tin nhắn hiện tại được giữ nguyên."
                : "Could not load conversation history. Current messages are preserved."}
            </p>
            <button
              type="button"
              onClick={() => void restoreConversation()}
              className="mt-2 underline"
            >
              {language === "vi" ? "Thử tải lại" : "Retry loading"}
            </button>
          </div>
        )}
        {messages.map((m, i) => {
          const operation = m.operationKey
            ? operationsByKey.get(m.operationKey)
            : undefined;

          return (
            <div
              key={m.operationKey ?? m.id ?? i}
              className={`flex ${m.role === "user" ? "justify-end" : "justify-start"}`}
            >
              <div
                className={`max-w-[85%] rounded-2xl px-3 py-2 text-sm ${
                  m.role === "user"
                    ? "whitespace-pre-wrap bg-primary text-white rounded-br-sm"
                    : "whitespace-normal bg-gray-100 dark:bg-gray-800 text-gray-800 dark:text-gray-100 rounded-bl-sm"
                }`}
              >
                {m.role === "assistant" ? (
                  <ReactMarkdown
                    components={{
                      p: ({ children }) => (
                        <p className="mb-1 last:mb-0">{children}</p>
                      ),
                      strong: ({ children }) => (
                        <strong className="font-semibold">{children}</strong>
                      ),
                      em: ({ children }) => (
                        <em>{children}</em>
                      ),
                      ul: ({ children }) => (
                        <ul className="my-1 list-disc pl-5">{children}</ul>
                      ),
                      ol: ({ children }) => (
                        <ol className="my-1 list-decimal pl-5">{children}</ol>
                      ),
                      li: ({ children }) => (
                        <li className="mb-0.5">{children}</li>
                      ),
                      h2: ({ children }) => (
                        <h2 className="mb-1 mt-2 text-base font-semibold">{children}</h2>
                      ),
                      h3: ({ children }) => (
                        <h3 className="mb-1 mt-2 font-semibold">{children}</h3>
                      ),
                      code: ({ children }) => (
                        <code className="rounded bg-gray-200 px-1 py-0.5 dark:bg-gray-700">
                          {children}
                        </code>
                      ),
                    }}
                  >
                    {m.content}
                  </ReactMarkdown>
                ) : (
                  m.content
                )}

                {operation && (
                  <div className="mt-2 text-xs" role="status" aria-live="polite">
                    <p>{operationStatusText(operation)}</p>
                    {operation.status === "network-error" && (
                      <button
                        type="button"
                        disabled={isSending}
                        onClick={() => void retryOperation(operation.key)}
                        className="mt-1 underline disabled:opacity-60"
                      >
                        {language === "vi" ? "Thử lại cùng yêu cầu" : "Retry the same request"}
                      </button>
                    )}
                    {(operation.status === "pending" || operation.status === "invalid-response") && (
                      <button
                        type="button"
                        disabled={isSending}
                        onClick={() => void checkOperationStatus(operation.key)}
                        className="mt-1 underline disabled:opacity-60"
                      >
                        {language === "vi" ? "Kiểm tra trạng thái" : "Check status"}
                      </button>
                    )}
                  </div>
                )}
              </div>
            </div>
          );
        })}
        {isSending && (
          <div className="flex justify-start">
            <div className="bg-gray-100 dark:bg-gray-800 rounded-2xl px-3 py-2 flex items-center gap-1">
              <Loader2 className="w-4 h-4 animate-spin text-gray-400" />
            </div>
          </div>
        )}
      </div>

      <form onSubmit={handleSend} className="p-3 border-t border-gray-200 dark:border-gray-800 flex gap-2">
        <input
          value={input}
          onChange={(e) => setInput(e.target.value)}
          disabled={restoreStatus !== "ready" || isSending}
          maxLength={1000}
          placeholder={language === "vi" ? "Nhập câu hỏi của bạn..." : "Type your question..."}
          className="flex-1 rounded-lg border border-gray-300 dark:border-gray-700 bg-transparent px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-primary"
        />
        <button
          type="submit"
          disabled={
            restoreStatus !== "ready" ||
            isSending ||
            !input.trim()
          }
          className="w-9 h-9 rounded-lg bg-primary text-white flex items-center justify-center disabled:opacity-60"
        >
          <Send className="w-4 h-4" />
        </button>
      </form>
    </div>
  );
}
