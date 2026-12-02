import { useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Eye, Loader2, Plus, Send, Trash2, X } from "lucide-react";
import { api } from "../../services/api";
import type { Article } from "../../types";
import { getApiErrorMessage } from "../../utils/apiError";

const CATEGORIES = ["Tim mạch", "Thần kinh", "Sức khỏe trẻ em", "Da liễu", "Lối sống lành mạnh", "Dinh dưỡng", "Phòng ngừa bệnh"];

interface ArticleForm {
  title: string;
  category: string;
  excerpt: string;
  content: string;
  cover_image_url: string;
  content_images: string[];
  read_minutes: string;
}

const EMPTY_FORM: ArticleForm = {
  title: "",
  category: "",
  excerpt: "",
  content: "",
  cover_image_url: "",
  content_images: [],
  read_minutes: "4",
};

const STATUS_LABEL: Record<string, string> = {
  pending: "Chờ admin duyệt",
  published: "Đã đăng",
  draft: "Bản nháp - cần gửi lại",
};

export default function DoctorArticles() {
  const queryClient = useQueryClient();
  const [formOpen, setFormOpen] = useState(false);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [form, setForm] = useState<ArticleForm>(EMPTY_FORM);
  const [error, setError] = useState<string | null>(null);
  const [uploadingImages, setUploadingImages] = useState(0);

  const { data: articles, isLoading } = useQuery({
    queryKey: ["doctor", "articles"],
    queryFn: async () => (await api.get<{ articles: Article[] }>("/doctor/articles")).data.articles,
  });

  const saveMutation = useMutation({
    mutationFn: async () => {
      const payload = { ...form, read_minutes: Number(form.read_minutes) || 4 };
      if (editingId) return api.patch(`/doctor/articles/${editingId}`, payload);
      return api.post("/doctor/articles", payload);
    },
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ["doctor", "articles"] });
      setFormOpen(false);
      setEditingId(null);
      setForm(EMPTY_FORM);
      setError(null);
    },
    onError: (err: unknown) => setError(getApiErrorMessage(err, "Không thể gửi bài viết.")),
  });

  const deleteMutation = useMutation({
    mutationFn: async (id: number) => api.delete(`/doctor/articles/${id}`),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ["doctor", "articles"] }),
    onError: (err: unknown) => setError(getApiErrorMessage(err, "Không thể xóa bài viết.")),
  });

  async function uploadImage(file: File): Promise<string> {
    if (file.size > 8 * 1024 * 1024) throw new Error(`Ảnh "${file.name}" vượt quá 8 MB.`);
    const body = new FormData();
    body.append("image", file);
    const { data } = await api.post<{ image_url: string }>("/doctor/articles/images", body, {
      headers: { "Content-Type": "multipart/form-data" },
    });
    const apiOrigin = new URL(api.defaults.baseURL ?? window.location.origin, window.location.origin).origin;
    return new URL(data.image_url, apiOrigin).toString();
  }

  async function uploadCover(file?: File) {
    if (!file) return;
    setUploadingImages((count) => count + 1);
    setError(null);
    try {
      const url = await uploadImage(file);
      setForm((current) => ({ ...current, cover_image_url: url }));
    } catch (uploadError: unknown) {
      setError(getApiErrorMessage(uploadError, "Tải ảnh bìa thất bại."));
    } finally {
      setUploadingImages((count) => Math.max(0, count - 1));
    }
  }

  async function uploadGallery(files: FileList | null) {
    const selected = files ? Array.from(files) : [];
    if (!selected.length) return;
    if (form.content_images.length + selected.length > 12) {
      setError("Mỗi bài viết chỉ được có tối đa 12 ảnh minh họa.");
      return;
    }
    setUploadingImages((count) => count + 1);
    setError(null);
    try {
      const results = await Promise.allSettled(selected.map(uploadImage));
      const urls = results.flatMap((result) => result.status === "fulfilled" ? [result.value] : []);
      if (urls.length) setForm((current) => ({ ...current, content_images: [...current.content_images, ...urls] }));
      const failed = results.find((result) => result.status === "rejected");
      if (failed?.status === "rejected") throw failed.reason;
    } catch (uploadError: unknown) {
      setError(getApiErrorMessage(uploadError, "Tải ảnh minh họa thất bại."));
    } finally {
      setUploadingImages((count) => Math.max(0, count - 1));
    }
  }

  function editArticle(article: Article) {
    setEditingId(article.id);
    setForm({
      title: article.title,
      category: article.category,
      excerpt: article.excerpt ?? "",
      content: article.content ?? "",
      cover_image_url: article.cover_image_url ?? "",
      content_images: article.content_images ?? [],
      read_minutes: String(article.read_minutes),
    });
    setError(null);
    setFormOpen(true);
  }

  function openNewArticle() {
    setEditingId(null);
    setForm(EMPTY_FORM);
    setError(null);
    setFormOpen(true);
  }

  return (
    <div className="space-y-5">
      <div className="flex items-center justify-between gap-3">
        <div>
          <h1 className="font-display text-2xl font-medium text-gray-900">Bài viết sức khỏe</h1>
          <p className="text-sm text-gray-500 mt-1">Bài viết sẽ được admin duyệt trước khi hiển thị công khai.</p>
        </div>
        <button onClick={openNewArticle} className="flex items-center gap-1.5 rounded-lg bg-primary px-4 py-2.5 text-sm font-medium text-white">
          <Plus className="h-4 w-4" /> Viết bài mới
        </button>
      </div>

      <div className="space-y-3">
        {articles?.map((article) => (
          <article key={article.id} className="rounded-2xl border border-gray-100 bg-white p-4">
            <div className="flex flex-wrap items-center gap-2">
              <span className="rounded-full bg-blue-50 px-2.5 py-1 text-xs text-primary">{article.category}</span>
              <span className={`rounded-full px-2.5 py-1 text-xs ${article.status === "published" ? "bg-success/10 text-success" : article.status === "pending" ? "bg-amber-100 text-amber-700" : "bg-gray-100 text-gray-600"}`}>
                {STATUS_LABEL[article.status ?? "draft"]}
              </span>
              <span className="ml-auto flex items-center gap-1 text-xs text-gray-400">
                <Eye className="h-3.5 w-3.5" /> {article.view_count.toLocaleString("vi-VN")} lượt xem
              </span>
            </div>
            <div className="mt-2 flex gap-4">
              {article.cover_image_url && <img src={article.cover_image_url} alt="" className="h-24 w-36 rounded-lg object-cover" />}
              <div className="min-w-0">
                <h2 className="font-semibold text-gray-900">{article.title}</h2>
                <p className="mt-1 line-clamp-2 text-sm text-gray-500">{article.excerpt}</p>
                <p className="mt-2 text-xs text-gray-400">{article.published_at ? new Date(article.published_at).toLocaleDateString("vi-VN") : "Chưa đăng"}</p>
              </div>
            </div>
            <div className="mt-3 flex justify-end gap-2 border-t border-gray-100 pt-3">
              {article.status !== "published" && (
                <>
                  <button onClick={() => editArticle(article)} className="rounded-lg border border-gray-200 px-3 py-1.5 text-xs font-medium text-gray-600">
                    Sửa và gửi duyệt
                  </button>
                  <button onClick={() => deleteMutation.mutate(article.id)} disabled={deleteMutation.isPending} className="rounded-lg border border-danger/30 px-3 py-1.5 text-xs font-medium text-danger disabled:opacity-60">
                    <Trash2 className="mr-1 inline h-3.5 w-3.5" /> Xóa
                  </button>
                </>
              )}
              {article.status === "published" && (
                <button onClick={() => editArticle(article)} className="rounded-lg border border-gray-200 px-3 py-1.5 text-xs font-medium text-gray-600">
                  Chỉnh sửa (sẽ gửi admin duyệt lại)
                </button>
              )}
            </div>
          </article>
        ))}
        {!isLoading && articles?.length === 0 && <p className="rounded-xl bg-white py-12 text-center text-sm text-gray-400">Bạn chưa có bài viết nào.</p>}
      </div>

      {formOpen && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <button aria-label="Đóng" className="absolute inset-0 bg-black/40" onClick={() => setFormOpen(false)} />
          <div className="relative max-h-[90vh] w-full max-w-2xl overflow-y-auto rounded-2xl bg-white p-6">
            <div className="mb-4 flex items-center justify-between">
              <div>
                <h2 className="font-display text-xl font-medium text-gray-900">{editingId ? "Sửa bài viết" : "Gửi bài viết mới"}</h2>
                <p className="mt-1 text-xs text-amber-700">Bài viết sẽ ở trạng thái chờ admin duyệt.</p>
              </div>
              <button onClick={() => setFormOpen(false)} aria-label="Đóng"><X className="h-5 w-5 text-gray-400" /></button>
            </div>
            {error && <p className="mb-4 rounded-lg bg-danger/10 px-3 py-2 text-sm text-danger">{error}</p>}
            <div className="space-y-4">
              <Field label="Tiêu đề" value={form.title} onChange={(title) => setForm((current) => ({ ...current, title }))} />
              <div className="grid gap-4 sm:grid-cols-2">
                <label className="text-xs font-semibold uppercase tracking-wide text-gray-400">
                  Chuyên đề
                  <select value={form.category} onChange={(e) => setForm((current) => ({ ...current, category: e.target.value }))} className="mt-1 block w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm font-normal normal-case text-gray-700">
                    <option value="">Chọn chuyên đề</option>
                    {CATEGORIES.map((category) => <option key={category}>{category}</option>)}
                  </select>
                </label>
                <Field label="Thời gian đọc (phút)" type="number" value={form.read_minutes} onChange={(read_minutes) => setForm((current) => ({ ...current, read_minutes }))} />
              </div>
              <label className="block text-xs font-semibold uppercase tracking-wide text-gray-400">
                Tóm tắt
                <textarea rows={2} value={form.excerpt} onChange={(e) => setForm((current) => ({ ...current, excerpt: e.target.value }))} className="mt-1 block w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm font-normal normal-case text-gray-700" />
              </label>
              <ImageUpload
                label="Ảnh bìa"
                coverUrl={form.cover_image_url}
                gallery={[]}
                uploading={uploadingImages > 0}
                onCover={(file) => void uploadCover(file)}
                onGallery={(files) => void uploadGallery(files)}
                onRemoveCover={() => setForm((current) => ({ ...current, cover_image_url: "" }))}
                onRemoveGallery={() => undefined}
                galleryEnabled={false}
              />
              <ImageUpload
                label="Ảnh minh họa trong bài (tối đa 12 ảnh)"
                coverUrl=""
                gallery={form.content_images}
                uploading={uploadingImages > 0}
                onCover={() => undefined}
                onGallery={(files) => void uploadGallery(files)}
                onRemoveCover={() => undefined}
                onRemoveGallery={(index) => setForm((current) => ({ ...current, content_images: current.content_images.filter((_, imageIndex) => imageIndex !== index) }))}
                galleryEnabled
              />
              <label className="block text-xs font-semibold uppercase tracking-wide text-gray-400">
                Nội dung
                <textarea rows={9} value={form.content} onChange={(e) => setForm((current) => ({ ...current, content: e.target.value }))} className="mt-1 block w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm font-normal normal-case text-gray-700" />
              </label>
            </div>
            <div className="mt-6 flex justify-end gap-3">
              <button onClick={() => setFormOpen(false)} className="rounded-lg border border-gray-200 px-4 py-2.5 text-sm text-gray-600">Hủy</button>
              <button onClick={() => saveMutation.mutate()} disabled={saveMutation.isPending || uploadingImages > 0} className="flex items-center gap-2 rounded-lg bg-primary px-4 py-2.5 text-sm font-medium text-white disabled:opacity-60">
                {saveMutation.isPending || uploadingImages > 0 ? <Loader2 className="h-4 w-4 animate-spin" /> : <Send className="h-4 w-4" />}
                {uploadingImages > 0 ? "Đang tải ảnh..." : "Gửi admin duyệt"}
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  );
}

