import axios from "axios";
import { useMutation, useQuery } from "@tanstack/react-query";
import { AlertCircle, CalendarDays, Check, ClipboardList, LoaderCircle, PhoneCall, RotateCw, UserRoundX, X } from "lucide-react";
import { useEffect, useRef, useState, type FormEvent } from "react";
import { api, patchWithStableIdempotencyKey, postWithStableIdempotencyKey } from "../../services/api";
import { getApiErrorMessage } from "../../utils/apiError";
import ReceptionIntakePanel from "./ReceptionIntakePanel";

type QueueStatus = "waiting" | "called" | "skipped" | "withdrawn" | "accepted" | "no_show";
type QueueAction = "skip" | "withdraw" | "readmit" | "no_show";

interface QueueEntrySummary {
  id: number;
  check_in_id: number;
  doctor_id: number;
  service_date: string;
  queue_number: number;
  room_snapshot: string;
  status: QueueStatus;
  arrived_at: string;
  called_at: string | null;
  source: "appointment" | "walk_in";
  check_in_status: "active" | "closed" | "voided";
  previous_check_in_id: number | null;
  appointment_id: number | null;
  patient_id: number;
  patient_code: string;
  full_name: string;
  encounter_id: number | null;
  encounter_status: string | null;
}

interface ReceptionDashboardData {
  appointments: unknown[];
  queue: QueueEntrySummary[];
  serviceDate: string;
}

interface ReceptionDoctorSummary {
  id: number;
  doctor_profile?: { display_name?: string } | null;
  primary_specialty_id?: number | null;
  specialty?: { name?: string } | null;
}

interface QueueActionDialog {
  entry: QueueEntrySummary;
  action: QueueAction;
  serviceDate: string;
}

interface QueueActionRequest extends QueueActionDialog {
  reason: string;
}

const QUEUE_STATUSES: { status: QueueStatus; label: string }[] = [
  { status: "waiting", label: "Đang chờ" },
  { status: "called", label: "Đã gọi" },
  { status: "accepted", label: "Đã được bác sĩ nhận" },
  { status: "skipped", label: "Đã bỏ lượt" },
  { status: "withdrawn", label: "Đã rút lượt" },
  { status: "no_show", label: "Đã xác nhận vắng" },
];

const QUEUE_STATUS_LABEL: Record<QueueStatus, string> = {
  waiting: "Đang chờ",
  called: "Đã gọi",
  skipped: "Đã bỏ lượt",
  withdrawn: "Đã rút lượt",
  accepted: "Bác sĩ đã nhận",
  no_show: "Đã xác nhận vắng",
};

const ACTION_LABEL: Record<QueueAction, string> = {
  skip: "Bỏ lượt",
  withdraw: "Rút khỏi hàng đợi",
  readmit: "Tiếp nhận lại và cấp số mới",
  no_show: "Xác nhận vắng",
};

function isQueueEntrySummary(value: unknown): value is QueueEntrySummary {
  if (typeof value !== "object" || value === null) {
    return false;
  }
  const entry = value as Record<string, unknown>;
  return Number.isInteger(entry.id)
    && Number.isInteger(entry.check_in_id)
    && Number.isInteger(entry.doctor_id)
    && Number.isInteger(entry.queue_number)
    && Number.isInteger(entry.patient_id)
    && typeof entry.service_date === "string"
    && typeof entry.room_snapshot === "string"
    && typeof entry.arrived_at === "string"
    && (entry.called_at === null || typeof entry.called_at === "string")
    && typeof entry.patient_code === "string"
    && typeof entry.full_name === "string"
    && (entry.source === "appointment" || entry.source === "walk_in")
    && (entry.check_in_status === "active" || entry.check_in_status === "closed" || entry.check_in_status === "voided")
    && (entry.previous_check_in_id === null || Number.isInteger(entry.previous_check_in_id))
    && (entry.appointment_id === null || Number.isInteger(entry.appointment_id))
    && (entry.encounter_id === null || Number.isInteger(entry.encounter_id))
    && (entry.encounter_status === null || typeof entry.encounter_status === "string")
    && QUEUE_STATUSES.some(({ status }) => status === entry.status);
}

