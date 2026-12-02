import { useMemo, useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { differenceInYears, format, isToday, parseISO } from "date-fns";
import { vi } from "date-fns/locale";
import { CalendarDays, Clock3, Phone, Search, Users } from "lucide-react";
import { api } from "../../services/api";
import type { Appointment } from "../../types";

const STATUS_LABEL: Record<string, { label: string; cls: string }> = {
  pending: { label: "Chờ xác nhận", cls: "border-amber-200 bg-amber-50 text-amber-700" },
  confirmed: { label: "Đã xác nhận", cls: "border-emerald-200 bg-emerald-50 text-emerald-700" },
  checked_in: { label: "Đã đến", cls: "border-blue-200 bg-blue-50 text-blue-700" },
  late: { label: "Trễ hẹn", cls: "border-orange-200 bg-orange-50 text-orange-700" },
  in_progress: { label: "Đang khám", cls: "border-violet-200 bg-violet-50 text-violet-700" },
};

const TYPE_LABEL: Record<string, string> = {
  quick_followup: "Tái khám nhanh",
  regular: "Khám thường",
  first_visit: "Khám mới",
  deep_consultation: "Khám chuyên sâu",
  emergency: "Cấp cứu",
  internal: "Khám nội bộ",
};

type StatusFilter = "all" | "pending" | "confirmed" | "late";
const EMPTY_APPOINTMENTS: Appointment[] = [];

export default function DoctorUpcomingAppointments() {
  const [search, setSearch] = useState("");
  const [filter, setFilter] = useState<StatusFilter>("all");
  const [expandedId, setExpandedId] = useState<number | null>(null);
  const { data: appointments, isLoading, isError } = useQuery({
    queryKey: ["doctor", "appointments", "upcoming"],
    queryFn: async () =>
      (await api.get<{ appointments: Appointment[] }>("/doctor/appointments", { params: { upcoming: 1 } })).data.appointments,
  });

  const allAppointments = appointments ?? EMPTY_APPOINTMENTS;
  const waitingCount = allAppointments.filter((appointment) => appointment.status === "pending").length;
  const confirmedCount = allAppointments.filter((appointment) => appointment.status === "confirmed").length;
  const lateCount = allAppointments.filter((appointment) => appointment.status === "late").length;
  const appointmentDays = new Set(allAppointments.map((appointment) => format(parseISO(appointment.scheduled_at), "yyyy-MM-dd"))).size;

  const filteredAppointments = useMemo(() => {
    const query = search.trim().toLocaleLowerCase("vi");
    return allAppointments.filter((appointment) => {
      if (filter !== "all" && appointment.status !== filter) return false;
      if (!query) return true;
      return [
        appointment.patient?.full_name,
        appointment.patient?.user?.phone,
        appointment.patient_note,
        appointment.specialty?.name,
      ].some((value) => value?.toLocaleLowerCase("vi").includes(query));
    });
  }, [allAppointments, filter, search]);

  const groupedAppointments = useMemo(() => {
    const groups = new Map<string, Appointment[]>();
    for (const appointment of filteredAppointments) {
      const key = format(parseISO(appointment.scheduled_at), "yyyy-MM-dd");
      groups.set(key, [...(groups.get(key) ?? []), appointment]);
    }
    return Array.from(groups.entries());
  }, [filteredAppointments]);

  const filters: { key: StatusFilter; label: string; count: number }[] = [
    { key: "all", label: "Tất cả", count: allAppointments.length },
    { key: "confirmed", label: "Đã xác nhận", count: confirmedCount },
    { key: "pending", label: "Chờ xác nhận", count: waitingCount },
    { key: "late", label: "Trễ hẹn", count: lateCount },
  ];

  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-end justify-between gap-4">
        <div>
          <p className="text-xs font-semibold uppercase tracking-[0.2em] text-primary">Trung tâm điều phối</p>
          <h1 className="mt-2 font-display text-3xl font-medium text-gray-900">Lịch hẹn sắp tới</h1>
          <p className="mt-1 text-sm text-gray-500">Chủ động xem trước hồ sơ và xác nhận kế hoạch khám.</p>
        </div>
        <p className="flex items-center gap-2 rounded-xl bg-white px-4 py-2.5 text-sm text-gray-600 shadow-sm">
          <CalendarDays className="h-4 w-4 text-primary" />
          {format(new Date(), "EEEE, dd MMMM yyyy", { locale: vi })}
        </p>
      </div>

      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <SummaryCard icon={CalendarDays} label="Lịch sắp tới" value={isLoading ? "…" : allAppointments.length} tone="blue" />
        <SummaryCard icon={Clock3} label="Chờ xác nhận" value={isLoading ? "…" : waitingCount} tone="amber" />
        <SummaryCard icon={Users} label="Đã xác nhận" value={isLoading ? "…" : confirmedCount} tone="green" />
        <SummaryCard icon={CalendarDays} label="Ngày có lịch" value={isLoading ? "…" : appointmentDays} tone="violet" />
      </div>

      <section className="rounded-2xl border border-gray-100 bg-white p-4 shadow-sm">
        <label className="relative block">
          <Search className="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-gray-400" />
          <input
            value={search}
            onChange={(event) => setSearch(event.target.value)}
            placeholder="Tìm bệnh nhân, triệu chứng, số điện thoại..."
            className="w-full rounded-xl border border-gray-200 bg-gray-50 py-3 pl-10 pr-3 text-sm outline-none focus:border-primary focus:bg-white"
          />
        </label>
        <div className="mt-3 flex flex-wrap gap-2">
          {filters.map((item) => (
            <button
              key={item.key}
              onClick={() => setFilter(item.key)}
              className={`rounded-lg px-3.5 py-2 text-xs font-medium transition-colors ${
                filter === item.key ? "bg-darkbg text-white" : "bg-gray-100 text-gray-600 hover:bg-gray-200"
              }`}
            >
              {item.label} <span className="ml-1 opacity-70">{item.count}</span>
            </button>
          ))}
        </div>
      </section>

      {isLoading && <p className="rounded-2xl bg-white p-8 text-center text-sm text-gray-400">Đang tải lịch hẹn...</p>}
      {isError && <p role="alert" className="rounded-xl bg-danger/10 p-4 text-sm text-danger">Không thể tải lịch hẹn sắp tới. Vui lòng tải lại trang.</p>}

      {!isLoading && !isError && groupedAppointments.length === 0 && (
        <div className="rounded-2xl border border-gray-100 bg-white px-6 py-14 text-center">
          <CalendarDays className="mx-auto h-10 w-10 text-gray-300" />
          <p className="mt-3 font-medium text-gray-700">Không tìm thấy lịch hẹn phù hợp</p>
          <p className="mt-1 text-sm text-gray-400">Các lịch sắp diễn ra sẽ được hiển thị tại đây.</p>
        </div>
      )}

      <div className="space-y-6">
        {groupedAppointments.map(([dateKey, dayAppointments]) => {
          const date = parseISO(`${dateKey}T00:00:00`);
          return (
            <section key={dateKey} className="space-y-3">
              <div className="flex items-center gap-3">
                <span className="h-px flex-1 bg-gray-200" />
                <h2 className="shrink-0 text-xs font-semibold uppercase tracking-wide text-gray-400">
                  {isToday(date) ? "Hôm nay" : format(date, "EEEE, dd/MM/yyyy", { locale: vi })}
                </h2>
                <span className="h-px flex-1 bg-gray-200" />
              </div>

              {dayAppointments.map((appointment) => {
                const scheduledAt = parseISO(appointment.scheduled_at);
                const status = STATUS_LABEL[appointment.status] ?? { label: appointment.status, cls: "border-gray-200 bg-gray-50 text-gray-600" };
                const age = appointment.patient?.date_of_birth ? differenceInYears(new Date(), parseISO(appointment.patient.date_of_birth)) : null;
                const isExpanded = expandedId === appointment.id;
                return (
                  <article key={appointment.id} className={`overflow-hidden rounded-2xl border bg-white shadow-sm transition ${isExpanded ? "border-sky-200" : "border-gray-100"}`}>
                    <button
                      type="button"
                      onClick={() => setExpandedId(isExpanded ? null : appointment.id)}
                      aria-expanded={isExpanded}
                      className="w-full p-4 text-left sm:p-5"
                    >
                      <div className="flex flex-wrap items-center gap-4">
                        <div className="min-w-16 rounded-xl bg-sky-500 px-2.5 py-2 text-center text-white">
                          <p className="font-mono text-base font-bold">{format(scheduledAt, "HH:mm")}</p>
                          <p className="mt-0.5 text-[11px]">{appointment.duration_minutes} phút</p>
                        </div>
                        <div className="min-w-0 flex-1">
                          <p className="font-semibold text-gray-900">{appointment.patient?.full_name ?? "Bệnh nhân"}</p>
                          <p className="mt-1 text-sm text-gray-600">{appointment.patient_note || appointment.specialty?.name || "Không có triệu chứng được ghi"}</p>
                          <p className="mt-1.5 text-xs text-gray-400">
                            {appointment.patient?.gender === "male" ? "Nam" : appointment.patient?.gender === "female" ? "Nữ" : appointment.patient?.gender === "other" ? "Khác" : "Chưa cập nhật"}
                            {age !== null && `, ${age} tuổi`}
                            {` · ${TYPE_LABEL[appointment.appointment_type ?? "regular"] ?? "Khám thường"}`}
                            {appointment.patient?.user?.phone && ` · ${appointment.patient.user.phone}`}
                          </p>
                        </div>
                        <span className={`rounded-full border px-3 py-1.5 text-xs font-medium ${status.cls}`}>{status.label}</span>
                      </div>
                    </button>

                    {isExpanded && (
                      <div className="border-t border-gray-100">
                        <div className="bg-gradient-to-r from-slate-900 to-blue-950 p-5 text-white">
                          <div className="flex flex-wrap items-center gap-3">
                            <div className="flex h-12 w-12 items-center justify-center rounded-xl bg-sky-500/20 text-lg font-semibold text-sky-200">
                              {appointment.patient?.full_name?.split(/\s+/).slice(-2).map((part) => part[0]).join("").toUpperCase() || "BN"}
                            </div>
                            <div className="min-w-0 flex-1">
                              <p className="font-semibold">{appointment.patient?.full_name ?? "Bệnh nhân"}</p>
                              <p className="mt-0.5 text-sm text-blue-100">
                                {appointment.patient?.gender === "male" ? "Nam" : appointment.patient?.gender === "female" ? "Nữ" : "Chưa cập nhật"}
                                {age !== null && ` · ${age} tuổi`}
                                {appointment.patient?.user?.phone && ` · ${appointment.patient.user.phone}`}
                              </p>
                            </div>
                            {appointment.patient?.user?.phone && (
                              <a href={`tel:${appointment.patient.user.phone}`} onClick={(event) => event.stopPropagation()} className="rounded-lg bg-white/10 px-3 py-2 text-sm hover:bg-white/20">
                                <Phone className="mr-1.5 inline h-4 w-4" /> Gọi bệnh nhân
                              </a>
                            )}
                          </div>
                          <div className="mt-4 grid gap-4 border-t border-white/10 pt-4 sm:grid-cols-3">
                            <Detail label="Loại khám" value={TYPE_LABEL[appointment.appointment_type ?? "regular"] ?? "Khám thường"} />
                            <Detail label="Chuyên khoa" value={appointment.specialty?.name ?? "—"} />
                            <Detail label="Thời gian" value={`${format(scheduledAt, "dd/MM/yyyy")} · ${format(scheduledAt, "HH:mm")}`} />
                          </div>
                        </div>

                        <div className="grid gap-5 p-5 sm:grid-cols-2">
                          <DetailList
                            label="Dị ứng"
                            items={appointment.patient?.patient_allergies?.map((allergy) => allergy.allergen) ?? []}
                            empty="Chưa ghi nhận dị ứng"
                          />
                          <DetailList
                            label="Bệnh nền"
                            items={appointment.patient?.patient_medical_history?.map((history) => history.condition_name) ?? []}
                            empty="Chưa ghi nhận bệnh nền"
                          />
                          <DetailList
                            label="Thuốc đang dùng"
                            items={appointment.patient?.patient_medications?.map((medication) => medication.medication_name) ?? []}
                            empty="Chưa có thuốc đang dùng"
                          />
                          <div>
                            <p className="text-xs font-semibold uppercase tracking-wide text-gray-400">Ghi chú tiếp nhận</p>
                            <p className="mt-2 rounded-xl bg-sky-50 p-3 text-sm text-sky-900">{appointment.patient_note || "Bệnh nhân chưa để lại ghi chú."}</p>
                          </div>
                        </div>
                      </div>
                    )}
                  </article>
                );
              })}
            </section>
          );
        })}
      </div>
    </div>
  );
}

