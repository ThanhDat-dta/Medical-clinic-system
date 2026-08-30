import { useQuery } from "@tanstack/react-query";
import { Users, CalendarCheck, CalendarClock, AlertTriangle, Stethoscope, UserRound } from "lucide-react";
import { api } from "../../services/api";

interface DashboardStats {
  today_appointments: number;
  pending_appointments: number;
  cancelled_today: number;
  no_show_this_month: number;
  total_doctors: number;
  total_patients: number;
}

const CARDS = [
  { key: "today_appointments", label: "Lịch khám hôm nay", icon: CalendarCheck, color: "text-primary bg-primary/10" },
  { key: "pending_appointments", label: "Chờ xác nhận", icon: CalendarClock, color: "text-warning bg-warning/10" },
  { key: "cancelled_today", label: "Đã hủy hôm nay", icon: AlertTriangle, color: "text-danger bg-danger/10" },
  { key: "no_show_this_month", label: "Không đến khám (tháng)", icon: AlertTriangle, color: "text-gray-500 bg-gray-100" },
  { key: "total_doctors", label: "Bác sĩ đang hoạt động", icon: Stethoscope, color: "text-secondary bg-secondary/10" },
  { key: "total_patients", label: "Tổng số bệnh nhân", icon: UserRound, color: "text-success bg-success/10" },
] as const;

export default function AdminDashboard() {
  const { data, isLoading } = useQuery({
    queryKey: ["admin-dashboard"],
    queryFn: async () => (await api.get<DashboardStats>("/admin/dashboard")).data,
  });

  return (
    <div className="max-w-5xl mx-auto space-y-6">
      <div>
        <h1 className="text-xl font-bold text-gray-900 dark:text-white">Tổng quan hệ thống</h1>
        <p className="text-sm text-gray-500 dark:text-gray-400">Vận hành hôm nay và các chỉ số quan trọng</p>
      </div>

      <div className="grid grid-cols-2 lg:grid-cols-3 gap-4">
        {CARDS.map(({ key, label, icon: Icon, color }) => (
          <div
            key={key}
            className="bg-white dark:bg-darksurface rounded-xl border border-gray-100 dark:border-gray-800 p-5"
          >
            <div className={`w-10 h-10 rounded-lg flex items-center justify-center mb-3 ${color}`}>
              <Icon className="w-5 h-5" />
            </div>
            {isLoading ? (
              <div className="skeleton h-7 w-16 mb-1" />
            ) : (
              <p className="text-2xl font-bold text-gray-900 dark:text-white">
                {data?.[key as keyof DashboardStats] ?? 0}
              </p>
            )}
            <p className="text-sm text-gray-500 dark:text-gray-400">{label}</p>
          </div>
        ))}
      </div>

      <div className="bg-white dark:bg-darksurface rounded-xl border border-gray-100 dark:border-gray-800 p-5">
        <h3 className="font-semibold text-gray-900 dark:text-white mb-2 flex items-center gap-2">
          <Users className="w-4 h-4" /> Lối tắt quản lý
        </h3>
        <div className="flex gap-3 flex-wrap">
          <a href="/admin/doctors" className="text-sm text-primary hover:underline">
            Quản lý bác sĩ →
          </a>
          <a href="/admin/medications" className="text-sm text-primary hover:underline">
            Danh mục thuốc →
          </a>
        </div>
      </div>
    </div>
  );
}
