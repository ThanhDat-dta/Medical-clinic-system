import { useMemo, useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { CheckCircle2, Loader2, Star } from "lucide-react";
import { format, parseISO } from "date-fns";
import { vi } from "date-fns/locale";
import { isAxiosError } from "axios";
import { api } from "../services/api";
import { useClinicReviewIdentity } from "../hooks/useClinicReviewIdentity";
import type { Appointment } from "../types";

const HIGHLIGHTS = [
  "Bác sĩ tận tâm",
  "Đúng giờ hẹn",
  "Nhân viên thân thiện",
  "Cơ sở sạch sẽ",
  "Thủ tục nhanh",
];

const CRITERIA: { key: string; label: string }[] = [
  { key: "doctor_rating", label: "Bác sĩ tư vấn" },
  { key: "staff_rating", label: "Nhân viên hỗ trợ" },
  { key: "wait_rating", label: "Thời gian chờ" },
  { key: "facility_rating", label: "Cơ sở vật chất" },
];
const EMPTY_APPOINTMENTS: Appointment[] = [];

export default function ClinicReviewForm({
  appointmentId,
  onCancel,
}: {
  appointmentId?: number;
  onCancel?: () => void;
}) {
  const queryClient = useQueryClient();
  const patientUserId = useClinicReviewIdentity();
  const [selectedAppointmentId, setSelectedAppointmentId] = useState(appointmentId ? String(appointmentId) : "");
  const [rating, setRating] = useState(0);
  const [criteria, setCriteria] = useState<Record<string, number>>({});
  const [tags, setTags] = useState<string[]>([]);
  const [comment, setComment] = useState("");
  const [isAnonymous, setIsAnonymous] = useState(true);
  const [submitted, setSubmitted] = useState(false);
  const eligibleQuery = useQuery({
    queryKey: ["clinic-reviews", "eligible", patientUserId],
    queryFn: async ({ signal }) => (await api.get<{ appointments: Appointment[] }>("/reviews/eligible", { signal })).data.appointments,
    enabled: patientUserId !== null,
  });
  const eligibleAppointments = useMemo(
    () => eligibleQuery.data ?? EMPTY_APPOINTMENTS,
    [eligibleQuery.data]
  );
  const selectedAppointmentIdForForm = appointmentId
    ? String(appointmentId)
    : eligibleAppointments.some((appointment) => String(appointment.id) === selectedAppointmentId)
      ? selectedAppointmentId
      : String(eligibleAppointments[0]?.id ?? "");
  const selectedAppointment = eligibleAppointments.find(
    (appointment) => String(appointment.id) === selectedAppointmentIdForForm
  );
  const submitMutation = useMutation({
    mutationFn: async () => api.post("/reviews", {
      appointment_id: Number(selectedAppointmentIdForForm),
      rating,
      ...criteria,
      tags,
      comment: comment.trim(),
      is_anonymous: isAnonymous,
    }),
    onSuccess: async () => {
      setSubmitted(true);
      await Promise.all([
        queryClient.invalidateQueries({ queryKey: ["clinic-reviews"] }),
        queryClient.invalidateQueries({ queryKey: ["appointments"] }),
      ]);
    },
  });

  if (submitted) {
    return (
      <div className="rounded-2xl border border-emerald-300/20 bg-emerald-400/10 p-6 text-center">
        <CheckCircle2 className="mx-auto h-9 w-9 text-emerald-400" />
        <h3 className="mt-3 font-semibold text-white">Cảm ơn bạn đã chia sẻ!</h3>
        <p className="mt-1 text-sm text-blue-100">Đánh giá đã gửi và sẽ được hiển thị sau khi kiểm duyệt.</p>
        {onCancel && <button onClick={onCancel} className="mt-4 rounded-lg border border-white/20 px-4 py-2 text-sm text-white hover:bg-white/10">Đóng</button>}
      </div>
    );
  }

  if (patientUserId === null) {
    return <p role="alert" className="text-sm text-rose-200">Không thể xác minh phiên bệnh nhân để tải lượt khám.</p>;
  }

  if (eligibleQuery.isLoading) {
    return <p className="flex items-center gap-2 text-sm text-blue-100"><Loader2 className="h-4 w-4 animate-spin" /> Đang tìm lượt khám đủ điều kiện...</p>;
  }

  if (eligibleQuery.isError) {
    return <p role="alert" className="text-sm text-rose-200">Không tải được lượt khám đủ điều kiện. Vui lòng thử tải lại trang.</p>;
  }

  if (!eligibleAppointments.length || !selectedAppointment) {
    return (
      <div className="rounded-xl border border-white/10 bg-white/5 p-5">
        <p className="font-medium text-white">Chưa có lượt khám đủ điều kiện để đánh giá</p>
        <p className="mt-1 text-sm text-blue-100">Bạn có thể gửi đánh giá sau khi một lượt khám của mình được bác sĩ xác nhận hoàn thành.</p>
        {onCancel && <button onClick={onCancel} className="mt-4 rounded-lg border border-white/20 px-4 py-2 text-sm text-white hover:bg-white/10">Đóng</button>}
      </div>
    );
  }

  return (
    <form
      className="space-y-5"
      onSubmit={(event) => {
        event.preventDefault();
        submitMutation.mutate();
      }}
    >
      {!appointmentId && (
        <label className="block text-sm font-medium text-white">
          Chọn lượt khám đã hoàn thành
          <select
            value={selectedAppointmentIdForForm}
            onChange={(event) => setSelectedAppointmentId(event.target.value)}
            className="mt-2 w-full rounded-xl border border-white/15 bg-slate-800 px-3 py-2.5 text-sm text-white"
          >
            {eligibleAppointments.map((appointment) => (
              <option key={appointment.id} value={appointment.id}>
                {format(parseISO(appointment.scheduled_at), "dd/MM/yyyy")} · {appointment.specialty?.name ?? "Khám"} · {appointment.doctor?.doctor_profile?.display_name ?? "Bác sĩ"}
              </option>
            ))}
          </select>
        </label>
      )}

      <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-white/10 bg-white/[0.04] p-4">
        <div>
          <p className="font-semibold text-white">{selectedAppointment.specialty?.name ?? "Lượt khám đã hoàn thành"}</p>
          <p className="mt-1 text-xs text-blue-200">{selectedAppointment.doctor?.doctor_profile?.display_name ?? "Bác sĩ"} · {format(parseISO(selectedAppointment.scheduled_at), "dd/MM/yyyy", { locale: vi })}</p>
        </div>
        <span className="rounded-full bg-emerald-400/10 px-3 py-1.5 text-xs font-medium text-emerald-300">Đã xác thực lượt khám</span>
      </div>

      <div className="rounded-xl border border-white/10 bg-white/[0.04] p-4">
        <p className="text-sm font-semibold text-white">Đánh giá tổng thể <span className="text-rose-400">*</span></p>
        <StarPicker value={rating} onChange={setRating} label="Đánh giá tổng thể" />
        <p className="mt-1 text-xs text-blue-100">{rating ? `${rating}/5 sao` : "Chọn số sao"}</p>
      </div>

      <div>
        <p className="text-sm font-semibold text-white">Đánh giá từng tiêu chí <span className="font-normal text-blue-200">(không bắt buộc)</span></p>
        <div className="mt-3 grid gap-3 sm:grid-cols-2">
          {CRITERIA.map(({ key, label }) => (
            <div key={key} className="rounded-xl border border-white/10 bg-white/[0.04] p-3">
              <p className="text-xs text-blue-100">{label}</p>
              <StarPicker value={criteria[key] ?? 0} onChange={(value) => setCriteria((previous) => ({ ...previous, [key]: value }))} label={label} compact />
            </div>
          ))}
        </div>
      </div>

      <div>
        <p className="text-sm font-semibold text-white">Điểm nổi bật trong trải nghiệm <span className="font-normal text-blue-200">(không bắt buộc)</span></p>
        <div className="mt-3 flex flex-wrap gap-2">
          {HIGHLIGHTS.map((highlight) => {
            const active = tags.includes(highlight);
            return (
              <button
                key={highlight}
                type="button"
                aria-pressed={active}
                onClick={() => setTags((previous) => active ? previous.filter((tag) => tag !== highlight) : [...previous, highlight])}
                className={`rounded-lg border px-3 py-2 text-xs transition ${active ? "border-sky-300 bg-sky-400/15 text-sky-100" : "border-white/15 text-blue-100 hover:bg-white/10"}`}
              >
                {highlight}
              </button>
            );
          })}
        </div>
      </div>

      <label className="block text-sm font-semibold text-white">
        Chia sẻ thêm về trải nghiệm <span className="text-rose-400">*</span>
        <span className="float-right text-xs font-normal text-blue-200">{comment.length}/500</span>
        <textarea
          required
          maxLength={500}
          minLength={3}
          value={comment}
          onChange={(event) => setComment(event.target.value)}
          rows={4}
          placeholder="Điều gì khiến bạn hài lòng hoặc bệnh viện có thể làm tốt hơn?"
          className="mt-2 w-full resize-y rounded-xl border border-white/15 bg-white/[0.06] px-4 py-3 text-sm font-normal text-white placeholder:text-blue-200/60 focus:border-sky-300 focus:outline-none"
        />
      </label>

      <label className="flex items-center gap-2 text-sm text-blue-100">
        <input type="checkbox" checked={isAnonymous} onChange={(event) => setIsAnonymous(event.target.checked)} className="h-4 w-4 accent-sky-500" />
        Hiển thị đánh giá ẩn danh
      </label>

      {submitMutation.isError && (
        <p role="alert" className="text-sm text-rose-200">
          {isAxiosError<{ error?: string }>(submitMutation.error)
            ? submitMutation.error.response?.data?.error ?? "Không thể gửi đánh giá. Vui lòng thử lại."
            : "Không thể gửi đánh giá. Vui lòng thử lại."}
        </p>
      )}

      <div className="flex flex-wrap items-center justify-between gap-3 border-t border-white/10 pt-4">
        <p className="text-xs text-blue-200">Lượt khám {format(parseISO(selectedAppointment.scheduled_at), "dd/MM/yyyy", { locale: vi })} · {selectedAppointment.specialty?.name ?? "Khám"}</p>
        <div className="flex gap-2">
          {onCancel && <button type="button" onClick={onCancel} className="rounded-lg border border-white/20 px-4 py-2.5 text-sm text-white hover:bg-white/10">Để sau</button>}
          <button
            type="submit"
            disabled={rating === 0 || comment.trim().length < 3 || submitMutation.isPending}
            className="flex items-center gap-2 rounded-lg bg-sky-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-sky-400 disabled:cursor-not-allowed disabled:opacity-40"
          >
            {submitMutation.isPending && <Loader2 className="h-4 w-4 animate-spin" />}
            Gửi đánh giá
          </button>
        </div>
      </div>
    </form>
  );
}

export function StarPicker({
  value,
  onChange,
  label,
  compact = false,
}: {
  value: number;
  onChange: (value: number) => void;
  label: string;
  compact?: boolean;
}) {
  return (
    <div className={`mt-2 flex items-center ${compact ? "gap-0.5" : "gap-2"}`}>
      {Array.from({ length: 5 }, (_, index) => {
        const star = index + 1;
        return (
          <button
            key={star}
            type="button"
            onClick={() => onChange(star)}
            aria-label={`${label}: ${star} sao`}
            aria-pressed={value === star}
            className={`flex items-center justify-center ${compact ? "h-7 w-7" : "h-11 w-11 rounded-xl border border-white/15 bg-white/[0.04] hover:bg-white/10"}`}
          >
            <Star className={`${compact ? "h-4 w-4" : "h-6 w-6"} ${star <= value ? "fill-amber-400 text-amber-400" : "text-slate-400"}`} />
          </button>
        );
      })}
    </div>
  );
}
