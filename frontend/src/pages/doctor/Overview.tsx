import { useQuery } from "@tanstack/react-query";
import { useNavigate } from "react-router-dom";
import { format, parseISO } from "date-fns";
import { CalendarDays } from "lucide-react";
import { api } from "../../services/api";
import type { Appointment, Doctor, DoctorOverviewStats } from "../../types";

const STATUS_LABEL: Record<string, { label: string; cls: string }> = {
  pending: { label: "Chờ khám", cls: "bg-amber-100 text-amber-700" },
  confirmed: { label: "Chờ khám", cls: "bg-amber-100 text-amber-700" },
  checked_in: { label: "Đang khám", cls: "bg-blue-100 text-blue-700" },
  late: { label: "Trễ hẹn", cls: "bg-orange-100 text-orange-700" },
  in_progress: { label: "Đang khám", cls: "bg-blue-100 text-blue-700" },
  completed: { label: "Đã khám", cls: "bg-success/10 text-success" },
  cancelled: { label: "Đã hủy", cls: "bg-gray-100 text-gray-500" },
  no_show: { label: "Không đến", cls: "bg-gray-100 text-gray-500" },
};

export default function DoctorOverview() {
  const navigate = useNavigate();

  const { data, isLoading } = useQuery({
    queryKey: ["doctor", "overview"],
    queryFn: async () =>
      (
        await api.get<{
          doctor: Doctor;
          stats: DoctorOverviewStats;
          today_appointments: Appointment[];
          recent_patients: Appointment[];
        }>("/doctor/overview")
      ).data,
  });

  const displayName = data?.doctor?.doctor_profile?.display_name ?? "";

  return (
    <div className="space-y-6">
      <div className="flex items-center justify-between flex-wrap gap-3">
        <div>
          <h1 className="font-display text-2xl font-medium text-gray-900">
            Xin chào, {displayName} 👋
          </h1>
          <p className="text-sm text-gray-500">
            Hôm nay bạn có {data?.stats.today_count ?? 0} lịch hẹn. Chúc buổi làm việc hiệu quả!
          </p>
        </div>
        <button
          onClick={() => navigate("/doctor/schedule")}
          className="flex items-center gap-2 bg-primary text-white text-sm font-medium px-4 py-2.5 rounded-lg"
        >
          <CalendarDays className="w-4 h-4" /> Quản lý lịch
        </button>
      </div>

      <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
        <StatCard dotColor="bg-blue-500" label="Lịch hẹn hôm nay" value={data?.stats.today_count} sub={`${data?.stats.waiting_count ?? 0} chờ khám`} subCls="bg-blue-50 text-blue-600" />
        <StatCard dotColor="bg-success" label="Bệnh nhân đã khám" value={data?.stats.patients_total} sub={`Tháng này: ${data?.stats.patients_this_month ?? 0}`} subCls="bg-success/10 text-success" />
        <StatCard dotColor="bg-amber-500" label="Đang chờ" value={data?.stats.waiting_count} sub="" subCls="" />
        <StatCard
          dotColor="bg-violet-500"
          label="Đánh giá TB"
          value={data?.stats.rating_average ?? "—"}
          sub={`★ ${data?.stats.review_count ?? 0} lượt đánh giá`}
          subCls="bg-violet-50 text-violet-600"
        />
      </div>

      <div className="grid lg:grid-cols-2 gap-6">
        <div className="bg-white rounded-2xl border border-gray-100">
          <div className="flex items-center justify-between p-5 pb-3">
            <h2 className="font-semibold text-gray-900">Lịch hẹn hôm nay</h2>
            <button onClick={() => navigate("/doctor/today")} className="text-sm text-primary font-medium">
              Xem tất cả →
            </button>
          </div>
          <div className="divide-y divide-gray-100">
            {data?.today_appointments.slice(0, 6).map((a) => {
              const status = STATUS_LABEL[a.status] ?? { label: a.status, cls: "bg-gray-100 text-gray-500" };
              return (
                <div key={a.id} className="flex items-center gap-3 px-5 py-3">
                  <span className="text-sm font-medium text-gray-500 w-12 shrink-0">
                    {format(parseISO(a.scheduled_at), "HH:mm")}
                  </span>
                  <div className="w-8 h-8 rounded-full bg-gray-100 flex items-center justify-center text-xs font-semibold text-gray-500 shrink-0">
                    {a.patient?.full_name?.charAt(0) ?? "?"}
                  </div>
                  <div className="flex-1 min-w-0">
                    <p className="text-sm font-medium text-gray-900 truncate">{a.patient?.full_name}</p>
                    <p className="text-xs text-gray-400">{a.patient_note || a.specialty?.name}</p>
                  </div>
                  <span className={`text-[11px] font-medium px-2.5 py-1 rounded-full shrink-0 ${status.cls}`}>
                    {status.label}
                  </span>
                </div>
              );
            })}
            {(!data || data.today_appointments.length === 0) && !isLoading && (
              <p className="text-center text-gray-400 text-sm py-8">Không có lịch hẹn nào hôm nay.</p>
            )}
          </div>
        </div>

        <div className="bg-white rounded-2xl border border-gray-100">
          <div className="flex items-center justify-between p-5 pb-3">
            <h2 className="font-semibold text-gray-900">Bệnh nhân gần đây</h2>
            <button onClick={() => navigate("/doctor/patients")} className="text-sm text-primary font-medium">
              Xem tất cả →
            </button>
          </div>
          <div className="divide-y divide-gray-100">
            {data?.recent_patients.map((a) => (
              <div key={a.id} className="flex items-center gap-3 px-5 py-3">
                <div className="w-8 h-8 rounded-full bg-blue-50 text-primary flex items-center justify-center text-xs font-semibold shrink-0">
                  {a.patient?.full_name?.charAt(0) ?? "?"}
                </div>
                <div className="flex-1 min-w-0">
                  <p className="text-sm font-medium text-gray-900 truncate">{a.patient?.full_name}</p>
                  <p className="text-xs text-gray-400 truncate">{a.medical_record?.diagnosis || a.specialty?.name}</p>
                </div>
                <span className="text-xs text-gray-400 shrink-0">{format(parseISO(a.scheduled_at), "dd/MM/yyyy")}</span>
              </div>
            ))}
            {(!data || data.recent_patients.length === 0) && !isLoading && (
              <p className="text-center text-gray-400 text-sm py-8">Chưa có bệnh nhân nào.</p>
            )}
          </div>
        </div>
      </div>
    </div>
  );
}

function StatCard({ dotColor, label, value, sub, subCls }: { dotColor: string; label: string; value: string | number | null | undefined; sub: string; subCls: string }) {
  return (
    <div className="bg-white rounded-2xl border border-gray-100 p-5">
      <p className="flex items-center gap-1.5 text-xs text-gray-500 mb-2">
        <span className={`w-1.5 h-1.5 rounded-full ${dotColor}`} /> {label}
      </p>
      <p className="text-3xl font-semibold text-gray-900">{value ?? "—"}</p>
      {sub && <span className={`inline-block text-[11px] font-medium px-2 py-0.5 rounded-full mt-2 ${subCls}`}>{sub}</span>}
    </div>
  );
}