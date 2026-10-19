import { useEffect, useMemo, useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { addDays, addWeeks, format, isSameDay, startOfWeek, subWeeks } from "date-fns";
import { vi } from "date-fns/locale";
import { ChevronDown, ChevronLeft, ChevronRight, ChevronUp, Clock3, Loader2, Plus, Trash2 } from "lucide-react";
import { api } from "../../services/api";
import type { Doctor, DoctorScheduleRule } from "../../types";

const DAYS = [
  { value: 1, label: "T2" }, { value: 2, label: "T3" }, { value: 3, label: "T4" },
  { value: 4, label: "T5" }, { value: 5, label: "T6" }, { value: 6, label: "T7" }, { value: 0, label: "CN" },
];
const SHIFTS = {
  morning: { label: "Ca sáng", start: "07:00", end: "12:00" },
  afternoon: { label: "Ca chiều", start: "13:00", end: "17:00" },
  evening: { label: "Ca tối", start: "18:00", end: "21:00" },
};

function toTimeParts(value: string) {
  const [hours, minutes] = value.split(":").map(Number);
  return {
    hour: hours.toString().padStart(2, "0"),
    minute: minutes.toString().padStart(2, "0"),
  };
}

function fromTimeParts(hour: string, minute: string) {
  return `${hour}:${minute}`;
}

function TimeField({
  value,
  min,
  max,
  onChange,
}: {
  value: string;
  min: string;
  max: string;
  onChange: (value: string) => void;
}) {
  const parts = toTimeParts(value);
  const hours = Array.from({ length: 24 }, (_, index) => index.toString().padStart(2, "0"));
  const minutes = ["00", "05", "10", "15", "20", "25", "30", "35", "40", "45", "50", "55"];
  const update = (hour: string, minute: string) => {
    const next = fromTimeParts(hour, minute);
    if (next >= min && next <= max) onChange(next);
  };

  return (
    <div className="flex items-center gap-1 rounded-lg border border-gray-200 px-2 py-1.5">
      <select value={parts.hour} onChange={(event) => update(event.target.value, parts.minute)} className="bg-transparent px-1 py-1 text-sm outline-none">
        {hours.map((hour) => <option key={hour} value={hour}>{hour}</option>)}
      </select>
      <span className="text-gray-400">:</span>
      <select value={parts.minute} onChange={(event) => update(parts.hour, event.target.value)} className="bg-transparent px-1 py-1 text-sm outline-none">
        {minutes.map((minute) => <option key={minute} value={minute}>{minute}</option>)}
      </select>
      <span className="text-xs font-medium text-gray-500">giờ</span>
      <span className="ml-auto text-gray-400">◷</span>
    </div>
  );
}

export default function AdminSchedules() {
  const queryClient = useQueryClient();
  const [formOpen, setFormOpen] = useState(false);
  const [expandedDoctorId, setExpandedDoctorId] = useState<number | null>(null);
  const [weekStart, setWeekStart] = useState(() => startOfWeek(new Date(), { weekStartsOn: 1 }));
  const [currentWeekStart, setCurrentWeekStart] = useState(() => startOfWeek(new Date(), { weekStartsOn: 1 }));
  const [form, setForm] = useState({
    doctor_id: "", days_of_week: [] as number[], shift: "morning",
    start_time: SHIFTS.morning.start, end_time: SHIFTS.morning.end, slot_duration_minutes: 20,
    max_capacity_percent: 90, room: "Phòng khám 1",
  });

  const { data: doctors = [] } = useQuery({
    queryKey: ["admin", "doctors"],
    queryFn: async () => (await api.get<{ doctors: Doctor[] }>("/admin/doctors")).data.doctors,
  });
  const { data: schedules = [], isLoading } = useQuery({
    queryKey: ["admin", "schedules"],
    queryFn: async () => (await api.get<{ schedules: DoctorScheduleRule[] }>("/admin/schedules")).data.schedules,
  });
  const saveMutation = useMutation({
    mutationFn: () => api.post("/admin/schedules", { ...form, doctor_id: Number(form.doctor_id) }),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ["admin", "schedules"] });
      setFormOpen(false);
      setForm((current) => ({ ...current, days_of_week: [] }));
    },
  });
  const deleteMutation = useMutation({
    mutationFn: (id: number) => api.delete(`/admin/schedules/${id}`),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ["admin", "schedules"] }),
  });
  const mutationError = saveMutation.error ?? deleteMutation.error;
  useEffect(() => {
    const timer = window.setInterval(() => {
      const nextCurrentWeek = startOfWeek(new Date(), { weekStartsOn: 1 });
      setCurrentWeekStart((previous) => {
        if (!isSameDay(previous, nextCurrentWeek)) {
          setWeekStart((selected) => (isSameDay(selected, previous) ? nextCurrentWeek : selected));
          return nextCurrentWeek;
        }
        return previous;
      });
    }, 60_000);
    return () => window.clearInterval(timer);
  }, []);
  const groupedSchedules = useMemo(() => {
    const groups = new Map<number, DoctorScheduleRule[]>();
    schedules.forEach((schedule) => {
      const doctorId = schedule.doctor_id ?? schedule.doctor?.id;
      if (!doctorId) return;
      groups.set(doctorId, [...(groups.get(doctorId) ?? []), schedule]);
    });
    return Array.from(groups.entries()).map(([doctorId, doctorSchedules]) => ({
      doctorId,
      schedules: doctorSchedules.sort((a, b) => a.day_of_week - b.day_of_week || a.start_time.localeCompare(b.start_time)),
      doctorName:
        doctorSchedules[0].doctor?.doctor_profile?.display_name ??
        doctors.find((doctor) => doctor.id === doctorId)?.doctor_profile?.display_name ??
        `Bác sĩ #${doctorId}`,
    }));
  }, [doctors, schedules]);

  function toggleDay(day: number) {
    setForm((current) => ({
      ...current,
      days_of_week: current.days_of_week.includes(day)
        ? current.days_of_week.filter((value) => value !== day)
        : [...current.days_of_week, day],
    }));
  }

  return (
    <div className="space-y-5">
      <div className="flex items-center justify-between gap-3 flex-wrap">
        <div>
          <h1 className="font-display text-2xl font-medium text-gray-900">Khung giờ bác sĩ</h1>
          <p className="text-sm text-gray-500 mt-1">Lịch cố định tự lặp theo tuần và tự chuyển sang tuần mới. Admin có thể điều chỉnh bất cứ lúc nào.</p>
        </div>
        <button onClick={() => setFormOpen((open) => !open)} className="flex items-center gap-2 bg-primary text-white rounded-lg px-4 py-2 text-sm font-medium">
          <Plus className="w-4 h-4" /> Thêm khung giờ
        </button>
      </div>

      {formOpen && (
        <div className="bg-white rounded-2xl border border-gray-100 p-5 space-y-4">
          {mutationError && (
            <p className="text-sm text-danger bg-danger/10 rounded-lg px-3 py-2">
              {(mutationError as { response?: { data?: { error?: string } } }).response?.data?.error ?? "Không thể lưu khung giờ."}
            </p>
          )}
          <div className="grid sm:grid-cols-2 lg:grid-cols-4 gap-3">
            <select value={form.doctor_id} onChange={(event) => setForm({ ...form, doctor_id: event.target.value })} className="rounded-lg border border-gray-200 px-3 py-2 text-sm">
              <option value="">Chọn bác sĩ</option>
              {doctors.map((doctor) => <option key={doctor.id} value={doctor.id}>{doctor.doctor_profile?.display_name}</option>)}
            </select>
            <select
              value={form.shift}
              onChange={(event) => {
                const shift = event.target.value as keyof typeof SHIFTS;
                setForm({ ...form, shift, start_time: SHIFTS[shift].start, end_time: SHIFTS[shift].end });
              }}
              className="rounded-lg border border-gray-200 px-3 py-2 text-sm"
            >
              {Object.entries(SHIFTS).map(([value, shift]) => <option key={value} value={value}>{shift.label}</option>)}
            </select>
            <label className="text-xs text-gray-500">
              Bắt đầu (24 giờ)
              <TimeField
                value={form.start_time}
                min={SHIFTS[form.shift as keyof typeof SHIFTS].start}
                max={SHIFTS[form.shift as keyof typeof SHIFTS].end}
                onChange={(start_time) => setForm({ ...form, start_time })}
              />
            </label>
            <label className="text-xs text-gray-500">
              Kết thúc (24 giờ)
              <TimeField
                value={form.end_time}
                min={SHIFTS[form.shift as keyof typeof SHIFTS].start}
                max={SHIFTS[form.shift as keyof typeof SHIFTS].end}
                onChange={(end_time) => setForm({ ...form, end_time })}
              />
            </label>
            <input type="number" min={5} max={240} value={form.slot_duration_minutes} onChange={(event) => setForm({ ...form, slot_duration_minutes: Number(event.target.value) })} placeholder="Phút/slot" className="rounded-lg border border-gray-200 px-3 py-2 text-sm" />
            <input type="number" min={1} max={100} value={form.max_capacity_percent} onChange={(event) => setForm({ ...form, max_capacity_percent: Number(event.target.value) })} placeholder="% công suất" className="rounded-lg border border-gray-200 px-3 py-2 text-sm" />
            <input value={form.room} onChange={(event) => setForm({ ...form, room: event.target.value })} placeholder="Phòng khám" className="rounded-lg border border-gray-200 px-3 py-2 text-sm" />
          </div>
          <div className="flex items-center gap-2 flex-wrap">
            <span className="text-sm text-gray-500">Áp dụng:</span>
            {DAYS.map((day) => <button key={day.value} onClick={() => toggleDay(day.value)} className={`px-3 py-1.5 rounded-lg border text-sm ${form.days_of_week.includes(day.value) ? "border-primary bg-primary/5 text-primary" : "border-gray-200 text-gray-500"}`}>{day.label}</button>)}
          </div>
          <button onClick={() => saveMutation.mutate()} disabled={saveMutation.isPending || !form.doctor_id || form.days_of_week.length === 0} className="flex items-center gap-2 bg-primary text-white rounded-lg px-4 py-2 text-sm font-medium disabled:opacity-50">
            {saveMutation.isPending && <Loader2 className="w-4 h-4 animate-spin" />} Lưu và tự tạo slot
          </button>
        </div>
      )}

      <div className="bg-white rounded-2xl border border-gray-100 px-4 py-3 flex items-center justify-between gap-3 flex-wrap">
        <div>
          <p className="text-xs font-medium text-gray-400 uppercase tracking-wide">Tuần đang xem</p>
          <p className="text-lg font-semibold text-gray-900">
            {format(weekStart, "dd/MM/yyyy", { locale: vi })} - {format(addDays(weekStart, 6), "dd/MM/yyyy", { locale: vi })}
          </p>
        </div>
        <div className="flex items-center gap-2">
          <button onClick={() => setWeekStart((week) => subWeeks(week, 1))} className="w-9 h-9 rounded-lg border border-gray-200 flex items-center justify-center text-gray-600 hover:bg-gray-50" aria-label="Tuần trước">
            <ChevronLeft className="w-4 h-4" />
          </button>
          <button onClick={() => setWeekStart(currentWeekStart)} className={`px-3 py-2 rounded-lg border text-sm font-medium ${isSameDay(weekStart, currentWeekStart) ? "border-primary bg-primary/5 text-primary" : "border-gray-200 text-gray-600 hover:bg-gray-50"}`}>
            Tuần này
          </button>
          <button onClick={() => setWeekStart((week) => addWeeks(week, 1))} className="w-9 h-9 rounded-lg border border-gray-200 flex items-center justify-center text-gray-600 hover:bg-gray-50" aria-label="Tuần sau">
            <ChevronRight className="w-4 h-4" />
          </button>
        </div>
      </div>

      <div className="bg-white rounded-2xl border border-gray-100 overflow-hidden">
        <div className="grid grid-cols-[minmax(220px,1.3fr)_140px_1fr_150px] gap-4 px-5 py-3 border-b border-gray-100 text-[11px] font-semibold uppercase tracking-wide text-gray-400">
          <span>Bác sĩ</span>
          <span>Số ngày</span>
          <span>Khung giờ đã cấu hình</span>
          <span className="text-right">Thao tác</span>
        </div>
        {groupedSchedules.map((group) => {
          const isExpanded = expandedDoctorId === group.doctorId;
          const workingDays = new Set(group.schedules.map((schedule) => schedule.day_of_week)).size;
          return (
            <div key={group.doctorId} className="border-b border-gray-100 last:border-b-0">
              <div className="grid grid-cols-[minmax(220px,1.3fr)_140px_1fr_150px] gap-4 items-center px-5 py-4">
                <div className="flex items-center gap-3 min-w-0">
                  <div className="w-9 h-9 rounded-full bg-primary/10 text-primary flex items-center justify-center shrink-0">
                    <Clock3 className="w-4 h-4" />
                  </div>
                  <div className="min-w-0">
                    <p className="font-semibold text-gray-900 truncate">{group.doctorName}</p>
                    <p className="text-xs text-gray-400">{group.schedules.length} ca làm việc</p>
                  </div>
                </div>
                <span className="text-sm text-gray-600">{workingDays} ngày/tuần</span>
                <div className="flex flex-wrap gap-1.5">
                  {Object.entries(SHIFTS).map(([shift, label]) => {
                    const count = group.schedules.filter((schedule) => schedule.shift === shift).length;
                    return count > 0 ? <span key={shift} className="text-xs rounded-full bg-gray-50 border border-gray-200 px-2 py-1 text-gray-600">{SHIFTS[shift as keyof typeof SHIFTS].label}: {count}</span> : null;
                  })}
                </div>
                <button
                  onClick={() => setExpandedDoctorId(isExpanded ? null : group.doctorId)}
                  className="justify-self-end inline-flex items-center gap-1.5 text-sm font-medium text-primary hover:text-primary/80"
                >
                  {isExpanded ? "Thu gọn" : "Xem chi tiết"}
                  {isExpanded ? <ChevronUp className="w-4 h-4" /> : <ChevronDown className="w-4 h-4" />}
                </button>
              </div>

              {isExpanded && (
                <div className="border-t border-gray-100 bg-gray-50/60 p-4 overflow-x-auto">
                  <div className="min-w-[900px]">
                    <div className="grid grid-cols-[112px_repeat(7,minmax(110px,1fr))] border border-gray-200 rounded-xl overflow-hidden bg-white">
                      <div className="bg-gray-50 border-b border-r border-gray-200 p-3 text-xs font-medium text-gray-400 flex items-end">Giờ làm việc</div>
                      {DAYS.map((day, dayIndex) => {
                        const date = addDays(weekStart, dayIndex);
                        const isToday = isSameDay(date, new Date());
                        return (
                        <div key={day.value} className={`bg-gray-50 border-b border-gray-200 p-3 text-center ${isToday ? "bg-primary/5" : ""}`}>
                          <p className={`text-sm font-semibold ${isToday ? "text-primary" : "text-gray-800"}`}>{day.label}</p>
                          <p className={`text-[11px] mt-0.5 ${isToday ? "text-primary" : "text-gray-400"}`}>{format(date, "dd/MM")}</p>
                        </div>
                        );
                      })}
                      {Object.entries(SHIFTS).map(([shift, shiftConfig]) => (
                        <div key={shift} className="contents">
                          <div className="border-r border-gray-200 p-3 text-xs font-medium text-gray-500 bg-gray-50/60">{shiftConfig.label}</div>
                          {DAYS.map((day) => {
                            const daySchedules = group.schedules.filter((schedule) => schedule.day_of_week === day.value && schedule.shift === shift);
                            return (
                              <div key={`${shift}-${day.value}`} className="min-h-[88px] border-r border-b border-gray-200 last:border-r-0 p-2 space-y-1.5">
                                {daySchedules.map((schedule) => (
                                  <div key={schedule.id} className="rounded-lg border border-primary/20 bg-primary/5 p-2">
                                    <p className="text-xs font-semibold text-primary">{schedule.start_time.slice(0, 5)} - {schedule.end_time.slice(0, 5)}</p>
                                    <p className="text-[10px] text-gray-500 mt-1">{schedule.slot_duration_minutes ?? 20} phút / {schedule.max_capacity_percent ?? 90}%</p>
                                    <button onClick={() => deleteMutation.mutate(schedule.id)} className="mt-1.5 inline-flex items-center gap-1 text-[10px] text-danger hover:underline">
                                      <Trash2 className="w-3 h-3" /> Xóa
                                    </button>
                                  </div>
                                ))}
                                {daySchedules.length === 0 && <span className="text-xs text-gray-300">—</span>}
                              </div>
                            );
                          })}
                        </div>
                      ))}
                    </div>
                  </div>
                </div>
              )}
            </div>
          );
        })}
        {!isLoading && groupedSchedules.length === 0 && <p className="text-center text-gray-400 py-10 text-sm">Chưa có khung giờ nào.</p>}
      </div>
    </div>
  );
}
