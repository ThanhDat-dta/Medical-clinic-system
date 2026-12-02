import { useState } from "react";
import { useQuery, useMutation, useQueryClient } from "@tanstack/react-query";
import { Search, Plus, X, Loader2, Eye, Trash2, Check, Undo2 } from "lucide-react";
import { api } from "../../services/api";
import type { Article } from "../../types";
import { getApiErrorMessage } from "../../utils/apiError";

const CATEGORIES = ["Tim mạch", "Thần kinh", "Sức khỏe trẻ em", "Da liễu", "Lối sống lành mạnh", "Dinh dưỡng", "Phòng ngừa bệnh"];

const STATUS_TABS = [
  { key: "all", label: "Tất cả" },
  { key: "published", label: "Đã đăng" },
  { key: "pending", label: "Chờ duyệt" },
  { key: "draft", label: "Bản nháp" },
] as const;

const STATUS_LABEL: Record<string, { label: string; cls: string }> = {
  published: { label: "Đã đăng", cls: "bg-success/10 text-success" },
  pending: { label: "Chờ duyệt", cls: "bg-amber-100 text-amber-700" },
  draft: { label: "Bản nháp", cls: "bg-gray-100 text-gray-500" },
};

interface ArticleForm {
  title: string; category: string; excerpt: string; content: string; cover_image_url: string; content_images: string;
  read_minutes: string; status: string; is_featured: boolean;
}
const EMPTY_FORM: ArticleForm = {
  title: "", category: "", excerpt: "", content: "", cover_image_url: "", content_images: "",
  read_minutes: "4", status: "published", is_featured: false,
};

