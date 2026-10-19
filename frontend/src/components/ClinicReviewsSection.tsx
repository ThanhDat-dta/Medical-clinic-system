import { Link } from "react-router-dom";
import { useQuery } from "@tanstack/react-query";
import { BadgeCheck, Star } from "lucide-react";
import { format, parseISO } from "date-fns";
import { vi } from "date-fns/locale";
import ClinicReviewForm from "./ClinicReviewForm";
import { api } from "../services/api";
import type { ClinicReviewSummary, PublicClinicReview } from "../types";

export default function ClinicReviewsSection({ canReview }: { canReview: boolean }) {
  const { data, isLoading, isError } = useQuery({
    queryKey: ["clinic-reviews", "public"],
    queryFn: async () => (await api.get<{ summary: ClinicReviewSummary; reviews: PublicClinicReview[] }>("/reviews")).data,
  });
  const summary = data?.summary;
  const reviews = data?.reviews ?? [];

  return (
    <section className="bg-darkbg py-20">
      <div className="mx-auto max-w-6xl px-4 lg:px-8">
        <div className="text-center">
          <p className="text-xs font-semibold tracking-widest text-blue-300 uppercase">Đánh giá đã xác thực</p>
          <h2 className="mt-2 font-display text-3xl font-medium text-white sm:text-4xl">Bệnh nhân nói gì về chúng tôi?</h2>
        </div>

        {isError && <p role="alert" className="mt-8 text-center text-sm text-rose-200">Không tải được đánh giá. Vui lòng thử lại sau.</p>}
        {!isError && !isLoading && (
          reviews.length ? (
            <div className="mt-8 grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
              {reviews.slice(0, 3).map((review) => (
                <article key={review.id} className="rounded-2xl border border-white/10 bg-darksurface p-6 text-left">
                  <div className="flex items-center gap-0.5 text-amber-400" aria-label={`${review.rating} trên 5 sao`}>
                    {Array.from({ length: 5 }, (_, index) => <Star key={index} className={`h-4 w-4 ${index < review.rating ? "fill-current" : "text-gray-600"}`} />)}
                  </div>
                  <p className="mt-4 text-sm leading-relaxed text-gray-300">“{review.comment}”</p>
                  {review.tags.length > 0 && <div className="mt-3 flex flex-wrap gap-1.5">{review.tags.slice(0, 3).map((tag) => <span key={tag} className="rounded-full bg-sky-400/10 px-2 py-1 text-[10px] text-sky-200">{tag}</span>)}</div>}
                  <div className="mt-5 flex items-center gap-3 border-t border-white/10 pt-4">
                    <div className="flex h-9 w-9 items-center justify-center rounded-full bg-sky-500 text-xs font-semibold text-white">{review.initials}</div>
                    <div className="min-w-0">
                      <p className="truncate text-sm font-medium text-white">{review.patient_name}</p>
                      <p className="text-xs text-gray-500">{format(parseISO(review.created_at), "dd/MM/yyyy", { locale: vi })} · Đã xác thực</p>
                    </div>
                  </div>
                </article>
              ))}
            </div>
          ) : <p className="mt-8 rounded-2xl border border-white/10 bg-white/[0.03] p-6 text-center text-sm text-blue-200">Chưa có đánh giá được duyệt. Những đánh giá xác thực sẽ xuất hiện tại đây.</p>
        )}

        {!isError && (
          <div className="mt-8 grid overflow-hidden rounded-3xl border border-white/10 bg-gradient-to-br from-sky-950/80 to-blue-950/60 lg:grid-cols-[0.72fr_1.28fr]">
            <aside className="border-b border-white/10 p-6 sm:p-8 lg:border-b-0 lg:border-r">
              <p className="text-[11px] font-semibold tracking-[0.22em] text-sky-300 uppercase">Mức độ hài lòng</p>
              <div className="mt-3 flex items-end gap-2">
                <span className="font-display text-6xl font-medium text-white">{isLoading ? "…" : summary?.count ? summary.average.toFixed(1) : "—"}</span>
                <span className="mb-2 text-sm text-blue-200">/ 5</span>
              </div>
              <div className="mt-2 flex gap-1 text-amber-400">
                {Array.from({ length: 5 }, (_, index) => (
                  <Star key={index} className={`h-5 w-5 ${summary?.count && index < Math.round(summary.average) ? "fill-amber-400 text-amber-400" : "text-slate-500"}`} />
                ))}
              </div>
              <p className="mt-3 text-sm text-blue-200">Từ {(summary?.count ?? 0).toLocaleString("vi-VN")} đánh giá đã xác thực</p>

              <div className="mt-7 space-y-3">
                {[5, 4, 3, 2, 1].map((rating) => {
                  const count = summary?.distribution?.[rating - 1] ?? 0;
                  const percent = summary?.count ? Math.round((count / summary.count) * 100) : 0;
                  return (
                    <div key={rating} className="grid grid-cols-[18px_1fr_34px] items-center gap-3 text-xs">
                      <span className="text-blue-100">{rating}</span>
                      <div className="h-1.5 overflow-hidden rounded-full bg-white/10">
                        <div className="h-full rounded-full bg-sky-400" style={{ width: `${percent}%` }} />
                      </div>
                      <span className="text-right text-blue-300">{percent}%</span>
                    </div>
                  );
                })}
              </div>
              <div className="mt-7 border-t border-white/10 pt-5">
                <p className="flex items-center gap-2 text-sm font-semibold text-white"><BadgeCheck className="h-5 w-5 text-emerald-400" /> Đánh giá từ bệnh nhân thực tế</p>
                <p className="mt-2 text-xs leading-relaxed text-blue-200">Chỉ bệnh nhân có lượt khám đã hoàn tất mới được gửi đánh giá xác thực.</p>
              </div>
            </aside>

            <div className="p-6 sm:p-8">
              <div className="mb-5 flex flex-wrap items-start justify-between gap-3">
                <div>
                  <p className="text-[11px] font-semibold tracking-[0.22em] text-sky-300 uppercase">Chia sẻ trải nghiệm</p>
                  <h3 className="mt-2 font-display text-2xl font-medium text-white">Bạn cảm thấy thế nào?</h3>
                  <p className="mt-1 text-sm text-blue-200">Nhận xét của bạn sẽ được hiển thị sau khi kiểm duyệt.</p>
                </div>
                <span className="rounded-full border border-sky-400/20 bg-sky-400/5 px-3 py-1.5 text-[10px] font-semibold text-sky-200">BẢO MẬT THÔNG TIN</span>
              </div>

              {canReview ? (
                <ClinicReviewForm />
              ) : (
                <div className="rounded-2xl border border-white/10 bg-white/[0.04] p-5">
                  <p className="text-sm text-blue-100">Đăng nhập bằng tài khoản bệnh nhân để gửi đánh giá sau khi hoàn tất lượt khám.</p>
                  <Link to="/login" className="mt-4 inline-flex rounded-lg bg-sky-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-sky-400">Đăng nhập để đánh giá</Link>
                </div>
              )}
            </div>
          </div>
        )}
      </div>
    </section>
  );
}
