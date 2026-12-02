import axios from "axios";
import { useMemo, useState, type FormEvent } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { format, isValid, parseISO } from "date-fns";
import { CalendarCheck, CheckCircle2, LoaderCircle, Search, Stethoscope, UserRoundPlus, X } from "lucide-react";
import { api, postWithStableIdempotencyKey } from "../../services/api";
import { getApiErrorMessage } from "../../utils/apiError";
import PatientCreateDialog from "./PatientCreateDialog";
import type { ReceptionPatient } from "./patientDtos";

type LateArrivalDisposition =
  | "accept_now"
  | "doctor_confirmed"
  | "defer_to_end_of_day"
  | "move_to_queue_tail"
  | "reschedule";

interface AppointmentOption {
  id: number;
  scheduledAt: string;
  status: "confirmed" | "late";
  cancellationPending: boolean;
  patientName: string;
  patientCode: string;
  patientDateOfBirth: string | null;
  patientPhone: string | null;
  doctorName: string;
  specialtyName: string;
}

interface PatientOption {
  id: number;
  patientCode: string;
  fullName: string;
  dateOfBirth: string | null;
  gender: "male" | "female" | "other" | null;
  phone: string;
  hasAccount: boolean;
}

interface DoctorOption {
  id: number;
  name: string;
  specialtyId: number | null;
  specialtyName: string;
}

interface QueueResult {
  id: number;
  doctor_id: number;
  queue_number: number;
  room_snapshot: string;
  status: string;
}

interface LateArrivalAssessment {
  band: string;
  allowedDispositions: LateArrivalDisposition[];
  rescheduleRecommended?: boolean;
}

interface ReceptionIntakePanelProps {
  appointments: unknown[];
  appointmentsLoading: boolean;
  doctors: unknown[];
  doctorsLoading: boolean;
  doctorError: string | null;
  queueUnverified: boolean;
  onRetryDoctors: () => void;
  onIntakeCompleted: () => Promise<boolean>;
}

const DISPOSITION_LABEL: Record<LateArrivalDisposition, string> = {
  accept_now: "Tiếp nhận theo ngưỡng đến muộn đầu tiên",
  doctor_confirmed: "Bác sĩ phụ trách đã xác nhận",
  defer_to_end_of_day: "Hoãn xử lý đến cuối ngày",
  move_to_queue_tail: "Chuyển xuống cuối hàng đợi",
  reschedule: "Ghi nhận đề xuất đổi lịch (không tạo lượt khám)",
};

const LATE_DISPOSITIONS: LateArrivalDisposition[] = [
  "accept_now",
  "doctor_confirmed",
  "defer_to_end_of_day",
  "move_to_queue_tail",
  "reschedule",
];

function isLateArrivalDisposition(value: unknown): value is LateArrivalDisposition {
  return LATE_DISPOSITIONS.some((disposition) => disposition === value);
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === "object" && value !== null && !Array.isArray(value);
}

function nestedRecord(value: unknown): Record<string, unknown> | null {
  return isRecord(value) ? value : null;
}

function text(value: unknown): string {
  return typeof value === "string" ? value.trim() : "";
}

function parseAppointment(value: unknown): AppointmentOption | null {
  const appointment = nestedRecord(value);
  const patient = nestedRecord(appointment?.patient);
  const doctor = nestedRecord(appointment?.doctor);
  const profile = nestedRecord(doctor?.doctor_profile);
  const specialty = nestedRecord(appointment?.specialty) ?? nestedRecord(doctor?.specialty);
  const patientProfile = nestedRecord(patient?.user);
  const status = appointment?.status;

  if (!appointment
    || !Number.isSafeInteger(appointment.id)
    || typeof appointment.scheduled_at !== "string"
    || (status !== "confirmed" && status !== "late")
    || !patient
    || !doctor
    || !Number.isSafeInteger(doctor.id)
    || !text(patient.full_name)) {
    return null;
  }

  return {
    id: Number(appointment.id),
    scheduledAt: appointment.scheduled_at,
    status,
    cancellationPending: appointment.cancellation_requested_at !== null
      && appointment.cancellation_requested_at !== undefined,
    patientName: text(patient.full_name),
    patientCode: text(patient.patient_code),
    patientDateOfBirth: typeof patient.date_of_birth === "string" && patient.date_of_birth.length >= 10
      ? patient.date_of_birth.slice(0, 10)
      : null,
    patientPhone: text(patient.contact_phone) || text(patientProfile?.phone) || null,
    doctorName: text(profile?.display_name) || `Bác sĩ #${Number(doctor.id)}`,
    specialtyName: text(specialty?.name),
  };
}

