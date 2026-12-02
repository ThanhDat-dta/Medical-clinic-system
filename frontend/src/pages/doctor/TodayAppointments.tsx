import { useState } from "react";
import { useQuery, useMutation, useQueryClient } from "@tanstack/react-query";
import { isAxiosError } from "axios";
import { format, parseISO, differenceInYears } from "date-fns";
import { Activity, CalendarDays, CheckCircle2, Clock3, Phone, RefreshCw, Search, Users, XCircle, Loader2 } from "lucide-react";
import type { LucideIcon } from "lucide-react";
import { api, postWithStableIdempotencyKey } from "../../services/api";
import { useAuth } from "../../hooks/authContext";
import type { Appointment, DoctorAcceptResponse, DoctorDispatchResponse, DoctorQueueResponse, Medication } from "../../types";
import DoctorEncounterWorkspace from "./DoctorEncounterWorkspace";

const STATUS_LABEL: Record<string, { label: string; cls: string }> = {
  pending: { label: "Chờ khám", cls: "bg-amber-100 text-amber-700" },
  confirmed: { label: "Chờ khám", cls: "bg-amber-100 text-amber-700" },
  checked_in: { label: "Đã đến", cls: "bg-blue-100 text-blue-700" },
  in_progress: { label: "Đang khám", cls: "bg-blue-100 text-blue-700" },
  late: { label: "Trễ hẹn", cls: "bg-orange-100 text-orange-700" },
  completed: { label: "Đã khám", cls: "bg-success/10 text-success" },
  cancelled: { label: "Đã hủy", cls: "bg-gray-100 text-gray-500" },
  no_show: { label: "Không đến", cls: "bg-gray-100 text-gray-500" },
};

const FILTER_TABS = [
  { key: "all", label: "Tất cả" },
  { key: "waiting", label: "Chờ khám" },
  { key: "active", label: "Đang khám" },
  { key: "done", label: "Đã khám" },
];
const APPOINTMENT_TYPE_LABEL: Record<string, string> = {
  quick_followup: "Tái khám nhanh",
  regular: "Khám thường",
  first_visit: "Khám mới",
  deep_consultation: "Khám chuyên sâu",
  emergency: "Cấp cứu",
  internal: "Khám nội bộ",
};
const QUEUE_STATUS_LABEL: Record<string, { label: string; cls: string }> = {
  waiting: { label: "Đang chờ", cls: "bg-amber-100 text-amber-700" },
  called: { label: "Đã gọi", cls: "bg-blue-100 text-blue-700" },
  skipped: { label: "Đã bỏ lượt", cls: "bg-orange-100 text-orange-700" },
  accepted: { label: "Đang khám", cls: "bg-primary/10 text-primary" },
  in_progress: { label: "Đang khám", cls: "bg-primary/10 text-primary" },
  completed: { label: "Đã hoàn tất", cls: "bg-success/10 text-success" },
  withdrawn: { label: "Đã rút khỏi hàng đợi", cls: "bg-gray-100 text-gray-500" },
  no_show: { label: "Không đến", cls: "bg-gray-100 text-gray-500" },
};

type PrescriptionDraft = {
  medication_id: string;
  medication_name: string;
  dosage: string;
  quantity_mode: "scheduled" | "manual";
  units_per_dose: string;
  total_quantity: string;
  frequency_per_day: string;
  duration_days: string;
  instructions: string;
};

const emptyPrescription: PrescriptionDraft = {
  medication_id: "",
  medication_name: "",
  dosage: "",
  quantity_mode: "scheduled",
  units_per_dose: "1",
  total_quantity: "",
  frequency_per_day: "",
  duration_days: "",
  instructions: "",
};

