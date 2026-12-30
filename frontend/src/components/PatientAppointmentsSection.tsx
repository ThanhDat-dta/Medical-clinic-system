import { useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Link, useNavigate } from "react-router-dom";
import { CalendarPlus, Clock, MapPin, Stethoscope, XCircle, Star, X } from "lucide-react";
import { differenceInHours, format, formatDistanceToNowStrict, parseISO } from "date-fns";
import { vi } from "date-fns/locale";
import { api } from "../services/api";
import type { Appointment } from "../types";
import ClinicReviewForm from "./ClinicReviewForm";
import DoctorTransferDialog from "./DoctorTransferDialog";
import { getApiErrorMessage } from "../utils/apiError";

const TABS = [
  { key: "upcoming", label: "Sắp tới" },
  { key: "past", label: "Đã hoàn thành" },
  { key: "cancelled", label: "Đã hủy" },
] as const;

const STATUS_LABEL: Record<string, { label: string; className: string }> = {
  pending: { label: "Chờ xác nhận", className: "bg-warning/10 text-warning" },
  confirmed: { label: "Đã xác nhận", className: "bg-primary/10 text-primary" },
  checked_in: { label: "Đã check-in", className: "bg-secondary/10 text-secondary" },
  in_progress: { label: "Đang khám", className: "bg-secondary/10 text-secondary" },
  late: { label: "Trễ hẹn", className: "bg-amber-100 text-amber-700" },
  completed: { label: "Đã hoàn thành", className: "bg-success/10 text-success" },
  cancelled: { label: "Đã hủy", className: "bg-danger/10 text-danger" },
  no_show: { label: "Không đến khám", className: "bg-gray-200 text-gray-600" },
};

