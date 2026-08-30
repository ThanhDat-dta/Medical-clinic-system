import { useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { Link } from "react-router-dom";
import { CalendarPlus, Clock, MapPin, Stethoscope, XCircle } from "lucide-react";
import { format, parseISO, formatDistanceToNowStrict } from "date-fns";
import { vi } from "date-fns/locale";
import { api } from "../services/api";
import type { Appointment } from "../types";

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
  completed: { label: "Đã hoàn thành", className: "bg-success/10 text-success" },
  cancelled: { label: "Đã hủy", className: "bg-danger/10 text-danger" },
  no_show: { label: "Không đến khám", className: "bg-gray-200 text-gray-600" },
};

export default function PatientAppointmentsSection() {
  const [tab, setTab] = useState<(typeof TABS)[number]["key"]>("upcoming");

  const { data, isLoading } = useQuery({
    queryKey: ["appointments", tab],
    queryFn: async () => {
      const { data } = await api.get<{ appointments: Appointment[] }>("/appointments", {
        params: { status: tab },
      });
      return data.appointments;
    },
  });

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
    </section>
  );
}