import { useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { BellRing, Loader2, X } from "lucide-react";
import { format, parseISO } from "date-fns";
import { api } from "../services/api";
import { getApiErrorMessage } from "../utils/apiError";

interface WaitlistEntry {
  id: number;
  doctor_id: number;
  desired_date: string;
  desired_shift: "morning" | "afternoon" | "evening";
  appointment_type: string;
  status: "waiting" | "offered";
  offered_slot_at?: string | null;
  offer_expires_at?: string | null;
  doctor?: {
    doctor_profile?: { display_name?: string };
  };
}

interface WaitlistAppointment {
  id: number;
  status: string;
}

const SHIFT_LABELS = {
  morning: "Buổi sáng (trước 12:00)",
  afternoon: "Buổi chiều (12:00–16:59)",
  evening: "Buổi tối (từ 17:00)",
} as const;

export default function WaitlistPanel({
  doctorId,
  date,
  appointmentType,
  noSlots,
  onAccepted,
}: {
  doctorId: number;
  date: string;
  appointmentType: string;
  noSlots: boolean;
  onAccepted: (appointment: WaitlistAppointment, notificationWarning?: string | null) => void;
}) {
  const queryClient = useQueryClient();
  const [shift, setShift] = useState<keyof typeof SHIFT_LABELS>("morning");
  const [error, setError] = useState<string | null>(null);
  const { data: entries } = useQuery({
    queryKey: ["waitlist", "mine"],
    queryFn: async () =>
      (await api.get<{ waitlist_entries: WaitlistEntry[] }>("/waitlist")).data.waitlist_entries,
    refetchInterval: 30_000,
  });
  const joinMutation = useMutation({
    mutationFn: async () => api.post("/waitlist", {
      doctor_id: doctorId,
      desired_date: date,
      desired_shift: shift,
      appointment_type: appointmentType,
    }),
    onSuccess: async () => {
      setError(null);
      await queryClient.invalidateQueries({ queryKey: ["waitlist", "mine"] });
    },
    onError: (requestError: unknown) =>
      setError(getApiErrorMessage(requestError, "Không thể đăng ký hàng chờ.")),
  });
  const cancelMutation = useMutation({
    mutationFn: async (id: number) => api.delete(`/waitlist/${id}`),
    onSuccess: async () => {
      setError(null);
      await queryClient.invalidateQueries({ queryKey: ["waitlist", "mine"] });
    },
    onError: (requestError: unknown) =>
      setError(getApiErrorMessage(requestError, "Không thể hủy đăng ký hàng chờ.")),
  });
  const acceptMutation = useMutation({
    mutationFn: async (id: number) =>
      (await api.post<{ appointment: WaitlistAppointment; notification_warning?: string | null }>(`/waitlist/${id}/accept`)).data,
    onSuccess: async ({ appointment, notification_warning }) => {
      setError(null);
      await Promise.all([
        queryClient.invalidateQueries({ queryKey: ["waitlist", "mine"] }),
        queryClient.invalidateQueries({ queryKey: ["appointments"] }),
      ]);
      onAccepted(appointment, notification_warning);
    },
    onError: async (requestError: unknown) => {
      setError(getApiErrorMessage(requestError, "Không thể nhận khung giờ được mời."));
      await queryClient.invalidateQueries({ queryKey: ["waitlist", "mine"] });
    },
  });
  const alreadyJoined = entries?.some((entry) =>
    entry.doctor_id === doctorId
      && entry.desired_date.slice(0, 10) === date
      && entry.desired_shift === shift
      && ["waiting", "offered"].includes(entry.status)
  );

  return (
    <section className="mt-5 rounded-xl border border-blue-100 bg-blue-50/50 p-4">
      <div className="flex items-start gap-2">
        <BellRing className="mt-0.5 h-4 w-4 shrink-0 text-primary" />
        <div className="min-w-0 flex-1">
          <p className="text-sm font-semibold text-gray-800">Hàng chờ khung giờ trống</p>
          <p className="mt-1 text-xs text-gray-500">
            Khi có chỗ trống đúng ca, bạn được mời xác nhận trong 5 phút. Lời mời giữ chỗ tạm thời.
          </p>
        </div>
      </div>

      {noSlots && (
        <div className="mt-3 flex flex-wrap items-center gap-2">
          <select
            aria-label="Ca mong muốn"
            value={shift}
            onChange={(event) => setShift(event.target.value as keyof typeof SHIFT_LABELS)}
            className="rounded-lg border border-gray-200 bg-white px-2.5 py-2 text-xs"
          >
            {Object.entries(SHIFT_LABELS).map(([value, label]) => (
              <option key={value} value={value}>{label}</option>
            ))}
          </select>
          <button
            type="button"
            onClick={() => joinMutation.mutate()}
            disabled={joinMutation.isPending || alreadyJoined}
            className="flex items-center gap-2 rounded-lg bg-primary px-3 py-2 text-xs font-medium text-white disabled:opacity-50"
          >
            {joinMutation.isPending && <Loader2 className="h-3.5 w-3.5 animate-spin" />}
            {alreadyJoined ? "Đã đăng ký chờ ca này" : "Đăng ký hàng chờ"}
          </button>
        </div>
      )}

      {error && <p role="alert" className="mt-3 text-xs text-danger">{error}</p>}
      {!!entries?.length && (
        <div className="mt-3 space-y-2 border-t border-blue-100 pt-3">
          {entries.map((entry) => (
            <div key={entry.id} className="flex flex-wrap items-center gap-2 rounded-lg bg-white px-3 py-2">
              <div className="min-w-0 flex-1">
                <p className="text-xs font-medium text-gray-800">
                  {entry.doctor?.doctor_profile?.display_name ?? "Bác sĩ"} · {format(parseISO(entry.desired_date.slice(0, 10)), "dd/MM/yyyy")}
                </p>
                <p className="text-[11px] text-gray-500">
                  {entry.status === "offered" && entry.offered_slot_at
                    ? `Được mời lúc ${format(parseISO(entry.offered_slot_at), "HH:mm dd/MM")} — xác nhận trước ${entry.offer_expires_at ? format(parseISO(entry.offer_expires_at), "HH:mm:ss") : "hết hạn"}`
                    : `Đang chờ · ${SHIFT_LABELS[entry.desired_shift]}`}
                </p>
              </div>
              {entry.status === "offered" ? (
                <button
                  type="button"
                  onClick={() => acceptMutation.mutate(entry.id)}
                  disabled={acceptMutation.isPending}
                  className="rounded-lg bg-success px-3 py-1.5 text-xs font-medium text-white disabled:opacity-50"
                >
                  Nhận lịch
                </button>
              ) : null}
              <button
                type="button"
                aria-label="Hủy hàng chờ"
                onClick={() => cancelMutation.mutate(entry.id)}
                disabled={cancelMutation.isPending || acceptMutation.isPending}
                className="rounded p-1 text-gray-400 hover:text-danger"
              >
                <X className="h-4 w-4" />
              </button>
            </div>
          ))}
        </div>
      )}
    </section>
  );
}