export default function DoctorTodayAppointments() {
  const { user } = useAuth();
  const queryClient = useQueryClient();
  const today = format(new Date(), "yyyy-MM-dd");
  const verificationKey = `clinic:doctor-queue-verification:${user?.id ?? "unknown"}`;
  const [verification, setVerification] = useState<{
    required: boolean;
    reviewed: boolean;
    storageError: boolean;
    refreshFailed: boolean;
  }>(() => {
    try {
      return { required: sessionStorage.getItem(verificationKey) !== null, reviewed: false, storageError: false, refreshFailed: false };
    } catch {
      return { required: true, reviewed: false, storageError: true, refreshFailed: false };
    }
  });
  const [filter, setFilter] = useState("all");
  const [search, setSearch] = useState("");
  const [selectedId, setSelectedId] = useState<number | null>(null);
  const [selectedEncounterId, setSelectedEncounterId] = useState<number | null>(null);
  const [note, setNote] = useState("");
  const [diagnosis, setDiagnosis] = useState("");
  const [clinicalNotes, setClinicalNotes] = useState("");
  const [treatmentPlan, setTreatmentPlan] = useState("");
  const [bloodPressure, setBloodPressure] = useState("");
  const [heartRate, setHeartRate] = useState("");
  const [spo2, setSpo2] = useState("");
  const [weightAtVisit, setWeightAtVisit] = useState("");
  const [adviceNote, setAdviceNote] = useState("");
  const [followUpNote, setFollowUpNote] = useState("");
  const [prescriptions, setPrescriptions] = useState<PrescriptionDraft[]>([{ ...emptyPrescription }]);
  const [prescriptionWarnings, setPrescriptionWarnings] = useState<string[]>([]);

  const { data: appointments, isLoading, isError } = useQuery({
    queryKey: ["doctor", "appointments", today],
    queryFn: async () =>
      (await api.get<{ appointments: Appointment[] }>("/doctor/appointments", { params: { date: today } })).data.appointments,
  });

  const { data: medications, isLoading: medicationsLoading, isError: medicationsError } = useQuery({
    queryKey: ["doctor", "medications"],
    queryFn: async () =>
      (await api.get<{ medications: Medication[] }>("/doctor/medications")).data.medications,
  });

  const {
    data: clinicQueue,
    isLoading: queueLoading,
    isError: queueError,
    error: queueLoadError,
    refetch: refetchQueue,
    isFetching: queueFetching,
  } = useQuery({
    queryKey: ["doctor", "queue", today],
    queryFn: async () =>
      (await api.get<DoctorQueueResponse>("/doctor/queue", { params: { date: today } })).data,
    refetchInterval: 15000,
  });

  const beginQueueOperation = (): boolean => {
    try {
      sessionStorage.setItem(verificationKey, "pending");
      setVerification({ required: true, reviewed: false, storageError: false, refreshFailed: false });
      return true;
    } catch {
      setVerification({ required: true, reviewed: false, storageError: true, refreshFailed: false });
      return false;
    }
  };

  const clearVerification = () => {
    try {
      sessionStorage.removeItem(verificationKey);
      setVerification({ required: false, reviewed: false, storageError: false, refreshFailed: false });
    } catch {
      setVerification({ required: true, reviewed: false, storageError: true, refreshFailed: false });
    }
  };

  const refreshForVerification = async () => {
    setVerification((state) => ({ ...state, reviewed: false }));
    try {
      await refetchQueue({ throwOnError: true });
      setVerification((state) => ({ ...state, reviewed: true, refreshFailed: false }));
    } catch {
      setVerification((state) => ({ ...state, reviewed: false, refreshFailed: true }));
    }
  };

  const refreshAfterCommit = async () => {
    try {
      await refetchQueue({ throwOnError: true });
      clearVerification();
    } catch {
      setVerification({ required: true, reviewed: false, storageError: false, refreshFailed: true });
    }
  };

  const handleQueueOperationError = (error: unknown) => {
    if (queueOutcomeIsUncertain(error)) {
      setVerification({ required: true, reviewed: false, storageError: false, refreshFailed: false });
    } else {
      clearVerification();
    }
  };

  const selected = appointments?.find((a) => a.id === selectedId) ?? appointments?.[0];
  const activeEncounterId = selectedEncounterId ?? clinicQueue?.active_encounter?.id ?? null;
  const livePrescriptionWarnings = prescriptions.flatMap((item) => {
    const medication = medications?.find((entry) => entry.id === Number(item.medication_id));
    if (!medication) return [];
    const totalQuantity = item.quantity_mode === "manual"
      ? Number(item.total_quantity)
      : Number(item.units_per_dose) * Number(item.frequency_per_day) * Number(item.duration_days);
    const warnings: string[] = [];
    if (totalQuantity > 0 && medication.stock_quantity < totalQuantity) {
      warnings.push(`Tồn kho ${medication.name} hiện không đủ: cần ${totalQuantity} ${medication.dispensing_unit ?? "đơn vị"}, còn ${medication.stock_quantity}.`);
    }
    const normalizedName = `${medication.name} ${medication.generic_name ?? ""} ${medication.description ?? ""}`.toLocaleLowerCase("vi");
    for (const allergy of selected?.patient?.patient_allergies ?? []) {
      const allergen = allergy.allergen.trim().toLocaleLowerCase("vi");
      if (allergen && normalizedName.includes(allergen)) {
        warnings.push(`Cảnh báo dị ứng: bệnh nhân khai dị ứng "${allergy.allergen}", có thể liên quan đến ${medication.name}.`);
      }
    }
    return warnings;
  });

  const dispatchMutation = useMutation({
    retry: false,
    mutationFn: async () => postWithStableIdempotencyKey<DoctorDispatchResponse>(
      "/doctor/queue/dispatch",
      { date: today },
      `doctor:${user?.id ?? "unknown"}:dispatch:${today}`
    ),
    onSuccess: async (response) => {
      setSelectedEncounterId(response.data.encounter.id);
      await refreshAfterCommit();
    },
    onError: handleQueueOperationError,
  });

  const acceptMutation = useMutation({
    retry: false,
    mutationFn: async (queueEntryId: number) => postWithStableIdempotencyKey<DoctorAcceptResponse>(
      `/doctor/queue-entries/${queueEntryId}/accept`,
      {},
      `doctor:${user?.id ?? "unknown"}:accept:${queueEntryId}`
    ),
    onSuccess: async (response) => {
      setSelectedEncounterId(response.data.encounter.id);
      await refreshAfterCommit();
    },
    onError: handleQueueOperationError,
  });

  const completeMutation = useMutation({
    mutationFn: async (id: number) => api.patch(`/appointments/${id}/complete`),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ["doctor", "appointments", today] });
      queryClient.invalidateQueries({ queryKey: ["doctor", "appointments", "upcoming"] });
      queryClient.invalidateQueries({ queryKey: ["doctor", "queue", today] });
    },
  });

  const publishMutation = useMutation({
    mutationFn: async (recordId: number) => api.patch(`/doctor/medical-records/${recordId}/publish`),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ["doctor", "appointments", today] }),
  });

  const medicalRecordMutation = useMutation({
    mutationFn: async (appointment: Appointment) => {
      const prescriptionItems = prescriptions
        .filter((item) => item.medication_id)
        .map((item) => ({
          ...item,
          medication_id: Number(item.medication_id),
          units_per_dose: item.quantity_mode === "scheduled" ? Number(item.units_per_dose) : null,
          total_quantity: item.quantity_mode === "manual" ? Number(item.total_quantity) : null,
          frequency_per_day: item.frequency_per_day ? Number(item.frequency_per_day) : null,
          duration_days: item.duration_days ? Number(item.duration_days) : null,
        }));
      return api.post<{ prescription_warnings?: string[] }>("/doctor/medical-records", {
        appointment_id: appointment.id,
        diagnosis,
        clinical_notes: clinicalNotes,
        treatment_plan: treatmentPlan,
        blood_pressure: bloodPressure || null,
        heart_rate: heartRate ? Number(heartRate) : null,
        spo2: spo2 ? Number(spo2) : null,
        weight_at_visit: weightAtVisit ? Number(weightAtVisit) : null,
        advice_note: adviceNote,
        follow_up_note: followUpNote,
        prescription_items: prescriptionItems,
      });
    },
    onSuccess: (response) => {
      setPrescriptionWarnings(response.data.prescription_warnings ?? []);
      queryClient.invalidateQueries({ queryKey: ["doctor", "appointments", today] });
    },
  });

  const cancelMutation = useMutation({
    mutationFn: async (id: number) => api.patch(`/appointments/${id}/cancel`, { reason: "Bác sĩ hủy lịch" }),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ["doctor", "appointments", today] }),
  });

  const noteMutation = useMutation({
    mutationFn: async (id: number) => api.patch(`/doctor/appointments/${id}/note`, { note }),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ["doctor", "appointments", today] }),
  });

  const filtered = (appointments ?? []).filter((a) => {
    if (filter === "waiting") return ["pending", "confirmed", "late"].includes(a.status);
    if (filter === "active") return ["checked_in", "in_progress"].includes(a.status);
    if (filter === "done") return a.status === "completed";
    return true;
  }).filter((a) => {
    const query = search.trim().toLocaleLowerCase("vi");
    if (!query) return true;
    return [
      a.patient?.full_name,
      a.patient?.user?.phone,
      a.patient_note,
      a.specialty?.name,
    ].some((value) => value?.toLocaleLowerCase("vi").includes(query));
  });
  const todayAppointments = appointments ?? [];
  const waitingCount = todayAppointments.filter((a) => ["pending", "confirmed"].includes(a.status)).length;
  const activeCount = todayAppointments.filter((a) => ["checked_in", "in_progress"].includes(a.status)).length;
  const expectedMinutes = todayAppointments.reduce((sum, appointment) => sum + appointment.duration_minutes, 0);
  const formatDuration = (minutes: number) => `${Math.floor(minutes / 60)}h ${minutes % 60}p`;

  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-end justify-between gap-4">
        <div>
          <p className="text-xs font-semibold uppercase tracking-[0.2em] text-primary">Trung tâm điều phối</p>
          <h1 className="mt-2 font-display text-3xl font-medium text-gray-900">Lịch khám hôm nay</h1>
          <p className="mt-1 text-sm text-gray-500">Theo dõi tiến độ và chuẩn bị thông tin trước mỗi lượt khám.</p>
        </div>
        <p className="flex items-center gap-2 rounded-xl bg-white px-4 py-2.5 text-sm text-gray-600 shadow-sm">
          <CalendarDays className="h-4 w-4 text-primary" />
          {format(new Date(), "EEEE, dd MMMM yyyy")}
        </p>
      </div>

      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <SummaryCard icon={CalendarDays} label="Tổng lịch hôm nay" value={isLoading ? "…" : todayAppointments.length} tone="blue" />
        <SummaryCard icon={Clock3} label="Đang chờ" value={isLoading ? "…" : waitingCount} tone="amber" />
        <SummaryCard icon={Activity} label="Đang khám" value={isLoading ? "…" : activeCount} tone="green" />
        <SummaryCard icon={Users} label="Thời lượng dự kiến" value={isLoading ? "…" : formatDuration(expectedMinutes)} tone="violet" />
      </div>

      <section className="rounded-2xl border border-gray-100 bg-white p-4 shadow-sm">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <div>
            <h2 className="font-semibold text-gray-900">Điều phối hàng đợi</h2>
            <p className="mt-1 text-sm text-gray-500">
              {clinicQueue?.active_encounter
                ? `Encounter #${clinicQueue.active_encounter.id} đang hoạt động · Queue Entry #${clinicQueue.active_encounter.queue_entry_id}`
                : "Chỉ tiếp nhận lượt đã được lễ tân gọi."}
            </p>
          </div>
          <div className="flex items-center gap-2">
            <button
              type="button"
              onClick={() => void refreshForVerification()}
              disabled={queueFetching}
              className="flex items-center gap-2 rounded-lg border border-gray-200 px-3 py-2.5 text-sm font-medium text-gray-700 disabled:opacity-50"
            >
              <RefreshCw className={`h-4 w-4 ${queueFetching ? "animate-spin" : ""}`} />
              Làm mới
            </button>
            <button
              type="button"
              onClick={() => { if (beginQueueOperation()) dispatchMutation.mutate(); }}
              disabled={
                dispatchMutation.isPending ||
                acceptMutation.isPending ||
                queueLoading ||
                queueFetching ||
                !!queueError ||
                verification.required ||
                !!clinicQueue?.active_encounter ||
                !clinicQueue?.queue.some((entry) => entry.status === "called")
              }
              className="rounded-lg bg-primary px-4 py-2.5 text-sm font-medium text-white disabled:cursor-not-allowed disabled:opacity-50"
            >
              {dispatchMutation.isPending ? "Đang tiếp nhận..." : "Tiếp nhận lượt đã gọi tiếp theo"}
            </button>
          </div>
        </div>
        {queueLoading && <p className="mt-3 text-sm text-gray-500">Đang tải hàng đợi...</p>}
        {verification.required && !dispatchMutation.isPending && !acceptMutation.isPending && (
          <div role="alert" className="mt-3 rounded-lg bg-amber-50 p-3 text-sm text-amber-900">
            {verification.storageError
              ? "Không thể lưu trạng thái xác minh trong phiên trình duyệt; thao tác tiếp nhận đang bị khóa."
              : verification.refreshFailed
                ? "Không thể tải mới hàng đợi sau thao tác. Hãy tải lại và xác minh kết quả trước khi tiếp tục."
                : "Kết quả thao tác cần được xác minh. Hãy tải mới hàng đợi và đối chiếu kết quả giao dịch trước khi tiếp tục; không gửi lại bằng khóa mới."}
            {!verification.storageError && verification.reviewed && !queueError && !queueFetching && (
              <button type="button" onClick={clearVerification} className="mt-2 block font-semibold underline">
                Tôi đã xác minh kết quả giao dịch và trạng thái hàng đợi
              </button>
            )}
          </div>
        )}
        {queueError && (
          <div role="alert" className="mt-3 rounded-lg bg-danger/10 p-3 text-sm text-danger">
            <p>{getQueueErrorMessage(queueLoadError)}</p>
            {clinicQueue && (
              <p className="mt-1">
                Đang giữ dữ liệu hàng đợi đã tải trước đó; không thể tiếp nhận lượt cho đến khi xác minh tải mới thành công.
              </p>
            )}
            <button type="button" onClick={() => void refreshForVerification()} className="mt-2 font-semibold underline">
              Thử tải lại hàng đợi
            </button>
          </div>
        )}
        {clinicQueue?.active_encounter && (
          <div className="mt-3 rounded-lg border border-primary/20 bg-primary/5 p-3 text-sm text-primary">
            Đang có Encounter #{clinicQueue.active_encounter.id} (trạng thái: {clinicQueue.active_encounter.status}).
            Queue Entry #{clinicQueue.active_encounter.queue_entry_id}. Không tự hoàn tất Encounter khi rời trang.
          </div>
        )}
        {dispatchMutation.isError && (
          <p role="alert" className="mt-3 rounded-lg bg-danger/10 p-3 text-sm text-danger">
            {getQueueErrorMessage(dispatchMutation.error)}
            {queueOutcomeIsRolledBack(dispatchMutation.error) && " Giao dịch đã được hủy; nếu thử lại, khóa idempotency được giữ nguyên."}
          </p>
        )}
        {dispatchMutation.isSuccess && (
          <p role="status" className="mt-3 text-sm text-success">
            Encounter #{dispatchMutation.data.data.encounter.id} đã được xác nhận bởi API.
          </p>
        )}
        {acceptMutation.isError && (
          <p role="alert" className="mt-3 rounded-lg bg-danger/10 p-3 text-sm text-danger">
            Không thể tiếp nhận Queue Entry #{acceptMutation.variables}: {getQueueErrorMessage(acceptMutation.error)}
            {queueOutcomeIsRolledBack(acceptMutation.error) && " Giao dịch đã được hủy; nếu thử lại, khóa idempotency được giữ nguyên."}
          </p>
        )}
        {acceptMutation.isSuccess && (
          <p role="status" className="mt-3 text-sm text-success">
            Encounter #{acceptMutation.data.data.encounter.id} đã được xác nhận bởi API.
          </p>
        )}
        {clinicQueue && clinicQueue.queue.length === 0 && !queueLoading && !queueError && (
          <p className="mt-4 rounded-lg bg-gray-50 p-4 text-center text-sm text-gray-500">
            Hàng đợi hôm nay đang trống.
          </p>
        )}
        {!!clinicQueue?.queue.length && !queueError && (
          <ul className="mt-4 space-y-2">
            {clinicQueue.queue.map((entry) => {
              const status = QUEUE_STATUS_LABEL[entry.encounter_status ?? entry.status] ?? {
                label: entry.encounter_status ?? entry.status,
                cls: "bg-gray-100 text-gray-600",
              };
              const isActive = clinicQueue.active_encounter?.id === entry.encounter_id;
              return (
                <li key={entry.id} className="rounded-xl border border-gray-100 bg-gray-50 p-3">
                  <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="min-w-0">
                      <p className="font-semibold text-gray-900">
                        #{entry.queue_number} · {entry.full_name || `Bệnh nhân #${entry.patient_id}`}
                      </p>
                      <p className="mt-1 text-xs text-gray-500">
                        {entry.appointment_id === null ? "Walk-in" : `Lịch hẹn #${entry.appointment_id}`}
                        {" · "}Bác sĩ #{entry.doctor_id}
                        {" · "}Phòng {entry.room_snapshot?.trim() || "chưa được chỉ định"}
                      </p>
                      <p className="mt-1 text-xs text-gray-500">Queue Entry #{entry.id}</p>
                    </div>
                    <div className="flex items-center gap-2">
                      <span className={`rounded-full px-2.5 py-1 text-xs font-medium ${status.cls}`}>{status.label}</span>
                      {entry.status === "called" && (
                        <button
                          type="button"
                          onClick={() => { if (beginQueueOperation()) acceptMutation.mutate(entry.id); }}
                          disabled={
                            acceptMutation.isPending ||
                            dispatchMutation.isPending ||
                            !!clinicQueue.active_encounter ||
                            !!queueError ||
                            verification.required ||
                            queueLoading ||
                            queueFetching
                          }
                          className="rounded-lg bg-success px-3 py-2 text-xs font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50"
                        >
                          {acceptMutation.isPending && acceptMutation.variables === entry.id ? "Đang tiếp nhận..." : "Tiếp nhận"}
                        </button>
                      )}
                    </div>
                  </div>
                  {isActive && (
                    <p className="mt-2 text-xs font-medium text-primary">Encounter đang hoạt động cho Queue Entry này.</p>
                  )}
                  {entry.encounter_id !== null && (
                    <button
                      type="button"
                      onClick={() => setSelectedEncounterId(entry.encounter_id)}
                      className="mt-2 text-xs font-semibold text-primary underline"
                    >
                      Mở hồ sơ lượt khám #{entry.encounter_id}
                    </button>
                  )}
                </li>
              );
            })}
          </ul>
        )}
      </section>

      {activeEncounterId !== null && (
        <DoctorEncounterWorkspace
          key={activeEncounterId}
          encounterId={activeEncounterId}
          serviceDate={today}
        />
      )}

      <section className="rounded-2xl border border-gray-100 bg-white p-4 shadow-sm">
        <div className="flex flex-col gap-3 sm:flex-row">
          <label className="relative flex-1">
            <Search className="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-gray-400" />
            <input
              value={search}
              onChange={(event) => setSearch(event.target.value)}
              placeholder="Tìm bệnh nhân, triệu chứng, số điện thoại..."
              className="w-full rounded-xl border border-gray-200 bg-gray-50 py-3 pl-10 pr-3 text-sm outline-none focus:border-primary focus:bg-white"
            />
          </label>
        </div>
        <div className="mt-3 flex flex-wrap gap-2">
          {FILTER_TABS.map((tab) => {
            const count = tab.key === "all" ? todayAppointments.length
              : tab.key === "waiting" ? waitingCount
                : tab.key === "active" ? activeCount
                  : todayAppointments.filter((appointment) => appointment.status === "completed").length;
            return (
              <button
                key={tab.key}
                onClick={() => setFilter(tab.key)}
                className={`rounded-lg px-3.5 py-2 text-xs font-medium transition-colors ${
                  filter === tab.key ? "bg-darkbg text-white" : "bg-gray-100 text-gray-600 hover:bg-gray-200"
                }`}
              >
                {tab.label} <span className="ml-1 opacity-70">{count}</span>
              </button>
            );
          })}
        </div>
      </section>

      {isLoading && <p className="rounded-2xl bg-white p-8 text-center text-sm text-gray-400">Đang tải lịch hẹn...</p>}
      {isError && <p role="alert" className="rounded-xl bg-danger/10 p-4 text-sm text-danger">Không thể tải lịch hẹn hôm nay. Vui lòng tải lại trang.</p>}
      {!isLoading && !isError && (
        <section className="space-y-3">
          {filtered.map((a) => {
            const status = STATUS_LABEL[a.status] ?? { label: a.status, cls: "bg-gray-100 text-gray-500" };
            const isSelected = selected?.id === a.id;
            const age = a.patient?.date_of_birth ? differenceInYears(new Date(), parseISO(a.patient.date_of_birth)) : null;
            return (
              <button
                key={a.id}
                onClick={() => {
                  setSelectedId(a.id);
                  setPrescriptionWarnings([]);
                  setNote(a.doctor_visit_note ?? "");
                  setDiagnosis(a.medical_record?.diagnosis ?? "");
                  setClinicalNotes(a.medical_record?.clinical_notes ?? "");
                  setTreatmentPlan(a.medical_record?.treatment_plan ?? "");
                  setBloodPressure(a.medical_record?.blood_pressure ?? "");
                  setHeartRate(a.medical_record?.heart_rate?.toString() ?? "");
                  setSpo2(a.medical_record?.spo2?.toString() ?? "");
                  setWeightAtVisit(a.medical_record?.weight_at_visit?.toString() ?? "");
                  setAdviceNote(a.medical_record?.advice_note ?? "");
                  setFollowUpNote(a.medical_record?.follow_up_note ?? "");
                  setPrescriptions([{ ...emptyPrescription }]);
                }}
                className={`w-full rounded-2xl border p-4 text-left shadow-sm transition ${
                  isSelected ? "border-sky-300 bg-sky-50" : "border-gray-100 bg-white hover:border-sky-200 hover:shadow-md"
                }`}
              >
                <div className="flex flex-wrap items-center gap-4">
                  <div className={`min-w-16 rounded-xl px-2.5 py-2 text-center ${isSelected ? "bg-primary text-white" : "bg-gray-100 text-gray-700"}`}>
                    <p className="font-mono text-base font-bold">{format(parseISO(a.scheduled_at), "HH:mm")}</p>
                    <p className="mt-0.5 text-[11px]">{a.duration_minutes} phút</p>
                  </div>
                  <div className="min-w-0 flex-1">
                    <p className="font-semibold text-gray-900">{a.patient?.full_name ?? "Bệnh nhân"}</p>
                    <p className="mt-1 text-sm text-gray-600">{a.patient_note || a.specialty?.name || "Không có triệu chứng được ghi"}</p>
                    <p className="mt-1.5 text-xs text-gray-400">
                      {a.patient?.gender === "male" ? "Nam" : a.patient?.gender === "female" ? "Nữ" : a.patient?.gender === "other" ? "Khác" : "Chưa cập nhật"}
                      {age !== null && `, ${age} tuổi`}
                      {` · ${APPOINTMENT_TYPE_LABEL[a.appointment_type ?? "regular"] ?? "Khám thường"}`}
                      {a.patient?.user?.phone && ` · ${a.patient.user.phone}`}
                    </p>
                  </div>
                  <span className={`rounded-full border px-3 py-1.5 text-xs font-medium ${status.cls}`}>{status.label}</span>
                </div>
              </button>
            );
          })}
          {filtered.length === 0 && <p className="rounded-2xl bg-white py-12 text-center text-sm text-gray-400">Không có lịch hẹn nào phù hợp.</p>}
        </section>
      )}

      {selected && (
        <div className="space-y-4 scroll-mt-4">
          <div className="bg-white rounded-2xl border border-gray-100 p-5">
            <div className="flex items-start justify-between gap-3 flex-wrap">
              <div className="flex items-center gap-3">
                <div className="w-14 h-14 rounded-full bg-primary/10 text-primary flex items-center justify-center font-semibold text-lg shrink-0">
                  {selected.patient?.full_name?.charAt(0) ?? "?"}
                </div>
                <div>
                  <p className="font-display text-lg font-medium text-gray-900">{selected.patient?.full_name}</p>
                  <p className="text-sm text-gray-500 flex items-center gap-2 flex-wrap">
                    <span>{selected.patient?.gender === "male" ? "Nam" : selected.patient?.gender === "female" ? "Nữ" : ""}</span>
                    {selected.patient?.user?.phone && (
                      <span className="flex items-center gap-1">
                        <Phone className="w-3 h-3" /> {selected.patient.user.phone}
                      </span>
                    )}
                  </p>
                  <span className={`inline-block text-[11px] font-medium px-2 py-0.5 rounded-full mt-1 ${STATUS_LABEL[selected.status]?.cls}`}>
                    {STATUS_LABEL[selected.status]?.label} · {format(parseISO(selected.scheduled_at), "HH:mm")}
                  </span>
                </div>
              </div>
              <div className="flex flex-wrap gap-2">
                {selected.status === "completed" && selected.medical_record && !selected.medical_record.is_published && (
                  <button
                    onClick={() => publishMutation.mutate(selected.medical_record!.id)}
                    disabled={publishMutation.isPending}
                    className="text-sm font-medium px-3 py-2 rounded-lg bg-primary text-white disabled:opacity-60"
                  >
                    {publishMutation.isPending ? "Đang công bố..." : "Công bố kết quả"}
                  </button>
                )}
                {selected.status === "checked_in" || selected.status === "in_progress" ? (
                  <>
                    <button
                      onClick={() => completeMutation.mutate(selected.id)}
                      disabled={completeMutation.isPending || !selected.medical_record}
                      title={!selected.medical_record ? "Cần lưu hồ sơ bệnh án trước" : undefined}
                      className="flex items-center gap-1.5 text-sm font-medium px-3 py-2 rounded-lg bg-success text-white disabled:opacity-50"
                    >
                      <CheckCircle2 className="w-4 h-4" /> Hoàn thành
                    </button>
                    <button
                      onClick={() => cancelMutation.mutate(selected.id)}
                      disabled={cancelMutation.isPending}
                      className="flex items-center gap-1.5 text-sm font-medium px-3 py-2 rounded-lg border border-danger/30 text-danger"
                    >
                      <XCircle className="w-4 h-4" /> Hủy lịch
                    </button>
                  </>
                ) : selected.status !== "completed" && selected.status !== "cancelled" ? (
                  <button
                    onClick={() => cancelMutation.mutate(selected.id)}
                    disabled={cancelMutation.isPending}
                    className="flex items-center gap-1.5 text-sm font-medium px-3 py-2 rounded-lg border border-danger/30 text-danger"
                  >
                    <XCircle className="w-4 h-4" /> Hủy lịch
                  </button>
                ) : null}
              </div>
            </div>

            <div className="mt-4 pt-4 border-t border-gray-100">
              <p className="text-xs font-semibold text-gray-400 uppercase tracking-wide mb-1.5">Lý do khám</p>
              <p className="text-sm text-gray-700 bg-gray-50 rounded-lg p-3">{selected.patient_note || "Không có ghi chú."}</p>
            </div>
          </div>

          {["checked_in", "in_progress"].includes(selected.status) && !selected.medical_record && (
          <form
            className="bg-white rounded-2xl border border-gray-100 p-5 space-y-4"
            onSubmit={(event) => {
              event.preventDefault();
              medicalRecordMutation.mutate(selected);
            }}
          >
            <div>
              <p className="text-xs font-semibold text-gray-400 uppercase tracking-wide mb-2">Hồ sơ khám bệnh</p>
              <label className="block text-sm font-medium text-gray-700 mb-1">Chẩn đoán *</label>
              <textarea
                required
                rows={2}
                value={diagnosis}
                onChange={(event) => setDiagnosis(event.target.value)}
                className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
                placeholder="Nhập chẩn đoán"
              />
            </div>
            <div>
              <label className="block text-sm font-medium text-gray-700 mb-1">Ghi chú lâm sàng</label>
              <textarea
                rows={3}
                value={clinicalNotes}
                onChange={(event) => setClinicalNotes(event.target.value)}
                className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
                placeholder="Triệu chứng, kết quả thăm khám..."
              />
            </div>
            <div>
              <label className="block text-sm font-medium text-gray-700 mb-1">Phác đồ điều trị</label>
              <textarea
                rows={2}
                value={treatmentPlan}
                onChange={(event) => setTreatmentPlan(event.target.value)}
                className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
                placeholder="Hướng điều trị và lời dặn"
              />
            </div>
            <div>
              <p className="text-sm font-medium text-gray-700 mb-2">Chỉ số sức khỏe khi khám</p>
              <div className="grid sm:grid-cols-2 gap-2">
                <input
                  value={bloodPressure}
                  onChange={(event) => setBloodPressure(event.target.value)}
                  className="rounded-lg border border-gray-200 px-3 py-2 text-sm"
                  placeholder="Huyết áp, ví dụ 120/80"
                  maxLength={20}
                />
                <input
                  type="number"
                  min="1"
                  max="32767"
                  value={heartRate}
                  onChange={(event) => setHeartRate(event.target.value)}
                  className="rounded-lg border border-gray-200 px-3 py-2 text-sm"
                  placeholder="Mạch (lần/phút)"
                />
                <input
                  type="number"
                  min="1"
                  max="100"
                  value={spo2}
                  onChange={(event) => setSpo2(event.target.value)}
                  className="rounded-lg border border-gray-200 px-3 py-2 text-sm"
                  placeholder="SpO₂ (%)"
                />
                <input
                  type="number"
                  min="0.01"
                  max="999.99"
                  step="0.01"
                  value={weightAtVisit}
                  onChange={(event) => setWeightAtVisit(event.target.value)}
                  className="rounded-lg border border-gray-200 px-3 py-2 text-sm"
                  placeholder="Cân nặng khi khám (kg)"
                />
              </div>
            </div>
            <div className="grid sm:grid-cols-2 gap-3">
              <div>
                <label className="block text-sm font-medium text-gray-700 mb-1">Lưu ý</label>
                <textarea
                  rows={2}
                  value={adviceNote}
                  onChange={(event) => setAdviceNote(event.target.value)}
                  className="w-full rounded-lg border border-gray-200 px-3 py-2 text-sm"
                />
              </div>
              <div>
                <label className="block text-sm font-medium text-gray-700 mb-1">Kế hoạch tái khám</label>
                <textarea
                  rows={2}
                  value={followUpNote}
                  onChange={(event) => setFollowUpNote(event.target.value)}
                  className="w-full rounded-lg border border-gray-200 px-3 py-2 text-sm"
                />
              </div>
            </div>
            <div className="space-y-3">
              <div className="flex items-center justify-between">
                <p className="text-sm font-medium text-gray-700">Đơn thuốc (không bắt buộc)</p>
                <button
                  type="button"
                  onClick={() => setPrescriptions((items) => [...items, { ...emptyPrescription }])}
                  className="text-sm font-medium text-primary"
                >
                  + Thêm thuốc
                </button>
              </div>
              {prescriptions.map((item, index) => (
                <div key={index} className="grid sm:grid-cols-2 gap-2 rounded-lg border border-gray-100 p-3">
                  <select
                    value={item.medication_id}
                    onChange={(event) => {
                      const medication = medications?.find((entry) => entry.id === Number(event.target.value));
                      setPrescriptions((items) => items.map((entry, i) => i === index ? {
                        ...entry,
                        medication_id: event.target.value,
                        medication_name: medication?.name ?? "",
                        units_per_dose: "1",
                      } : entry));
                    }}
                    className="rounded-lg border border-gray-200 px-3 py-2 text-sm"
                    disabled={medicationsLoading || medicationsError || (medications?.length ?? 0) === 0}
                  >
                    <option value="">
                      {medicationsLoading ? "Đang tải danh mục thuốc..." : medicationsError ? "Không tải được danh mục thuốc" : "Chọn thuốc trong kho"}
                    </option>
                    {(medications ?? []).map((medication) => (
                      <option key={medication.id} value={medication.id}>
                        {medication.name}{medication.generic_name ? ` (${medication.generic_name})` : ""} · Còn {medication.stock_quantity} {medication.dispensing_unit ?? "đơn vị"}
                      </option>
                    ))}
                  </select>
                  <input
                    value={item.dosage}
                    onChange={(event) => setPrescriptions((items) => items.map((entry, i) => i === index ? { ...entry, dosage: event.target.value } : entry))}
                    className="rounded-lg border border-gray-200 px-3 py-2 text-sm"
                    placeholder="Liều dùng, ví dụ 500 mg"
                  />
                  <select
                    value={item.quantity_mode}
                    onChange={(event) => setPrescriptions((items) => items.map((entry, i) => i === index ? {
                      ...entry,
                      quantity_mode: event.target.value as PrescriptionDraft["quantity_mode"],
                    } : entry))}
                    className="rounded-lg border border-gray-200 px-3 py-2 text-sm"
                    aria-label="Cách tính số lượng thuốc"
                  >
                    <option value="scheduled">Tính theo liều, lần/ngày, số ngày</option>
                    <option value="manual">Nhập tổng lượng phát (chai/tuýp...)</option>
                  </select>
                  {item.quantity_mode === "scheduled" ? (
                    <input
                      type="number"
                      min="0.001"
                      step="0.001"
                      required={!!item.medication_id}
                      value={item.units_per_dose}
                      onChange={(event) => setPrescriptions((items) => items.map((entry, i) => i === index ? { ...entry, units_per_dose: event.target.value } : entry))}
                      className="rounded-lg border border-gray-200 px-3 py-2 text-sm"
                      placeholder={`Số ${medications?.find((medication) => medication.id === Number(item.medication_id))?.dispensing_unit ?? "đơn vị"} mỗi lần`}
                    />
                  ) : (
                    <input
                      type="number"
                      min="0.001"
                      step="0.001"
                      required={!!item.medication_id}
                      value={item.total_quantity}
                      onChange={(event) => setPrescriptions((items) => items.map((entry, i) => i === index ? { ...entry, total_quantity: event.target.value } : entry))}
                      className="rounded-lg border border-gray-200 px-3 py-2 text-sm"
                      placeholder={`Tổng lượng cần phát (${medications?.find((medication) => medication.id === Number(item.medication_id))?.dispensing_unit ?? "đơn vị"})`}
                    />
                  )}
                  {item.quantity_mode === "scheduled" && (
                    <>
                  <input
                    type="number"
                    min="1"
                    max="32767"
                    required={!!item.medication_id}
                    value={item.frequency_per_day}
                    onChange={(event) => setPrescriptions((items) => items.map((entry, i) => i === index ? { ...entry, frequency_per_day: event.target.value } : entry))}
                    className="rounded-lg border border-gray-200 px-3 py-2 text-sm"
                    placeholder="Số lần/ngày"
                  />
                  <input
                    type="number"
                    min="1"
                    max="32767"
                    required={!!item.medication_id}
                    value={item.duration_days}
                    onChange={(event) => setPrescriptions((items) => items.map((entry, i) => i === index ? { ...entry, duration_days: event.target.value } : entry))}
                    className="rounded-lg border border-gray-200 px-3 py-2 text-sm"
                    placeholder="Số ngày dùng"
                  />
                    </>
                  )}
                  <input
                    value={item.instructions}
                    onChange={(event) => setPrescriptions((items) => items.map((entry, i) => i === index ? { ...entry, instructions: event.target.value } : entry))}
                    className="sm:col-span-2 rounded-lg border border-gray-200 px-3 py-2 text-sm"
                    placeholder="Hướng dẫn sử dụng"
                  />
                  {item.medication_id && (
                    <div className="sm:col-span-2 space-y-1 text-xs text-gray-500">
                      {(() => {
                        const medication = medications?.find((entry) => entry.id === Number(item.medication_id));
                        const total = item.quantity_mode === "manual"
                          ? Number(item.total_quantity)
                          : Number(item.units_per_dose) * Number(item.frequency_per_day) * Number(item.duration_days);
                        return (
                          <>
                            <p>
                              {medication?.indication && <span><strong>Công dụng:</strong> {medication.indication}</span>}
                              {medication?.category && <span>{medication?.indication ? " · " : ""}{medication.category}</span>}
                            </p>
                            {medication?.contraindications && <p className="text-amber-700"><strong>Chống chỉ định:</strong> {medication.contraindications}</p>}
                            {medication?.common_side_effects && <p><strong>Tác dụng phụ:</strong> {medication.common_side_effects}</p>}
                            {total > 0 && <p className="font-semibold text-gray-700">Tổng dự kiến: {total} {medication?.dispensing_unit ?? "đơn vị"} (chưa trừ kho)</p>}
                          </>
                        );
                      })()}
                    </div>
                  )}
                  {prescriptions.length > 1 && (
                    <button type="button" onClick={() => setPrescriptions((items) => items.filter((_, i) => i !== index))} className="sm:col-span-2 text-left text-xs text-danger">
                      Xóa thuốc này
                    </button>
                  )}
                </div>
              ))}
              {(livePrescriptionWarnings.length > 0 || prescriptionWarnings.length > 0) && (
                <div role="alert" className="space-y-1 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800">
                  {[...new Set([...livePrescriptionWarnings, ...prescriptionWarnings])].map((warning) => (
                    <p key={warning}>• {warning}</p>
                  ))}
                  <p className="pt-1 text-xs">Đơn kê chưa trừ kho. Thuốc chỉ bị trừ khi admin/lễ tân xác nhận đã phát.</p>
                </div>
              )}
              {medicationsError && (
                <p role="alert" className="text-sm text-danger">Không thể tải danh mục thuốc trong kho. Vui lòng thử tải lại trang trước khi kê đơn.</p>
              )}
              {!medicationsLoading && !medicationsError && medications?.length === 0 && (
                <p className="text-sm text-amber-700">Hiện không có thuốc còn tồn kho trong danh mục để kê đơn.</p>
              )}
            </div>
            {medicalRecordMutation.isError && (
              <p role="alert" className="text-sm text-danger">
                {isAxiosError<{ error?: string }>(medicalRecordMutation.error)
                  ? medicalRecordMutation.error.response?.data?.error ?? "Không thể lưu hồ sơ bệnh án. Vui lòng thử lại."
                  : "Không thể lưu hồ sơ bệnh án. Vui lòng thử lại."}
              </p>
            )}
            <button
              type="submit"
              disabled={medicalRecordMutation.isPending}
              className="flex items-center gap-2 bg-primary text-white text-sm font-medium px-4 py-2 rounded-lg disabled:opacity-60"
            >
              {medicalRecordMutation.isPending && <Loader2 className="w-3.5 h-3.5 animate-spin" />}
              Lưu hồ sơ bệnh án
            </button>
          </form>
          )}

          {selected.medical_record && (
            <>
            {prescriptionWarnings.length > 0 && (
              <div role="alert" className="space-y-1 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800">
                {prescriptionWarnings.map((warning) => <p key={warning}>• {warning}</p>)}
              </div>
            )}
            <div className="bg-white rounded-2xl border border-success/20 p-5">
              <p className="text-xs font-semibold text-success uppercase tracking-wide mb-2">Hồ sơ bệnh án đã lưu</p>
              <p className="text-sm text-gray-700"><strong>Chẩn đoán:</strong> {selected.medical_record.diagnosis}</p>
              {selected.medical_record.clinical_notes && <p className="text-sm text-gray-700 mt-1"><strong>Ghi chú lâm sàng:</strong> {selected.medical_record.clinical_notes}</p>}
              {selected.medical_record.treatment_plan && <p className="text-sm text-gray-700 mt-1"><strong>Điều trị:</strong> {selected.medical_record.treatment_plan}</p>}
              {selected.medical_record.advice_note && <p className="text-sm text-gray-700 mt-1"><strong>Lời dặn:</strong> {selected.medical_record.advice_note}</p>}
              {selected.medical_record.follow_up_note && <p className="text-sm text-gray-700 mt-1"><strong>Tái khám:</strong> {selected.medical_record.follow_up_note}</p>}
              {(selected.medical_record.blood_pressure || selected.medical_record.heart_rate || selected.medical_record.spo2 || selected.medical_record.weight_at_visit) && (
                <p className="text-sm text-gray-700 mt-1">
                  <strong>Chỉ số:</strong> {[
                    selected.medical_record.blood_pressure && `HA ${selected.medical_record.blood_pressure}`,
                    selected.medical_record.heart_rate && `Mạch ${selected.medical_record.heart_rate} lần/phút`,
                    selected.medical_record.spo2 && `SpO₂ ${selected.medical_record.spo2}%`,
                    selected.medical_record.weight_at_visit && `${selected.medical_record.weight_at_visit} kg`,
                  ].filter(Boolean).join(" · ")}
                </p>
              )}
              {selected.medical_record.prescriptions?.flatMap((prescription) => prescription.prescription_items ?? []).length ? (
                <div className="mt-3">
                  <p className="text-sm font-semibold text-gray-700">Đơn thuốc</p>
                  <div className="mt-2 space-y-2">
                    {selected.medical_record.prescriptions.flatMap((prescription) => prescription.prescription_items ?? []).map((item) => (
                      <div key={item.id} className="rounded-lg bg-gray-50 px-3 py-2 text-sm text-gray-700">
                        <p className="font-medium">{item.medication_name}{item.dosage ? ` · ${item.dosage}` : ""}</p>
                        <p className="mt-0.5 text-xs text-gray-500">
                          {[
                            item.frequency_per_day && `${item.units_per_dose ?? 1} ${item.medication?.dispensing_unit ?? "đơn vị"}/lần × ${item.frequency_per_day} lần/ngày`,
                            item.duration_days && `${item.duration_days} ngày`,
                            item.total_quantity && `Tổng ${item.total_quantity} ${item.medication?.dispensing_unit ?? "đơn vị"}`,
                            item.instructions,
                          ].filter(Boolean).join(" · ") || "Chưa có hướng dẫn sử dụng"}
                        </p>
                        {item.medication?.indication && <p className="mt-1 text-xs text-gray-600">Công dụng: {item.medication.indication}</p>}
                      </div>
                    ))}
                  </div>
                </div>
              ) : (
                <p className="mt-2 text-sm text-gray-500">Hồ sơ này chưa có thuốc kê đơn.</p>
              )}
            </div>
            </>
          )}

          {completeMutation.isError && <p role="alert" className="text-sm text-danger">Không thể hoàn thành lịch khám. Hãy lưu hồ sơ bệnh án trước.</p>}
          {publishMutation.isError && <p role="alert" className="text-sm text-danger">Không thể công bố kết quả. Vui lòng thử lại.</p>}
          {selected.medical_record?.is_published && <p className="text-sm text-success">Kết quả đã được công bố cho bệnh nhân.</p>}

          <div className="bg-white rounded-2xl border border-gray-100 p-5">
            <p className="text-xs font-semibold text-gray-400 uppercase tracking-wide mb-3">Hồ sơ bệnh nhân</p>
            <div className="grid grid-cols-2 gap-3">
              <InfoBox label="Nhóm máu" value={selected.patient?.blood_type || "—"} />
              <InfoBox label="Dị ứng" value={selected.patient?.patient_allergies?.map((a) => a.allergen).join(", ") || "Không có"} />
              <InfoBox label="Bệnh mãn tính" value={selected.patient?.patient_medical_history?.map((h) => h.condition_name).join(", ") || "Không có"} />
              <InfoBox label="Thuốc đang dùng" value={selected.patient?.patient_medications?.map((m) => m.medication_name).join(", ") || "Không có"} />
            </div>
          </div>

          <div className="bg-white rounded-2xl border border-gray-100 p-5">
            <p className="text-xs font-semibold text-gray-400 uppercase tracking-wide mb-2">Ghi chú của bác sĩ</p>
            <textarea
              rows={3}
              value={note}
              onChange={(e) => setNote(e.target.value)}
              placeholder="Ghi chú nhanh trong lúc khám..."
              className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
            />
            <button
              onClick={() => noteMutation.mutate(selected.id)}
              disabled={noteMutation.isPending}
              className="mt-2 flex items-center gap-2 bg-primary text-white text-sm font-medium px-4 py-2 rounded-lg disabled:opacity-60"
            >
              {noteMutation.isPending && <Loader2 className="w-3.5 h-3.5 animate-spin" />}
              Lưu ghi chú
            </button>
          </div>
        </div>
      )}
    </div>
  );
}