function parsePatientResults(value: unknown): PatientOption[] {
  const response = nestedRecord(value);
  if (!Array.isArray(response?.patients)) {
    throw new Error("API tìm kiếm bệnh nhân trả về dữ liệu không đúng định dạng.");
  }

  return response.patients.map((item): PatientOption => {
    const patient = nestedRecord(item);
    const user = nestedRecord(patient?.user);
    if (!patient
      || !user
      || !Number.isSafeInteger(patient.id)
      || typeof patient.full_name !== "string"
      || typeof patient.patient_code !== "string"
      || (patient.date_of_birth !== null && typeof patient.date_of_birth !== "string")
      || (patient.gender !== null && patient.gender !== "male" && patient.gender !== "female" && patient.gender !== "other")
      || (patient.contact_phone !== null && typeof patient.contact_phone !== "string")
      || typeof user.has_account !== "boolean"
      || (user.phone !== null && typeof user.phone !== "string")) {
      throw new Error("API tìm kiếm bệnh nhân trả về dữ liệu không đúng định dạng.");
    }
    return {
      id: Number(patient.id),
      patientCode: patient.patient_code,
      fullName: patient.full_name,
      dateOfBirth: typeof patient.date_of_birth === "string" ? patient.date_of_birth.slice(0, 10) : null,
      gender: patient.gender,
      phone: text(patient.contact_phone) || text(user.phone),
      hasAccount: user.has_account,
    };
  });
}

function parseDoctors(value: unknown): DoctorOption[] {
  const response = nestedRecord(value);
  if (!Array.isArray(response?.doctors)) {
    throw new Error("API danh sách bác sĩ trả về dữ liệu không đúng định dạng.");
  }

  return response.doctors.flatMap((item): DoctorOption[] => {
    const doctor = nestedRecord(item);
    const profile = nestedRecord(doctor?.doctor_profile);
    const specialty = nestedRecord(doctor?.specialty);
    if (!doctor
      || !Number.isSafeInteger(doctor.id)
      || (doctor.employment_status !== undefined && doctor.employment_status !== "active")) {
      return [];
    }
    return [{
      id: Number(doctor.id),
      name: text(profile?.display_name) || `Bác sĩ #${Number(doctor.id)}`,
      specialtyId: Number.isSafeInteger(doctor.primary_specialty_id)
        ? Number(doctor.primary_specialty_id)
        : null,
      specialtyName: text(specialty?.name),
    }];
  });
}

function parseQueueResult(value: unknown): QueueResult | null {
  const entry = nestedRecord(value);
  if (!entry
    || !Number.isSafeInteger(entry.id)
    || !Number.isSafeInteger(entry.doctor_id)
    || !Number.isSafeInteger(entry.queue_number)
    || typeof entry.room_snapshot !== "string"
    || typeof entry.status !== "string") {
    return null;
  }
  return {
    id: Number(entry.id),
    doctor_id: Number(entry.doctor_id),
    queue_number: Number(entry.queue_number),
    room_snapshot: entry.room_snapshot,
    status: entry.status,
  };
}

function parseLateAssessment(value: unknown): LateArrivalAssessment | null {
  const payload = nestedRecord(value);
  const assessment = nestedRecord(payload?.late_arrival_assessment);
  const allowed = assessment?.allowed_dispositions;
  if (!assessment
    || typeof assessment.band !== "string"
    || !Array.isArray(allowed)
    || !allowed.every(isLateArrivalDisposition)) {
    return null;
  }
  return {
    band: assessment.band,
    allowedDispositions: allowed,
  };
}

function formatAppointmentTime(value: string): string {
  const parsed = parseISO(value);
  return isValid(parsed) ? format(parsed, "HH:mm") : "Giờ hẹn không hợp lệ";
}

function formatAppointmentDate(value: string): string {
  const parsed = parseISO(value);
  return isValid(parsed) ? format(parsed, "dd/MM/yyyy") : "Ngày hẹn không hợp lệ";
}

function describeQueueResult(entry: QueueResult, doctor: DoctorOption | undefined): string {
  const room = entry.room_snapshot ? ` · Phòng ${entry.room_snapshot}` : "";
  const doctorName = doctor?.name ?? `Bác sĩ #${entry.doctor_id}`;
  return `Đã xếp lượt #${entry.queue_number} · ${doctorName}${room}.`;
}

