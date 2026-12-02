import { useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { format, parseISO } from "date-fns";
import { api } from "../services/api";
import type { Appointment, Doctor } from "../types";

type TransferSlot = {
  start: string;
  end: string;
  room: string;
  doctor_schedule_id: number;
};

type Props = {
  appointment: Appointment;
  scope: "patient" | "admin";
  onClose: () => void;
  onSuccess: () => void;
};

export default function DoctorTransferDialog({ appointment, scope, onClose, onSuccess }: Props) {
  const queryClient = useQueryClient();
  const [doctorId, setDoctorId] = useState("");
  const [date, setDate] = useState(format(new Date(), "yyyy-MM-dd"));
  const [selectedSlot, setSelectedSlot] = useState("");
  const basePath = scope === "admin" ? "/admin/appointments" : "/appointments";

  const { data: doctors = [], isLoading: doctorsLoading } = useQuery({
    queryKey: ["doctors", "doctor-transfer"],
    queryFn: async () => (await api.get<{ doctors: Doctor[] }>("/doctors")).data.doctors,
  });

  const { data: slots = [], isLoading: slotsLoading, isError: slotsError, refetch } = useQuery({
    queryKey: ["doctor-transfer-slots", scope, appointment.id, doctorId, date],
    queryFn: async () => (
      await api.get<{ slots: TransferSlot[] }>(
        `${basePath}/${appointment.id}/doctor-transfer-slots`,
        { params: { doctor_id: Number(doctorId), date } }
      )
    ).data.slots,
    enabled: !!doctorId && !!date,
  });

  const transferMutation = useMutation({
    mutationFn: async () => api.patch(`${basePath}/${appointment.id}/transfer-doctor`, {
      doctor_id: Number(doctorId),
      date,
      ...(selectedSlot ? { scheduled_at: selectedSlot } : {}),
    }),
    onSuccess: async () => {
      await queryClient.invalidateQueries({ queryKey: ["appointments"] });
      await queryClient.invalidateQueries({ queryKey: ["admin", "appointments"] });
      await queryClient.invalidateQueries({ queryKey: ["admin", "appointment-queue"] });
      await queryClient.invalidateQueries({ queryKey: ["patients", "me"] });
      await queryClient.invalidateQueries({ queryKey: ["doctor-transfer-slots"] });
      onSuccess();
      onClose();
    },
  });

  const error = transferMutation.error as {
    response?: { data?: { message?: string; error?: string } };
  } | null;
  const errorMessage = error?.response?.data?.message
    ?? error?.response?.data?.error
    ?? "Không thể chuyển bác sĩ. Vui lòng kiểm tra lại lịch trống và thử lại.";

  const availableDoctors = doctors.filter(
    (doctor) => doctor.id !== appointment.doctor_id
      && (!doctor.employment_status || doctor.employment_status === "active")
  );

  return (
    <div
      className="fixed inset-0 z-[70] flex items-center justify-center bg-slate-950/70 p-4"
      onMouseDown={(event) => {
        if (event.target === event.currentTarget && !transferMutation.isPending) onClose();
      }}
    >
      <section
        role="dialog"
        aria-modal="true"
        aria-labelledby="doctor-transfer-title"
        className="w-full max-w-xl max-h-[90vh] overflow-y-auto rounded-2xl bg-white p-6 shadow-2xl"
      >
        <header className="mb-4 flex items-start justify-between gap-4">
          <div>
            <p className="text-xs font-semibold uppercase tracking-wide text-primary">
              Lịch khám #{appointment.id}
            </p>
            <h2 id="doctor-transfer-title" className="mt-1 text-xl font-semibold text-gray-900">
              Chuyển bác sĩ khám
            </h2>
          </div>
          <button
            type="button"
            onClick={onClose}
            disabled={transferMutation.isPending}
            aria-label="Đóng"
            className="rounded-lg px-3 py-1 text-gray-500 hover:bg-gray-100 disabled:opacity-50"
          >
            ×
          </button>
        </header>

        <div className="mb-4 rounded-lg bg-gray-50 p-3 text-sm text-gray-600">
          Lịch hiện tại: <strong>{format(parseISO(appointment.scheduled_at), "HH:mm dd/MM/yyyy")}</strong>
          <br />
          Bác sĩ hiện tại: <strong>{appointment.doctor?.doctor_profile?.display_name ?? `Bác sĩ #${appointment.doctor_id}`}</strong>
        </div>

        <div className="space-y-4">
          <label className="block text-sm font-medium text-gray-700">
            Bác sĩ muốn chuyển sang
            <select
              value={doctorId}
              onChange={(event) => {
                setDoctorId(event.target.value);
                setSelectedSlot("");
                transferMutation.reset();
              }}
              disabled={doctorsLoading || transferMutation.isPending}
              className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2"
            >
              <option value="">-- Chọn bác sĩ --</option>
              {availableDoctors.map((doctor) => (
                <option key={doctor.id} value={doctor.id}>
                  {doctor.doctor_profile?.display_name ?? `Bác sĩ #${doctor.id}`}
                  {doctor.specialty?.name ? ` · ${doctor.specialty.name}` : ""}
                </option>
              ))}
            </select>
          </label>

          <label className="block text-sm font-medium text-gray-700">
            Ngày muốn khám
            <input
              type="date"
              min={format(new Date(), "yyyy-MM-dd")}
              value={date}
              onChange={(event) => {
                setDate(event.target.value);
                setSelectedSlot("");
                transferMutation.reset();
              }}
              className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2"
            />
          </label>

          {doctorId && (
            <div>
              <div className="mb-2 flex items-center justify-between gap-2">
                <p className="text-sm font-medium text-gray-700">Khung giờ còn trống</p>
                {slots.length > 0 && (
                  <span className="text-xs text-gray-500">{slots.length} khung giờ</span>
                )}
              </div>

              {slotsLoading && <p className="text-sm text-gray-500">Đang tìm lịch trống...</p>}

              {slotsError && (
                <div className="rounded-lg bg-danger/10 p-3 text-sm text-danger">
                  Không tải được lịch trống.
                  <button type="button" onClick={() => refetch()} className="ml-2 underline">Thử lại</button>
                </div>
              )}

              {!slotsLoading && !slotsError && slots.length > 0 && (
                <>
                  <div className="grid grid-cols-2 gap-2 sm:grid-cols-3">
                    {slots.map((slot) => (
                      <button
                        key={`${slot.doctor_schedule_id}-${slot.start}`}
                        type="button"
                        onClick={() => {
                          setSelectedSlot(slot.start);
                          transferMutation.reset();
                        }}
                        className={`rounded-lg border px-3 py-2 text-left text-sm ${
                          selectedSlot === slot.start
                            ? "border-primary bg-primary/10 text-primary"
                            : "border-gray-200 hover:border-primary"
                        }`}
                      >
                        <span className="block font-semibold">{format(parseISO(slot.start), "HH:mm")}</span>
                        <span className="block text-xs text-gray-500">
                          {slot.room ? `Phòng ${slot.room}` : "Chưa có phòng"}
                        </span>
                      </button>
                    ))}
                  </div>
                  <p className="mt-2 text-xs text-gray-500">
                    Chọn một khung giờ cụ thể hoặc để trống để hệ thống tự chọn giờ trống gần nhất trong ngày này.
                  </p>
                </>
              )}

              {!slotsLoading && !slotsError && slots.length === 0 && (
                <div className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800">
                  Bác sĩ này hiện không còn giờ trống trong ngày đã chọn. Lịch cũ vẫn được giữ nguyên.
                  Bạn có thể chọn ngày khác, chọn bác sĩ khác hoặc đóng cửa sổ để giữ lịch hiện tại.
                  Nếu muốn hủy lịch, hãy sử dụng chức năng Hủy riêng.
                </div>
              )}
            </div>
          )}

          {transferMutation.isError && (
            <div role="alert" className="rounded-lg bg-danger/10 p-3 text-sm text-danger">
              {errorMessage}
              <button
                type="button"
                onClick={() => refetch()}
                className="ml-2 underline"
              >
                Cập nhật giờ trống
              </button>
            </div>
          )}

          <div className="flex flex-wrap justify-end gap-2 border-t border-gray-100 pt-4">
            <button
              type="button"
              onClick={onClose}
              disabled={transferMutation.isPending}
              className="rounded-lg border border-gray-200 px-4 py-2 text-sm"
            >
              Giữ lịch cũ
            </button>
            <button
              type="button"
              onClick={() => transferMutation.mutate()}
              disabled={!doctorId || !date || slotsLoading || slotsError || slots.length === 0 || transferMutation.isPending}
              className="rounded-lg bg-primary px-4 py-2 text-sm font-medium text-white disabled:opacity-50"
            >
              {transferMutation.isPending
                ? "Đang chuyển..."
                : selectedSlot
                  ? "Xác nhận chuyển bác sĩ"
                  : "Chuyển sang giờ trống gần nhất"}
            </button>
          </div>
        </div>
      </section>
    </div>
  );
}