export default function AdminManageArticles() {
  const queryClient = useQueryClient();
  const [status, setStatus] = useState<string>("all");
  const [search, setSearch] = useState("");
  const [category, setCategory] = useState("");
  const [formOpen, setFormOpen] = useState(false);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [form, setForm] = useState<ArticleForm>(EMPTY_FORM);
  const [error, setError] = useState<string | null>(null);
  const [uploadingImages, setUploadingImages] = useState(0);

  const { data: articles, isLoading } = useQuery({
    queryKey: ["admin", "articles", status, search, category],
    queryFn: async () =>
      (
        await api.get<{ articles: Article[] }>("/admin/articles", {
          params: { status: status === "all" ? undefined : status, search: search || undefined, category: category || undefined },
        })
      ).data.articles,
  });

  const reviewMutation = useMutation({
    mutationFn: async ({ id, action }: { id: number; action: "approve" | "return-to-draft" }) =>
      api.patch(`/admin/articles/${id}/${action}`),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ["admin", "articles"] }),
    onError: (err: unknown) => setError(getApiErrorMessage(err, "Không thể cập nhật trạng thái bài viết.")),
  });

  const saveMutation = useMutation({
    mutationFn: async () => {
      const payload = {
        ...form,
        read_minutes: Number(form.read_minutes) || 4,
        content_images: form.content_images.split(/\r?\n/).map((url) => url.trim()).filter(Boolean),
      };
      if (editingId) return api.patch(`/admin/articles/${editingId}`, payload);
      return api.post("/admin/articles", payload);
    },
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ["admin", "articles"] });
      setFormOpen(false);
      setEditingId(null);
      setForm(EMPTY_FORM);
      setError(null);
    },
    onError: (err: unknown) => setError(getApiErrorMessage(err, "Lưu thất bại.")),
  });

  const deleteMutation = useMutation({
    mutationFn: async (id: number) => api.delete(`/admin/articles/${id}`),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ["admin", "articles"] }),
  });

  async function uploadArticleImage(file: File): Promise<string> {
    if (file.size > 8 * 1024 * 1024) {
      throw new Error(`Ảnh "${file.name}" vượt quá dung lượng tối đa 8 MB.`);
    }

    const payload = new FormData();
    payload.append("image", file);
    const { data } = await api.post<{ image_url: string }>("/admin/articles/images", payload, {
      headers: { "Content-Type": "multipart/form-data" },
    });
    const apiOrigin = new URL(api.defaults.baseURL ?? window.location.origin, window.location.origin).origin;
    return new URL(data.image_url, apiOrigin).toString();
  }

  async function handleCoverImageUpload(file?: File) {
    if (!file) return;
    setError(null);
    setUploadingImages((count) => count + 1);
    try {
      const imageUrl = await uploadArticleImage(file);
      setForm((current) => ({ ...current, cover_image_url: imageUrl }));
    } catch (uploadError: unknown) {
      setError(getApiErrorMessage(uploadError, "Tải ảnh bìa thất bại."));
    } finally {
      setUploadingImages((count) => Math.max(0, count - 1));
    }
  }

  async function handleContentImagesUpload(files: FileList | null) {
    const selectedFiles = files ? Array.from(files) : [];
    if (selectedFiles.length === 0) return;
    const existingCount = form.content_images.split(/\r?\n/).filter((url) => url.trim()).length;
    if (existingCount + selectedFiles.length > 12) {
      setError("Mỗi bài viết chỉ được có tối đa 12 ảnh minh họa.");
      return;
    }

    setError(null);
    setUploadingImages((count) => count + 1);
    try {
      const results = await Promise.allSettled(selectedFiles.map(uploadArticleImage));
      const imageUrls = results.flatMap((result) => result.status === "fulfilled" ? [result.value] : []);
      if (imageUrls.length > 0) {
        setForm((current) => ({
          ...current,
          content_images: [...current.content_images.split(/\r?\n/).filter((url) => url.trim()), ...imageUrls].join("\n"),
        }));
      }
      const failure = results.find((result) => result.status === "rejected");
      if (failure?.status === "rejected") throw failure.reason;
    } catch (uploadError: unknown) {
      setError(getApiErrorMessage(uploadError, "Tải ảnh minh họa thất bại."));
    } finally {
      setUploadingImages((count) => Math.max(0, count - 1));
    }
  }

  function openEdit(a: Article) {
    setEditingId(a.id);
    setForm({
      title: a.title,
      category: a.category,
      excerpt: a.excerpt ?? "",
      content: a.content ?? "",
      cover_image_url: a.cover_image_url ?? "",
      content_images: a.content_images?.join("\n") ?? "",
      read_minutes: String(a.read_minutes),
      status: a.status ?? "draft",
      is_featured: a.is_featured,
    });
    setFormOpen(true);
  }

  return (
    <div className="space-y-4">
      <div className="flex items-center justify-between flex-wrap gap-3">
        <h1 className="font-display text-2xl font-medium text-gray-900">Quản lý bài viết</h1>
        <button
          onClick={() => {
            setEditingId(null);
            setForm(EMPTY_FORM);
            setFormOpen(true);
          }}
          className="flex items-center gap-1.5 bg-primary text-white text-sm font-medium px-4 py-2.5 rounded-lg"
        >
          <Plus className="w-4 h-4" /> Viết bài mới
        </button>
      </div>

      <div className="flex items-center gap-2 flex-wrap">
        <div className="relative">
          <Search className="w-4 h-4 text-gray-400 absolute left-3 top-1/2 -translate-y-1/2" />
          <input
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="Tìm bài viết..."
            className="rounded-lg border border-gray-200 pl-9 pr-3 py-2 text-sm w-56"
          />
        </div>
        {STATUS_TABS.map((t) => (
          <button
            key={t.key}
            onClick={() => setStatus(t.key)}
            className={`text-sm font-medium px-3 py-2 rounded-lg ${status === t.key ? "bg-primary text-white" : "bg-white border border-gray-200 text-gray-600"}`}
          >
            {t.label}
          </button>
        ))}
        <select value={category} onChange={(e) => setCategory(e.target.value)} className="rounded-lg border border-gray-200 px-3 py-2 text-sm">
          <option value="">Tất cả chuyên đề</option>
          {CATEGORIES.map((c) => (
            <option key={c} value={c}>{c}</option>
          ))}
        </select>
      </div>

      <div className="space-y-3">
        {articles?.map((a) => {
          const s = STATUS_LABEL[a.status ?? "draft"];
          return (
            <div key={a.id} className="bg-white rounded-2xl border border-gray-100 p-4">
              <div className="flex items-center gap-2 flex-wrap mb-1.5">
                <span className="text-[11px] font-medium px-2 py-0.5 rounded-full bg-blue-50 text-primary">{a.category}</span>
                <span className={`text-[11px] font-medium px-2 py-0.5 rounded-full ${s.cls}`}>{s.label}</span>
                {a.is_featured && <span className="text-[11px] font-medium px-2 py-0.5 rounded-full bg-rose-50 text-rose-600">Nổi bật</span>}
                <span className="ml-auto flex items-center gap-1 text-xs text-gray-400">
                  <Eye className="w-3.5 h-3.5" /> {a.view_count.toLocaleString("vi-VN")} lượt xem
                </span>
              </div>
              <p className="font-semibold text-gray-900">{a.title}</p>
              {a.cover_image_url && <img src={a.cover_image_url} alt="" className="mt-2 h-24 w-40 rounded-lg object-cover bg-gray-100" />}
              <p className="text-sm text-gray-500 mt-0.5 line-clamp-1">{a.excerpt}</p>
              <div className="flex items-center justify-between mt-2">
                <p className="text-xs text-gray-400">
                  {a.author_type === "doctor" ? a.doctor?.doctor_profile?.display_name : a.admin_author_name} ·{" "}
                  {a.published_at ? new Date(a.published_at).toLocaleDateString("vi-VN") : "Chưa đăng"}
                </p>
                <div className="flex gap-2">
                  {a.status === "pending" && a.author_type === "doctor" && (
                    <>
                      <button
                        onClick={() => reviewMutation.mutate({ id: a.id, action: "approve" })}
                        disabled={reviewMutation.isPending}
                        className="flex items-center gap-1 text-xs font-medium px-3 py-1.5 rounded-lg bg-success/10 text-success disabled:opacity-60"
                      >
                        <Check className="w-3.5 h-3.5" /> Duyệt và đăng
                      </button>
                      <button
                        onClick={() => reviewMutation.mutate({ id: a.id, action: "return-to-draft" })}
                        disabled={reviewMutation.isPending}
                        className="flex items-center gap-1 text-xs font-medium px-3 py-1.5 rounded-lg border border-amber-200 text-amber-700 disabled:opacity-60"
                      >
                        <Undo2 className="w-3.5 h-3.5" /> Trả về bản nháp
                      </button>
                    </>
                  )}
                  <button onClick={() => openEdit(a)} className="text-xs font-medium px-3 py-1.5 rounded-lg border border-gray-200 text-gray-600">
                    Sửa
                  </button>
                  <button onClick={() => deleteMutation.mutate(a.id)} className="text-xs font-medium px-3 py-1.5 rounded-lg border border-danger/30 text-danger">
                    Xóa
                  </button>
                </div>
              </div>
            </div>
          );
        })}
        {!isLoading && (!articles || articles.length === 0) && (
          <p className="text-center text-gray-400 text-sm py-16">Không có bài viết nào phù hợp.</p>
        )}
      </div>

      {formOpen && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-black/40" onClick={() => setFormOpen(false)} />
          <div className="relative bg-white rounded-2xl w-full max-w-2xl max-h-[90vh] overflow-y-auto p-6">
            <div className="flex items-center justify-between mb-4">
              <h3 className="font-display text-xl font-medium text-gray-900">{editingId ? "Sửa bài viết" : "Viết bài mới"}</h3>
              <button onClick={() => setFormOpen(false)}>
                <X className="w-5 h-5 text-gray-400" />
              </button>
            </div>

            {error && <div className="mb-4 text-sm text-danger bg-danger/10 rounded-lg px-3 py-2">{error}</div>}

            <div className="space-y-4">
              <Field label="Tiêu đề" value={form.title} onChange={(v) => setForm((f) => ({ ...f, title: v }))} />
              <div className="grid sm:grid-cols-3 gap-4">
                <div>
                  <label className="block text-xs font-semibold text-gray-400 uppercase tracking-wide mb-1">Chuyên đề</label>
                  <select
                    value={form.category}
                    onChange={(e) => setForm((f) => ({ ...f, category: e.target.value }))}
                    className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
                  >
                    <option value="">Chọn chuyên đề</option>
                    {CATEGORIES.map((c) => (
                      <option key={c} value={c}>{c}</option>
                    ))}
                  </select>
                </div>
                <Field label="Thời gian đọc (phút)" type="number" value={form.read_minutes} onChange={(v) => setForm((f) => ({ ...f, read_minutes: v }))} />
                {editingId && <div>
                  <label className="block text-xs font-semibold text-gray-400 uppercase tracking-wide mb-1">Trạng thái</label>
                  <select
                    value={form.status}
                    onChange={(e) => setForm((f) => ({ ...f, status: e.target.value }))}
                    className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
                  >
                    <option value="draft">Bản nháp</option>
                    <option value="pending">Chờ duyệt</option>
                    <option value="published">Đăng ngay</option>
                  </select>
                </div>}
              </div>
              {!editingId && <p className="text-sm text-success bg-success/10 rounded-lg px-3 py-2">Bài viết do admin tạo sẽ được đăng ngay sau khi lưu.</p>}
              <div>
                <label className="block text-xs font-semibold text-gray-400 uppercase tracking-wide mb-1">Tóm tắt</label>
                <textarea
                  rows={2}
                  value={form.excerpt}
                  onChange={(e) => setForm((f) => ({ ...f, excerpt: e.target.value }))}
                  className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
                />
              </div>
              <div>
                <label className="block text-xs font-semibold text-gray-400 uppercase tracking-wide mb-1">Ảnh bìa</label>
                <input
                  type="file"
                  accept="image/jpeg,image/png,image/gif,image/webp"
                  disabled={uploadingImages > 0}
                  onChange={(e) => {
                    void handleCoverImageUpload(e.target.files?.[0]);
                    e.currentTarget.value = "";
                  }}
                  className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
                />
                <p className="text-xs text-gray-400 mt-1">JPEG, PNG, GIF hoặc WebP; tối đa 8 MB. Tự động chuyển thành WebP.</p>
                {form.cover_image_url && (
                  <div className="relative mt-2">
                    <img src={form.cover_image_url} alt="Xem trước ảnh bìa" className="h-40 w-full rounded-lg object-cover bg-gray-100" />
                    <button
                      type="button"
                      onClick={() => setForm((current) => ({ ...current, cover_image_url: "" }))}
                      className="absolute right-2 top-2 rounded-full bg-white p-2 text-danger shadow"
                      aria-label="Xóa ảnh bìa"
                    >
                      <Trash2 className="h-4 w-4" />
                    </button>
                  </div>
                )}
              </div>
              <div>
                <label className="block text-xs font-semibold text-gray-400 uppercase tracking-wide mb-1">Ảnh minh họa trong bài (tối đa 12 ảnh)</label>
                <input
                  type="file"
                  accept="image/jpeg,image/png,image/gif,image/webp"
                  multiple
                  disabled={uploadingImages > 0}
                  onChange={(e) => {
                    void handleContentImagesUpload(e.currentTarget.files);
                    e.currentTarget.value = "";
                  }}
                  className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
                />
                <p className="text-xs text-gray-400 mt-1">JPEG, PNG, GIF hoặc WebP; mỗi ảnh tối đa 8 MB. Tự động chuyển thành WebP.</p>
                {form.content_images.split(/\r?\n/).filter((url) => url.trim()).length > 0 && (
                  <div className="mt-3 grid grid-cols-2 sm:grid-cols-3 gap-3">
                    {form.content_images.split(/\r?\n/).filter((url) => url.trim()).map((imageUrl, index) => (
                      <div key={`${imageUrl}-${index}`} className="relative">
                        <img src={imageUrl} alt={`Ảnh minh họa ${index + 1}`} className="h-28 w-full rounded-lg object-cover bg-gray-100" />
                        <button
                          type="button"
                          onClick={() => setForm((current) => ({
                            ...current,
                            content_images: current.content_images.split(/\r?\n/).filter((url) => url.trim()).filter((_, imageIndex) => imageIndex !== index).join("\n"),
                          }))}
                          className="absolute right-1.5 top-1.5 rounded-full bg-white p-1.5 text-danger shadow"
                          aria-label={`Xóa ảnh minh họa ${index + 1}`}
                        >
                          <Trash2 className="h-3.5 w-3.5" />
                        </button>
                      </div>
                    ))}
                  </div>
                )}
              </div>
              <div>
                <label className="block text-xs font-semibold text-gray-400 uppercase tracking-wide mb-1">Nội dung</label>
                <textarea
                  rows={8}
                  value={form.content}
                  onChange={(e) => setForm((f) => ({ ...f, content: e.target.value }))}
                  className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
                />
              </div>
              <label className="flex items-center gap-2 text-sm text-gray-700">
                <input type="checkbox" checked={form.is_featured} onChange={(e) => setForm((f) => ({ ...f, is_featured: e.target.checked }))} />
                Đánh dấu là bài viết nổi bật
              </label>
            </div>

            <div className="flex items-center justify-end gap-3 mt-6">
              <button onClick={() => setFormOpen(false)} className="px-4 py-2.5 rounded-lg border border-gray-200 text-sm font-medium text-gray-600">
                Hủy
              </button>
              <button
                onClick={() => saveMutation.mutate()}
                disabled={saveMutation.isPending || uploadingImages > 0}
                className="px-4 py-2.5 rounded-lg bg-primary text-white text-sm font-medium flex items-center gap-2 disabled:opacity-60"
              >
                {(saveMutation.isPending || uploadingImages) && <Loader2 className="w-4 h-4 animate-spin" />}
                {uploadingImages > 0 ? "Đang tải ảnh..." : editingId ? "Lưu thay đổi" : "Lưu bài viết"}
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  );
}

function Field({ label, value, onChange, type = "text" }: { label: string; value: string; onChange: (v: string) => void; type?: string }) {
  return (
    <div>
      <label className="block text-xs font-semibold text-gray-400 uppercase tracking-wide mb-1">{label}</label>
      <input type={type} value={value} onChange={(e) => onChange(e.target.value)} className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm" />
    </div>
  );
}