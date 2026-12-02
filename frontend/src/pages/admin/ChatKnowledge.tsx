import { useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { BookOpen, Loader2, Pencil, Plus, Power, Trash2, X } from "lucide-react";
import { api } from "../../services/api";
import { getApiErrorPayload } from "../../utils/apiError";

interface KnowledgeEntry {
  id: number;
  title: string;
  category: string | null;
  content: string;
  is_active: boolean;
  updated_at: string;
}

interface KnowledgeForm {
  title: string;
  category: string;
  content: string;
  is_active: boolean;
}

const EMPTY_FORM: KnowledgeForm = { title: "", category: "", content: "", is_active: true };

export default function AdminChatKnowledge() {
  const queryClient = useQueryClient();
  const [formOpen, setFormOpen] = useState(false);
  const [editingEntry, setEditingEntry] = useState<KnowledgeEntry | null>(null);
  const [form, setForm] = useState<KnowledgeForm>(EMPTY_FORM);
  const [error, setError] = useState<string | null>(null);
  const { data: entries, isLoading, isError } = useQuery({
    queryKey: ["admin", "chat-knowledge"],
    queryFn: async () => (await api.get<{ entries: KnowledgeEntry[] }>("/admin/chat-knowledge")).data.entries,
  });

  const saveMutation = useMutation({
    mutationFn: async () => {
      const payload = { ...form, category: form.category.trim() || null };
      if (editingEntry) {
        return api.patch(`/admin/chat-knowledge/${editingEntry.id}`, payload);
      }
      return api.post("/admin/chat-knowledge", payload);
    },
    onSuccess: async () => {
      await queryClient.invalidateQueries({ queryKey: ["admin", "chat-knowledge"] });
      closeForm();
    },
    onError: (requestError: unknown) => {
      const details = getApiErrorPayload(requestError)?.errors;
      setError(
        getApiErrorPayload(requestError)?.error
          ?? (details ? "Kiểm tra tiêu đề, danh mục và nội dung; giới hạn nội dung là 20.000 ký tự." : "Không thể lưu dữ liệu chatbot.")
      );
    },
  });

  const toggleMutation = useMutation({
    mutationFn: async (entry: KnowledgeEntry) =>
      api.patch(`/admin/chat-knowledge/${entry.id}`, { is_active: !entry.is_active }),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ["admin", "chat-knowledge"] }),
    onError: () => setError("Không thể thay đổi trạng thái mục kiến thức."),
  });

  const deleteMutation = useMutation({
    mutationFn: async (id: number) => api.delete(`/admin/chat-knowledge/${id}`),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ["admin", "chat-knowledge"] }),
    onError: () => setError("Không thể xóa mục kiến thức."),
  });

  function openCreateForm() {
    setEditingEntry(null);
    setForm(EMPTY_FORM);
    setError(null);
    setFormOpen(true);
  }

  function openEditForm(entry: KnowledgeEntry) {
    setEditingEntry(entry);
    setForm({
      title: entry.title,
      category: entry.category ?? "",
      content: entry.content,
      is_active: entry.is_active,
    });
    setError(null);
    setFormOpen(true);
  }

  function closeForm() {
    setFormOpen(false);
    setEditingEntry(null);
    setForm(EMPTY_FORM);
    setError(null);
  }

  function deleteEntry(entry: KnowledgeEntry) {
    if (window.confirm(`Xóa mục "${entry.title}" khỏi kho kiến thức?`)) {
      setError(null);
      deleteMutation.mutate(entry.id);
    }
  }

  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="font-display text-2xl font-medium text-gray-900">Dữ liệu chatbot AI</h1>
          <p className="mt-1 text-sm text-gray-500">
            Quản lý nội dung phòng khám được truy xuất khi chatbot trả lời. Kiểm chứng thông tin trước khi bật.
          </p>
        </div>
        <button
          type="button"
          onClick={openCreateForm}
          className="flex items-center gap-2 rounded-lg bg-primary px-4 py-2.5 text-sm font-medium text-white"
        >
          <Plus className="h-4 w-4" /> Thêm kiến thức
        </button>
      </div>

      <div className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
        Không nhập dữ liệu cá nhân hoặc bệnh án. Mỗi mục nên tập trung một chủ đề và chỉ ghi thông tin đã được phòng khám xác nhận.
      </div>

      {error && <p role="alert" className="text-sm text-danger">{error}</p>}
      {isError && <p role="alert" className="text-sm text-danger">Không thể tải kho kiến thức chatbot.</p>}

      <section className="overflow-hidden rounded-2xl border border-gray-100 bg-white">
        {isLoading ? (
          <div className="flex items-center justify-center gap-2 p-10 text-sm text-gray-400">
            <Loader2 className="h-4 w-4 animate-spin" /> Đang tải dữ liệu...
          </div>
        ) : !isError && !entries?.length ? (
          <div className="p-10 text-center text-sm text-gray-400">Chưa có mục kiến thức nào.</div>
        ) : (
          <div className="divide-y divide-gray-100">
            {entries?.map((entry) => (
              <article key={entry.id} className="flex flex-wrap items-start gap-4 p-5">
                <BookOpen className={`mt-0.5 h-5 w-5 shrink-0 ${entry.is_active ? "text-primary" : "text-gray-300"}`} />
                <div className="min-w-0 flex-1">
                  <div className="flex flex-wrap items-center gap-2">
                    <h2 className="font-semibold text-gray-900">{entry.title}</h2>
                    {entry.category && (
                      <span className="rounded-full bg-gray-100 px-2.5 py-0.5 text-xs text-gray-600">{entry.category}</span>
                    )}
                    <span className={`rounded-full px-2.5 py-0.5 text-xs ${entry.is_active ? "bg-success/10 text-success" : "bg-gray-100 text-gray-500"}`}>
                      {entry.is_active ? "Đang dùng" : "Đã tắt"}
                    </span>
                  </div>
                  <p className="mt-2 whitespace-pre-wrap text-sm leading-6 text-gray-600">{entry.content}</p>
                </div>
                <div className="flex shrink-0 items-center gap-1">
                  <button
                    type="button"
                    aria-label={entry.is_active ? "Tắt kiến thức" : "Bật kiến thức"}
                    title={entry.is_active ? "Tắt" : "Bật"}
                    onClick={() => toggleMutation.mutate(entry)}
                    disabled={toggleMutation.isPending}
                    className="rounded-lg p-2 text-gray-500 hover:bg-gray-100 disabled:opacity-50"
                  >
                    <Power className="h-4 w-4" />
                  </button>
                  <button
                    type="button"
                    aria-label="Sửa kiến thức"
                    onClick={() => openEditForm(entry)}
                    className="rounded-lg p-2 text-gray-500 hover:bg-gray-100"
                  >
                    <Pencil className="h-4 w-4" />
                  </button>
                  <button
                    type="button"
                    aria-label="Xóa kiến thức"
                    onClick={() => deleteEntry(entry)}
                    disabled={deleteMutation.isPending}
                    className="rounded-lg p-2 text-danger hover:bg-red-50 disabled:opacity-50"
                  >
                    <Trash2 className="h-4 w-4" />
                  </button>
                </div>
              </article>
            ))}
          </div>
        )}
      </section>

      {formOpen && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
          <section
            role="dialog"
            aria-modal="true"
            aria-labelledby="knowledge-form-title"
            className="max-h-[90vh] w-full max-w-2xl overflow-y-auto rounded-2xl bg-white p-6 shadow-xl"
          >
            <div className="mb-5 flex items-center justify-between">
              <h2 id="knowledge-form-title" className="text-lg font-semibold text-gray-900">
                {editingEntry ? "Sửa mục kiến thức" : "Thêm mục kiến thức"}
              </h2>
              <button type="button" onClick={closeForm} aria-label="Đóng" className="rounded p-1 text-gray-400 hover:bg-gray-100">
                <X className="h-5 w-5" />
              </button>
            </div>
            <form
              onSubmit={(event) => {
                event.preventDefault();
                setError(null);
                saveMutation.mutate();
              }}
              className="space-y-4"
            >
              <label className="block text-sm font-medium text-gray-700">
                Tiêu đề
                <input
                  required
                  maxLength={255}
                  value={form.title}
                  onChange={(event) => setForm((current) => ({ ...current, title: event.target.value }))}
                  className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2.5 font-normal"
                />
              </label>
              <label className="block text-sm font-medium text-gray-700">
                Danh mục
                <input
                  maxLength={100}
                  value={form.category}
                  onChange={(event) => setForm((current) => ({ ...current, category: event.target.value }))}
                  className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2.5 font-normal"
                />
              </label>
              <label className="block text-sm font-medium text-gray-700">
                Nội dung
                <textarea
                  required
                  maxLength={20000}
                  rows={9}
                  value={form.content}
                  onChange={(event) => setForm((current) => ({ ...current, content: event.target.value }))}
                  className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2.5 font-normal"
                />
                <span className="mt-1 block text-right text-xs font-normal text-gray-400">{form.content.length}/20.000</span>
              </label>
              <label className="flex items-center gap-2 text-sm text-gray-700">
                <input
                  type="checkbox"
                  checked={form.is_active}
                  onChange={(event) => setForm((current) => ({ ...current, is_active: event.target.checked }))}
                  className="rounded border-gray-300 text-primary focus:ring-primary"
                />
                Cho phép chatbot dùng mục này
              </label>
              {error && <p role="alert" className="text-sm text-danger">{error}</p>}
              <div className="flex justify-end gap-2 border-t border-gray-100 pt-4">
                <button type="button" onClick={closeForm} className="rounded-lg border border-gray-200 px-4 py-2 text-sm text-gray-600">
                  Đóng
                </button>
                <button
                  type="submit"
                  disabled={saveMutation.isPending}
                  className="flex items-center gap-2 rounded-lg bg-primary px-4 py-2 text-sm font-medium text-white disabled:opacity-50"
                >
                  {saveMutation.isPending && <Loader2 className="h-4 w-4 animate-spin" />}
                  Lưu kiến thức
                </button>
              </div>
            </form>
          </section>
        </div>
      )}
    </div>
  );
}
