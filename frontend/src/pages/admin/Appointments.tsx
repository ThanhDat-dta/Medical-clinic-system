import { useState } from "react";
import { useQuery, useMutation, useQueryClient } from "@tanstack/react-query";
import { format, parseISO } from "date-fns";
import { Search } from "lucide-react";
import { api } from "../../services/api";
import { useAuth } from "../../hooks/authContext";
import type { Appointment, Doctor } from "../../types";
import DoctorTransferDialog from "../../components/DoctorTransferDialog";

const STATUS_TABS = [
  { key: "all", label: "Tất cả" },
  { key: "pending", label: "Chờ xác nhận" },
  { key: "confirmed", label: "Xác nhận" },
  { key: "completed", label: "Hoàn thành" },
  { key: "cancelled", label: "Đã hủy" },
] as const;

const STATUS_LABEL: Record<string, { label: string; cls: string }> = {
  pending: { label: "Chờ xác nhận", cls: "bg-amber-100 text-amber-700" },
  confirmed: { label: "Đã xác nhận", cls: "bg-blue-100 text-blue-700" },
  checked_in: { label: "Đã check-in", cls: "bg-blue-100 text-blue-700" },
  in_progress: { label: "Đang khám", cls: "bg-blue-100 text-blue-700" },
  late: { label: "Trễ hẹn", cls: "bg-orange-100 text-orange-700" },
  completed: { label: "Hoàn thành", cls: "bg-success/10 text-success" },
  cancelled: { label: "Đã hủy", cls: "bg-gray-100 text-gray-500" },
  no_show: { label: "Không đến", cls: "bg-gray-100 text-gray-500" },
};

function formatAppointmentDate(value: string | undefined, pattern: string): string {
  if (!value) return "—";
  const parsed = parseISO(value);
  return Number.isNaN(parsed.getTime()) ? "—" : format(parsed, pattern);
}

