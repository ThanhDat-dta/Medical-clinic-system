import { useState, useMemo } from "react";
import { useQuery, useMutation, useQueryClient } from "@tanstack/react-query";
import { Plus, X, Loader2, Clock } from "lucide-react";
import { api } from "../../services/api";
import type { DoctorScheduleRule } from "../../types";

const WEEKDAYS = [
  { value: 1, label: "Thứ 2" },
  { value: 2, label: "Thứ 3" },
  { value: 3, label: "Thứ 4" },
  { value: 4, label: "Thứ 5" },
  { value: 5, label: "Thứ 6" },
  { value: 6, label: "Thứ 7" },
  { value: 0, label: "CN" },
];

const SHIFT_LABEL: Record<string, string> = { morning: "Ca sáng", afternoon: "Ca chiều", evening: "Ca tối" };
const SHIFT_COLOR: Record<string, string> = {
  morning: "bg-blue-50 border-blue-200 text-blue-700",
  afternoon: "bg-violet-50 border-violet-200 text-violet-700",
  evening: "bg-amber-50 border-amber-200 text-amber-700",
};
const STATUS_LABEL: Record<string, { label: string; cls: string }> = {
  pending: { label: "Chờ duyệt", cls: "bg-amber-100 text-amber-700" },
  approved: { label: "Đã duyệt", cls: "bg-success/10 text-success" },
  rejected: { label: "Bị từ chối", cls: "bg-danger/10 text-danger" },
};

