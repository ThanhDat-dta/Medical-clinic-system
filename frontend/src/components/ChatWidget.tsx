import { useState, useRef, useEffect, FormEvent } from "react";
import { MessageCircle, X, Send, Loader2, AlertTriangle } from "lucide-react";
import { api } from "../services/api";
import type { ChatMessage } from "../types";

/**
 * ChatWidget - Chatbot AI hỗ trợ tư vấn/hỏi đáp cho bệnh nhân.
 * Hỗ trợ song ngữ Việt/Anh, luôn hiển thị disclaimer y tế nhận từ backend.
 * Không bắt buộc realtime (theo yêu cầu nghiệp vụ) - dùng request/response đơn giản.
 */
export default function ChatWidget() {
  const [isOpen, setIsOpen] = useState(false);
  const [conversationId, setConversationId] = useState<number | null>(null);
  const [messages, setMessages] = useState<ChatMessage[]>([]);
  const [input, setInput] = useState("");
  const [isSending, setIsSending] = useState(false);
  const [language, setLanguage] = useState<"vi" | "en">("vi");
  const scrollRef = useRef<HTMLDivElement>(null);

  useEffect(() => {
    scrollRef.current?.scrollTo({ top: scrollRef.current.scrollHeight, behavior: "smooth" });
  }, [messages]);

  async function ensureConversation() {
    if (conversationId) return conversationId;
    const { data } = await api.post("/chat/conversations", { language });
    setConversationId(data.conversation.id);
    return data.conversation.id;
  }

  async function handleOpen() {
    setIsOpen(true);
    if (!conversationId) {
      setMessages([
        {
          role: "assistant",
          content:
            language === "vi"
                ? "Xin chào! Tôi là trợ lý AI của phòng khám. Tôi có thể giúp bạn tìm hiểu thông tin sức khỏe, hướng dẫn đặt lịch khám, hoặc gợi ý chuyên khoa phù hợp. Tôi không thể chẩn đoán hay kê đơn. Bạn cần hỗ trợ gì?"
                : "Hi! I'm the clinic's AI assistant. I can explain health information, guide you through booking, or suggest a relevant specialty. I cannot diagnose or prescribe. How can I help?",
        },
      ]);
    }
  }

  async function handleSend(e: FormEvent) {
    e.preventDefault();
    if (!input.trim() || isSending) return;

    const userMessage = input.trim();
    setInput("");
    setMessages((m) => [...m, { role: "user", content: userMessage }]);
    setIsSending(true);

    try {
      const convId = await ensureConversation();
      const { data } = await api.post(`/chat/conversations/${convId}/messages`, { message: userMessage });
      setMessages((m) => [...m, { role: "assistant", content: data.reply }]);
    } catch (err: any) {
      const status = err?.response?.status;
      const serverMessage = err?.response?.data?.error;
      const errorMessage =
        status === 503
            ? serverMessage ?? "Chatbot AI hiện chưa sẵn sàng. Vui lòng thử lại sau."
            : serverMessage ?? "Xin lỗi, hiện tôi chưa thể phản hồi. Vui lòng thử lại sau hoặc liên hệ trực tiếp phòng khám.";

      setMessages((m) => [
        ...m,
        {
          role: "assistant",
          content: errorMessage,
        },
      ]);
    } finally {
      setIsSending(false);
    }
  }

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
        {messages.map((m, i) => (
          <div key={i} className={`flex ${m.role === "user" ? "justify-end" : "justify-start"}`}>
            <div
              className={`max-w-[85%] rounded-2xl px-3 py-2 text-sm whitespace-pre-wrap ${
                m.role === "user"
                  ? "bg-primary text-white rounded-br-sm"
                  : "bg-gray-100 dark:bg-gray-800 text-gray-800 dark:text-gray-100 rounded-bl-sm"
              }`}
            >
              {m.content}
            </div>
          </div>
        ))}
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
          maxLength={1000}
          placeholder={language === "vi" ? "Nhập câu hỏi của bạn..." : "Type your question..."}
          className="flex-1 rounded-lg border border-gray-300 dark:border-gray-700 bg-transparent px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-primary"
        />
        <button
          type="submit"
          disabled={isSending || !input.trim()}
          className="w-9 h-9 rounded-lg bg-primary text-white flex items-center justify-center disabled:opacity-60"
        >
          <Send className="w-4 h-4" />
        </button>
      </form>
    </div>
  );
}
