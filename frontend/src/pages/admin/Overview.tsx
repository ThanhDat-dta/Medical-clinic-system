import { lazy, Suspense, useEffect, useRef, useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { format, parseISO } from "date-fns";
import { CalendarDays, Users, AlertTriangle, UserRound } from "lucide-react";
import { api } from "../../services/api";
import type { Appointment } from "../../types";

const AppointmentTrendChart = lazy(() => import("../../components/AppointmentTrendChart"));

interface DashboardData {
  today_appointments: number;
  pending_appointments: number;
  cancelled_today: number;
  no_show_this_month: number;
  total_doctors: number;
  total_patients: number;
  chart: { date: string; total: number }[];
  recent_appointments: Appointment[];
}

const STATUS_LABEL: Record<string, { label: string; cls: string }> = {
  pending: { label: "Chờ xác nhận", cls: "bg-amber-100 text-amber-700" },
  confirmed: { label: "Đã xác nhận", cls: "bg-blue-100 text-blue-700" },
  late: { label: "Trễ hẹn", cls: "bg-orange-100 text-orange-700" },
  completed: { label: "Hoàn thành", cls: "bg-success/10 text-success" },
  cancelled: { label: "Đã hủy", cls: "bg-gray-100 text-gray-500" },
  no_show: { label: "Không đến", cls: "bg-gray-100 text-gray-500" },
};

export default function AdminOverview() {
  const chartSectionRef = useRef<HTMLDivElement>(null);
  const [shouldLoadChart, setShouldLoadChart] = useState(false);
  const { data, isLoading } = useQuery({
    queryKey: ["admin", "dashboard"],
    queryFn: async () => (await api.get<DashboardData>("/admin/dashboard")).data,
  });

  useEffect(() => {
    const chartSection = chartSectionRef.current;
    if (!chartSection) return;
    if (!("IntersectionObserver" in window)) {
      setShouldLoadChart(true);
      return;
    }

    const observer = new IntersectionObserver(
      ([entry]) => {
        if (entry.isIntersecting) {
          setShouldLoadChart(true);
          observer.disconnect();
        }
      },
      { rootMargin: "120px" }
    );
    observer.observe(chartSection);
    return () => observer.disconnect();
  }, []);

  const cards = [
    { key: "today_appointments", label: "Lịch khám hôm nay", icon: CalendarDays, color: "text-primary bg-primary/10" },
    { key: "pending_appointments", label: "Chờ xác nhận", icon: CalendarDays, color: "text-warning bg-warning/10" },
    { key: "cancelled_today", label: "Đã hủy hôm nay", icon: AlertTriangle, color: "text-danger bg-danger/10" },
    { key: "total_doctors", label: "Bác sĩ đang hoạt động", icon: UserRound, color: "text-secondary bg-secondary/10" },
    { key: "total_patients", label: "Tổng số bệnh nhân", icon: Users, color: "text-success bg-success/10" },
  ] as const;

  return (
    <div className="space-y-6">
      <div>
        <h1 className="font-display text-2xl font-medium text-gray-900">Tổng quan hệ thống</h1>
        <p className="text-sm text-gray-500">Vận hành hôm nay và các chỉ số quan trọng</p>
      </div>

      <div className="grid grid-cols-2 lg:grid-cols-5 gap-4">
        {cards.map(({ key, label, icon: Icon, color }) => (
          <div key={key} className="bg-white rounded-2xl border border-gray-100 p-5">
            <div className={`w-10 h-10 rounded-lg flex items-center justify-center mb-3 ${color}`}>
              <Icon className="w-5 h-5" />
            </div>
            {isLoading ? (
              <div className="skeleton h-7 w-14 mb-1" />
            ) : (
              <p className="text-2xl font-bold text-gray-900">{(data as any)?.[key] ?? 0}</p>
            )}
            <p className="text-sm text-gray-500">{label}</p>
          </div>
        ))}
      </div>

      <div ref={chartSectionRef} className="bg-white rounded-2xl border border-gray-100 p-5">
        <h2 className="font-semibold text-gray-900 mb-4">Lịch hẹn 14 ngày gần đây</h2>
        {shouldLoadChart ? (
          <Suspense fallback={<div className="skeleton h-64 w-full" role="status">Đang tải biểu đồ...</div>}>
            <AppointmentTrendChart data={data?.chart ?? []} />
          </Suspense>
        ) : (
          <div className="h-64" aria-hidden="true" />
        )}
      </div>

      <div className="bg-white rounded-2xl border border-gray-100">
        <div className="flex items-center justify-between p-5 pb-3">
          <h2 className="font-semibold text-gray-900">Lịch hẹn gần đây</h2>
          <a href="/admin/appointments" className="text-sm text-primary font-medium">Xem tất cả →</a>
        </div>
        <div className="divide-y divide-gray-100">
          {data?.recent_appointments.map((a) => {
            const status = STATUS_LABEL[a.status] ?? { label: a.status, cls: "bg-gray-100 text-gray-500" };
            return (
              <div key={a.id} className="flex items-center gap-3 px-5 py-3">
                <div className="w-9 h-9 rounded-full bg-blue-50 text-primary flex items-center justify-center text-xs font-semibold shrink-0">
                  {(a.patient as any)?.full_name?.charAt(0) ?? "?"}
                </div>
                <div className="flex-1 min-w-0">
                  <p className="text-sm font-medium text-gray-900 truncate">{(a.patient as any)?.full_name}</p>
                  <p className="text-xs text-gray-400">
                    {a.doctor?.doctor_profile?.display_name} · {format(parseISO(a.scheduled_at), "dd/MM/yyyy HH:mm")}
                  </p>
                </div>
                <span className={`text-[11px] font-medium px-2.5 py-1 rounded-full shrink-0 ${status.cls}`}>{status.label}</span>
              </div>
            );
          })}
          {(!data || data.recent_appointments.length === 0) && !isLoading && (
            <p className="text-center text-gray-400 text-sm py-8">Chưa có lịch hẹn nào.</p>
          )}
        </div>
      </div>
    </div>
  );
}