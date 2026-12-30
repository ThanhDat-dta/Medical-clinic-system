import { useEffect, useMemo, useRef, useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { addDays, addWeeks, format, isSameDay, parseISO, startOfWeek, subWeeks } from "date-fns";
import { vi } from "date-fns/locale";
import { ChevronDown, ChevronLeft, ChevronRight, ChevronUp, Clock3, Loader2, Plus, Trash2, Pencil, X } from "lucide-react";
import { api } from "../../services/api";
import type { Doctor, DoctorScheduleException, DoctorScheduleRule } from "../../types";
import { getApiErrorMessage } from "../../utils/apiError";
import { useAuth } from "../../hooks/authContext";

const DAYS = [
  { value: 1, label: "T2" }, { value: 2, label: "T3" }, { value: 3, label: "T4" },
  { value: 4, label: "T5" }, { value: 5, label: "T6" }, { value: 6, label: "T7" }, { value: 0, label: "CN" },
];
const SHIFTS = {
  morning: { label: "Ca sáng", start: "07:00", end: "12:00" },
  afternoon: { label: "Ca chiều", start: "13:00", end: "17:30" },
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
  const { user } = useAuth();
  const isAdmin = user?.role === "admin";
  const queryClient = useQueryClient();
  const [formOpen, setFormOpen] = useState(false);
  const [editingScheduleId, setEditingScheduleId] = useState<number | null>(null);
  const [expandedDoctorId, setExpandedDoctorId] = useState<number | null>(null);
  const [doctorFilter, setDoctorFilter] = useState("");
  const [specialtyFilter, setSpecialtyFilter] = useState("");
  const [dayFilter, setDayFilter] = useState("");
  const [scheduleDateFilter, setScheduleDateFilter] = useState("");
  const [roomFilter, setRoomFilter] = useState("");
  const [exceptionDateFilter, setExceptionDateFilter] = useState("");
  const [weekStart, setWeekStart] = useState(() => startOfWeek(new Date(), { weekStartsOn: 1 }));
  const [currentWeekStart, setCurrentWeekStart] = useState(() => startOfWeek(new Date(), { weekStartsOn: 1 }));
  const [exceptionFormOpen, setExceptionFormOpen] = useState(false);
  const [exceptionForm, setExceptionForm] = useState({
    doctor_id: "",
    starts_at: "",
    ends_at: "",
    exception_type: "blocked" as DoctorScheduleException["exception_type"],
    reason: "",
  });
  const [form, setForm] = useState({
    doctor_id: "", days_of_week: [] as number[], shift: "morning",
    start_time: SHIFTS.morning.start, end_time: SHIFTS.morning.end, slot_duration_minutes: 20,
    max_capacity_percent: 90, room: "Phòng khám 1",
  });

  const { data: doctors = [], isError: doctorsError, error: doctorsLoadError, refetch: refetchDoctors } = useQuery({
    queryKey: ["admin", "schedule-doctors", user?.role],
    queryFn: async () => (await api.get<{ doctors: Doctor[] }>(
      isAdmin ? "/admin/doctors" : "/doctors"
    )).data.doctors,
  });
  const { data: schedules = [], isLoading, isError: schedulesError, error: schedulesLoadError, refetch: refetchSchedules } = useQuery({
    queryKey: ["admin", "schedules"],
    queryFn: async () => (await api.get<{ schedules: DoctorScheduleRule[] }>("/admin/schedules")).data.schedules,
  });
  const exceptionsQuery = useQuery({
    queryKey: ["admin", "schedule-exceptions"],
    queryFn: async () => (await api.get<{ exceptions: DoctorScheduleException[] }>("/admin/schedule-exceptions")).data.exceptions,
  });
  const saveMutation = useMutation({
    mutationFn: () => {
      const payload = { ...form, doctor_id: Number(form.doctor_id) };
      return editingScheduleId === null
        ? api.post("/admin/schedules", payload)
        : api.patch(`/admin/schedules/${editingScheduleId}`, payload);
    },
    onSuccess: async () => {
      await queryClient.invalidateQueries({ queryKey: ["admin", "schedules"] });
      await queryClient.invalidateQueries({ queryKey: ["slots"] });
      setFormOpen(false);
      setEditingScheduleId(null);
      setForm((current) => ({ ...current, days_of_week: [] }));
    },
  });
  const deleteMutation = useMutation({
    mutationFn: (id: number) => api.delete(`/admin/schedules/${id}`),
    onSuccess: async () => {
      await queryClient.invalidateQueries({ queryKey: ["admin", "schedules"] });
      await queryClient.invalidateQueries({ queryKey: ["slots"] });
    },
  });
  const createExceptionMutation = useMutation({
    mutationFn: () => api.post("/admin/schedule-exceptions", {
      ...exceptionForm,
      doctor_id: Number(exceptionForm.doctor_id),
    }),
    onSuccess: async () => {
      await queryClient.invalidateQueries({ queryKey: ["admin", "schedule-exceptions"] });
      await queryClient.invalidateQueries({ queryKey: ["slots"] });
      setExceptionFormOpen(false);
      setExceptionForm({ doctor_id: "", starts_at: "", ends_at: "", exception_type: "blocked", reason: "" });
    },
  });
  const exceptionActionMutation = useMutation({
    mutationFn: ({ id, action }: { id: number; action: "approve" | "reject" | "delete" }) => {
      if (action === "delete") return api.delete(`/admin/schedule-exceptions/${id}`);
      return api.patch(`/admin/schedule-exceptions/${id}/${action}`);
    },
    onSuccess: async () => {
      await queryClient.invalidateQueries({ queryKey: ["admin", "schedule-exceptions"] });
      await queryClient.invalidateQueries({ queryKey: ["slots"] });
    },
  });
  const mutationError = saveMutation.error ?? deleteMutation.error;
  const saveLock = useRef(false);
  const deleteLock = useRef(false);
  const exceptionCreateLock = useRef(false);
  const exceptionActionLock = useRef(false);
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
  const filteredSchedules = useMemo(() => schedules.filter((schedule) => {
    const doctorId = schedule.doctor_id ?? schedule.doctor?.id;
    const doctor = doctors.find((entry) => entry.id === doctorId) ?? schedule.doctor;
    return (!doctorFilter || String(doctorId) === doctorFilter)
      && (!specialtyFilter || String(doctor?.primary_specialty_id ?? "") === specialtyFilter)
      && (dayFilter === "" || schedule.day_of_week === Number(dayFilter))
      && (!roomFilter || (schedule.room ?? "").toLocaleLowerCase("vi").includes(roomFilter.trim().toLocaleLowerCase("vi")));
  }), [dayFilter, doctorFilter, doctors, roomFilter, schedules, specialtyFilter]);
  const groupedSchedules = useMemo(() => {
    const groups = new Map<number, DoctorScheduleRule[]>();
    filteredSchedules.forEach((schedule) => {
      const doctorId = schedule.doctor_id ?? schedule.doctor?.id;
      if (!doctorId) return;
      groups.set(doctorId, [...(groups.get(doctorId) ?? []), schedule]);
    });
    return Array.from(groups.entries()).map(([doctorId, doctorSchedules]) => ({
      doctorId,
      schedules: doctorSchedules.sort((a, b) => a.day_of_week - b.day_of_week || a.start_time.localeCompare(b.start_time)),
      doctorSpecialty:
        doctors.find((doctor) => doctor.id === doctorId)?.specialty?.name ?? doctorSchedules[0].doctor?.specialty?.name ?? "",
      doctorName:
        doctorSchedules[0].doctor?.doctor_profile?.display_name ??
        doctors.find((doctor) => doctor.id === doctorId)?.doctor_profile?.display_name ??
        `Bác sĩ #${doctorId}`,
    }));
  }, [doctors, filteredSchedules]);

  const filteredExceptions = (exceptionsQuery.data ?? []).filter((exception) =>
    (!doctorFilter || String(exception.doctor_id) === doctorFilter)
    && (!exceptionDateFilter || exception.starts_at.slice(0, 10) === exceptionDateFilter)
  );

  function toggleDay(day: number) {
    setForm((current) => ({
      ...current,
      days_of_week: current.days_of_week.includes(day)
        ? current.days_of_week.filter((value) => value !== day)
        : [...current.days_of_week, day],
    }));
  }

  function startEditing(schedule: DoctorScheduleRule) {
    if (!isAdmin) return;
    setEditingScheduleId(schedule.id);
    setForm({
      doctor_id: String(schedule.doctor_id ?? schedule.doctor?.id ?? ""),
      days_of_week: [schedule.day_of_week],
      shift: schedule.shift,
      start_time: schedule.start_time.slice(0, 5),
      end_time: schedule.end_time.slice(0, 5),
      slot_duration_minutes: schedule.slot_duration_minutes ?? 20,
      max_capacity_percent: schedule.max_capacity_percent ?? 90,
      room: schedule.room ?? "",
    });
    setFormOpen(true);
    setExpandedDoctorId(schedule.doctor_id ?? schedule.doctor?.id ?? null);
  }

  function closeForm() {
    setFormOpen(false);
    setEditingScheduleId(null);
    setForm((current) => ({ ...current, days_of_week: [] }));
    saveMutation.reset();
  }

  function saveSchedule() {
    if (!isAdmin) return;
    if (saveLock.current || saveMutation.isPending || !form.doctor_id || form.days_of_week.length === 0) return;
    saveLock.current = true;
    saveMutation.mutate(undefined, { onSettled: () => { saveLock.current = false; } });
  }

  function deleteSchedule(scheduleId: number) {
    if (!isAdmin) return;
    if (deleteLock.current || deleteMutation.isPending) return;
    deleteLock.current = true;
    deleteMutation.mutate(scheduleId, { onSettled: () => { deleteLock.current = false; } });
  }

  function createException() {
    if (!isAdmin || exceptionCreateLock.current || createExceptionMutation.isPending) return;
    exceptionCreateLock.current = true;
    createExceptionMutation.mutate(undefined, { onSettled: () => { exceptionCreateLock.current = false; } });
  }

  function updateException(exceptionId: number, action: "approve" | "reject" | "delete") {
    if (!isAdmin || exceptionActionLock.current || exceptionActionMutation.isPending) return;
    exceptionActionLock.current = true;
    exceptionActionMutation.mutate(
      { id: exceptionId, action },
      { onSettled: () => { exceptionActionLock.current = false; } },
    );
  }

  return (
    <div className="space-y-5">
      <div className="flex items-center justify-between gap-3 flex-wrap">
        <div>
          <h1 className="font-display text-2xl font-medium text-gray-900">Khung giờ bác sĩ</h1>
          <p className="text-sm text-gray-500 mt-1">Lịch cố định tự lặp theo tuần. Lễ tân và quản trị viên có thể xem khung giờ; chỉ quản trị viên được thêm, sửa, xóa và xử lý ngoại lệ.</p>
        </div>
        {isAdmin && (
          <button onClick={() => {
            if (formOpen) closeForm();
            else setFormOpen(true);
          }} className="flex items-center gap-2 bg-primary text-white rounded-lg px-4 py-2 text-sm font-medium">
            {formOpen ? <X className="w-4 h-4" /> : <Plus className="w-4 h-4" />} {formOpen ? "Đóng" : "Thêm khung giờ"}
          </button>
        )}
      </div>

      <section aria-label="Bộ lọc lịch làm việc" className="grid gap-3 rounded-2xl border border-gray-100 bg-white p-4 sm:grid-cols-2 lg:grid-cols-5">
        <label className="text-xs text-gray-500">
          Bác sĩ
          <select aria-label="Lọc bác sĩ" value={doctorFilter} onChange={(event) => setDoctorFilter(event.target.value)} className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2 text-sm">
            <option value="">Tất cả bác sĩ</option>
            {doctors.map((doctor) => <option key={doctor.id} value={doctor.id}>{doctor.doctor_profile?.display_name ?? `Bác sĩ #${doctor.id}`}</option>)}
          </select>
        </label>
        <label className="text-xs text-gray-500">
          Chuyên khoa
          <select aria-label="Lọc chuyên khoa" value={specialtyFilter} onChange={(event) => setSpecialtyFilter(event.target.value)} className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2 text-sm">
            <option value="">Tất cả chuyên khoa</option>
            {Array.from(new Map(doctors.filter((doctor) => doctor.specialty).map((doctor) => [doctor.primary_specialty_id, doctor.specialty!])).entries()).map(([id, specialty]) => <option key={id} value={id}>{specialty.name}</option>)}
          </select>
        </label>
        <label className="text-xs text-gray-500">
          Ngày cụ thể
          <input
            type="date"
            aria-label="Lọc theo ngày cụ thể"
            value={scheduleDateFilter}
            onChange={(event) => {
              const date = event.target.value;
              setScheduleDateFilter(date);
              if (!date) {
                setDayFilter("");
                return;
              }
              const selectedDate = parseISO(date);
              setWeekStart(startOfWeek(selectedDate, { weekStartsOn: 1 }));
              setDayFilter(String(selectedDate.getDay()));
            }}
            className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2 text-sm"
          />
          <span className="mt-1 block">Lịch được lưu theo thứ lặp hằng tuần.</span>
        </label>
        <label className="text-xs text-gray-500">
          Ngày trong tuần
          <select aria-label="Lọc ngày trong tuần" value={dayFilter} onChange={(event) => {
            setDayFilter(event.target.value);
            setScheduleDateFilter("");
          }} className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2 text-sm">
            <option value="">Tất cả ngày</option>
            {DAYS.map((day) => <option key={day.value} value={day.value}>{day.label}</option>)}
          </select>
        </label>
        <label className="text-xs text-gray-500">
          Phòng
          <input aria-label="Lọc phòng" value={roomFilter} onChange={(event) => setRoomFilter(event.target.value)} placeholder="Tên phòng" className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2 text-sm" />
        </label>
      </section>

      {doctorsError && (
        <p role="alert" className="rounded-lg bg-danger/10 px-3 py-2 text-sm text-danger">
          {getApiErrorMessage(doctorsLoadError, "Không thể tải danh sách bác sĩ.")}
          <button type="button" onClick={() => void refetchDoctors()} className="ml-2 underline">Thử lại</button>
        </p>
      )}
      {schedulesError && (
        <p role="alert" className="rounded-lg bg-danger/10 px-3 py-2 text-sm text-danger">
          {getApiErrorMessage(schedulesLoadError, "Không thể tải lịch làm việc.")}
          <button type="button" onClick={() => void refetchSchedules()} className="ml-2 underline">Thử lại</button>
        </p>
      )}

      {isAdmin && formOpen && (
        <div className="bg-white rounded-2xl border border-gray-100 p-5 space-y-4">
          {mutationError && (
            <p role="alert" className="text-sm text-danger bg-danger/10 rounded-lg px-3 py-2">
              {getApiErrorMessage(mutationError, "Không thể lưu khung giờ.")}
            </p>
          )}
          <div className="grid sm:grid-cols-2 lg:grid-cols-4 gap-3">
            <select aria-label="Bác sĩ của lịch" disabled={editingScheduleId !== null} value={form.doctor_id} onChange={(event) => setForm({ ...form, doctor_id: event.target.value })} className="rounded-lg border border-gray-200 px-3 py-2 text-sm disabled:bg-gray-50">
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
            {DAYS.map((day) => <button key={day.value} disabled={editingScheduleId !== null} onClick={() => toggleDay(day.value)} className={`px-3 py-1.5 rounded-lg border text-sm disabled:cursor-not-allowed ${form.days_of_week.includes(day.value) ? "border-primary bg-primary/5 text-primary" : "border-gray-200 text-gray-500"}`}>{day.label}</button>)}
          </div>
          <div className="flex gap-2">
            <button type="button" onClick={saveSchedule} disabled={saveMutation.isPending || !form.doctor_id || form.days_of_week.length === 0} className="flex items-center gap-2 bg-primary text-white rounded-lg px-4 py-2 text-sm font-medium disabled:opacity-50">
              {saveMutation.isPending && <Loader2 className="w-4 h-4 animate-spin" />} {editingScheduleId ? "Cập nhật khung giờ" : "Lưu lịch làm việc"}
            </button>
            {editingScheduleId !== null && <button type="button" onClick={closeForm} className="flex items-center gap-2 rounded-lg border border-gray-200 px-4 py-2 text-sm"><X className="h-4 w-4" /> Hủy sửa</button>}
          </div>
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
          <button onClick={() => {
            setWeekStart((week) => subWeeks(week, 1));
            setScheduleDateFilter("");
          }} className="w-9 h-9 rounded-lg border border-gray-200 flex items-center justify-center text-gray-600 hover:bg-gray-50" aria-label="Tuần trước">
            <ChevronLeft className="w-4 h-4" />
          </button>
          <button onClick={() => {
            setWeekStart(currentWeekStart);
            setScheduleDateFilter("");
          }} className={`px-3 py-2 rounded-lg border text-sm font-medium ${isSameDay(weekStart, currentWeekStart) ? "border-primary bg-primary/5 text-primary" : "border-gray-200 text-gray-600 hover:bg-gray-50"}`}>
            Tuần này
          </button>
          <button onClick={() => {
            setWeekStart((week) => addWeeks(week, 1));
            setScheduleDateFilter("");
          }} className="w-9 h-9 rounded-lg border border-gray-200 flex items-center justify-center text-gray-600 hover:bg-gray-50" aria-label="Tuần sau">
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
                    <p className="text-xs text-gray-400">{group.doctorSpecialty}{group.doctorSpecialty ? " · " : ""}{group.schedules.length} ca làm việc</p>
                  </div>
                </div>
                <span className="text-sm text-gray-600">{workingDays} ngày/tuần</span>
                <div className="flex flex-wrap gap-1.5">
                  {Object.entries(SHIFTS).map(([shift]) => {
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
                                    <p className="text-[10px] text-gray-500">{schedule.room || "Chưa phân phòng"} · Đang áp dụng</p>
                                    {isAdmin && (<button type="button" onClick={() => startEditing(schedule)} className="mt-1.5 mr-3 inline-flex items-center gap-1 text-[10px] text-primary hover:underline">
                                      <Pencil className="w-3 h-3" /> Sửa
                                    </button>)}
                                    {isAdmin && (<button type="button" onClick={() => {
                                      if (window.confirm("Bạn có chắc muốn xóa quy tắc lịch này? Khung giờ sẽ không còn xuất hiện khi đặt lịch.")) {
                                        deleteSchedule(schedule.id);
                                      }
                                    }} disabled={deleteMutation.isPending} className="mt-1.5 inline-flex items-center gap-1 text-[10px] text-danger hover:underline disabled:opacity-50">
                                      <Trash2 className="w-3 h-3" /> Xóa
                                    </button>)}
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
        {isLoading && <p role="status" className="px-5 py-4 text-sm text-gray-500">Đang tải khung giờ bác sĩ...</p>}
      </div>
      {deleteMutation.error && <p role="alert" className="rounded-lg bg-danger/10 px-3 py-2 text-sm text-danger">{getApiErrorMessage(deleteMutation.error, "Không thể xóa khung giờ.")}</p>}

      <section className="rounded-2xl border border-gray-100 bg-white p-5 space-y-4">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <div>
            <h2 className="font-semibold text-gray-900">Ngày nghỉ và khung giờ khóa</h2>
            <p className="mt-1 text-sm text-gray-500">Không áp dụng ngoại lệ nếu đã có lịch hẹn trùng; hãy xử lý các lịch hẹn riêng trước.</p>
          </div>
          {isAdmin && (
            <button type="button" onClick={() => setExceptionFormOpen((open) => !open)} className="rounded-lg bg-primary px-4 py-2 text-sm font-medium text-white">
              {exceptionFormOpen ? "Đóng" : "Thêm ngoại lệ"}
            </button>
          )}
        </div>
        {exceptionsQuery.isError && <p role="alert" className="rounded-lg bg-danger/10 px-3 py-2 text-sm text-danger">{getApiErrorMessage(exceptionsQuery.error, "Không thể tải ngoại lệ lịch.")}<button type="button" onClick={() => void exceptionsQuery.refetch()} className="ml-2 underline">Thử lại</button></p>}
        {createExceptionMutation.error && <p role="alert" className="rounded-lg bg-danger/10 px-3 py-2 text-sm text-danger">{getApiErrorMessage(createExceptionMutation.error, "Không thể thêm ngoại lệ lịch.")}</p>}
        {exceptionActionMutation.error && <p role="alert" className="rounded-lg bg-danger/10 px-3 py-2 text-sm text-danger">{getApiErrorMessage(exceptionActionMutation.error, "Không thể cập nhật ngoại lệ lịch.")}</p>}
        <label className="block max-w-xs text-xs text-gray-500">
          Lọc ngoại lệ theo ngày bắt đầu
          <input type="date" aria-label="Lọc ngoại lệ theo ngày bắt đầu" value={exceptionDateFilter} onChange={(event) => setExceptionDateFilter(event.target.value)} className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2 text-sm" />
        </label>
        {exceptionFormOpen && (
          <div className="grid gap-3 rounded-xl border border-gray-100 bg-gray-50 p-4 sm:grid-cols-2 lg:grid-cols-3">
            <select value={exceptionForm.doctor_id} onChange={(event) => setExceptionForm((current) => ({ ...current, doctor_id: event.target.value }))} className="rounded-lg border border-gray-200 px-3 py-2 text-sm">
              <option value="">Chọn bác sĩ</option>
              {doctors.map((doctor) => <option key={doctor.id} value={doctor.id}>{doctor.doctor_profile?.display_name ?? `Bác sĩ #${doctor.id}`}</option>)}
            </select>
            <select value={exceptionForm.exception_type} onChange={(event) => setExceptionForm((current) => ({ ...current, exception_type: event.target.value as DoctorScheduleException["exception_type"] }))} className="rounded-lg border border-gray-200 px-3 py-2 text-sm">
              <option value="blocked">Khóa giờ</option>
              <option value="leave">Nghỉ phép</option>
            </select>
            <input type="datetime-local" value={exceptionForm.starts_at} onChange={(event) => setExceptionForm((current) => ({ ...current, starts_at: event.target.value }))} className="rounded-lg border border-gray-200 px-3 py-2 text-sm" aria-label="Bắt đầu ngoại lệ" />
            <input type="datetime-local" value={exceptionForm.ends_at} onChange={(event) => setExceptionForm((current) => ({ ...current, ends_at: event.target.value }))} className="rounded-lg border border-gray-200 px-3 py-2 text-sm" aria-label="Kết thúc ngoại lệ" />
            <input value={exceptionForm.reason} onChange={(event) => setExceptionForm((current) => ({ ...current, reason: event.target.value }))} maxLength={500} placeholder="Lý do" className="rounded-lg border border-gray-200 px-3 py-2 text-sm lg:col-span-2" />
            <button type="button" disabled={createExceptionMutation.isPending || !exceptionForm.doctor_id || !exceptionForm.starts_at || !exceptionForm.ends_at || !exceptionForm.reason.trim()} onClick={createException} className="rounded-lg bg-primary px-4 py-2 text-sm font-medium text-white disabled:opacity-50">
              {createExceptionMutation.isPending ? "Đang lưu..." : "Áp dụng ngoại lệ"}
            </button>
          </div>
        )}
        {exceptionsQuery.isLoading && <p role="status" className="text-sm text-gray-500">Đang tải ngoại lệ lịch...</p>}
        {!exceptionsQuery.isLoading && !exceptionsQuery.isError && filteredExceptions.length === 0 && <p className="text-sm text-gray-500">Không có ngoại lệ lịch phù hợp bộ lọc.</p>}
        {filteredExceptions.map((exception) => (
          <div key={exception.id} className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-gray-100 p-3">
            <div className="text-sm">
              <p className="font-medium text-gray-800">
                {exception.doctor?.doctor_profile?.display_name ?? `Bác sĩ #${exception.doctor_id}`} · {exception.exception_type === "leave" ? "Nghỉ phép" : "Khóa giờ"}
              </p>
              <p className="text-gray-500">{exception.starts_at.replace(" ", "T").slice(0, 16)} – {exception.ends_at.replace(" ", "T").slice(0, 16)} · {exception.reason}</p>
              <p className="text-xs text-gray-400">Trạng thái: {exception.status === "pending" ? "Chờ duyệt" : exception.status === "approved" ? "Đã áp dụng" : "Từ chối"}</p>
            </div>
            {isAdmin && <div className="flex gap-2">
              {exception.status === "pending" && (
                <>
                  <button type="button" disabled={exceptionActionMutation.isPending} onClick={() => updateException(exception.id, "approve")} className="rounded-lg bg-success/10 px-3 py-1.5 text-xs font-medium text-success">Duyệt</button>
                  <button type="button" disabled={exceptionActionMutation.isPending} onClick={() => updateException(exception.id, "reject")} className="rounded-lg bg-danger/10 px-3 py-1.5 text-xs font-medium text-danger">Từ chối</button>
                </>
              )}
              {exception.status !== "pending" && <button type="button" disabled={exceptionActionMutation.isPending} onClick={() => updateException(exception.id, "delete")} className="rounded-lg border border-gray-200 px-3 py-1.5 text-xs text-gray-600">Xóa</button>}
            </div>}
          </div>
        ))}
      </section>
    </div>
  );
}