export default function AdminAppointments() {
  const queryClient = useQueryClient();
  const { user } = useAuth();
  const [status, setStatus] = useState<string>("all");
  const [date, setDate] = useState("");
  const [search, setSearch] = useState("");
  const [patientSearch, setPatientSearch] = useState("");
  const [patientId, setPatientId] = useState<number | null>(null);
  const [queueDoctorId, setQueueDoctorId] = useState("");
  const [transferAppointment, setTransferAppointment] = useState<Appointment | null>(null);
  const [walkInSuccess, setWalkInSuccess] = useState<string | null>(null);
  const today = format(new Date(), "yyyy-MM-dd");

  const { data: doctors } = useQuery({
    queryKey: ["doctors", "walk-in"],
    queryFn: async () => (await api.get<{ doctors: Doctor[] }>("/doctors")).data.doctors,
  });
  const { data: patientResults } = useQuery({
    queryKey: ["admin", "appointment-patients", patientSearch],
    queryFn: async () =>
      (await api.get<{ patients: { id: number; full_name: string; phone: string }[] }>("/admin/appointments/patients", {
        params: { search: patientSearch },
      })).data.patients,
    enabled: patientSearch.trim().length >= 2 && patientId === null,
  });
  const { data: queueData, isError: queueError } = useQuery({
    queryKey: ["admin", "appointment-queue", queueDoctorId, today],
    queryFn: async () =>
      (await api.get<{
        queue: {
          queue: { appointment: Appointment; patients_ahead_count: number; estimated_wait_minutes: number; estimated_call_time: string }[];
          late_appointments: Appointment[];
          average_exam_minutes: number;
        };
      }>("/admin/appointments/queue", { params: { doctor_id: queueDoctorId, date: today } })).data.queue,
    enabled: !!queueDoctorId,
    refetchInterval: 30000,
  });

  const { data, isLoading } = useQuery({
    queryKey: ["admin", "appointments", status, date, search],
    queryFn: async () =>
      (
        await api.get<{ appointments: Appointment[]; counts: Record<string, number> }>("/admin/appointments", {
          params: { status: status === "all" ? undefined : status, date: date || undefined, search: search || undefined },
        })
      ).data,
  });

  const approveMutation = useMutation({
    mutationFn: async (id: number) => api.patch(`/admin/appointments/${id}/approve`),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ["admin", "appointments"] }),
  });

  const cancelMutation = useMutation({
    mutationFn: async (id: number) => api.patch(`/admin/appointments/${id}/cancel`, { reason: "Admin hủy lịch" }),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ["admin", "appointments"] }),
  });

  const rejectCancellationMutation = useMutation({
    mutationFn: async (id: number) => api.patch(`/admin/appointments/${id}/reject-cancellation`),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ["admin", "appointments"] }),
  });

  const checkInMutation = useMutation({
    mutationFn: async (id: number) => api.patch(`/appointments/${id}/check-in`),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ["admin", "appointments"] });
      queryClient.invalidateQueries({ queryKey: ["admin", "appointment-queue", queueDoctorId] });
    },
  });

  const walkInMutation = useMutation({
    mutationFn: async () =>
      (await api.post<{ appointment: Appointment }>("/admin/appointments/walk-in", {
        patient_id: patientId,
        doctor_id: Number(queueDoctorId),
        appointment_type: "quick_followup",
      })).data.appointment,
    onSuccess: (appointment) => {
      queryClient.invalidateQueries({ queryKey: ["admin", "appointments"] });
      queryClient.invalidateQueries({ queryKey: ["admin", "appointment-queue", queueDoctorId] });
      setPatientId(null);
      setPatientSearch("");
      setWalkInSuccess(`Đã xếp lượt W-${String(appointment.queue_number ?? appointment.id).padStart(2, "0")} vào ${formatAppointmentDate(appointment.scheduled_at, "HH:mm")}.`);
    },
  });

  return (
    <div className="space-y-4">
      <section className="grid gap-4 xl:grid-cols-2">
        <div className="rounded-2xl border border-gray-100 bg-white p-5">
          <h2 className="font-semibold text-gray-900">Tiếp nhận bệnh nhân trực tiếp</h2>
          <p className="mt-1 text-sm text-gray-500">Hệ thống sẽ tìm khoảng trống 15 phút, không chồng lên lịch online hoặc lượt đang giữ.</p>
          <div className="mt-4 space-y-3">
            <label className="block text-sm font-medium text-gray-700">
              Bác sĩ
              <select
                value={queueDoctorId}
                onChange={(event) => setQueueDoctorId(event.target.value)}
                className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2 text-sm"
              >
                <option value="">Chọn bác sĩ</option>
                {doctors?.map((doctor) => (
                  <option key={doctor.id} value={doctor.id}>
                    {doctor.doctor_profile?.display_name ?? `Bác sĩ #${doctor.id}`}
                  </option>
                ))}
              </select>
            </label>
            <div className="relative">
              <label className="block text-sm font-medium text-gray-700">
                Bệnh nhân (tìm theo tên hoặc số điện thoại)
                <input
                  value={patientSearch}
                  onChange={(event) => {
                    setPatientSearch(event.target.value);
                    setPatientId(null);
                  }}
                  placeholder="Nhập ít nhất 2 ký tự"
                  className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2 text-sm"
                />
              </label>
              {patientId === null && patientResults && patientResults.length > 0 && (
                <div className="absolute z-10 mt-1 max-h-48 w-full overflow-y-auto rounded-lg border border-gray-200 bg-white shadow-lg">
                  {patientResults.map((patient) => (
                    <button
                      key={patient.id}
                      type="button"
                      onClick={() => {
                        setPatientId(patient.id);
                        setPatientSearch(`${patient.full_name} · ${patient.phone}`);
                      }}
                      className="block w-full px-3 py-2 text-left text-sm hover:bg-gray-50"
                    >
                      {patient.full_name} <span className="text-gray-400">{patient.phone}</span>
                    </button>
                  ))}
                </div>
              )}
            </div>
            {walkInMutation.isError && (
              <p role="alert" className="text-sm text-danger">
                {(walkInMutation.error as { response?: { data?: { error?: string } } }).response?.data?.error ?? "Không thể đăng ký lượt trực tiếp."}
              </p>
            )}
            {walkInSuccess && <p role="status" className="text-sm text-success">{walkInSuccess}</p>}
            <button
              type="button"
              disabled={!queueDoctorId || !patientId || walkInMutation.isPending}
              onClick={() => walkInMutation.mutate()}
              className="rounded-lg bg-primary px-4 py-2 text-sm font-medium text-white disabled:cursor-not-allowed disabled:opacity-50"
            >
              {walkInMutation.isPending ? "Đang xếp lượt..." : "Đăng ký khám nhanh 15 phút"}
            </button>
          </div>
        </div>

        <div className="rounded-2xl border border-gray-100 bg-white p-5">
          <div className="flex flex-wrap items-center justify-between gap-2">
            <div>
              <h2 className="font-semibold text-gray-900">Hàng đợi hôm nay</h2>
              <p className="mt-1 text-sm text-gray-500">EWT cập nhật theo 5 ca gần nhất · thời lượng đệm 2 phút</p>
            </div>
            {queueData && <span className="text-xs text-gray-500">TB khám {queueData.average_exam_minutes} phút</span>}
          </div>
          {!queueDoctorId && <p className="mt-4 text-sm text-gray-400">Chọn bác sĩ để xem hàng đợi hiện tại.</p>}
          {queueError && <p role="alert" className="mt-4 text-sm text-danger">Không thể tải hàng đợi.</p>}
          {queueDoctorId && queueData && (
            <div className="mt-4 space-y-2">
              {queueData.queue.map((entry) => (
                <div key={entry.appointment.id} className="flex items-center justify-between gap-3 rounded-lg bg-gray-50 px-3 py-2 text-sm">
                  <div>
                    <p className="font-medium text-gray-900">{entry.appointment.patient?.full_name ?? `Lịch #${entry.appointment.id}`}</p>
                    <p className="text-xs text-gray-500">{entry.appointment.booking_source === "walk_in" ? `Walk-in W-${String(entry.appointment.queue_number ?? entry.appointment.id).padStart(2, "0")}` : "Lịch online"}</p>
                  </div>
                  <p className="shrink-0 text-right text-xs text-gray-600">
                    Chờ ~{entry.estimated_wait_minutes} phút<br />Gọi lúc {entry.estimated_call_time}
                  </p>
                </div>
              ))}
              {queueData.queue.length === 0 && <p className="text-sm text-gray-400">Chưa có bệnh nhân check-in.</p>}
              {queueData.late_appointments.map((appointment) => (
                <p key={appointment.id} className="rounded-lg bg-orange-50 px-3 py-2 text-xs text-orange-800">
                  Trễ hẹn: {appointment.patient?.full_name ?? `Lịch #${appointment.id}`} · lịch {formatAppointmentDate(appointment.scheduled_at, "HH:mm")}
                </p>
              ))}
            </div>
          )}
        </div>
      </section>

      <div className="flex items-center justify-between flex-wrap gap-3">
        <div>
          <h1 className="font-display text-2xl font-medium text-gray-900">Danh sách lịch hẹn</h1>
          <p className="text-sm text-gray-500">{data?.counts.pending ?? 0} chờ xác nhận</p>
        </div>
        <div className="flex items-center gap-2">
          <input type="date" value={date} onChange={(e) => setDate(e.target.value)} className="rounded-lg border border-gray-200 px-3 py-2 text-sm" />
          <div className="relative">
            <Search className="w-4 h-4 text-gray-400 absolute left-3 top-1/2 -translate-y-1/2" />
            <input
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder="Tìm bệnh nhân..."
              className="rounded-lg border border-gray-200 pl-9 pr-3 py-2 text-sm"
            />
          </div>
        </div>
      </div>

      <div className="flex gap-2 flex-wrap">
        {STATUS_TABS.map((t) => (
          <button
            key={t.key}
            onClick={() => setStatus(t.key)}
            className={`text-sm font-medium px-3.5 py-2 rounded-lg ${
              status === t.key ? "bg-primary text-white" : "bg-white border border-gray-200 text-gray-600"
            }`}
          >
            {t.label} {data?.counts[t.key] !== undefined ? data.counts[t.key] : ""}
          </button>
        ))}
      </div>

      <div className="bg-white rounded-2xl border border-gray-100 overflow-x-auto">
        <table className="w-full text-sm min-w-[900px]">
          <thead>
            <tr className="border-b border-gray-100 text-left text-gray-400 text-xs uppercase">
              <th className="px-4 py-3 font-medium">Bệnh nhân</th>
              <th className="px-4 py-3 font-medium">Bác sĩ</th>
              <th className="px-4 py-3 font-medium">Ngày &amp; giờ</th>
              <th className="px-4 py-3 font-medium">Lý do</th>
              <th className="px-4 py-3 font-medium">Trạng thái</th>
              <th className="px-4 py-3 font-medium">Thao tác</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-gray-100">
            {data?.appointments.map((a) => {
              const s = STATUS_LABEL[a.status] ?? { label: a.status, cls: "bg-gray-100 text-gray-500" };
              return (
                <tr key={a.id}>
                  <td className="px-4 py-3">
                    <p className="font-medium text-gray-900">{a.patient?.full_name}</p>
                    <p className="text-xs text-gray-400">{a.patient?.user?.phone}</p>
                  </td>
                  <td className="px-4 py-3">
                    <p className="text-gray-700">{a.doctor?.doctor_profile?.display_name}</p>
                    <p className="text-xs text-gray-400">{a.doctor?.specialty?.name ?? a.specialty?.name}</p>
                  </td>
                  <td className="px-4 py-3 text-gray-700">
                    {formatAppointmentDate(a.scheduled_at, "dd/MM/yyyy")}
                    <br />
                    <span className="text-xs text-gray-400">
                      {formatAppointmentDate(a.scheduled_at, "HH:mm")}
                      {a.booking_source === "walk_in" && ` · W-${String(a.queue_number ?? a.id).padStart(2, "0")}`}
                    </span>
                  </td>
                  <td className="px-4 py-3 text-gray-500 max-w-[200px] truncate">
                    {a.cancellation_requested_at ? `Bác sĩ yêu cầu hủy: ${a.cancel_reason || "Không có lý do"}` : a.patient_note || "—"}
                  </td>
                  <td className="px-4 py-3">
                    <span className={`text-[11px] font-medium px-2.5 py-1 rounded-full ${s.cls}`}>{s.label}</span>
                  </td>
                  <td className="px-4 py-3">
                    {user?.role === "admin" && a.cancellation_requested_at && !["completed", "cancelled", "no_show"].includes(a.status) && (
                      <div className="flex gap-2">
                        <button onClick={() => approveMutation.mutate(a.id)} className="text-xs font-medium px-2.5 py-1.5 rounded-lg bg-danger/10 text-danger">
                          Duyệt hủy
                        </button>
                        <button onClick={() => rejectCancellationMutation.mutate(a.id)} className="text-xs font-medium px-2.5 py-1.5 rounded-lg bg-gray-100 text-gray-600">
                          Từ chối
                        </button>
                      </div>
                    )}
                    {user?.role === "admin" && !a.cancellation_requested_at && a.status === "pending" && (
                      <div className="flex gap-2">
                        <button onClick={() => approveMutation.mutate(a.id)} className="text-xs font-medium px-2.5 py-1.5 rounded-lg bg-success/10 text-success">
                          Duyệt
                        </button>
                        <button onClick={() => cancelMutation.mutate(a.id)} className="text-xs font-medium px-2.5 py-1.5 rounded-lg bg-danger/10 text-danger">
                          Hủy
                        </button>
                      </div>
                    )}
                    {["admin", "receptionist"].includes(user?.role ?? "")
                      && ["pending", "confirmed", "late"].includes(a.status)
                      && !a.cancellation_requested_at && (
                      <button
                        onClick={() => setTransferAppointment(a)}
                        className="mr-2 rounded-lg border border-primary/30 px-2.5 py-1.5 text-xs font-medium text-primary hover:bg-primary/5"
                      >
                        Chuyển bác sĩ
                      </button>
                    )}
                    {["admin", "receptionist"].includes(user?.role ?? "") && ["confirmed", "late"].includes(a.status) && (
                      <button
                        onClick={() => checkInMutation.mutate(a.id)}
                        disabled={checkInMutation.isPending}
                        className="mr-2 rounded-lg bg-success/10 px-2.5 py-1.5 text-xs font-medium text-success disabled:opacity-50"
                      >
                        Check-in
                      </button>
                    )}
                    {user?.role === "admin" && ["confirmed", "checked_in", "in_progress", "late"].includes(a.status) && (
                      <button onClick={() => cancelMutation.mutate(a.id)} className="text-xs font-medium px-2.5 py-1.5 rounded-lg bg-danger/10 text-danger">
                        Hủy
                      </button>
                    )}
                    {["completed", "cancelled", "no_show"].includes(a.status) && <span className="text-gray-300">—</span>}
                  </td>
                </tr>
              );
            })}
          </tbody>
        </table>
        {!isLoading && (!data || data.appointments.length === 0) && (
          <p className="text-center text-gray-400 text-sm py-10">Không có lịch hẹn nào phù hợp.</p>
        )}
      </div>

      {transferAppointment && (
        <DoctorTransferDialog
          appointment={transferAppointment}
          scope="admin"
          onClose={() => setTransferAppointment(null)}
          onSuccess={() => {
            queryClient.invalidateQueries({ queryKey: ["admin", "appointments"] });
            queryClient.invalidateQueries({ queryKey: ["admin", "appointment-queue"] });
          }}
        />
      )}
    </div>
  );
}