export default function ReceptionIntakePanel({
  appointments,
  appointmentsLoading,
  doctors,
  doctorsLoading,
  doctorError,
  queueUnverified,
  onRetryDoctors,
  onIntakeCompleted,
}: ReceptionIntakePanelProps) {
  const queryClient = useQueryClient();
  const [appointmentSearch, setAppointmentSearch] = useState("");
  const [selectedAppointmentId, setSelectedAppointmentId] = useState<number | null>(null);
  const [lateAssessment, setLateAssessment] = useState<LateArrivalAssessment | null>(null);
  const [lateDisposition, setLateDisposition] = useState<LateArrivalDisposition | "">("");
  const [lateReason, setLateReason] = useState("");
  const [appointmentError, setAppointmentError] = useState<string | null>(null);
  const [appointmentSuccess, setAppointmentSuccess] = useState<string | null>(null);
  const [appointmentNotice, setAppointmentNotice] = useState<string | null>(null);
  const [appointmentIdentityConfirmed, setAppointmentIdentityConfirmed] = useState(false);
  const [processedAppointmentIds, setProcessedAppointmentIds] = useState<number[]>([]);
  const [rescheduleRecommendedAppointmentIds, setRescheduleRecommendedAppointmentIds] = useState<number[]>([]);
  const [walkInSearch, setWalkInSearch] = useState("");
  const [selectedPatient, setSelectedPatient] = useState<PatientOption | null>(null);
  const [walkInIdentityConfirmed, setWalkInIdentityConfirmed] = useState(false);
  const [specialtyId, setSpecialtyId] = useState("");
  const [doctorId, setDoctorId] = useState("");
  const [walkInError, setWalkInError] = useState<string | null>(null);
  const [walkInSuccess, setWalkInSuccess] = useState<string | null>(null);
  const [createPatientOpen, setCreatePatientOpen] = useState(false);

  const appointmentOptions = useMemo(
    () => appointments.map(parseAppointment).filter((item): item is AppointmentOption => item !== null),
    [appointments]
  );
  const availableAppointments = appointmentOptions.filter((appointment) => {
    if (appointment.cancellationPending || processedAppointmentIds.includes(appointment.id)) return false;
    const search = appointmentSearch.trim().toLocaleLowerCase();
    return !search || [
      appointment.patientName,
      appointment.patientCode,
      appointment.doctorName,
      appointment.specialtyName,
    ].some((value) => value.toLocaleLowerCase().includes(search));
  });
  const doctorOptions = useMemo(() => parseDoctors({ doctors }), [doctors]);
  const specialties = useMemo(() => {
    const unique = new Map<number, string>();
    doctorOptions.forEach((doctor) => {
      if (doctor.specialtyId !== null && doctor.specialtyName) {
        unique.set(doctor.specialtyId, doctor.specialtyName);
      }
    });
    return Array.from(unique, ([id, name]) => ({ id, name }))
      .sort((left, right) => left.name.localeCompare(right.name, "vi"));
  }, [doctorOptions]);
  const filteredDoctors = doctorOptions.filter((doctor) =>
    !specialtyId || doctor.specialtyId === Number(specialtyId));
  const selectedAppointment = appointmentOptions.find(({ id }) => id === selectedAppointmentId) ?? null;
  const patientSearchQuery = useQuery({
    queryKey: ["reception", "walk-in-patient-search", walkInSearch.trim()],
    queryFn: async () => {
      const { data } = await api.post<unknown>("/admin/patients/search", {
        query: walkInSearch.trim(),
        page: 1,
        limit: 25,
      });
      return parsePatientResults(data);
    },
    enabled: !selectedPatient && walkInSearch.trim().length >= 2,
    retry: false,
  });

  const checkInMutation = useMutation({
    mutationFn: async (appointmentId: number) => {
      const body: {
        appointment_id: number;
        late_arrival_disposition?: LateArrivalDisposition;
        late_arrival_reason?: string;
      } = { appointment_id: appointmentId };
      if (lateAssessment && lateDisposition) {
        body.late_arrival_disposition = lateDisposition;
        body.late_arrival_reason = lateReason.trim();
      }
      return postWithStableIdempotencyKey<unknown>(
        "/admin/operations/check-ins",
        body,
        `reception-check-in-${appointmentId}`
      );
    },
    retry: false,
    onSuccess: async ({ data, status }, appointmentId) => {
      const response = nestedRecord(data);
      if (
        status === 202
        && response?.status === "deferred_recorded"
        && response.disposition === "defer_to_end_of_day"
        && response.appointment_status_unchanged === true
        && response.check_in_created === false
        && response.queue_entry_created === false
      ) {
        setLateDisposition("");
        setLateReason("");
        setAppointmentNotice(
          "Đã ghi nhận hoãn xử lý đến cuối ngày. Lịch hẹn vẫn giữ nguyên trạng thái; chưa tạo check-in và chưa cấp số queue. Cuối ngày, lễ tân sẽ chủ động kiểm tra khả năng tiếp nhận hoặc đổi lịch."
        );
        setAppointmentSuccess(null);
        setAppointmentError(null);
        return;
      }
      if (status === 202
        && response?.status === "recommendation_recorded"
        && response.appointment_status_unchanged === true) {
        setRescheduleRecommendedAppointmentIds((current) => current.includes(appointmentId)
          ? current
          : [...current, appointmentId]);
        setLateAssessment((current) => current
          ? { ...current, rescheduleRecommended: true }
          : current);
        setLateDisposition("");
        setAppointmentNotice("Đã ghi nhận đề xuất đổi lịch. Đây chưa phải check-in: lịch vẫn chưa đổi trạng thái và chưa có số queue. Lịch hẹn vẫn được giữ để chọn một phương án tiếp nhận cuối cùng nếu bệnh nhân tiếp tục khám.");
        setAppointmentSuccess(null);
        return;
      }

      const entry = status === 200 || status === 201
        ? parseQueueResult(response?.queue_entry)
        : null;
      if (!entry) {
        setAppointmentError("Máy chủ đã phản hồi nhưng kết quả check-in không đúng định dạng. Hãy tải lại hàng đợi để xác minh trước khi gửi lại.");
        await queryClient.invalidateQueries({ queryKey: ["reception", "dashboard"] });
        return;
      }
      const doctor = doctorOptions.find(({ id }) => id === entry.doctor_id);
      setAppointmentSuccess(`${status === 200 ? "Lượt đã được tiếp nhận trước đó. " : ""}${describeQueueResult(entry, doctor)}`);
      setProcessedAppointmentIds((current) => current.includes(appointmentId)
        ? current
        : [...current, appointmentId]);
      setSelectedAppointmentId(null);
      setLateAssessment(null);
      setLateDisposition("");
      setLateReason("");
      setAppointmentNotice(null);
      setAppointmentError(null);
      if (!await onIntakeCompleted()) {
        setAppointmentSuccess((current) => `${current ?? ""} Chưa tải lại được hàng đợi; hãy làm mới để xác minh.`);
      }
    },
    onError: async (error: unknown, appointmentId) => {
      const assessment = axios.isAxiosError(error)
        ? parseLateAssessment(error.response?.data)
        : null;
      if (assessment) {
        setLateAssessment({
          ...assessment,
          rescheduleRecommended: rescheduleRecommendedAppointmentIds.includes(appointmentId),
        });
        setLateDisposition("");
        setLateReason("");
        setAppointmentError(null);
        return;
      }
      setAppointmentError(getApiErrorMessage(error, "Không thể check-in lịch hẹn. Hãy tải lại lịch và thử lại."));
      if (axios.isAxiosError(error)
        && (error.response?.status === 409 || !error.response || error.response.status >= 500)) {
        if (!await onIntakeCompleted()) {
          setAppointmentError((current) => `${current ?? ""} Chưa xác minh được hàng đợi mới; thao tác tiếp nhận tiếp tục bị khóa.`);
        }
      }
    },
  });

  const walkInMutation = useMutation({
    mutationFn: async () => {
      if (!selectedPatient || !doctorId) {
        throw new Error("Hãy chọn bệnh nhân và bác sĩ trước khi xác nhận.");
      }
      return postWithStableIdempotencyKey<unknown>(
        "/admin/operations/walk-ins",
        { patient_id: selectedPatient.id, doctor_id: Number(doctorId) },
        `reception-walk-in-${selectedPatient.id}`
      );
    },
    retry: false,
    onSuccess: async ({ data, status }) => {
      const response = nestedRecord(data);
      const entry = status === 200 || status === 201
        ? parseQueueResult(response?.queue_entry)
        : null;
      if (!entry) {
        setWalkInError("Máy chủ đã phản hồi nhưng kết quả tiếp nhận không đúng định dạng. Hãy tải lại hàng đợi để xác minh trước khi gửi lại.");
        await queryClient.invalidateQueries({ queryKey: ["reception", "dashboard"] });
        return;
      }
      const selectedDoctor = doctorOptions.find(({ id }) => id === entry.doctor_id);
      setWalkInSuccess(`${selectedPatient?.fullName ?? "Bệnh nhân"}: ${status === 200 ? "Lượt đã được tiếp nhận trước đó. " : ""}${describeQueueResult(entry, selectedDoctor)}`);
      setWalkInError(null);
      setSelectedPatient(null);
      setWalkInSearch("");
      setDoctorId("");
      if (!await onIntakeCompleted()) {
        setWalkInSuccess((current) => `${current ?? ""} Chưa tải lại được hàng đợi; hãy làm mới để xác minh.`);
      }
    },
    onError: async (error: unknown) => {
      setWalkInError(getApiErrorMessage(error, "Không thể tạo lượt walk-in. Hãy kiểm tra trạng thái hàng đợi trước khi thử lại."));
      if (axios.isAxiosError(error)
        && (error.response?.status === 409 || !error.response || error.response.status >= 500)) {
        if (!await onIntakeCompleted()) {
          setWalkInError((current) => `${current ?? ""} Chưa xác minh được hàng đợi mới; thao tác tiếp nhận tiếp tục bị khóa.`);
        }
      }
    },
  });

  function chooseAppointment(appointment: AppointmentOption) {
    setSelectedAppointmentId(appointment.id);
    setLateAssessment(null);
    setLateDisposition("");
    setLateReason("");
    setAppointmentIdentityConfirmed(false);
    setAppointmentError(null);
    setAppointmentSuccess(null);
    setAppointmentNotice(null);
  }

  function submitCheckIn(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (selectedAppointmentId === null) return;
    if (!appointmentIdentityConfirmed) {
      setAppointmentError("Cần xác nhận đã đối chiếu họ tên, ngày sinh và mã hồ sơ bệnh nhân.");
      return;
    }
    if (lateAssessment
      && (!lateDisposition
        || !lateReason.trim()
        || lateReason.trim().length > 500
        || !lateAssessment.allowedDispositions.includes(lateDisposition))) {
      setAppointmentError("Chọn phương án đến muộn được hệ thống cho phép và nhập lý do không quá 500 ký tự.");
      return;
    }
    setAppointmentError(null);
    checkInMutation.mutate(selectedAppointmentId);
  }

  function submitWalkIn(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setWalkInError(null);
    walkInMutation.mutate();
  }

  function handleCreatedPatient(patient: ReceptionPatient) {
    setSelectedPatient({
      id: patient.id,
      patientCode: patient.patient_code,
      fullName: patient.full_name,
      dateOfBirth: patient.date_of_birth,
      gender: patient.gender,
      phone: patient.contact_phone ?? patient.user.phone ?? "",
      hasAccount: patient.user.has_account,
    });
    setWalkInIdentityConfirmed(false);
    setWalkInSearch("");
    setCreatePatientOpen(false);
    setWalkInError(null);
    void queryClient.invalidateQueries({ queryKey: ["reception", "walk-in-patient-search"] });
  }

  return (
    <>
      <section className="grid gap-4 xl:grid-cols-2" aria-label="Tiếp nhận bệnh nhân">
        {queueUnverified && (
          <p className="xl:col-span-2 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900" role="status">
            Hàng đợi đang hiển thị dữ liệu gần nhất nhưng chưa xác minh được lần làm mới. Hãy tải lại Dashboard trước khi tiếp nhận thêm lượt.
          </p>
        )}
        <div className="rounded-2xl border border-gray-100 bg-white p-5 sm:p-6">
          <div className="flex items-start gap-3">
            <CalendarCheck className="mt-0.5 h-5 w-5 shrink-0 text-primary" aria-hidden="true" />
            <div>
              <h2 className="font-semibold text-gray-900">Check-in lịch hẹn</h2>
              <p className="mt-1 text-sm text-gray-500">Chỉ hiển thị lịch hôm nay còn đủ điều kiện tiếp nhận.</p>
            </div>
          </div>
          <label className="mt-4 block text-sm font-medium text-gray-700">
            Tìm theo bệnh nhân, mã hồ sơ hoặc bác sĩ
            <span className="relative mt-1 block">
              <Search className="absolute left-3 top-2.5 h-4 w-4 text-gray-400" aria-hidden="true" />
              <input
                value={appointmentSearch}
                onChange={(event) => setAppointmentSearch(event.target.value)}
                disabled={checkInMutation.isPending || queueUnverified}
                className="w-full rounded-lg border border-gray-200 py-2 pl-9 pr-3 text-sm"
                placeholder="Nhập từ khóa"
              />
            </span>
          </label>

          {appointmentsLoading ? (
            <p className="mt-4 inline-flex items-center gap-2 text-sm text-gray-500" role="status">
              <LoaderCircle className="h-4 w-4 animate-spin" /> Đang tải lịch hẹn...
            </p>
          ) : appointmentOptions.length === 0 ? (
            <p className="mt-4 rounded-lg bg-gray-50 px-3 py-4 text-sm text-gray-500">Không có lịch hẹn trong ngày.</p>
          ) : availableAppointments.length === 0 ? (
            <p className="mt-4 rounded-lg bg-gray-50 px-3 py-4 text-sm text-gray-500">Không tìm thấy lịch hẹn đủ điều kiện.</p>
          ) : (
            <ul className="mt-4 max-h-64 space-y-2 overflow-y-auto" aria-label="Lịch hẹn có thể check-in">
              {availableAppointments.map((appointment) => (
                <li key={appointment.id}>
                  <button
                    type="button"
                    onClick={() => chooseAppointment(appointment)}
                    disabled={checkInMutation.isPending || queueUnverified}
                    aria-pressed={selectedAppointmentId === appointment.id}
                    className={`w-full rounded-xl border p-3 text-left transition ${
                      selectedAppointmentId === appointment.id
                        ? "border-primary bg-primary/5"
                        : "border-gray-100 hover:border-gray-300"
                    }`}
                  >
                    <span className="flex flex-wrap items-start justify-between gap-2">
                      <span>
                        <span className="block font-medium text-gray-900">{appointment.patientName}</span>
                        <span className="mt-1 block text-xs text-gray-500">
                          {appointment.patientCode || `Lịch hẹn #${appointment.id}`} · {formatAppointmentDate(appointment.scheduledAt)} {formatAppointmentTime(appointment.scheduledAt)}
                        </span>
                        <span className="mt-1 block text-xs text-gray-500">
                          {appointment.doctorName}{appointment.specialtyName ? ` · ${appointment.specialtyName}` : ""}
                        </span>
                      </span>
                      <span className="rounded-full bg-blue-50 px-2.5 py-1 text-xs font-medium text-blue-700">
                        {appointment.status === "late" ? "Đến muộn" : "Đã xác nhận"}
                      </span>
                    </span>
                  </button>
                </li>
              ))}
            </ul>
          )}

          {selectedAppointment && (
            <form onSubmit={submitCheckIn} className="mt-4 space-y-3 rounded-xl border border-primary/20 bg-primary/5 p-4">
              <div>
                <p className="font-medium text-gray-900">Xác nhận bệnh nhân đã đến</p>
                <p className="mt-1 text-sm text-gray-600">
                  {selectedAppointment.patientName} · {formatAppointmentDate(selectedAppointment.scheduledAt)} {formatAppointmentTime(selectedAppointment.scheduledAt)}
                </p>
                <p className="text-sm text-gray-600">
                  {selectedAppointment.doctorName}{selectedAppointment.specialtyName ? ` · ${selectedAppointment.specialtyName}` : ""}
                </p>
                <dl className="mt-2 grid gap-1 text-sm text-gray-600">
                  <div className="flex gap-2"><dt>Ngày sinh:</dt><dd>{selectedAppointment.patientDateOfBirth ?? "Chưa có dữ liệu"}</dd></div>
                  <div className="flex gap-2"><dt>Mã hồ sơ:</dt><dd>{selectedAppointment.patientCode || "Chưa có dữ liệu"}</dd></div>
                  {selectedAppointment.patientPhone && (
                    <div className="flex gap-2"><dt>Điện thoại:</dt><dd>{selectedAppointment.patientPhone}</dd></div>
                  )}
                </dl>
              </div>
              <label className="flex items-start gap-2 text-sm text-gray-800">
                <input
                  type="checkbox"
                  checked={appointmentIdentityConfirmed}
                  onChange={(event) => setAppointmentIdentityConfirmed(event.target.checked)}
                  disabled={!selectedAppointment.patientDateOfBirth || !selectedAppointment.patientCode}
                  className="mt-0.5"
                />
                Tôi đã đối chiếu họ tên đầy đủ, ngày sinh và mã hồ sơ với bệnh nhân.
              </label>
              {(!selectedAppointment.patientDateOfBirth || !selectedAppointment.patientCode) && (
                <p className="text-sm text-amber-800" role="status">
                  Lịch hẹn thiếu ngày sinh hoặc mã hồ sơ để xác minh. Hãy tra cứu hồ sơ bệnh nhân trước khi check-in.
                </p>
              )}
              {lateAssessment && (
                <div className="space-y-3 rounded-lg bg-white p-3">
                  <p className="text-sm text-amber-800">
                    Hệ thống yêu cầu chọn phương án đến muộn ({lateAssessment.band}). Lý do bắt buộc; phương án cần xác nhận của bác sĩ sẽ chỉ thành công khi xác nhận đó đã có.
                  </p>
                  <label className="block text-sm font-medium text-gray-700">
                    Phương án
                    <select
                      required
                      value={lateDisposition}
                      onChange={(event) => setLateDisposition(
                        isLateArrivalDisposition(event.target.value) ? event.target.value : ""
                      )}
                      className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2"
                    >
                      <option value="">Chọn phương án được phép</option>
                      {lateAssessment.allowedDispositions
                        .filter((disposition) => !(
                          lateAssessment.rescheduleRecommended && disposition === "reschedule"
                        ))
                        .map((disposition) => (
                          <option key={disposition} value={disposition}>{DISPOSITION_LABEL[disposition]}</option>
                        ))}
                    </select>
                  </label>
                  <label className="block text-sm font-medium text-gray-700">
                    Lý do
                    <textarea
                      required
                      maxLength={500}
                      rows={2}
                      value={lateReason}
                      onChange={(event) => setLateReason(event.target.value)}
                      className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2"
                    />
                    <span className="mt-1 block text-xs font-normal text-gray-500">{lateReason.length}/500 ký tự</span>
                  </label>
                </div>
              )}
              {appointmentError && <p className="text-sm text-danger" role="alert">{appointmentError}</p>}
              <div className="flex flex-wrap justify-end gap-2">
                <button
                  type="button"
                  onClick={() => {
                    if (!checkInMutation.isPending) {
                      setSelectedAppointmentId(null);
                      setLateAssessment(null);
                      setAppointmentError(null);
                    }
                  }}
                  disabled={checkInMutation.isPending}
                  className="rounded-lg border border-gray-200 px-3 py-2 text-sm text-gray-700 disabled:opacity-50"
                >
                  Hủy
                </button>
                <button
                  type="submit"
                  disabled={checkInMutation.isPending || queueUnverified || !appointmentIdentityConfirmed
                    || (lateAssessment !== null && (
                      !lateDisposition
                      || !lateReason.trim()
                      || lateReason.trim().length > 500
                    ))}
                  className="inline-flex items-center gap-2 rounded-lg bg-primary px-3 py-2 text-sm font-medium text-white disabled:cursor-not-allowed disabled:opacity-50"
                >
                  {checkInMutation.isPending
                    ? <LoaderCircle className="h-4 w-4 animate-spin" />
                    : <CheckCircle2 className="h-4 w-4" />}
                  Xác nhận đã đến
                </button>
              </div>
            </form>
          )}
          {appointmentSuccess && (
            <p className="mt-4 rounded-lg bg-green-50 px-3 py-2 text-sm text-green-800" role="status">{appointmentSuccess}</p>
          )}
          {appointmentNotice && (
            <p className="mt-4 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900" role="status">{appointmentNotice}</p>
          )}
          {!selectedAppointment && appointmentError && (
            <p className="mt-4 text-sm text-danger" role="alert">{appointmentError}</p>
          )}
        </div>

        <div className="rounded-2xl border border-gray-100 bg-white p-5 sm:p-6">
          <div className="flex items-start gap-3">
            <Stethoscope className="mt-0.5 h-5 w-5 shrink-0 text-primary" aria-hidden="true" />
            <div>
              <h2 className="font-semibold text-gray-900">Đăng ký bệnh nhân walk-in</h2>
              <p className="mt-1 text-sm text-gray-500">Tìm đúng hồ sơ trước; hồ sơ mới phải qua quy trình rà soát danh tính hiện có.</p>
            </div>
          </div>
          {selectedPatient ? (
            <div className="mt-4 flex items-start justify-between gap-3 rounded-xl border border-primary/20 bg-primary/5 p-3">
              <div>
                <p className="font-medium text-gray-900">{selectedPatient.fullName}</p>
                <dl className="mt-2 grid gap-1 text-xs text-gray-600">
                  <div className="flex gap-2"><dt>Mã hồ sơ:</dt><dd>{selectedPatient.patientCode || "Chưa có"}</dd></div>
                  <div className="flex gap-2"><dt>Ngày sinh:</dt><dd>{selectedPatient.dateOfBirth ?? "Chưa khai báo"}</dd></div>
                  <div className="flex gap-2"><dt>Điện thoại:</dt><dd>{selectedPatient.phone || "Chưa khai báo"}</dd></div>
                  <div className="flex gap-2"><dt>Tài khoản:</dt><dd>{selectedPatient.hasAccount ? "Có tài khoản đăng nhập" : "Chưa có tài khoản đăng nhập"}</dd></div>
                </dl>
                <label className="mt-3 flex items-start gap-2 text-sm text-gray-800">
                  <input
                    type="checkbox"
                    checked={walkInIdentityConfirmed}
                    onChange={(event) => setWalkInIdentityConfirmed(event.target.checked)}
                    disabled={!selectedPatient.dateOfBirth || !selectedPatient.patientCode}
                    className="mt-0.5"
                  />
                  Tôi đã đối chiếu họ tên đầy đủ, ngày sinh và mã hồ sơ với bệnh nhân.
                </label>
                {(!selectedPatient.dateOfBirth || !selectedPatient.patientCode) && (
                  <p className="mt-2 text-xs text-amber-800" role="status">
                    Hồ sơ thiếu ngày sinh hoặc mã hồ sơ để xác minh; không thể tiếp nhận walk-in.
                  </p>
                )}
              </div>
              <button
                type="button"
                onClick={() => {
                  setSelectedPatient(null);
                  setWalkInIdentityConfirmed(false);
                  setWalkInSuccess(null);
                  setWalkInError(null);
                }}
                disabled={walkInMutation.isPending}
                aria-label="Chọn bệnh nhân khác"
                className="rounded p-1 text-gray-500 hover:bg-white"
              >
                <X className="h-4 w-4" />
              </button>
            </div>
          ) : (
            <>
              <label className="mt-4 block text-sm font-medium text-gray-700">
                Tìm bệnh nhân theo tên, mã hồ sơ, ngày sinh hoặc thông tin liên hệ
                <span className="relative mt-1 block">
                  <Search className="absolute left-3 top-2.5 h-4 w-4 text-gray-400" aria-hidden="true" />
                  <input
                    value={walkInSearch}
                    onChange={(event) => {
                      setWalkInSearch(event.target.value);
                      setWalkInError(null);
                      setWalkInSuccess(null);
                    }}
                    disabled={walkInMutation.isPending}
                    className="w-full rounded-lg border border-gray-200 py-2 pl-9 pr-3 text-sm"
                    placeholder="Nhập ít nhất 2 ký tự"
                  />
                </span>
              </label>
              {walkInSearch.trim().length > 0 && walkInSearch.trim().length < 2 && (
                <p className="mt-2 text-xs text-gray-500">Nhập thêm để tìm kiếm.</p>
              )}
              {patientSearchQuery.isFetching && (
                <p className="mt-3 inline-flex items-center gap-2 text-sm text-gray-500" role="status">
                  <LoaderCircle className="h-4 w-4 animate-spin" /> Đang tìm bệnh nhân...
                </p>
              )}
              {patientSearchQuery.isError && (
                <div className="mt-3" role="alert">
                  <p className="text-sm text-danger">
                    {getApiErrorMessage(patientSearchQuery.error, "Không thể tìm bệnh nhân. Hãy thử lại.")}
                  </p>
                  <button
                    type="button"
                    onClick={() => void patientSearchQuery.refetch()}
                    className="mt-1 text-sm font-medium text-primary underline"
                  >
                    Thử tìm lại
                  </button>
                </div>
              )}
              {!patientSearchQuery.isFetching && patientSearchQuery.isSuccess && patientSearchQuery.data.length === 0 && (
                <p className="mt-3 text-sm text-gray-500">Không tìm thấy hồ sơ phù hợp. Không tự động gộp hồ sơ trùng.</p>
              )}
              {patientSearchQuery.isSuccess && !patientSearchQuery.isFetching && patientSearchQuery.data.length > 0 && (
                <ul className="mt-3 max-h-48 space-y-2 overflow-y-auto" aria-label="Kết quả tìm bệnh nhân">
                  {patientSearchQuery.data.map((patient) => (
                    <li key={patient.id}>
                      <button
                        type="button"
                        onClick={() => {
                          setSelectedPatient(patient);
                          setWalkInIdentityConfirmed(false);
                          setWalkInError(null);
                          setWalkInSuccess(null);
                        }}
                        disabled={walkInMutation.isPending}
                        className="w-full rounded-lg border border-gray-100 p-3 text-left hover:border-gray-300"
                      >
                        <span className="block font-medium text-gray-900">{patient.fullName}</span>
                        <span className="mt-1 block text-xs text-gray-500">
                          Mã hồ sơ: {patient.patientCode || "chưa có"} · Ngày sinh: {patient.dateOfBirth ?? "chưa khai báo"}
                        </span>
                        <span className="mt-1 block text-xs text-gray-500">
                          {patient.gender ? `Giới tính: ${patient.gender}` : "Chưa khai báo giới tính"} · {patient.phone || "Chưa khai báo điện thoại"}
                        </span>
                      </button>
                    </li>
                  ))}
                </ul>
              )}
              <button
                type="button"
                onClick={() => setCreatePatientOpen(true)}
                disabled={walkInMutation.isPending || queueUnverified}
                className="mt-3 inline-flex items-center gap-2 rounded-lg border border-gray-200 px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50"
              >
                <UserRoundPlus className="h-4 w-4" />
                Rà soát và tạo hồ sơ mới
              </button>
            </>
          )}

          <form onSubmit={submitWalkIn} className="mt-4 space-y-3 border-t border-gray-100 pt-4">
            {doctorsLoading && (
              <p className="inline-flex items-center gap-2 text-sm text-gray-500" role="status">
                <LoaderCircle className="h-4 w-4 animate-spin" /> Đang tải danh sách bác sĩ...
              </p>
            )}
            {doctorError && (
              <div role="alert">
                <p className="text-sm text-danger">{doctorError}</p>
                <button
                  type="button"
                  onClick={onRetryDoctors}
                  className="mt-1 text-sm font-medium text-primary underline"
                >
                  Tải lại danh sách bác sĩ
                </button>
              </div>
            )}
            <label className="block text-sm font-medium text-gray-700">
              Chuyên khoa
              <select
                value={specialtyId}
                onChange={(event) => {
                  setSpecialtyId(event.target.value);
                  setDoctorId("");
                }}
                disabled={!specialties.length || walkInMutation.isPending || doctorsLoading || doctorError !== null || queueUnverified}
                className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2"
              >
                <option value="">{specialties.length ? "Tất cả chuyên khoa" : "Chưa có chuyên khoa khả dụng"}</option>
                {specialties.map((specialty) => (
                  <option key={specialty.id} value={specialty.id}>{specialty.name}</option>
                ))}
              </select>
            </label>
            <label className="block text-sm font-medium text-gray-700">
              Bác sĩ
              <select
                required
                value={doctorId}
                onChange={(event) => setDoctorId(event.target.value)}
                disabled={!filteredDoctors.length || walkInMutation.isPending || doctorsLoading || doctorError !== null || queueUnverified}
                className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2"
              >
                <option value="">Chọn bác sĩ</option>
                {filteredDoctors.map((doctor) => (
                  <option key={doctor.id} value={doctor.id}>
                    {doctor.name}{doctor.specialtyName ? ` · ${doctor.specialtyName}` : ""}
                  </option>
                ))}
              </select>
              {!doctorsLoading && !doctorError && doctorOptions.length === 0 && (
                <span className="mt-1 block text-xs text-amber-700">Không tải được bác sĩ khả dụng. Hãy thử làm mới trang.</span>
              )}
            </label>
            {walkInError && <p className="text-sm text-danger" role="alert">{walkInError}</p>}
            <button
              type="submit"
              disabled={!selectedPatient || !walkInIdentityConfirmed || !doctorId || walkInMutation.isPending || queueUnverified}
              className="inline-flex w-full items-center justify-center gap-2 rounded-lg bg-primary px-4 py-2.5 text-sm font-medium text-white disabled:cursor-not-allowed disabled:opacity-50"
            >
              {walkInMutation.isPending && <LoaderCircle className="h-4 w-4 animate-spin" />}
              Xác nhận tiếp nhận walk-in
            </button>
          </form>
          {walkInSuccess && (
            <p className="mt-4 rounded-lg bg-green-50 px-3 py-2 text-sm text-green-800" role="status">{walkInSuccess}</p>
          )}
        </div>
      </section>

      {createPatientOpen && (
        <PatientCreateDialog
          onClose={() => setCreatePatientOpen(false)}
          onCreated={handleCreatedPatient}
        />
      )}
    </>
  );
}