function isReceptionDoctorSummary(value: unknown): value is ReceptionDoctorSummary {
  if (typeof value !== "object" || value === null || !("id" in value)) {
    return false;
  }
  const doctor = value as {
    id: unknown;
    primary_specialty_id?: unknown;
    doctor_profile?: unknown;
    specialty?: unknown;
  };
  return Number.isInteger(doctor.id)
    && (doctor.primary_specialty_id == null || Number.isInteger(doctor.primary_specialty_id))
    && (doctor.doctor_profile === undefined
      || doctor.doctor_profile === null
      || (typeof doctor.doctor_profile === "object"
        && !Array.isArray(doctor.doctor_profile)
        && (!("display_name" in doctor.doctor_profile)
          || typeof doctor.doctor_profile.display_name === "string")))
    && (doctor.specialty === undefined
      || doctor.specialty === null
      || (typeof doctor.specialty === "object"
        && !Array.isArray(doctor.specialty)
        && (!("name" in doctor.specialty) || typeof doctor.specialty.name === "string")));
}

function getClinicDate(): string {
  const parts = new Intl.DateTimeFormat("en", {
    timeZone: "Asia/Ho_Chi_Minh",
    year: "numeric",
    month: "2-digit",
    day: "2-digit",
  }).formatToParts(new Date());
  const values = Object.fromEntries(parts.map(({ type, value }) => [type, value]));
  return `${values.year}-${values.month}-${values.day}`;
}

function formatClinicTime(value: string | null): string {
  if (value === null) {
    return "—";
  }
  const timestamp = value.includes("T") ? value : value.replace(" ", "T");
  const normalized = /(?:Z|[+-]\d{2}:\d{2})$/i.test(timestamp)
    ? timestamp
    : `${timestamp}+07:00`;
  const date = new Date(normalized);
  if (Number.isNaN(date.getTime())) {
    return "Không rõ";
  }
  return new Intl.DateTimeFormat("vi-VN", {
    timeZone: "Asia/Ho_Chi_Minh",
    hour: "2-digit",
    minute: "2-digit",
  }).format(date);
}

function getRequestErrorMessage(error: unknown): string {
  if (axios.isAxiosError(error)) {
    switch (error.response?.status) {
      case 401:
        return "Phiên đăng nhập không hợp lệ hoặc đã hết hạn. Vui lòng đăng nhập lại.";
      case 403:
        return "Tài khoản hiện không có quyền xem dữ liệu tiếp nhận.";
      case 409:
        return "Dữ liệu vận hành vừa thay đổi. Hãy thử tải lại.";
      case 422:
        return getApiErrorMessage(error, "Ngày truy vấn không hợp lệ.");
      default:
        return getApiErrorMessage(error, "Không thể tải dữ liệu tiếp nhận.");
    }
  }
  return getApiErrorMessage(error, "Không thể tải dữ liệu tiếp nhận.");
}

function getActionErrorMessage(error: unknown): string {
  if (axios.isAxiosError(error)) {
    switch (error.response?.status) {
      case 401:
        return "Phiên đăng nhập không hợp lệ hoặc đã hết hạn. Vui lòng đăng nhập lại.";
      case 403:
        return "Tài khoản hiện không có quyền thực hiện thao tác này.";
      case 404:
        return "Lượt tiếp nhận không còn tồn tại. Hãy tải lại hàng đợi.";
      case 409:
        return getApiErrorMessage(error, "Trạng thái lượt đã thay đổi. Hãy tải lại hàng đợi trước khi thử lại.");
      case 422:
        return getApiErrorMessage(error, "Thông tin thao tác chưa hợp lệ.");
      default:
        return getApiErrorMessage(error, "Không thể hoàn tất thao tác. Hãy tải lại hàng đợi để kiểm tra trạng thái.");
    }
  }
  return getApiErrorMessage(error, "Không thể hoàn tất thao tác.");
}