export default function PatientAppointmentsSection() {
  const queryClient = useQueryClient();
  const navigate = useNavigate();
  const [tab, setTab] = useState<(typeof TABS)[number]["key"]>("upcoming");
  const [reviewAppointmentId, setReviewAppointmentId] = useState<number | null>(null);
  const [detailAppointmentId, setDetailAppointmentId] = useState<number | null>(null);
  const [actionAppointment, setActionAppointment] = useState<Appointment | null>(null);
  const [transferAppointment, setTransferAppointment] = useState<Appointment | null>(null);
  const [action, setAction] = useState<"cancel" | "reschedule" | null>(null);
  const [rescheduleDate, setRescheduleDate] = useState("");
  const [selectedSlot, setSelectedSlot] = useState("");
  const [confirmedShortNotice, setConfirmedShortNotice] = useState(false);
  const [successMessage, setSuccessMessage] = useState<string | null>(null);

  const { data, isLoading, isError } = useQuery({
    queryKey: ["appointments", tab],
    queryFn: async () => {
      const { data } = await api.get<{ appointments: Appointment[] }>("/appointments", {
        params: { status: tab },
      });
      return data.appointments;
    },
  });

  const { data: myReviews } = useQuery({
    queryKey: ["clinic-reviews", "mine"],
    queryFn: async () => (await api.get<{ reviews: { appointment_id: number; status: string }[] }>("/reviews/mine")).data.reviews,
    enabled: tab === "past",
  });
  const reviewStatusByAppointment = new Map((myReviews ?? []).map((review) => [review.appointment_id, review.status]));
  const { data: appointmentDetails, isLoading: detailsLoading, isError: detailsError } = useQuery({
    queryKey: ["appointments", "detail", detailAppointmentId],
    queryFn: async () => (await api.get<{ appointment: Appointment }>(`/appointments/${detailAppointmentId}`)).data.appointment,
    enabled: detailAppointmentId !== null,
  });
  const { data: availableSlots, isLoading: slotsLoading, isError: slotsError } = useQuery({
    queryKey: ["appointments", "reschedule-slots", actionAppointment?.doctor_id, rescheduleDate, actionAppointment?.appointment_type],
    queryFn: async () => (await api.get<{ slots: { start: string; end: string }[] }>(
      `/doctors/${actionAppointment?.doctor_id}/available-slots`,
      { params: { date: rescheduleDate, appointment_type: actionAppointment?.appointment_type ?? "regular" } }
    )).data.slots,
    enabled: action === "reschedule" && !!actionAppointment && !!rescheduleDate,
  });
  const cancelMutation = useMutation({
    mutationFn: async (appointmentId: number) => api.patch(`/appointments/${appointmentId}/cancel`, {
      reason: "Bệnh nhân yêu cầu hủy lịch.",
    }),
    onSuccess: async () => {
      await queryClient.invalidateQueries({ queryKey: ["appointments"] });
      await queryClient.invalidateQueries({ queryKey: ["patients", "me"] });
      setAction(null);
      setActionAppointment(null);
      setConfirmedShortNotice(false);
      setSuccessMessage("Đã hủy lịch khám.");
    },
  });
  const rescheduleMutation = useMutation({
    mutationFn: async ({ appointmentId, scheduledAt }: { appointmentId: number; scheduledAt: string }) =>
      api.patch(`/appointments/${appointmentId}/reschedule`, { scheduled_at: scheduledAt }),
    onSuccess: async () => {
      await queryClient.invalidateQueries({ queryKey: ["appointments"] });
      await queryClient.invalidateQueries({ queryKey: ["patients", "me"] });
      await queryClient.invalidateQueries({ queryKey: ["slots"] });
      setAction(null);
      setActionAppointment(null);
      setSelectedSlot("");
      setConfirmedShortNotice(false);
      setSuccessMessage("Đã đổi lịch khám.");
    },
  });
  const actionError = cancelMutation.error ?? rescheduleMutation.error;

  function openAppointmentAction(appointment: Appointment, requestedAction: "cancel" | "reschedule") {
    setSuccessMessage(null);
    setActionAppointment(appointment);
    setAction(requestedAction);
    setConfirmedShortNotice(false);
    setSelectedSlot("");
    setRescheduleDate(format(parseISO(appointment.scheduled_at), "yyyy-MM-dd"));
    cancelMutation.reset();
    rescheduleMutation.reset();
  }

  function closeAppointmentAction() {
    if (cancelMutation.isPending || rescheduleMutation.isPending) return;
    setAction(null);
    setActionAppointment(null);
    setConfirmedShortNotice(false);
    setSelectedSlot("");
  }

  return (
    <section className="max-w-7xl mx-auto px-4 lg:px-8 py-16">
      <div className="flex items-center justify-between flex-wrap gap-3 mb-6">
        <div>
          <p className="text-xs font-semibold tracking-widest text-primary uppercase">Của bạn</p>
          <h2 className="font-display text-3xl font-medium text-gray-900 mt-1">Lịch khám của tôi</h2>
        </div>
        <Link
          to="/patient/book"
          className="inline-flex items-center gap-2 bg-primary hover:bg-primary/90 text-white text-sm font-medium px-4 py-2.5 rounded-lg"
        >
          <CalendarPlus className="w-4 h-4" /> Đặt lịch khám mới
        </Link>
      </div>

      <div className="flex gap-2 border-b border-gray-200 mb-5">
        {TABS.map((t) => (
          <button
            key={t.key}
            onClick={() => setTab(t.key)}
            className={`px-4 py-2 text-sm font-medium border-b-2 -mb-px transition-colors ${
              tab === t.key ? "border-primary text-primary" : "border-transparent text-gray-500 hover:text-gray-700"
            }`}
          >
            {t.label}
          </button>
        ))}
      </div>

      <div className="space-y-3">
        {successMessage && (
          <div role="status" className="rounded-lg bg-success/10 px-4 py-3 text-sm text-success">
            {successMessage}
          </div>
        )}
        {isLoading && [1, 2].map((i) => <div key={i} className="skeleton h-24 w-full" />)}
        {isError && (
          <div role="alert" className="rounded-lg bg-danger/10 px-4 py-3 text-sm text-danger">
            Không thể tải lịch khám. Vui lòng tải lại trang hoặc thử lại sau.
          </div>
        )}

        {!isLoading && data?.length === 0 && (
          <div className="text-center py-12 text-gray-400 border border-dashed border-gray-200 rounded-2xl">
            <Stethoscope className="w-9 h-9 mx-auto mb-3 opacity-40" />
            <p>Không có lịch khám nào trong mục này.</p>
          </div>
        )}

        {data?.map((appt) => {
          const scheduled = parseISO(appt.scheduled_at);
          const statusInfo = STATUS_LABEL[appt.status] ?? { label: appt.status, className: "bg-gray-200" };

          return (
            <div
              key={appt.id}
              className="border border-gray-100 rounded-2xl p-4 flex flex-col sm:flex-row sm:items-center gap-4 hover:shadow-sm transition-shadow"
            >
              <div className="flex-1 min-w-0">
                <div className="flex items-center gap-2 flex-wrap">
                  <span className="font-semibold text-gray-900">
                    {appt.doctor?.doctor_profile?.display_name ?? "Bác sĩ"}
                  </span>
                  <span className={`text-xs font-medium px-2 py-0.5 rounded-full ${statusInfo.className}`}>
                    {statusInfo.label}
                  </span>
                </div>
                <div className="mt-1 flex items-center gap-4 text-sm text-gray-500 flex-wrap">
                  <span className="flex items-center gap-1">
                    <Clock className="w-3.5 h-3.5" />
                    {format(scheduled, "HH:mm, dd/MM/yyyy", { locale: vi })}
                  </span>
                  <span className="flex items-center gap-1">
                    <MapPin className="w-3.5 h-3.5" />
                    {appt.doctor?.specialty?.name
                      ?? appt.specialty?.name
                      ?? "Chuyên khoa"}
                  </span>
                  {tab === "upcoming" && (
                    <span className="text-primary">Còn {formatDistanceToNowStrict(scheduled, { locale: vi })}</span>
                  )}
                </div>
              </div>

              {tab === "upcoming" && (
                <div className="flex gap-2 shrink-0">
                  <button
                    type="button"
                    onClick={() => setDetailAppointmentId(appt.id)}
                    className="text-sm px-3 py-1.5 rounded-lg border border-gray-200 hover:bg-gray-50"
                  >
                    Chi tiết
                  </button>
                  {["pending", "confirmed", "late"].includes(appt.status)
                    && !appt.cancellation_requested_at && (
                    <button
                      type="button"
                      onClick={() => {
                        setSuccessMessage(null);
                        setTransferAppointment(appt);
                      }}
                      className="text-sm px-3 py-1.5 rounded-lg border border-primary/30 text-primary hover:bg-primary/5"
                    >
                      Chuyển bác sĩ
                    </button>
                  )}
                  {["pending", "confirmed"].includes(appt.status)
                    && !appt.cancellation_requested_at
                    && differenceInHours(parseISO(appt.scheduled_at), new Date()) >= 2 && (
                    <>
                      <button
                        type="button"
                        onClick={() => openAppointmentAction(appt, "reschedule")}
                        className="text-sm px-3 py-1.5 rounded-lg border border-gray-200 hover:bg-gray-50"
                      >
                        Dời lịch
                      </button>
                      <button
                        type="button"
                        onClick={() => openAppointmentAction(appt, "cancel")}
                        className="text-sm px-3 py-1.5 rounded-lg border border-danger/30 text-danger hover:bg-danger/5 flex items-center gap-1"
                      >
                        <XCircle className="w-3.5 h-3.5" /> Hủy
                      </button>
                    </>
                  )}
                </div>
              )}
              {tab === "past" && (
                <div className="flex gap-2 shrink-0">
                  {reviewStatusByAppointment.get(appt.id) === "approved" ? (
                    <span className="inline-flex items-center gap-1 rounded-lg bg-emerald-50 px-3 py-1.5 text-xs font-medium text-emerald-700">
                      <Star className="h-3.5 w-3.5 fill-current" /> Đã đánh giá
                    </span>
                  ) : reviewStatusByAppointment.get(appt.id) === "pending" ? (
                    <span className="rounded-lg bg-amber-50 px-3 py-1.5 text-xs font-medium text-amber-700">Đang chờ duyệt</span>
                  ) : (
                    <button
                      onClick={() => setReviewAppointmentId(appt.id)}
                      className="inline-flex items-center gap-1.5 rounded-lg bg-primary px-3 py-1.5 text-sm font-medium text-white hover:bg-primary/90"
                    >
                      <Star className="h-3.5 w-3.5" />
                      {reviewStatusByAppointment.get(appt.id) === "rejected" ? "Gửi lại đánh giá" : "Đánh giá"}
                    </button>
                  )}
                  <button
                    type="button"
                    onClick={() => navigate("/profile?tab=history")}
                    className="text-sm px-3 py-1.5 rounded-lg border border-gray-200 hover:bg-gray-50"
                  >
                    Xem kết quả
                  </button>
                  <button
                    type="button"
                    onClick={() => navigate("/profile?tab=prescriptions")}
                    className="text-sm px-3 py-1.5 rounded-lg border border-gray-200 hover:bg-gray-50"
                  >
                    Xem đơn thuốc
                  </button>
                </div>
              )}
            </div>
          );
        })}
      </div>

      {detailAppointmentId !== null && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/70 p-4" onMouseDown={(event) => {
          if (event.target === event.currentTarget) setDetailAppointmentId(null);
        }}>
          <section role="dialog" aria-modal="true" aria-labelledby="appointment-detail-title" className="w-full max-w-lg rounded-2xl bg-white p-6 shadow-2xl">
            <header className="mb-5 flex items-start justify-between gap-4">
              <div>
                <p className="text-xs font-semibold uppercase tracking-wide text-primary">Lịch khám #{detailAppointmentId}</p>
                <h2 id="appointment-detail-title" className="mt-1 text-xl font-semibold text-gray-900">Chi tiết lịch hẹn</h2>
              </div>
              <button type="button" onClick={() => setDetailAppointmentId(null)} aria-label="Đóng" className="rounded-lg p-2 text-gray-500 hover:bg-gray-100"><X className="h-5 w-5" /></button>
            </header>
            {detailsLoading && <p role="status" className="text-sm text-gray-500">Đang tải chi tiết...</p>}
            {detailsError && <p role="alert" className="text-sm text-danger">Không thể tải chi tiết lịch hẹn.</p>}
            {appointmentDetails && (
              <dl className="space-y-3 text-sm">
                <DetailRow label="Bác sĩ" value={appointmentDetails.doctor?.doctor_profile?.display_name ?? "Bác sĩ"} />
                <DetailRow
                  label="Chuyên khoa"
                  value={
                    appointmentDetails.doctor?.specialty?.name
                    ?? appointmentDetails.specialty?.name
                    ?? "Chưa có thông tin"
                  }
                />
                <DetailRow label="Thời gian" value={format(parseISO(appointmentDetails.scheduled_at), "HH:mm, dd/MM/yyyy", { locale: vi })} />
                <DetailRow label="Thời lượng" value={`${appointmentDetails.duration_minutes} phút`} />
                <DetailRow label="Trạng thái" value={STATUS_LABEL[appointmentDetails.status]?.label ?? appointmentDetails.status} />
                {appointmentDetails.cancel_reason && <DetailRow label="Lý do hủy" value={appointmentDetails.cancel_reason} />}
                {appointmentDetails.patient_note && <DetailRow label="Ghi chú của bạn" value={appointmentDetails.patient_note} />}
              </dl>
            )}
          </section>
        </div>
      )}

      {action && actionAppointment && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/70 p-4" onMouseDown={(event) => {
          if (event.target === event.currentTarget) closeAppointmentAction();
        }}>
          <section role="dialog" aria-modal="true" aria-labelledby="appointment-action-title" className="w-full max-w-lg rounded-2xl bg-white p-6 shadow-2xl">
            <header className="mb-4 flex items-start justify-between gap-4">
              <div>
                <p className="text-xs font-semibold uppercase tracking-wide text-primary">Lịch khám #{actionAppointment.id}</p>
                <h2 id="appointment-action-title" className="mt-1 text-xl font-semibold text-gray-900">
                  {action === "cancel" ? "Xác nhận hủy lịch" : "Dời lịch khám"}
                </h2>
              </div>
              <button type="button" onClick={closeAppointmentAction} aria-label="Đóng" className="rounded-lg p-2 text-gray-500 hover:bg-gray-100"><X className="h-5 w-5" /></button>
            </header>
            <p className="mb-4 text-sm text-gray-600">
              Lịch hiện tại: {format(parseISO(actionAppointment.scheduled_at), "HH:mm, dd/MM/yyyy", { locale: vi })}.
            </p>
            {action === "cancel" ? (
              <CancelAppointmentForm
                isPending={cancelMutation.isPending}
                requiresShortNoticeConfirmation={isShortNotice(actionAppointment)}
                confirmed={confirmedShortNotice}
                onConfirmedChange={setConfirmedShortNotice}
                onCancel={closeAppointmentAction}
                onSubmit={() => cancelMutation.mutate(actionAppointment.id)}
              />
            ) : (
              <div className="space-y-4">
                <label className="block text-sm font-medium text-gray-700">
                  Ngày mới
                  <input
                    type="date"
                    min={format(new Date(), "yyyy-MM-dd")}
                    value={rescheduleDate}
                    onChange={(event) => {
                      setRescheduleDate(event.target.value);
                      setSelectedSlot("");
                    }}
                    className="mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2"
                  />
                </label>
                {slotsLoading && <p role="status" className="text-sm text-gray-500">Đang tải khung giờ còn trống...</p>}
                {slotsError && <p role="alert" className="text-sm text-danger">Không thể tải khung giờ. Vui lòng thử lại.</p>}
                {!slotsLoading && !slotsError && availableSlots?.length === 0 && (
                  <p className="text-sm text-gray-500">Ngày này không còn khung giờ phù hợp.</p>
                )}
                {!!availableSlots?.length && (
                  <div className="grid grid-cols-2 gap-2">
                    {availableSlots.map((slot) => (
                      <button
                        type="button"
                        key={slot.start}
                        onClick={() => setSelectedSlot(slot.start)}
                        className={`rounded-lg border px-3 py-2 text-sm ${selectedSlot === slot.start ? "border-primary bg-primary/5 text-primary" : "border-gray-200 hover:bg-gray-50"}`}
                      >
                        {format(parseISO(slot.start), "HH:mm")}
                      </button>
                    ))}
                  </div>
                )}
                {isShortNotice(actionAppointment) && (
                  <label className="flex items-start gap-2 text-sm text-amber-800">
                    <input type="checkbox" checked={confirmedShortNotice} onChange={(event) => setConfirmedShortNotice(event.target.checked)} className="mt-1" />
                    Tôi hiểu lịch còn dưới 24 giờ và xác nhận yêu cầu đổi lịch.
                  </label>
                )}
                {actionError && <p role="alert" className="rounded-lg bg-danger/10 px-3 py-2 text-sm text-danger">{getApiErrorMessage(actionError, "Không thể đổi lịch. Vui lòng thử lại.")}</p>}
                <div className="flex justify-end gap-2">
                  <button type="button" onClick={closeAppointmentAction} disabled={rescheduleMutation.isPending} className="rounded-lg border border-gray-200 px-4 py-2 text-sm">Đóng</button>
                  <button
                    type="button"
                    disabled={!selectedSlot || rescheduleMutation.isPending || (isShortNotice(actionAppointment) && !confirmedShortNotice)}
                    onClick={() => rescheduleMutation.mutate({ appointmentId: actionAppointment.id, scheduledAt: selectedSlot })}
                    className="rounded-lg bg-primary px-4 py-2 text-sm font-medium text-white disabled:opacity-50"
                  >
                    {rescheduleMutation.isPending ? "Đang lưu..." : "Xác nhận đổi lịch"}
                  </button>
                </div>
              </div>
            )}
            {action === "cancel" && actionError && (
              <p role="alert" className="mt-3 rounded-lg bg-danger/10 px-3 py-2 text-sm text-danger">
                {getApiErrorMessage(actionError, "Không thể hủy lịch. Vui lòng thử lại.")}
              </p>
            )}
          </section>
        </div>
      )}

      {reviewAppointmentId !== null && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/70 p-4 backdrop-blur-sm" onMouseDown={(event) => {
          if (event.target === event.currentTarget) setReviewAppointmentId(null);
        }}>
          <section role="dialog" aria-modal="true" aria-labelledby="appointment-review-title" className="flex max-h-[92vh] w-full max-w-3xl flex-col overflow-hidden rounded-3xl border border-white/10 bg-gradient-to-br from-slate-900 to-blue-950 shadow-2xl">
            <header className="flex items-start justify-between gap-4 border-b border-white/10 p-5 sm:p-7">
              <div>
                <p className="text-[11px] font-semibold tracking-[0.22em] text-sky-300 uppercase">Lượt khám đã hoàn thành</p>
                <h2 id="appointment-review-title" className="mt-2 font-display text-2xl font-medium text-white">Đánh giá trải nghiệm khám</h2>
                <p className="mt-1 text-sm text-blue-200">Phản hồi giúp phòng khám cải thiện chất lượng dịch vụ.</p>
              </div>
              <button onClick={() => setReviewAppointmentId(null)} aria-label="Đóng" className="rounded-full border border-white/20 p-2 text-white hover:bg-white/10"><X className="h-5 w-5" /></button>
            </header>
            <div className="overflow-y-auto p-5 sm:p-7">
              <ClinicReviewForm appointmentId={reviewAppointmentId} onCancel={() => setReviewAppointmentId(null)} />
            </div>
          </section>
        </div>
      )}

      {transferAppointment && (
        <DoctorTransferDialog
          appointment={transferAppointment}
          scope="patient"
          onClose={() => setTransferAppointment(null)}
          onSuccess={() => setSuccessMessage("Đã chuyển bác sĩ và cập nhật lịch khám thành công.")}
        />
      )}
    </section>
  );
}

