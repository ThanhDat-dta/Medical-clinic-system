import { useQuery, useMutation, useQueryClient } from "@tanstack/react-query";
import { format, parseISO } from "date-fns";
import { vi } from "date-fns/locale";
import { Check, Loader2, MessageSquareText, Star, X } from "lucide-react";
import { isAxiosError } from "axios";
import { api } from "../../services/api";
import type { ClinicReview } from "../../types";

export default function AdminReviews() {
  const queryClient = useQueryClient();
  const { data: reviews, isLoading, isError } = useQuery({
    queryKey: ["admin", "clinic-reviews"],
    queryFn: async () => (await api.get<{ reviews: ClinicReview[] }>("/admin/reviews")).data.reviews,
  });
  const moderateMutation = useMutation({
    mutationFn: async ({ id, action }: { id: number; action: "approve" | "reject" }) =>
      api.patch(`/admin/reviews/${id}/${action}`),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ["admin", "clinic-reviews"] }),
  });

  return (
    <div className="space-y-5">
      <div>
        <p className="text-xs font-semibold uppercase tracking-[0.2em] text-primary">Kiểm duyệt nội dung</p>
        <h1 className="mt-2 font-display text-3xl font-medium text-gray-900">Đánh giá bệnh nhân</h1>
        <p className="mt-1 text-sm text-gray-500">Chỉ đánh giá đã duyệt mới được công khai trên trang chủ.</p>
      </div>

      {moderateMutation.isError && (
        <p role="alert" className="rounded-xl bg-danger/10 p-4 text-sm text-danger">
          {isAxiosError<{ error?: string }>(moderateMutation.error)
            ? moderateMutation.error.response?.data?.error ?? "Không thể xử lý đánh giá."
            : "Không thể xử lý đánh giá."}
        </p>
      )}
      {isLoading && <p className="rounded-2xl bg-white p-8 text-center text-sm text-gray-500">Đang tải đánh giá...</p>}
      {isError && <p role="alert" className="rounded-xl bg-danger/10 p-4 text-sm text-danger">Không tải được danh sách đánh giá.</p>}
      {!isLoading && !isError && !reviews?.length && (
        <div className="rounded-2xl border border-dashed border-gray-300 bg-white p-12 text-center">
          <MessageSquareText className="mx-auto h-9 w-9 text-gray-300" />
          <p className="mt-3 font-medium text-gray-700">Không có đánh giá chờ duyệt</p>
          <p className="mt-1 text-sm text-gray-400">Đánh giá mới của bệnh nhân sẽ xuất hiện tại đây.</p>
        </div>
      )}

      <div className="space-y-4">
        {reviews?.map((review) => (
          <article key={review.id} className="rounded-2xl border border-gray-100 bg-white p-5 shadow-sm">
            <div className="flex flex-wrap items-start justify-between gap-4">
              <div className="min-w-0 flex-1">
                <div className="flex flex-wrap items-center gap-2">
                  <p className="font-semibold text-gray-900">{review.is_anonymous ? "Bệnh nhân ẩn danh" : review.patient?.full_name}</p>
                  <span className="rounded-full bg-amber-50 px-2.5 py-1 text-xs font-medium text-amber-700">Chờ duyệt</span>
                </div>
                <p className="mt-1 text-xs text-gray-500">
                  {review.doctor?.doctor_profile?.display_name ?? "Bác sĩ"} · {review.appointment?.specialty?.name ?? "Khám"} · {review.appointment?.scheduled_at ? format(parseISO(review.appointment.scheduled_at), "dd/MM/yyyy", { locale: vi }) : ""}
                </p>
                <div className="mt-3 flex items-center gap-1 text-amber-500">
                  {Array.from({ length: 5 }, (_, index) => <Star key={index} className={`h-4 w-4 ${index < review.rating ? "fill-current" : "text-gray-200"}`} />)}
                  <span className="ml-1 text-xs font-semibold text-gray-600">{review.rating}/5</span>
                </div>
              </div>
              <div className="flex gap-2">
                <button
                  onClick={() => moderateMutation.mutate({ id: review.id, action: "reject" })}
                  disabled={moderateMutation.isPending}
                  className="inline-flex items-center gap-1.5 rounded-lg border border-danger/20 px-3 py-2 text-sm font-medium text-danger hover:bg-danger/5 disabled:opacity-50"
                >
                  <X className="h-4 w-4" /> Từ chối
                </button>
                <button
                  onClick={() => moderateMutation.mutate({ id: review.id, action: "approve" })}
                  disabled={moderateMutation.isPending}
                  className="inline-flex items-center gap-1.5 rounded-lg bg-success px-3 py-2 text-sm font-medium text-white hover:opacity-90 disabled:opacity-50"
                >
                  {moderateMutation.isPending ? <Loader2 className="h-4 w-4 animate-spin" /> : <Check className="h-4 w-4" />} Duyệt
                </button>
              </div>
            </div>

            <p className="mt-4 whitespace-pre-wrap text-sm leading-relaxed text-gray-700">{review.comment}</p>
            {review.tags?.length > 0 && <div className="mt-3 flex flex-wrap gap-2">{review.tags.map((tag) => <span key={tag} className="rounded-full bg-sky-50 px-2.5 py-1 text-xs text-sky-700">{tag}</span>)}</div>}
            <div className="mt-4 grid grid-cols-2 gap-2 border-t border-gray-100 pt-3 text-xs text-gray-500 sm:grid-cols-4">
              {[
                ["Bác sĩ", review.doctor_rating],
                ["Nhân viên", review.staff_rating],
                ["Thời gian chờ", review.wait_rating],
                ["Cơ sở vật chất", review.facility_rating],
              ].map(([label, value]) => <p key={String(label)}>{label}: <strong className="text-gray-700">{value ? `${value}/5` : "—"}</strong></p>)}
            </div>
            <p className="mt-3 text-[11px] text-gray-400">Gửi lúc {format(parseISO(review.created_at), "HH:mm dd/MM/yyyy", { locale: vi })} · Lượt khám đã xác thực</p>
          </article>
        ))}
      </div>
    </div>
  );
}