export default function DoctorSchedule() {
  const queryClient = useQueryClient();
  const [formOpen, setFormOpen] = useState(false);
  const [form, setForm] = useState({
    days_of_week: [] as number[],
    shift: "morning",
    start_time: "08:00",
    end_time: "12:00",
    room: "Phòng khám 1",
    note: "",
  });

  const { data: schedules, isLoading } = useQuery({
    queryKey: ["doctor", "schedule"],
    queryFn: async () => (await api.get<{ schedules: DoctorScheduleRule[] }>("/doctor/schedule")).data.schedules,
  });

  const addMutation = useMutation({
    mutationFn: async () => api.post("/doctor/schedule", form),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ["doctor", "schedule"] });
      setFormOpen(false);
      setForm({ days_of_week: [], shift: "morning", start_time: "08:00", end_time: "12:00", room: "Phòng khám 1", note: "" });
    },
  });

  const deleteMutation = useMutation({
    mutationFn: async (id: number) => api.delete(`/doctor/schedule/${id}`),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ["doctor", "schedule"] }),
  });

  const approvedSchedules = (schedules ?? []).filter((s: any) => s.status !== "rejected");

  const stats = useMemo(() => {
    const approved = (schedules ?? []).filter((s: any) => s.status === "approved");
    const totalShifts = approved.length;
    const totalHours = approved.reduce((sum, s) => {
      const [sh, sm] = s.start_time.split(":").map(Number);
      const [eh, em] = s.end_time.split(":").map(Number);
      return sum + (eh * 60 + em - (sh * 60 + sm)) / 60;
    }, 0);
    const workingDays = new Set(approved.map((s) => s.day_of_week)).size;
    const rooms = new Set(approved.map((s) => s.room).filter(Boolean)).size;
    return { totalShifts, totalHours: Math.round(totalHours), restDays: 7 - workingDays, rooms };
  }, [schedules]);

  function toggleDay(day: number) {
    setForm((f) => ({
      ...f,
      days_of_week: f.days_of_week.includes(day) ? f.days_of_week.filter((d) => d !== day) : [...f.days_of_week, day],
    }));
  }

  return (
    <div className="space-y-6">
      <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
        <MiniStat label="Ca làm việc (đã duyệt)" value={stats.totalShifts} />
        <MiniStat label="Tổng giờ" value={`${stats.totalHours}h`} />
        <MiniStat label="Ngày nghỉ" value={stats.restDays} />
        <MiniStat label="Phòng khám" value={stats.rooms} />
      </div>

      <div className="bg-white rounded-2xl border border-gray-100 overflow-x-auto">
        <table className="w-full text-sm min-w-[700px]">
          <thead>
            <tr className="border-b border-gray-100">
              <th className="w-16" />
              {WEEKDAYS.map((d) => (
                <th key={d.value} className="text-center py-3 font-medium text-gray-600">
                  {d.label}
                </th>
              ))}
            </tr>
          </thead>
          <tbody>
            <tr>
              <td className="text-xs text-gray-400 text-center py-4">Ca làm việc</td>
              {WEEKDAYS.map((d) => {
                const dayRules = approvedSchedules.filter((s: any) => s.day_of_week === d.value);
                return (
                  <td key={d.value} className="p-2 align-top">
                    <div className="space-y-1.5">
                      {dayRules.map((s: any) => (
                        <div key={s.id} className={`rounded-lg border px-2 py-1.5 text-xs relative group ${SHIFT_COLOR[s.shift] ?? "bg-gray-50 border-gray-200"}`}>
                          <p className="font-medium">{SHIFT_LABEL[s.shift] ?? s.shift}</p>
                          <p>{s.start_time.slice(0, 5)}-{s.end_time.slice(0, 5)}</p>
                          {s.room && <p className="text-[10px] opacity-70">{s.room}</p>}
                          {s.status === "pending" && (
                            <span className="absolute -top-1.5 -right-1.5 text-[9px] font-medium px-1.5 py-0.5 rounded-full bg-amber-400 text-white">
                              Chờ duyệt
                            </span>
                          )}
                          <button
                            onClick={() => deleteMutation.mutate(s.id)}
                            className="absolute top-1 right-1 opacity-0 group-hover:opacity-100 text-gray-400 hover:text-danger"
                          >
                            <X className="w-3 h-3" />
                          </button>
                        </div>
                      ))}
                      {dayRules.length === 0 && <p className="text-center text-gray-300 text-xs py-4">—</p>}
                    </div>
                  </td>
                );
              })}
            </tr>
          </tbody>
        </table>
      </div>

      <div className="bg-white rounded-2xl border border-gray-100 p-5">
        <div className="flex items-center justify-between mb-3">
          <h2 className="font-semibold text-gray-900">Quy tắc ca làm việc định kỳ</h2>
        </div>

        <div className="space-y-2">
          {schedules?.map((s: any) => {
            const status = STATUS_LABEL[s.status] ?? STATUS_LABEL.approved;
            return (
              <div key={s.id} className="border border-gray-100 rounded-xl p-3">
                <div className="flex items-center justify-between gap-3 flex-wrap">
                  <div className="flex items-center gap-3 flex-wrap text-sm">
                    <span className={`text-xs font-medium px-2 py-1 rounded-full ${SHIFT_COLOR[s.shift] ?? "bg-gray-50"}`}>
                      {SHIFT_LABEL[s.shift] ?? s.shift}
                    </span>
                    <span className="text-gray-600">{WEEKDAYS.find((w) => w.value === s.day_of_week)?.label}</span>
                    <span className="text-gray-400">{s.start_time.slice(0, 5)} – {s.end_time.slice(0, 5)}</span>
                    {s.room && <span className="text-gray-400">{s.room}</span>}
                    <span className={`text-[11px] font-medium px-2 py-0.5 rounded-full ${status.cls}`}>{status.label}</span>
                  </div>
                  <button onClick={() => deleteMutation.mutate(s.id)} className="text-sm text-danger font-medium">
                    Xóa
                  </button>
                </div>
                {s.status === "pending" && s.doctor_note && (
                  <p className="text-xs text-amber-700 bg-amber-50 rounded-lg px-2.5 py-1.5 mt-2 flex items-start gap-1.5">
                    <Clock className="w-3 h-3 mt-0.5 shrink-0" /> {s.doctor_note}
                  </p>
                )}
              </div>
            );
          })}
          {!isLoading && (!schedules || schedules.length === 0) && (
            <p className="text-center text-gray-400 text-sm py-6">Chưa có quy tắc ca làm việc nào.</p>
          )}
        </div>

        {!formOpen ? (
          <button onClick={() => setFormOpen(true)} className="flex items-center gap-1.5 text-sm font-medium text-primary mt-3">
            <Plus className="w-4 h-4" /> Thêm quy tắc mới
          </button>
        ) : (
          <div className="mt-4 border border-gray-100 rounded-xl p-4 space-y-3">
            <p className="text-xs text-gray-400 bg-gray-50 rounded-lg px-2.5 py-1.5">
              Ca làm việc mới sẽ ở trạng thái "Chờ duyệt" cho tới khi admin xác nhận.
            </p>
            <div>
              <p className="text-xs font-medium text-gray-500 mb-1.5">Áp dụng cho các ngày</p>
              <div className="flex gap-1.5 flex-wrap">
                {WEEKDAYS.map((d) => (
                  <button
                    key={d.value}
                    onClick={() => toggleDay(d.value)}
                    className={`text-xs font-medium px-2.5 py-1.5 rounded-lg border ${
                      form.days_of_week.includes(d.value) ? "border-primary bg-primary/5 text-primary" : "border-gray-200 text-gray-500"
                    }`}
                  >
                    {d.label}
                  </button>
                ))}
              </div>
            </div>
            <div className="grid sm:grid-cols-4 gap-3">
              <select value={form.shift} onChange={(e) => setForm((f) => ({ ...f, shift: e.target.value }))} className="rounded-lg border border-gray-200 px-2.5 py-2 text-sm">
                <option value="morning">Ca sáng</option>
                <option value="afternoon">Ca chiều</option>
                <option value="evening">Ca tối</option>
              </select>
              <input type="time" value={form.start_time} onChange={(e) => setForm((f) => ({ ...f, start_time: e.target.value }))} className="rounded-lg border border-gray-200 px-2.5 py-2 text-sm" />
              <input type="time" value={form.end_time} onChange={(e) => setForm((f) => ({ ...f, end_time: e.target.value }))} className="rounded-lg border border-gray-200 px-2.5 py-2 text-sm" />
              <input value={form.room} onChange={(e) => setForm((f) => ({ ...f, room: e.target.value }))} placeholder="Phòng khám" className="rounded-lg border border-gray-200 px-2.5 py-2 text-sm" />
            </div>
            <textarea
              value={form.note}
              onChange={(e) => setForm((f) => ({ ...f, note: e.target.value }))}
              placeholder="Ghi chú cho admin (không bắt buộc)..."
              rows={2}
              className="w-full rounded-lg border border-gray-200 px-2.5 py-2 text-sm"
            />
            <div className="flex items-center gap-2">
              <button
                onClick={() => addMutation.mutate()}
                disabled={addMutation.isPending || form.days_of_week.length === 0}
                className="bg-primary text-white text-sm font-medium px-4 py-2 rounded-lg disabled:opacity-50 flex items-center gap-2"
              >
                {addMutation.isPending && <Loader2 className="w-3.5 h-3.5 animate-spin" />}
                Gửi yêu cầu duyệt
              </button>
              <button onClick={() => setFormOpen(false)} className="text-sm font-medium text-gray-500 px-4 py-2">
                Hủy
              </button>
            </div>
          </div>
        )}
      </div>
    </div>
  );
}

function MiniStat({ label, value }: { label: string; value: any }) {
  return (
    <div className="bg-white rounded-2xl border border-gray-100 p-5 text-center">
      <p className="text-2xl font-semibold text-gray-900">{value}</p>
      <p className="text-xs text-gray-400 mt-1">{label}</p>
    </div>
  );
}