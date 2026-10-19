import { useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { Link } from "react-router-dom";
import { CalendarPlus, Clock, MapPin, Stethoscope, XCircle, Star, X } from "lucide-react";
import { format, parseISO, formatDistanceToNowStrict } from "date-fns";
import { vi } from "date-fns/locale";
import { api } from "../services/api";
import type { Appointment } from "../types";
import ClinicReviewForm from "./ClinicReviewForm";

const TABS = [
  { key: "upcoming", label: "Sắp tới" },
  { key: "past", label: "Đã hoàn thành" },
  { key: "cancelled", label: "Đã hủy" },
] as const;

const STATUS_LABEL: Record<string, { label: string; className: string }> = {
  pending: { label: "Chờ xác nhận", className: "bg-warning/10 text-warning" },
  confirmed: { label: "Đã xác nhận", className: "bg-primary/10 text-primary" },
  checked_in: { label: "Đã check-in", className: "bg-secondary/10 text-secondary" },
  in_progress: { label: "Đang khám", className: "bg-secondary/10 text-secondary" },
  late: { label: "Trễ hẹn", className: "bg-amber-100 text-amber-700" },
  completed: { label: "Đã hoàn thành", className: "bg-success/10 text-success" },
  cancelled: { label: "Đã hủy", className: "bg-danger/10 text-danger" },
  no_show: { label: "Không đến khám", className: "bg-gray-200 text-gray-600" },
};

export default function PatientAppointmentsSection() {
  const [tab, setTab] = useState<(typeof TABS)[number]["key"]>("upcoming");
  const [reviewAppointmentId, setReviewAppointmentId] = useState<number | null>(null);

  const { data, isLoading } = useQuery({
    queryKey: ["appointments", tab],
    queryFn: async () => {
      const { data } = await api.get<{ appointments: Appointment[] }>("/appointments", {
        params: { status: tab },
      });
      return data.appointments;
    },
  });

  const { data: myReviews } = useQuery({
    queryKey: ["clinic-reviews", "mine"],
    queryFn: async () => (await api.get<{ reviews: { appointment_id: number; status: string }[] }>("/reviews/mine")).data.reviews,
    enabled: tab === "past",
  });
  const reviewStatusByAppointment = new Map((myReviews ?? []).map((review) => [review.appointment_id, review.status]));

  return (
    <section className="max-w-7xl mx-auto px-4 lg:px-8 py-16">
      <div className="flex items-center justify-between flex-wrap gap-3 mb-6">
        <div>
          <p className="text-xs font-semibold tracking-widest text-primary uppercase">Của bạn</p>
          <h2 className="font-display text-3xl font-medium text-gray-900 mt-1">Lịch khám của tôi</h2>
        </div>
        <Link
          to="/patient/book"
          className="inline-flex items-center gap-2 bg-primary hover:bg-primary/90 text-white text-sm font-medium px-4 py-2.5 rounded-lg"
        >
          <CalendarPlus className="w-4 h-4" /> Đặt lịch khám mới
        </Link>
      </div>

      <div className="flex gap-2 border-b border-gray-200 mb-5">
        {TABS.map((t) => (
          <button
            key={t.key}
            onClick={() => setTab(t.key)}
            className={`px-4 py-2 text-sm font-medium border-b-2 -mb-px transition-colors ${
              tab === t.key ? "border-primary text-primary" : "border-transparent text-gray-500 hover:text-gray-700"
            }`}
          >
            {t.label}
          </button>
        ))}
      </div>

      <div className="space-y-3">
        {isLoading && [1, 2].map((i) => <div key={i} className="skeleton h-24 w-full" />)}

        {!isLoading && data?.length === 0 && (
          <div className="text-center py-12 text-gray-400 border border-dashed border-gray-200 rounded-2xl">
            <Stethoscope className="w-9 h-9 mx-auto mb-3 opacity-40" />
            <p>Không có lịch khám nào trong mục này.</p>
          </div>
        )}

        {data?.map((appt) => {
          const scheduled = parseISO(appt.scheduled_at);
          const statusInfo = STATUS_LABEL[appt.status] ?? { label: appt.status, className: "bg-gray-200" };

          return (
            <div
              key={appt.id}
              className="border border-gray-100 rounded-2xl p-4 flex flex-col sm:flex-row sm:items-center gap-4 hover:shadow-sm transition-shadow"
            >
              <div className="flex-1 min-w-0">
                <div className="flex items-center gap-2 flex-wrap">
                  <span className="font-semibold text-gray-900">
                    {appt.doctor?.doctor_profile?.display_name ?? "Bác sĩ"}
                  </span>
                  <span className={`text-xs font-medium px-2 py-0.5 rounded-full ${statusInfo.className}`}>
                    {statusInfo.label}
                  </span>
                </div>
                <div className="mt-1 flex items-center gap-4 text-sm text-gray-500 flex-wrap">
                  <span className="flex items-center gap-1">
                    <Clock className="w-3.5 h-3.5" />
                    {format(scheduled, "HH:mm, dd/MM/yyyy", { locale: vi })}
                  </span>
                  <span className="flex items-center gap-1">
                    <MapPin className="w-3.5 h-3.5" />
                    {appt.specialty?.name ?? "Chuyên khoa"}
                  </span>
                  {tab === "upcoming" && (
                    <span className="text-primary">Còn {formatDistanceToNowStrict(scheduled, { locale: vi })}</span>
                  )}
                </div>
              </div>

              {tab === "upcoming" && (
                <div className="flex gap-2 shrink-0">
                  <button className="text-sm px-3 py-1.5 rounded-lg border border-gray-200 hover:bg-gray-50">
                    Dời lịch
                  </button>
                  <button className="text-sm px-3 py-1.5 rounded-lg border border-danger/30 text-danger hover:bg-danger/5 flex items-center gap-1">
                    <XCircle className="w-3.5 h-3.5" /> Hủy
                  </button>
                </div>
              )}
              {tab === "past" && (
                <div className="flex gap-2 shrink-0">
                  {reviewStatusByAppointment.get(appt.id) === "approved" ? (
                    <span className="inline-flex items-center gap-1 rounded-lg bg-emerald-50 px-3 py-1.5 text-xs font-medium text-emerald-700">
                      <Star className="h-3.5 w-3.5 fill-current" /> Đã đánh giá
                    </span>
                  ) : reviewStatusByAppointment.get(appt.id) === "pending" ? (
                    <span className="rounded-lg bg-amber-50 px-3 py-1.5 text-xs font-medium text-amber-700">Đang chờ duyệt</span>
                  ) : (
                    <button
                      onClick={() => setReviewAppointmentId(appt.id)}
                      className="inline-flex items-center gap-1.5 rounded-lg bg-primary px-3 py-1.5 text-sm font-medium text-white hover:bg-primary/90"
                    >
                      <Star className="h-3.5 w-3.5" />
                      {reviewStatusByAppointment.get(appt.id) === "rejected" ? "Gửi lại đánh giá" : "Đánh giá"}
                    </button>
                  )}
                  <button className="text-sm px-3 py-1.5 rounded-lg border border-gray-200 hover:bg-gray-50">
                    Xem kết quả
                  </button>
                  <button className="text-sm px-3 py-1.5 rounded-lg border border-gray-200 hover:bg-gray-50">
                    Xem đơn thuốc
                  </button>
                </div>
              )}
            </div>
          );
        })}
      </div>

      {reviewAppointmentId !== null && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/70 p-4 backdrop-blur-sm" onMouseDown={(event) => {
          if (event.target === event.currentTarget) setReviewAppointmentId(null);
        }}>
          <section role="dialog" aria-modal="true" aria-labelledby="appointment-review-title" className="flex max-h-[92vh] w-full max-w-3xl flex-col overflow-hidden rounded-3xl border border-white/10 bg-gradient-to-br from-slate-900 to-blue-950 shadow-2xl">
            <header className="flex items-start justify-between gap-4 border-b border-white/10 p-5 sm:p-7">
              <div>
                <p className="text-[11px] font-semibold tracking-[0.22em] text-sky-300 uppercase">Lượt khám đã hoàn thành</p>
                <h2 id="appointment-review-title" className="mt-2 font-display text-2xl font-medium text-white">Đánh giá trải nghiệm khám</h2>
                <p className="mt-1 text-sm text-blue-200">Phản hồi giúp phòng khám cải thiện chất lượng dịch vụ.</p>
              </div>
              <button onClick={() => setReviewAppointmentId(null)} aria-label="Đóng" className="rounded-full border border-white/20 p-2 text-white hover:bg-white/10"><X className="h-5 w-5" /></button>
            </header>
            <div className="overflow-y-auto p-5 sm:p-7">
              <ClinicReviewForm appointmentId={reviewAppointmentId} onCancel={() => setReviewAppointmentId(null)} />
            </div>
          </section>
        </div>
      )}
    </section>
  );
}