function Field({ label, value, onChange, type = "text" }: { label: string; value: string; onChange: (value: string) => void; type?: string }) {
  return (
    <label className="block text-xs font-semibold uppercase tracking-wide text-gray-400">
      {label}
      <input type={type} value={value} onChange={(e) => onChange(e.target.value)} className="mt-1 block w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm font-normal normal-case text-gray-700" />
    </label>
  );
}

function ImageUpload({
  label, coverUrl, gallery, uploading, onCover, onGallery, onRemoveCover, onRemoveGallery, galleryEnabled,
}: {
  label: string;
  coverUrl: string;
  gallery: string[];
  uploading: boolean;
  onCover: (file?: File) => void;
  onGallery: (files: FileList | null) => void;
  onRemoveCover: () => void;
  onRemoveGallery: (index: number) => void;
  galleryEnabled: boolean;
}) {
  return (
    <div>
      <label className="block text-xs font-semibold uppercase tracking-wide text-gray-400">{label}</label>
      <input
        type="file"
        accept="image/jpeg,image/png,image/gif,image/webp"
        multiple={galleryEnabled}
        disabled={uploading || (galleryEnabled && gallery.length >= 12)}
        onChange={(e) => {
          if (galleryEnabled) onGallery(e.currentTarget.files);
          else onCover(e.currentTarget.files?.[0]);
          e.currentTarget.value = "";
        }}
        className="mt-1 block w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
      />
      <p className="mt-1 text-xs text-gray-400">JPEG, PNG, GIF hoặc WebP; tối đa 8 MB mỗi ảnh. Tự động chuyển thành WebP.</p>
      {coverUrl && (
        <div className="relative mt-2">
          <img src={coverUrl} alt="Ảnh bìa xem trước" className="h-36 w-full rounded-lg object-cover" />
          <button type="button" onClick={onRemoveCover} aria-label="Xóa ảnh bìa" className="absolute right-2 top-2 rounded-full bg-white p-2 text-danger shadow"><Trash2 className="h-4 w-4" /></button>
        </div>
      )}
      {gallery.length > 0 && (
        <div className="mt-2 grid grid-cols-2 gap-2 sm:grid-cols-4">
          {gallery.map((url, index) => (
            <div key={`${url}-${index}`} className="relative">
              <img src={url} alt={`Ảnh minh họa ${index + 1}`} className="h-24 w-full rounded-lg object-cover" />
              <button type="button" onClick={() => onRemoveGallery(index)} aria-label={`Xóa ảnh ${index + 1}`} className="absolute right-1 top-1 rounded-full bg-white p-1.5 text-danger shadow"><Trash2 className="h-3.5 w-3.5" /></button>
            </div>
          ))}
        </div>
      )}
    </div>
  );
}
