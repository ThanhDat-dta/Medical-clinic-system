import { useState, useMemo } from "react";
import { useQuery } from "@tanstack/react-query";
import { useNavigate } from "react-router-dom";
import {
  Search, Eye, Clock, HeartPulse, Brain, Baby, Smile, Sparkles, ShieldPlus,
  Utensils, Bookmark, ArrowRight, Newspaper,
} from "lucide-react";
import { api } from "../services/api";
import { useAuth } from "../hooks/authContext";
import PublicNavbar from "../components/PublicNavbar";
import PublicFooter from "../components/PublicFooter";
import type { Article, IconComponent } from "../types";
import { articleCoverImage } from "../utils/articleImages";

/**
 * Trang Tin tức & Kiến thức sức khỏe. Bài viết lấy thật từ bảng `articles`
 * (đã seed sẵn vài bài mẫu). Phần bác sĩ/admin tự đăng bài sẽ làm ở lượt sau
 * - hiện tại trang này chỉ đọc, chưa có form tạo bài viết.
 */

const CATEGORY_STYLE: Record<string, { icon: IconComponent; bg: string; fg: string }> = {
  "Tim mạch": { icon: HeartPulse, bg: "bg-rose-500", fg: "text-rose-500" },
  "Thần kinh": { icon: Brain, bg: "bg-violet-500", fg: "text-violet-500" },
  "Sức khỏe trẻ em": { icon: Baby, bg: "bg-amber-500", fg: "text-amber-500" },
  "Da liễu": { icon: Smile, bg: "bg-pink-500", fg: "text-pink-500" },
  "Lối sống lành mạnh": { icon: Sparkles, bg: "bg-teal-500", fg: "text-teal-500" },
  "Dinh dưỡng": { icon: Utensils, bg: "bg-emerald-500", fg: "text-emerald-500" },
  "Phòng ngừa bệnh": { icon: ShieldPlus, bg: "bg-blue-500", fg: "text-blue-500" },
};
const DEFAULT_STYLE = { icon: Newspaper, bg: "bg-gray-400", fg: "text-gray-500" };