export default function ReceptionDashboard() {
  const [serviceDate, setServiceDate] = useState(getClinicDate);
  const [actionDialog, setActionDialog] = useState<QueueActionDialog | null>(null);
  const [actionReason, setActionReason] = useState("");
  const [actionError, setActionError] = useState<string | null>(null);
  const [queueNeedsRefresh, setQueueNeedsRefresh] = useState(false);
  const queueOperationLock = useRef(false);

  useEffect(() => {
    const timer = window.setInterval(() => {
      const currentClinicDate = getClinicDate();
      setServiceDate((currentDate) => currentDate === currentClinicDate ? currentDate : currentClinicDate);
    }, 15_000);

    return () => window.clearInterval(timer);
  }, []);

  const { data, isLoading, isError, error, refetch, isFetching } = useQuery({
    queryKey: ["reception", "dashboard", serviceDate],
    queryFn: async (): Promise<ReceptionDashboardData> => {
      const [appointmentsResponse, queueResponse] = await Promise.all([
        api.get<{ appointments?: unknown }>("/admin/appointments", {
          params: { date: serviceDate },
        }),
        api.get<{ queue?: unknown; date?: unknown }>("/admin/operations/queue", {
          params: { date: serviceDate },
        }),
      ]);
      const appointments = appointmentsResponse.data.appointments;
      const queue = queueResponse.data.queue;
      if (!Array.isArray(appointments)) {
        throw new Error("API lịch hẹn trả về dữ liệu không đúng định dạng.");
      }
      if (!Array.isArray(queue) || !queue.every(isQueueEntrySummary)) {
        throw new Error("API hàng đợi trả về dữ liệu không đúng định dạng.");
      }
      if (queueResponse.data.date !== serviceDate || queue.some((entry) => entry.service_date !== serviceDate)) {
        throw new Error("API hàng đợi trả về ngày không khớp. Hãy tải lại để xác minh.");
      }
      return {
        appointments,
        queue: queue as QueueEntrySummary[],
        serviceDate,
      };
    },
    retry: false,
    refetchInterval: 30_000,
  });
  const doctorDirectory = useQuery({
    queryKey: ["reception", "doctor-directory"],
    queryFn: async (): Promise<ReceptionDoctorSummary[]> => {
      const response = await api.get<{ doctors?: unknown }>("/doctors");
      if (!Array.isArray(response.data.doctors) || !response.data.doctors.every(isReceptionDoctorSummary)) {
        throw new Error("API danh sách bác sĩ trả về dữ liệu không đúng định dạng.");
      }
      return response.data.doctors;
    },
    retry: false,
    staleTime: 5 * 60 * 1000,
  });
  const doctorNames = new Map(
    (doctorDirectory.data ?? []).map((doctor) => [
      doctor.id,
      doctor.doctor_profile?.display_name?.trim() || `Bác sĩ #${doctor.id}`,
    ])
  );

  async function refreshQueue() {
    setQueueNeedsRefresh(true);
    const result = await refetch();
    if (!result.isError) {
      setQueueNeedsRefresh(false);
    }
    return result;
  }

  async function refreshAfterMutation() {
    setQueueNeedsRefresh(true);
    const result = await refetch();
    if (!result.isError) {
      setQueueNeedsRefresh(false);
    }
    return result;
  }

  async function refreshAfterIntake(): Promise<boolean> {
    const result = await refreshAfterMutation();
    return !result.isError;
  }

  const queueUnverified = queueNeedsRefresh
    || isFetching
    || (isError && data !== undefined)
    || data?.serviceDate !== serviceDate;

  const queueAction = useMutation({
    mutationFn: async ({ entry, action, reason }: QueueActionRequest) => {
      const base = `/admin/operations/queue-entries/${entry.id}`;
      if (action === "readmit") {
        return postWithStableIdempotencyKey(
          `/admin/operations/check-ins/${entry.check_in_id}/readmission`,
          { doctor_id: entry.doctor_id, reason },
          `reception-readmit-${entry.check_in_id}`
        );
      }

      const path = action === "skip" ? "skip" : action === "withdraw" ? "withdraw" : "no-show";
      return patchWithStableIdempotencyKey(
        `${base}/${path}`,
        { reason },
        `reception-${action}-${entry.id}`
      );
    },
    retry: false,
    onSuccess: async () => {
      setActionDialog(null);
      setActionReason("");
      setActionError(null);
      const result = await refreshAfterMutation();
      if (result.isError) {
        setActionError("Thao tác đã được gửi nhưng chưa xác minh được trạng thái mới. Hãy tải lại hàng đợi trước khi tiếp tục.");
      }
    },
    onError: async (mutationError: unknown) => {
      setActionError(getActionErrorMessage(mutationError));
      await refreshAfterMutation();
    },
    onSettled: () => {
      queueOperationLock.current = false;
    },
  });

  const callQueueEntry = useMutation({
    mutationFn: (entry: QueueEntrySummary) => api.patch(
      `/admin/operations/queue-entries/${entry.id}/call`,
      {}
    ),
    retry: false,
    onSuccess: async () => {
      setActionError(null);
      const result = await refreshAfterMutation();
      if (result.isError) {
        setActionError("Đã gửi yêu cầu gọi lượt nhưng chưa xác minh được trạng thái. Hãy tải lại hàng đợi trước khi tiếp tục.");
      }
    },
    onError: async (mutationError: unknown) => {
      setActionError(getActionErrorMessage(mutationError));
      await refreshAfterMutation();
    },
    onSettled: () => {
      queueOperationLock.current = false;
    },
  });

  const statusCounts = data?.queue.reduce<Record<QueueStatus, number>>(
    (counts, entry) => {
      if (Object.prototype.hasOwnProperty.call(counts, entry.status)) {
        counts[entry.status] += 1;
      }
      return counts;
    },
    { waiting: 0, called: 0, accepted: 0, skipped: 0, withdrawn: 0, no_show: 0 }
  );
  const nextWaitingEntryId = data?.queue
    .filter((entry) => entry.status === "waiting")
    .reduce<QueueEntrySummary | null>(
      (next, entry) => next === null || entry.queue_number < next.queue_number ? entry : next,
      null
    )?.id ?? null;

  function openActionDialog(entry: QueueEntrySummary, action: QueueAction) {
    setActionDialog({ entry, action, serviceDate });
    setActionReason("");
    setActionError(null);
  }

  function submitQueueAction(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!actionDialog || queueOperationLock.current || queueAction.isPending
      || actionDialog.serviceDate !== serviceDate || queueUnverified
      || actionReason.trim().length === 0 || actionReason.trim().length > 500) {
      return;
    }
    queueOperationLock.current = true;
    queueAction.mutate({ ...actionDialog, reason: actionReason.trim() });
  }

  function callQueueEntryNow(entry: QueueEntrySummary) {
    if (queueOperationLock.current || callQueueEntry.isPending || queueAction.isPending || queueUnverified) {
      return;
    }
    queueOperationLock.current = true;
    callQueueEntry.mutate(entry);
  }

  return (
    <div className="mx-auto max-w-7xl space-y-6">
      <header>
        <h1 className="text-2xl font-semibold text-gray-900">Tổng quan tiếp nhận</h1>
        <p className="mt-1 text-sm text-gray-500">
          Số liệu trong ngày {data?.serviceDate ?? serviceDate} · cập nhật tự động mỗi 30 giây
        </p>
      </header>

      {isError && data === undefined ? (
        <section className="rounded-2xl border border-red-100 bg-white p-6" role="alert">
          <div className="flex items-start gap-3">
            <AlertCircle className="mt-0.5 h-5 w-5 shrink-0 text-danger" aria-hidden="true" />
            <div className="min-w-0 flex-1">
              <h2 className="font-semibold text-gray-900">Không tải được dữ liệu</h2>
              <p className="mt-1 text-sm text-danger">{getRequestErrorMessage(error)}</p>
              <button
                type="button"
                onClick={() => void refreshQueue()}
                disabled={isFetching}
                className="mt-4 inline-flex items-center gap-2 rounded-lg bg-primary px-4 py-2 text-sm font-medium text-white hover:bg-primary/90 disabled:cursor-not-allowed disabled:opacity-60"
              >
                <RotateCw className={`h-4 w-4 ${isFetching ? "animate-spin" : ""}`} />
                Thử tải lại
              </button>
            </div>
          </div>
        </section>
      ) : (
        <>
          <section aria-label="Tổng số trong ngày" className="grid gap-4 sm:grid-cols-2">
            <SummaryCard
              icon={CalendarDays}
              label="Lịch hẹn trong ngày"
              value={data?.appointments.length}
              isLoading={isLoading}
            />
            <SummaryCard
              icon={ClipboardList}
              label="Tổng số lượt queue trong ngày"
              value={data?.queue.length}
              isLoading={isLoading}
            />
          </section>

          {isError && data && (
            <section className="rounded-xl border border-amber-200 bg-amber-50 p-4" role="alert">
              <div className="flex flex-wrap items-center justify-between gap-3">
                <div>
                  <h2 className="font-medium text-amber-900">Không thể xác minh dữ liệu mới</h2>
                  <p className="mt-1 text-sm text-amber-800">
                    Đang giữ nguyên lịch hẹn và hàng đợi đã tải trước đó. Các thao tác tiếp nhận và queue bị khóa đến khi làm mới thành công.
                    {" "}{getRequestErrorMessage(error)}
                  </p>
                </div>
                <button
                  type="button"
                  onClick={() => void refreshQueue()}
                  disabled={isFetching}
                  className="inline-flex items-center gap-2 rounded-lg border border-amber-300 bg-white px-3 py-2 text-sm font-medium text-amber-900 disabled:opacity-60"
                >
                  <RotateCw className={`h-4 w-4 ${isFetching ? "animate-spin" : ""}`} />
                  Thử tải lại
                </button>
              </div>
            </section>
          )}

          <ReceptionIntakePanel
            appointments={data?.appointments ?? []}
            appointmentsLoading={isLoading}
            doctors={doctorDirectory.data ?? []}
            doctorsLoading={doctorDirectory.isLoading}
            doctorError={doctorDirectory.isError
              ? getApiErrorMessage(doctorDirectory.error, "Không thể tải danh sách bác sĩ.")
              : null}
            queueUnverified={queueUnverified}
            onRetryDoctors={() => void doctorDirectory.refetch()}
            onIntakeCompleted={refreshAfterIntake}
          />

          <section className="rounded-2xl border border-gray-100 bg-white p-5 sm:p-6">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <div>
                <h2 className="font-semibold text-gray-900">Trạng thái các lượt queue</h2>
                <p className="mt-1 text-sm text-gray-500">
                  Phân loại theo trạng thái trả về từ hệ thống; mỗi số là một lượt tiếp nhận.
                </p>
              </div>
              {isFetching && !isLoading && (
                <span className="text-xs text-gray-500" role="status">Đang cập nhật...</span>
              )}
            </div>

            {isLoading ? (
              <div className="mt-5 grid gap-3 sm:grid-cols-2 xl:grid-cols-3" role="status" aria-label="Đang tải trạng thái hàng đợi">
                {QUEUE_STATUSES.map(({ status }) => (
                  <div key={status} className="skeleton h-20 rounded-xl" />
                ))}
              </div>
            ) : data?.queue.length === 0 ? (
              <div className="mt-5 rounded-xl bg-gray-50 px-4 py-8 text-center text-sm text-gray-500">
                Chưa có lượt queue trong ngày.
              </div>
            ) : (
              <div className="mt-5 grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                {QUEUE_STATUSES.map(({ status, label }) => (
                  <div key={status} className="rounded-xl border border-gray-100 bg-gray-50 p-4">
                    <p className="text-sm text-gray-600">{label}</p>
                    <p className="mt-2 text-2xl font-semibold text-gray-900">
                      {statusCounts?.[status] ?? 0}
                    </p>
                    <p className="mt-1 text-xs text-gray-500">lượt</p>
                  </div>
                ))}
                <div className="rounded-xl border border-gray-100 bg-gray-50 p-4">
                  <p className="text-sm text-gray-600">Tiếp nhận lại</p>
                  <p className="mt-2 text-2xl font-semibold text-gray-900">
                    {data?.queue.filter((entry) => entry.previous_check_in_id !== null).length ?? 0}
                  </p>
                  <p className="mt-1 text-xs text-gray-500">lượt; bao gồm trong trạng thái trên</p>
                </div>
              </div>
            )}
          </section>

          <section className="rounded-2xl border border-gray-100 bg-white p-5 sm:p-6">
            <div className="flex flex-wrap items-center justify-between gap-3">
              <div>
                <h2 className="font-semibold text-gray-900">Quản lý hàng đợi</h2>
                <p className="mt-1 text-sm text-gray-500">
                  Hiển thị lượt theo số thứ tự; tiếp nhận lại sẽ tạo lượt mới ở cuối hàng.
                </p>
              </div>
              <button
                type="button"
                onClick={() => void refreshQueue()}
                disabled={isFetching}
                className="inline-flex items-center gap-2 rounded-lg border border-gray-200 px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-60"
              >
                <RotateCw className={`h-4 w-4 ${isFetching ? "animate-spin" : ""}`} />
                Làm mới
              </button>
            </div>

            {actionError && !actionDialog && (
              <p className="mt-4 rounded-lg bg-red-50 px-3 py-2 text-sm text-danger" role="alert">
                {actionError}
              </p>
            )}
            {queueUnverified && !isError && (
              <p className="mt-4 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800" role="status">
                Chưa xác minh được dữ liệu mới. Hãy tải lại trước khi tiếp tục thao tác.
              </p>
            )}

            {isLoading ? (
              <div className="mt-5 h-24 animate-pulse rounded-xl bg-gray-100" role="status" aria-label="Đang tải hàng đợi" />
            ) : data?.queue.length === 0 ? (
              <p className="mt-5 rounded-xl bg-gray-50 px-4 py-8 text-center text-sm text-gray-500">
                Chưa có lượt tiếp nhận trong ngày.
              </p>
            ) : (
              <div className="mt-5 overflow-x-auto">
                <table className="w-full min-w-[760px] border-collapse text-left text-sm">
                  <thead>
                    <tr className="border-b border-gray-100 text-xs uppercase tracking-wide text-gray-500">
                      <th className="px-3 py-3 font-medium">Số lượt</th>
                      <th className="px-3 py-3 font-medium">Bệnh nhân</th>
                      <th className="px-3 py-3 font-medium">Loại tiếp nhận</th>
                      <th className="px-3 py-3 font-medium">Bác sĩ / phòng</th>
                      <th className="px-3 py-3 font-medium">Thời gian</th>
                      <th className="px-3 py-3 font-medium">Trạng thái</th>
                      <th className="px-3 py-3 font-medium">Thao tác</th>
                    </tr>
                  </thead>
                  <tbody>
                    {data?.queue.map((entry) => (
                      <tr key={entry.id} className="border-b border-gray-50 align-top last:border-0">
                        <td className="whitespace-nowrap px-3 py-4 font-semibold text-gray-900">
                          #{entry.queue_number}
                        </td>
                        <td className="px-3 py-4">
                          <p className="font-medium text-gray-900">{entry.full_name}</p>
                          <p className="mt-1 text-xs text-gray-500">{entry.patient_code}</p>
                        </td>
                        <td className="px-3 py-4 text-gray-600">
                          {entry.source === "appointment" ? "Có lịch hẹn" : "Walk-in"}
                          {entry.previous_check_in_id !== null && (
                            <p className="mt-1 text-xs text-gray-500">
                              Tiếp nhận lại · check-in trước #{entry.previous_check_in_id}
                            </p>
                          )}
                        </td>
                        <td className="px-3 py-4 text-gray-600">
                          <p>{doctorNames.get(entry.doctor_id) ?? `Bác sĩ #${entry.doctor_id}`}</p>
                          <p className="mt-1 text-xs text-gray-500">
                            {entry.room_snapshot ? `Phòng ${entry.room_snapshot}` : "Chưa có phòng"}
                          </p>
                        </td>
                        <td className="whitespace-nowrap px-3 py-4 text-gray-600">
                          <p>Đến: {formatClinicTime(entry.arrived_at)}</p>
                          {entry.called_at && (
                            <p className="mt-1 text-xs text-gray-500">Gọi: {formatClinicTime(entry.called_at)}</p>
                          )}
                        </td>
                        <td className="px-3 py-4">
                          <span className="inline-flex rounded-full bg-gray-100 px-2.5 py-1 text-xs font-medium text-gray-700">
                            {QUEUE_STATUS_LABEL[entry.status]}
                          </span>
                          {entry.encounter_status === "in_progress" && (
                            <p className="mt-1 text-xs text-primary">Đang có encounter</p>
                          )}
                        </td>
                        <td className="px-3 py-4">
                          <div className="flex flex-wrap gap-2">
                            {entry.status === "waiting" && entry.id === nextWaitingEntryId && (
                              <button
                                type="button"
                                onClick={() => {
                                  setActionError(null);
                                  callQueueEntryNow(entry);
                                }}
                                disabled={callQueueEntry.isPending || queueAction.isPending || queueUnverified}
                                className="inline-flex items-center gap-1.5 rounded-lg bg-primary px-2.5 py-1.5 text-xs font-medium text-white hover:bg-primary/90 disabled:opacity-50"
                              >
                                <PhoneCall className="h-3.5 w-3.5" />
                                Gọi lượt tiếp theo
                              </button>
                            )}
                            {entry.status === "waiting" && (
                              <button
                                type="button"
                                onClick={() => openActionDialog(entry, "withdraw")}
                                disabled={callQueueEntry.isPending || queueAction.isPending || queueUnverified}
                                className="inline-flex items-center gap-1.5 rounded-lg border border-gray-200 px-2.5 py-1.5 text-xs font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50"
                              >
                                <UserRoundX className="h-3.5 w-3.5" />
                                Rút lượt
                              </button>
                            )}
                            {entry.status === "waiting" && entry.id !== nextWaitingEntryId && (
                              <span className="text-xs text-gray-500">Chờ lượt trước</span>
                            )}
                            {entry.status === "called" && (
                              <>
                                <button
                                  type="button"
                                  onClick={() => openActionDialog(entry, "skip")}
                                  disabled={callQueueEntry.isPending || queueAction.isPending || queueUnverified}
                                  className="inline-flex items-center gap-1.5 rounded-lg border border-amber-200 px-2.5 py-1.5 text-xs font-medium text-amber-700 hover:bg-amber-50 disabled:opacity-50"
                                >
                                  <X className="h-3.5 w-3.5" />
                                  Bỏ lượt
                                </button>
                                <button
                                  type="button"
                                  onClick={() => openActionDialog(entry, "withdraw")}
                                  disabled={callQueueEntry.isPending || queueAction.isPending || queueUnverified}
                                  className="inline-flex items-center gap-1.5 rounded-lg border border-gray-200 px-2.5 py-1.5 text-xs font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50"
                                >
                                  <UserRoundX className="h-3.5 w-3.5" />
                                  Rút lượt
                                </button>
                              </>
                            )}
                            {((entry.status === "skipped" && entry.check_in_status === "active") || (entry.status === "withdrawn" && entry.check_in_status === "closed")) && (
                              <>
                                <button
                                  type="button"
                                  onClick={() => openActionDialog(entry, "readmit")}
                                  disabled={callQueueEntry.isPending || queueAction.isPending || queueUnverified}
                                  className="inline-flex items-center gap-1.5 rounded-lg bg-primary px-2.5 py-1.5 text-xs font-medium text-white hover:bg-primary/90 disabled:opacity-50"
                                >
                                  <Check className="h-3.5 w-3.5" />
                                  Tiếp nhận lại
                                </button>
                                {entry.status === "skipped" && entry.source === "appointment" && (
                                  <button
                                    type="button"
                                    onClick={() => openActionDialog(entry, "no_show")}
                                    disabled={callQueueEntry.isPending || queueAction.isPending || queueUnverified}
                                    className="rounded-lg border border-gray-200 px-2.5 py-1.5 text-xs font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50"
                                  >
                                    Xác nhận vắng
                                  </button>
                                )}
                              </>
                            )}
                            {queueAction.isPending && (
                              <LoaderCircle className="h-4 w-4 animate-spin text-gray-500" aria-label="Đang xử lý" />
                            )}
                          </div>
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </section>

          {!isLoading && data?.appointments.length === 0 && data.queue.length === 0 && (
            <p className="rounded-xl border border-dashed border-gray-200 bg-white p-5 text-center text-sm text-gray-500">
              Chưa có lịch hẹn hoặc lượt queue cho ngày này.
            </p>
          )}
        </>
      )}

      {actionDialog && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
          <form
            onSubmit={submitQueueAction}
            role="dialog"
            aria-modal="true"
            aria-labelledby="queue-action-title"
            className="w-full max-w-md space-y-4 rounded-2xl bg-white p-5 shadow-xl"
          >
            <div className="flex items-start justify-between gap-3">
              <div>
                <h2 id="queue-action-title" className="font-semibold text-gray-900">
                  {ACTION_LABEL[actionDialog.action]}
                </h2>
                <p className="mt-1 text-sm text-gray-500">
                  Lượt #{actionDialog.entry.queue_number} · {actionDialog.entry.full_name}
                </p>
              </div>
              {actionDialog.serviceDate !== serviceDate && (
                <p className="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800" role="alert">
                  Ngày phục vụ đã thay đổi. Thao tác cũ đã bị khóa; hãy đóng hộp thoại và chọn lại lượt từ hàng đợi mới.
                </p>
              )}
              <button
                type="button"
                onClick={() => {
                  if (!queueAction.isPending) {
                    setActionDialog(null);
                    setActionError(null);
                  }
                }}
                disabled={queueAction.isPending}
                aria-label="Đóng"
                className="rounded-lg p-1 text-gray-500 hover:bg-gray-100 disabled:opacity-50"
              >
                <X className="h-5 w-5" />
              </button>
            </div>
            {actionDialog.action === "readmit" && (
              <p className="rounded-lg bg-blue-50 px-3 py-2 text-sm text-blue-800">
                Hệ thống sẽ giữ lượt cũ trong lịch sử và tạo lượt Walk-in mới cuối hàng cho cùng bệnh nhân.
              </p>
            )}
            {actionDialog.action === "no_show" && (
              <p className="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">
                Chỉ xác nhận vắng khi ca làm việc đã kết thúc. Hệ thống không tự chuyển lượt bỏ qua thành vắng.
              </p>
            )}
            <label className="block text-sm font-medium text-gray-700">
              Lý do <span className="text-danger">*</span>
              <textarea
                required
                minLength={1}
                maxLength={500}
                value={actionReason}
                onChange={(event) => setActionReason(event.target.value)}
                rows={3}
                className="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20"
              />
              <span className="mt-1 block text-xs font-normal text-gray-500">
                Tối đa 500 ký tự · {actionReason.length}/500
              </span>
            </label>
            {actionError && (
              <p className="rounded-lg bg-red-50 px-3 py-2 text-sm text-danger" role="alert">
                {actionError}
              </p>
            )}
            <div className="flex justify-end gap-2">
              <button
                type="button"
                onClick={() => {
                  if (!queueAction.isPending) {
                    setActionDialog(null);
                    setActionError(null);
                  }
                }}
                disabled={queueAction.isPending}
                className="rounded-lg border border-gray-200 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50"
              >
                Hủy
              </button>
              <button
                type="submit"
                disabled={queueAction.isPending || queueUnverified || actionDialog.serviceDate !== serviceDate
                  || actionReason.trim().length === 0}
                className="inline-flex items-center gap-2 rounded-lg bg-primary px-4 py-2 text-sm font-medium text-white hover:bg-primary/90 disabled:cursor-not-allowed disabled:opacity-50"
              >
                {queueAction.isPending && <LoaderCircle className="h-4 w-4 animate-spin" />}
                Xác nhận
              </button>
            </div>
          </form>
        </div>
      )}
    </div>
  );
}

function SummaryCard({
  icon: Icon,
  label,
  value,
  isLoading,
}: {
  icon: typeof CalendarDays;
  label: string;
  value: number | undefined;
  isLoading: boolean;
}) {
  return (
    <div className="rounded-2xl border border-gray-100 bg-white p-5">
      <div className="mb-3 flex h-10 w-10 items-center justify-center rounded-xl bg-primary/10 text-primary">
        <Icon className="h-5 w-5" aria-hidden="true" />
      </div>
      {isLoading ? (
        <div className="skeleton mb-1 h-7 w-16" role="status" aria-label="Đang tải số liệu" />
      ) : (
        <p className="text-2xl font-bold text-gray-900">{value ?? 0}</p>
      )}
      <p className="text-sm text-gray-500">{label}</p>
    </div>
  );
}
