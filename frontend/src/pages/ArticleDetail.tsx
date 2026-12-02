import { useQuery } from "@tanstack/react-query";
import { useNavigate, useParams } from "react-router-dom";
import { ChevronLeft, Clock, Eye, HeartPulse, Brain, Baby, Smile, Sparkles, ShieldPlus, Utensils, Newspaper } from "lucide-react";
import { api } from "../services/api";
import { useAuth } from "../hooks/authContext";
import PublicNavbar from "../components/PublicNavbar";
import PublicFooter from "../components/PublicFooter";
import type { Article, IconComponent } from "../types";
import { articleCoverImage, articleGalleryImages } from "../utils/articleImages";

const CATEGORY_STYLE: Record<string, { icon: IconComponent; bg: string }> = {
  "Tim mạch": { icon: HeartPulse, bg: "bg-rose-500" },
  "Thần kinh": { icon: Brain, bg: "bg-violet-500" },
  "Sức khỏe trẻ em": { icon: Baby, bg: "bg-amber-500" },
  "Da liễu": { icon: Smile, bg: "bg-pink-500" },
  "Lối sống lành mạnh": { icon: Sparkles, bg: "bg-teal-500" },
  "Dinh dưỡng": { icon: Utensils, bg: "bg-emerald-500" },
  "Phòng ngừa bệnh": { icon: ShieldPlus, bg: "bg-blue-500" },
};
const DEFAULT_STYLE = { icon: Newspaper, bg: "bg-gray-400" };

export default function ArticleDetailPage() {
  const { slug } = useParams();
  const navigate = useNavigate();
  const { user } = useAuth();

  const { data: article, isLoading } = useQuery({
    queryKey: ["articles", slug],
    queryFn: async () => (await api.get<{ article: Article }>(`/articles/${slug}`)).data.article,
    enabled: !!slug,
  });

  const meta = article ? CATEGORY_STYLE[article.category] ?? DEFAULT_STYLE : DEFAULT_STYLE;
  const Icon = meta.icon;
  const authorName = article
    ? article.author_type === "doctor"
      ? article.doctor?.doctor_profile?.display_name
      : article.admin_author_name
    : "";

  return (
    <div className="bg-white min-h-screen">
      <PublicNavbar />

      <div className="max-w-3xl mx-auto px-4 lg:px-8 py-8">
        <button
          onClick={() => navigate("/articles")}
          className="flex items-center gap-1 text-sm font-medium text-gray-600 mb-5 hover:text-primary"
        >
          <ChevronLeft className="w-4 h-4" /> Tin tức sức khỏe
        </button>

        {isLoading && (
          <div className="space-y-4">
            <div className="skeleton h-64 w-full rounded-2xl" />
            <div className="skeleton h-8 w-2/3" />
            <div className="skeleton h-24 w-full" />
          </div>
        )}

        {article && (
          <article>
            <div className={`h-56 sm:h-72 rounded-2xl ${meta.bg} relative overflow-hidden mb-6`}>
              <img src={articleCoverImage(article)} alt={article.title} className="absolute inset-0 w-full h-full object-cover" />
              <Icon className="absolute bottom-4 right-4 w-10 h-10 text-white/90 drop-shadow" />
            </div>

            <span className="text-[11px] font-medium px-2.5 py-1 rounded-full bg-primary/10 text-primary">
              {article.category}
            </span>
            <h1 className="font-display text-2xl sm:text-3xl font-medium text-gray-900 mt-3 leading-tight">
              {article.title}
            </h1>

            <div className="flex items-center gap-3 mt-4 pb-5 border-b border-gray-100">
              <div className="w-10 h-10 rounded-full bg-primary/10 text-primary flex items-center justify-center font-semibold">
                {authorName?.charAt(0) ?? "?"}
              </div>
              <div>
                <p className="text-sm font-medium text-gray-900">{authorName}</p>
                <p className="text-xs text-gray-400">
                  {new Date(article.published_at).toLocaleDateString("vi-VN")}
                </p>
              </div>
              <div className="ml-auto flex items-center gap-4 text-xs text-gray-400">
                <span className="flex items-center gap-1">
                  <Clock className="w-3.5 h-3.5" /> {article.read_minutes} phút đọc
                </span>
                <span className="flex items-center gap-1">
                  <Eye className="w-3.5 h-3.5" /> {article.view_count.toLocaleString("vi-VN")} lượt xem
                </span>
              </div>
            </div>

            <div className="prose prose-gray max-w-none mt-6">
              <p className="text-base text-gray-700 leading-relaxed whitespace-pre-line">{article.content}</p>
            </div>

            {articleGalleryImages(article).length > 0 && (
              <section className="mt-8" aria-label="Ảnh minh họa bài viết">
                <h2 className="font-display text-lg font-medium text-gray-900 mb-3">Hình ảnh liên quan</h2>
                <div className="grid sm:grid-cols-2 gap-4">
                  {articleGalleryImages(article).map((image, index) => (
                    <img
                      key={`${image}-${index}`}
                      src={image}
                      alt={`${article.title} - hình minh họa ${index + 1}`}
                      loading="lazy"
                      className="w-full h-52 object-cover rounded-xl bg-gray-100"
                    />
                  ))}
                </div>
              </section>
            )}

            <div className="mt-10 bg-darkbg rounded-2xl p-6 flex flex-col sm:flex-row items-center justify-between gap-4">
              <div>
                <p className="font-display text-lg font-medium text-white">Cần tư vấn thêm về vấn đề này?</p>
                <p className="text-sm text-gray-400 mt-1">Đặt lịch khám với bác sĩ chuyên khoa {article.category.toLowerCase()}.</p>
              </div>
              <button
                onClick={() => navigate(user?.role === "patient" ? "/patient/book" : "/login")}
                className="shrink-0 bg-primary hover:bg-primary/90 text-white font-medium px-5 py-2.5 rounded-lg text-sm"
              >
                Đặt lịch khám ngay
              </button>
            </div>
          </article>
        )}
      </div>

      <PublicFooter />
    </div>
  );
}