export default function ArticlesDirectory() {
  const navigate = useNavigate();
  const { user } = useAuth();
  const [category, setCategory] = useState<string | null>(null);
  const [search, setSearch] = useState("");
  const [sort, setSort] = useState<"latest" | "popular">("latest");

  const { data, isLoading } = useQuery({
    queryKey: ["articles", category, sort],
    queryFn: async () =>
      (
        await api.get<{ articles: Article[]; featured: Article | null; categories: string[] }>("/articles", {
          params: { category, sort },
        })
      ).data,
  });

  const articles = useMemo(() => {
    if (!search.trim()) return data?.articles ?? [];
    const q = search.toLowerCase();
    return (data?.articles ?? []).filter((a) => a.title.toLowerCase().includes(q) || a.category.toLowerCase().includes(q));
  }, [data, search]);

  function authorName(a: Article) {
    return a.author_type === "doctor" ? a.doctor?.doctor_profile?.display_name : a.admin_author_name;
  }

  return (
    <div className="bg-gray-50 min-h-screen">
      <PublicNavbar />

      {/* Hero */}
      <section className="bg-darkbg py-12">
        <div className="max-w-6xl mx-auto px-4 lg:px-8">
          <span className="inline-flex items-center gap-2 text-xs font-medium tracking-wide text-blue-300 bg-blue-500/10 border border-blue-400/20 rounded-full px-3 py-1.5">
            <span className="w-1.5 h-1.5 rounded-full bg-blue-400" /> CẬP NHẬT MỖI NGÀY
          </span>
          <h1 className="mt-4 font-display text-3xl sm:text-4xl font-medium text-white">
            Tin tức &amp; Kiến thức <span className="text-primary">sức khỏe</span>
          </h1>
          <p className="mt-2 text-sm text-gray-400 max-w-lg">
            Thông tin y tế chính xác, được kiểm duyệt bởi đội ngũ bác sĩ chuyên khoa hàng đầu tại Phòng Khám Master.
          </p>

          <div className="mt-6 max-w-xl flex items-center gap-2 bg-white rounded-xl p-1.5 shadow-lg">
            <Search className="w-4 h-4 text-gray-400 ml-2 shrink-0" />
            <input
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder="Tìm bệnh lý, chủ đề sức khỏe..."
              className="flex-1 text-sm text-gray-700 placeholder:text-gray-400 outline-none bg-transparent py-2"
            />
            <button className="bg-primary hover:bg-primary/90 text-white text-sm font-medium px-4 py-2 rounded-lg shrink-0">
              Tìm kiếm
            </button>
          </div>

          <div className="mt-8 flex items-center gap-8 flex-wrap">
            {[
              [`${data?.articles.length ?? 0}+`, "Bài viết"],
              [`${data?.categories.length ?? 0}`, "Chuyên đề"],
              ["50K+", "Lượt đọc/tháng"],
            ].map(([n, l]) => (
              <div key={l}>
                <p className="text-2xl font-semibold text-primary">{n}</p>
                <p className="text-xs text-gray-500">{l}</p>
              </div>
            ))}
          </div>
        </div>
      </section>

      <div className="max-w-6xl mx-auto px-4 lg:px-8 py-6">
        {/* Category pills */}
        <div className="flex items-center gap-2 overflow-x-auto pb-2">
          <button
            onClick={() => setCategory(null)}
            className={`shrink-0 flex items-center gap-1.5 text-sm font-medium px-4 py-2 rounded-full border ${
              category === null ? "border-primary text-primary bg-primary/5" : "border-gray-200 text-gray-600"
            }`}
          >
            <Newspaper className="w-3.5 h-3.5" /> Tất cả
          </button>
          {data?.categories.map((c) => {
            const meta = CATEGORY_STYLE[c] ?? DEFAULT_STYLE;
            const Icon = meta.icon;
            return (
              <button
                key={c}
                onClick={() => setCategory(c)}
                className={`shrink-0 flex items-center gap-1.5 text-sm font-medium px-4 py-2 rounded-full border ${
                  category === c ? "border-primary text-primary bg-primary/5" : "border-gray-200 text-gray-600"
                }`}
              >
                <Icon className="w-3.5 h-3.5" /> {c}
              </button>
            );
          })}
        </div>

        {/* Featured article */}
        {data?.featured && !category && !search && (
          <button
            onClick={() => navigate(`/articles/${data.featured!.slug}`)}
            className="w-full text-left mt-5 rounded-2xl overflow-hidden relative bg-darkbg group"
          >
            <div className={`h-56 sm:h-64 ${(CATEGORY_STYLE[data.featured.category] ?? DEFAULT_STYLE).bg} relative overflow-hidden`}>
              <img src={articleCoverImage(data.featured)} alt={data.featured.title} className="absolute inset-0 w-full h-full object-cover" />
              {(() => {
                const FIcon = (CATEGORY_STYLE[data.featured.category] ?? DEFAULT_STYLE).icon;
                return <FIcon className="absolute right-5 top-5 w-10 h-10 text-white/80 drop-shadow" />;
              })()}
            </div>
            <div className="absolute inset-0 bg-gradient-to-t from-black/85 via-black/20 to-transparent flex flex-col justify-end p-6">
              <div className="flex items-center gap-2 mb-2">
                <span className="text-[11px] font-medium px-2.5 py-1 rounded-full bg-rose-500 text-white">{data.featured.category}</span>
                <span className="text-[11px] font-medium px-2.5 py-1 rounded-full bg-white/15 text-white flex items-center gap-1">
                  🔥 BÀI NỔI BẬT
                </span>
              </div>
              <h2 className="font-display text-xl sm:text-2xl font-medium text-white max-w-2xl group-hover:underline">
                {data.featured.title}
              </h2>
              <p className="text-sm text-gray-300 mt-2 max-w-2xl line-clamp-2">{data.featured.excerpt}</p>
              <div className="flex items-center justify-between mt-4">
                <div className="flex items-center gap-2">
                  <div className="w-8 h-8 rounded-full bg-white/20 flex items-center justify-center text-white text-xs font-semibold">
                    {authorName(data.featured)?.charAt(0) ?? "?"}
                  </div>
                  <div>
                    <p className="text-xs font-medium text-white">{authorName(data.featured)}</p>
                    <p className="text-[11px] text-gray-400">
                      {new Date(data.featured.published_at).toLocaleDateString("vi-VN")} · {data.featured.read_minutes} phút đọc
                    </p>
                  </div>
                </div>
                <span className="flex items-center gap-1 text-xs text-gray-300">
                  <Eye className="w-3.5 h-3.5" /> {data.featured.view_count.toLocaleString("vi-VN")} lượt xem
                </span>
              </div>
            </div>
          </button>
        )}

        {/* Toolbar */}
        <div className="flex items-center justify-between mt-6 mb-4">
          <span className="text-sm font-medium text-gray-700">{articles.length} bài viết</span>
          <div className="flex border border-gray-200 rounded-lg overflow-hidden text-sm">
            <button
              onClick={() => setSort("latest")}
              className={`px-3 py-1.5 flex items-center gap-1.5 ${sort === "latest" ? "bg-primary text-white" : "bg-white text-gray-500"}`}
            >
              <Clock className="w-3.5 h-3.5" /> Mới nhất
            </button>
            <button
              onClick={() => setSort("popular")}
              className={`px-3 py-1.5 flex items-center gap-1.5 ${sort === "popular" ? "bg-primary text-white" : "bg-white text-gray-500"}`}
            >
              🔥 Phổ biến
            </button>
          </div>
        </div>

        {/* Grid */}
        {isLoading && (
          <div className="grid sm:grid-cols-2 lg:grid-cols-3 gap-5">
            {[1, 2, 3].map((i) => <div key={i} className="skeleton h-64 w-full rounded-2xl" />)}
          </div>
        )}

        <div className="grid sm:grid-cols-2 lg:grid-cols-3 gap-5">
          {articles.map((a) => {
            const meta = CATEGORY_STYLE[a.category] ?? DEFAULT_STYLE;
            const Icon = meta.icon;
            return (
              <button
                key={a.id}
                onClick={() => navigate(`/articles/${a.slug}`)}
                className="text-left bg-white rounded-2xl border border-gray-100 overflow-hidden hover:shadow-lg transition-shadow"
              >
                <div className={`h-36 ${meta.bg} relative overflow-hidden`}>
                  <img src={articleCoverImage(a)} alt={a.title} className="absolute inset-0 w-full h-full object-cover" />
                  <div className="absolute inset-0 bg-black/10" />
                  <Icon className="absolute right-3 bottom-3 w-8 h-8 text-white/90 drop-shadow" />
                  <span className="absolute top-2.5 left-2.5 text-[11px] font-medium px-2 py-0.5 rounded-full bg-white/90 text-gray-800">
                    {a.category}
                  </span>
                  <span className="absolute top-2.5 right-2.5 w-7 h-7 rounded-full bg-white/90 flex items-center justify-center">
                    <Bookmark className="w-3.5 h-3.5 text-gray-500" />
                  </span>
                </div>
                <div className="p-4">
                  <p className="flex items-center gap-3 text-[11px] text-gray-400 mb-1.5">
                    <span className="flex items-center gap-1">
                      <Clock className="w-3 h-3" /> {a.read_minutes} phút
                    </span>
                    <span className="flex items-center gap-1">
                      <Eye className="w-3 h-3" /> {a.view_count.toLocaleString("vi-VN")}
                    </span>
                  </p>
                  <p className="font-semibold text-gray-900 leading-snug line-clamp-2">{a.title}</p>
                  <p className="text-xs text-gray-500 mt-1.5 line-clamp-2">{a.excerpt}</p>
                  <div className="flex items-center gap-2 mt-3 pt-3 border-t border-gray-100">
                    <div className={`w-6 h-6 rounded-full ${meta.fg} bg-opacity-10 flex items-center justify-center text-[10px] font-semibold ${meta.fg}`}>
                      {authorName(a)?.charAt(0) ?? "?"}
                    </div>
                    <p className="text-xs text-gray-600">{authorName(a)}</p>
                    <p className="ml-auto text-[11px] text-gray-400">
                      {new Date(a.published_at).toLocaleDateString("vi-VN")}
                    </p>
                  </div>
                </div>
              </button>
            );
          })}
        </div>

        {!isLoading && articles.length === 0 && (
          <p className="text-center text-gray-400 py-16">Không tìm thấy bài viết phù hợp.</p>
        )}

        {/* CTA banner */}
        <div className="mt-10 bg-darkbg rounded-2xl p-8 flex flex-col sm:flex-row items-center justify-between gap-4 relative overflow-hidden">
          <div className="absolute -right-10 -top-10 w-40 h-40 rounded-full bg-white/5" />
          <div className="relative">
            <h3 className="font-display text-xl sm:text-2xl font-medium text-white">
              Cần tư vấn từ bác sĩ <span className="text-primary">chuyên khoa?</span>
            </h3>
            <p className="text-sm text-gray-400 mt-1.5 max-w-md">
              Đừng để thắc mắc về sức khỏe chờ đợi. Đặt lịch khám ngay hôm nay với đội ngũ bác sĩ chuyên khoa của chúng tôi.
            </p>
          </div>
          <button
            onClick={() => navigate(user?.role === "patient" ? "/patient/book" : "/login")}
            className="relative shrink-0 bg-primary hover:bg-primary/90 text-white font-medium px-5 py-3 rounded-lg text-sm flex items-center gap-1.5"
          >
            Đặt lịch khám ngay <ArrowRight className="w-4 h-4" />
          </button>
        </div>
      </div>

      <PublicFooter />
    </div>
  );
}