function isShortNotice(appointment: Appointment): boolean {
  const hoursUntil = differenceInHours(parseISO(appointment.scheduled_at), new Date());
  return hoursUntil >= 2 && hoursUntil < 24;
}

function DetailRow({ label, value }: { label: string; value: string }) {
  return (
    <div className="grid grid-cols-[120px_1fr] gap-3">
      <dt className="text-gray-500">{label}</dt>
      <dd className="font-medium text-gray-900">{value}</dd>
    </div>
  );
}

function CancelAppointmentForm({
  isPending,
  requiresShortNoticeConfirmation,
  confirmed,
  onConfirmedChange,
  onCancel,
  onSubmit,
}: {
  isPending: boolean;
  requiresShortNoticeConfirmation: boolean;
  confirmed: boolean;
  onConfirmedChange: (value: boolean) => void;
  onCancel: () => void;
  onSubmit: () => void;
}) {
  return (
    <div className="space-y-4">
      <p className="text-sm text-gray-600">Bạn có chắc muốn hủy lịch khám này? Thao tác sẽ cập nhật trạng thái lịch trên hệ thống.</p>
      {requiresShortNoticeConfirmation && (
        <label className="flex items-start gap-2 text-sm text-amber-800">
          <input type="checkbox" checked={confirmed} onChange={(event) => onConfirmedChange(event.target.checked)} className="mt-1" />
          Tôi hiểu lịch còn dưới 24 giờ và xác nhận yêu cầu hủy.
        </label>
      )}
      <div className="flex justify-end gap-2">
        <button type="button" onClick={onCancel} disabled={isPending} className="rounded-lg border border-gray-200 px-4 py-2 text-sm">Không hủy</button>
        <button
          type="button"
          onClick={onSubmit}
          disabled={isPending || (requiresShortNoticeConfirmation && !confirmed)}
          className="rounded-lg bg-danger px-4 py-2 text-sm font-medium text-white disabled:opacity-50"
        >
          {isPending ? "Đang hủy..." : "Xác nhận hủy"}
        </button>
      </div>
    </div>
  );
}