function SummaryCard({
  icon: Icon,
  label,
  value,
  tone,
}: {
  icon: typeof CalendarDays;
  label: string;
  value: number | string;
  tone: "blue" | "amber" | "green" | "violet";
}) {
  const tones = {
    blue: "bg-sky-50 text-sky-700",
    amber: "bg-amber-50 text-amber-700",
    green: "bg-emerald-50 text-emerald-700",
    violet: "bg-violet-50 text-violet-700",
  };
  return (
    <div className="flex items-center gap-4 rounded-2xl border border-gray-100 bg-white p-5 shadow-sm">
      <div className={`flex h-12 w-12 shrink-0 items-center justify-center rounded-xl ${tones[tone]}`}><Icon className="h-5 w-5" /></div>
      <div><p className="text-2xl font-semibold text-gray-900">{value}</p><p className="mt-0.5 text-sm text-gray-500">{label}</p></div>
    </div>
  );
}

function Detail({ label, value }: { label: string; value: string }) {
  return <div><p className="text-xs text-blue-200">{label}</p><p className="mt-1 text-sm font-semibold text-white">{value}</p></div>;
}

function DetailList({ label, items, empty }: { label: string; items: string[]; empty: string }) {
  return (
    <div>
      <p className="text-xs font-semibold uppercase tracking-wide text-gray-400">{label}</p>
      {items.length ? (
        <div className="mt-2 flex flex-wrap gap-2">{items.map((item, index) => <span key={`${item}-${index}`} className="rounded-lg bg-violet-50 px-2.5 py-1.5 text-xs font-medium text-violet-700">{item}</span>)}</div>
      ) : <p className="mt-2 text-sm text-gray-500">{empty}</p>}
    </div>
  );
}