function getQueueErrorMessage(error: unknown): string {
  if (!isAxiosError<{ error?: unknown }>(error)) {
    return "Không thể hoàn tất thao tác hàng đợi.";
  }

  const message = error.response?.data?.error;
  if (typeof message === "string" && message.trim()) return message;

  switch (error.response?.status) {
    case 401:
      return "Phiên đăng nhập không hợp lệ hoặc đã hết hạn. Vui lòng đăng nhập lại.";
    case 403:
      return "Tài khoản hiện không có quyền truy cập hoặc tiếp nhận hàng đợi này.";
    case 409:
      return "Trạng thái hàng đợi đã thay đổi hoặc đang có Encounter hoạt động. Hãy làm mới hàng đợi.";
    default:
      return "Không thể tải hoặc cập nhật hàng đợi.";
  }
}

function queueOutcomeIsRolledBack(error: unknown): boolean {
  return isAxiosError<{ transaction_outcome?: unknown }>(error)
    && error.response?.data?.transaction_outcome === "ROLLED_BACK";
}

function queueOutcomeIsUncertain(error: unknown): boolean {
  if (!isAxiosError<{ transaction_outcome?: unknown }>(error) || !error.response) return true;
  const outcome = error.response.data?.transaction_outcome;
  if (outcome === "ROLLED_BACK") return false;
  if (outcome !== undefined) return true;
  return error.response.status >= 500;
}

function InfoBox({ label, value }: { label: string; value: string }) {
  return (
    <div className="bg-gray-50 rounded-lg p-3">
      <p className="text-[10px] text-gray-400 uppercase tracking-wide">{label}</p>
      <p className="text-sm font-medium text-gray-800 mt-0.5">{value}</p>
    </div>
  );
}

function SummaryCard({
  icon: Icon,
  label,
  value,
  tone,
}: {
  icon: LucideIcon;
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
      <div className={`flex h-12 w-12 shrink-0 items-center justify-center rounded-xl ${tones[tone]}`}>
        <Icon className="h-5 w-5" />
      </div>
      <div>
        <p className="text-2xl font-semibold text-gray-900">{value}</p>
        <p className="mt-0.5 text-sm text-gray-500">{label}</p>
      </div>
    </div>
  );
}