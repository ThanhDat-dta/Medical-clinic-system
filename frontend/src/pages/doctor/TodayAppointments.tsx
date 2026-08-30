import { useState } from "react";
import { useQuery, useMutation, useQueryClient } from "@tanstack/react-query";
import { format, parseISO } from "date-fns";
import { Phone, CheckCircle2, XCircle, Loader2 } from "lucide-react";
import { api } from "../../services/api";
import type { Appointment } from "../../types";

const STATUS_LABEL: Record<string, { label: string; cls: string }> = {
  pending: { label: "Chờ khám", cls: "bg-amber-100 text-amber-700" },
  confirmed: { label: "Chờ khám", cls: "bg-amber-100 text-amber-700" },
  checked_in: { label: "Đang khám", cls: "bg-blue-100 text-blue-700" },
  in_progress: { label: "Đang khám", cls: "bg-blue-100 text-blue-700" },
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

export default function DoctorTodayAppointments() {
  const queryClient = useQueryClient();
  const today = format(new Date(), "yyyy-MM-dd");
  const [filter, setFilter] = useState("all");
  const [selectedId, setSelectedId] = useState<number | null>(null);
  const [note, setNote] = useState("");

  const { data: appointments, isLoading } = useQuery({
    queryKey: ["doctor", "appointments", today],
    queryFn: async () =>
      (await api.get<{ appointments: Appointment[] }>("/doctor/appointments", { params: { date: today } })).data.appointments,
  });

  const selected = appointments?.find((a) => a.id === selectedId) ?? appointments?.[0];

  const completeMutation = useMutation({
    mutationFn: async (id: number) => api.patch(`/appointments/${id}/complete`),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ["doctor", "appointments", today] }),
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
    if (filter === "waiting") return ["pending", "confirmed"].includes(a.status);
    if (filter === "active") return ["checked_in", "in_progress"].includes(a.status);
    if (filter === "done") return a.status === "completed";
    return true;
  });

  return (
    <div className="grid lg:grid-cols-[380px_1fr] gap-6 items-start">
      <div className="bg-white rounded-2xl border border-gray-100 overflow-hidden">
        <div className="p-4 border-b border-gray-100">
          <p className="font-semibold text-gray-900 mb-3">Lịch hẹn {format(new Date(), "dd/MM/yyyy")}</p>
          <div className="flex gap-1.5 flex-wrap">
            {FILTER_TABS.map((t) => (
              <button
                key={t.key}
                onClick={() => setFilter(t.key)}
                className={`text-xs font-medium px-3 py-1.5 rounded-full border ${
                  filter === t.key ? "border-primary text-primary bg-primary/5" : "border-gray-200 text-gray-500"
                }`}
              >
                {t.label}
              </button>
            ))}
          </div>
        </div>
        <div className="divide-y divide-gray-100 max-h-[70vh] overflow-y-auto">
          {filtered.map((a) => {
            const status = STATUS_LABEL[a.status] ?? { label: a.status, cls: "bg-gray-100 text-gray-500" };
            return (
              <button
                key={a.id}
                onClick={() => {
                  setSelectedId(a.id);
                  setNote(a.doctor_visit_note ?? "");
                }}
                className={`w-full text-left px-4 py-3 flex items-center justify-between gap-2 ${
                  selected?.id === a.id ? "bg-primary/5" : "hover:bg-gray-50"
                }`}
              >
                <div>
                  <p className="text-sm font-medium text-gray-900">
                    {format(parseISO(a.scheduled_at), "HH:mm")} · {a.patient?.full_name}
                  </p>
                  <p className="text-xs text-gray-400">{a.patient_note || a.specialty?.name}</p>
                </div>
                <span className={`text-[11px] font-medium px-2 py-0.5 rounded-full shrink-0 ${status.cls}`}>{status.label}</span>
              </button>
            );
          })}
          {!isLoading && filtered.length === 0 && (
            <p className="text-center text-gray-400 text-sm py-10">Không có lịch hẹn nào.</p>
          )}
        </div>
      </div>

      {selected && (
        <div className="space-y-4">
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
              <div className="flex gap-2">
                {selected.status !== "completed" && selected.status !== "cancelled" && (
                  <>
                    <button
                      onClick={() => completeMutation.mutate(selected.id)}
                      disabled={completeMutation.isPending}
                      className="flex items-center gap-1.5 text-sm font-medium px-3 py-2 rounded-lg bg-success text-white"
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
                )}
              </div>
            </div>

            <div className="mt-4 pt-4 border-t border-gray-100">
              <p className="text-xs font-semibold text-gray-400 uppercase tracking-wide mb-1.5">Lý do khám</p>
              <p className="text-sm text-gray-700 bg-gray-50 rounded-lg p-3">{selected.patient_note || "Không có ghi chú."}</p>
            </div>
          </div>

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

function InfoBox({ label, value }: { label: string; value: string }) {
  return (
    <div className="bg-gray-50 rounded-lg p-3">
      <p className="text-[10px] text-gray-400 uppercase tracking-wide">{label}</p>
      <p className="text-sm font-medium text-gray-800 mt-0.5">{value}</p>
    </div>
  );
}