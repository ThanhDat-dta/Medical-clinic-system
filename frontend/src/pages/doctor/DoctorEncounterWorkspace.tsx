import { useRef, useState, type FormEvent } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { isAxiosError } from "axios";
import { format, parseISO } from "date-fns";
import { api } from "../../services/api";
import type { Appointment, PatientProfile } from "../../types";

interface EncounterMedicalRecord {
  id: number;
  record_status: string;
  diagnosis: string;
  clinical_notes: string | null;
  treatment_plan: string | null;
  is_published: boolean;
}

interface DoctorEncounter {
  id: number;
  queue_entry_id: number;
  check_in_id: number;
  doctor_id: number;
  patient_id: number;
  status: string;
  started_at: string;
  completed_at: string | null;
  abandoned_at: string | null;
  queue_number: number;
  service_date: string;
  room_snapshot: string | null;
  source: string;
  appointment_id: number | null;
  patient_code: string;
  full_name: string;
  date_of_birth: string | null;
  gender: string | null;
  medical_record: EncounterMedicalRecord | null;
}

interface DoctorPatientDetail {
  patient: PatientProfile;
  visit_history: Appointment[];
}

export default function DoctorEncounterWorkspace({
  encounterId,
  serviceDate,
}: {
  encounterId: number;
  serviceDate: string;
}) {
  const queryClient = useQueryClient();
  const [diagnosis, setDiagnosis] = useState("");
  const [clinicalNotes, setClinicalNotes] = useState("");
  const [treatmentPlan, setTreatmentPlan] = useState("");
  const recordWriteLock = useRef(false);
  const completionLock = useRef(false);
  const publishLock = useRef(false);

  const encounterQuery = useQuery({
    queryKey: ["doctor", "encounter", encounterId],
    queryFn: async () => (await api.get<{ encounter: DoctorEncounter }>(`/doctor/encounters/${encounterId}`)).data.encounter,
  });
  const patientQuery = useQuery({
    queryKey: ["doctor", "patients", encounterQuery.data?.patient_id],
    queryFn: async () => (await api.get<DoctorPatientDetail>(`/doctor/patients/${encounterQuery.data!.patient_id}`)).data,
    enabled: encounterQuery.data !== undefined,
  });

  const medicalRecordMutation = useMutation({
    mutationFn: async () => api.post("/doctor/medical-records", {
      encounter_id: encounterId,
      diagnosis: diagnosis.trim(),
      clinical_notes: clinicalNotes.trim() || null,
      treatment_plan: treatmentPlan.trim() || null,
    }),
    onSuccess: async () => {
      await Promise.all([
        queryClient.invalidateQueries({ queryKey: ["doctor", "encounter", encounterId] }),
        queryClient.invalidateQueries({ queryKey: ["doctor", "queue", serviceDate] }),
        queryClient.invalidateQueries({ queryKey: ["doctor", "appointments", serviceDate] }),
        queryClient.invalidateQueries({ queryKey: ["doctor", "patients", encounterQuery.data?.patient_id] }),
      ]);
    },
    onSettled: () => {
      recordWriteLock.current = false;
    },
  });
  const completeMutation = useMutation({
    mutationFn: async () => api.patch(`/doctor/encounters/${encounterId}/complete`),
    onSuccess: async () => {
      await Promise.all([
        queryClient.invalidateQueries({ queryKey: ["doctor", "encounter", encounterId] }),
        queryClient.invalidateQueries({ queryKey: ["doctor", "queue", serviceDate] }),
        queryClient.invalidateQueries({ queryKey: ["doctor", "appointments", serviceDate] }),
        queryClient.invalidateQueries({ queryKey: ["doctor", "patients", encounterQuery.data?.patient_id] }),
      ]);
    },
    onSettled: () => {
      completionLock.current = false;
    },
  });
    const publishMutation = useMutation({
      mutationFn: async (recordId: number) =>
        api.patch(`/doctor/medical-records/${recordId}/publish`),
      onSuccess: async () => {
        await Promise.all([
          queryClient.invalidateQueries({ queryKey: ["doctor", "encounter", encounterId] }),
          queryClient.invalidateQueries({ queryKey: ["doctor", "queue", serviceDate] }),
          queryClient.invalidateQueries({ queryKey: ["doctor", "appointments", serviceDate] }),
          queryClient.invalidateQueries({ queryKey: ["doctor", "patients", encounterQuery.data?.patient_id] }),
        ]);
      },
      onSettled: () => {
        publishLock.current = false;
      },
    });

  function saveMedicalRecord(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (diagnosis.trim() && !recordWriteLock.current && !medicalRecordMutation.isPending) {
      recordWriteLock.current = true;
      medicalRecordMutation.mutate();
    }
  }

  function completeEncounter() {
    if (!completionLock.current && !completeMutation.isPending) {
      completionLock.current = true;
      completeMutation.mutate();
    }
  }
    function publishMedicalRecord() {
      const encounter = encounterQuery.data;
      const record = encounter?.medical_record;

      if (
        encounter?.status === "completed" &&
        record &&
        !record.is_published &&
        !publishLock.current &&
        !publishMutation.isPending
      ) {
        publishLock.current = true;
        publishMutation.mutate(record.id);
      }
    }

  return (
    <section aria-label="Không gian lượt khám" className="rounded-2xl border border-primary/20 bg-white p-5 shadow-sm">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <p className="text-xs font-semibold uppercase tracking-wide text-primary">Không gian lượt khám</p>
          <h2 className="mt-1 text-lg font-semibold text-gray-900">Encounter #{encounterId}</h2>
        </div>
        <div className="flex items-center gap-2">
          {encounterQuery.data && (
            <span className="rounded-full bg-primary/10 px-3 py-1 text-xs font-medium text-primary">
              {encounterQuery.data.status === "in_progress" ? "Đang khám" : encounterQuery.data.status}
            </span>
          )}
          <button
            type="button"
            onClick={() => void encounterQuery.refetch()}
            disabled={encounterQuery.isFetching}
            className="rounded-lg border border-gray-200 px-3 py-1.5 text-xs font-medium text-gray-700 disabled:opacity-50"
          >
            {encounterQuery.isFetching ? "Đang tải..." : "Làm mới lượt khám"}
          </button>
        </div>
      </div>

      {encounterQuery.isLoading && <p role="status" className="mt-4 text-sm text-gray-500">Đang tải lượt khám...</p>}
      {encounterQuery.isError && (
        <p role="alert" className="mt-4 rounded-lg bg-danger/10 p-3 text-sm text-danger">
          {getEncounterErrorMessage(encounterQuery.error)}
        </p>
      )}

      {encounterQuery.data && (
        <div className="mt-4 space-y-4">
          <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <Info label="Bệnh nhân" value={encounterQuery.data.full_name} />
            <Info label="Mã bệnh nhân" value={encounterQuery.data.patient_code} />
            <Info label="Số thứ tự" value={`#${encounterQuery.data.queue_number}`} />
            <Info label="Phòng" value={encounterQuery.data.room_snapshot?.trim() || "Chưa được chỉ định"} />
          </div>

          <div className="rounded-xl border border-gray-100 p-4">
            <h3 className="font-semibold text-gray-900">Dị ứng, tiền sử và lượt khám trước</h3>
            {patientQuery.isLoading && <p role="status" className="mt-2 text-sm text-gray-500">Đang tải thông tin trong phạm vi được phân quyền...</p>}
            {patientQuery.isError && (
              <p role="alert" className="mt-2 text-sm text-amber-700">
                Không thể tải hồ sơ bệnh nhân trong phạm vi được phân quyền. Thông tin encounter vẫn được giới hạn theo bác sĩ phụ trách.
              </p>
            )}
            {patientQuery.data && (
              <div className="mt-3 grid gap-4 md:grid-cols-2">
                <div>
                  <p className="text-xs font-semibold uppercase text-gray-500">Dị ứng</p>
                  {patientQuery.data.patient.patient_allergies?.length ? (
                    <ul className="mt-1 list-inside list-disc text-sm text-gray-700">
                      {patientQuery.data.patient.patient_allergies.map((allergy) => (
                        <li key={allergy.id}>
                          {allergy.allergen}{allergy.reaction ? ` — ${allergy.reaction}` : ""}
                          {allergy.verification_status === "verified" ? " (đã xác minh)" : " (chưa xác minh)"}
                        </li>
                      ))}
                    </ul>
                  ) : <p className="mt-1 text-sm text-gray-500">Chưa có thông tin dị ứng.</p>}

                  <p className="mt-3 text-xs font-semibold uppercase text-gray-500">Tiền sử y tế</p>
                  {patientQuery.data.patient.patient_medical_history?.length ? (
                    <ul className="mt-1 list-inside list-disc text-sm text-gray-700">
                      {patientQuery.data.patient.patient_medical_history.map((item) => (
                        <li key={item.id}>
                          {item.condition_name}{item.notes ? ` — ${item.notes}` : ""}
                          {item.verification_status === "verified" ? " (đã xác minh)" : " (chưa xác minh)"}
                        </li>
                      ))}
                    </ul>
                  ) : <p className="mt-1 text-sm text-gray-500">Chưa có thông tin tiền sử.</p>}
                </div>

                <div>
                  <p className="text-xs font-semibold uppercase text-gray-500">Lịch sử khám trong phạm vi bác sĩ</p>
                  {patientQuery.data.visit_history.length ? (
                    <ul className="mt-1 space-y-2 text-sm text-gray-700">
                      {patientQuery.data.visit_history.map((visit) => (
                        <li key={visit.id} className="rounded-lg bg-gray-50 p-2">
                          <span className="font-medium">{format(parseISO(visit.scheduled_at), "dd/MM/yyyy HH:mm")}</span>
                          {" · "}{visit.medical_record?.diagnosis || visit.specialty?.name || "Chưa có chẩn đoán"}
                          {" · "}{visit.status}
                        </li>
                      ))}
                    </ul>
                  ) : <p className="mt-1 text-sm text-gray-500">Chưa có lượt khám trước trong phạm vi truy cập.</p>}
                </div>
              </div>
            )}
          </div>

          {encounterQuery.data.medical_record ? (
            <div className="rounded-xl border border-success/20 bg-success/5 p-4">
              <p className="text-xs font-semibold uppercase text-success">Hồ sơ khám đã lưu · {encounterQuery.data.medical_record.record_status}</p>
              <p className="mt-2 text-sm text-gray-800"><strong>Chẩn đoán:</strong> {encounterQuery.data.medical_record.diagnosis}</p>
              {encounterQuery.data.medical_record.clinical_notes && (
                <p className="mt-1 text-sm text-gray-700"><strong>Ghi chú lâm sàng:</strong> {encounterQuery.data.medical_record.clinical_notes}</p>
              )}
              {encounterQuery.data.medical_record.treatment_plan && (
                <p className="mt-1 text-sm text-gray-700"><strong>Điều trị:</strong> {encounterQuery.data.medical_record.treatment_plan}</p>
              )}
            </div>
          ) : encounterQuery.data.status === "in_progress" ? (
            <form onSubmit={saveMedicalRecord} className="space-y-3 rounded-xl border border-gray-100 p-4">
              <h3 className="font-semibold text-gray-900">Hồ sơ khám bệnh</h3>
              <label className="block text-sm font-medium text-gray-700">
                Chẩn đoán *
                <textarea
                  required
                  value={diagnosis}
                  onChange={(event) => setDiagnosis(event.target.value)}
                  rows={2}
                  className="mt-1 block w-full rounded-lg border border-gray-200 px-3 py-2 text-sm"
                  placeholder="Nhập chẩn đoán"
                />
              </label>
              <label className="block text-sm font-medium text-gray-700">
                Ghi chú lâm sàng
                <textarea
                  value={clinicalNotes}
                  onChange={(event) => setClinicalNotes(event.target.value)}
                  rows={3}
                  className="mt-1 block w-full rounded-lg border border-gray-200 px-3 py-2 text-sm"
                  placeholder="Triệu chứng, kết quả thăm khám..."
                />
              </label>
              <label className="block text-sm font-medium text-gray-700">
                Phác đồ điều trị
                <textarea
                  value={treatmentPlan}
                  onChange={(event) => setTreatmentPlan(event.target.value)}
                  rows={2}
                  className="mt-1 block w-full rounded-lg border border-gray-200 px-3 py-2 text-sm"
                  placeholder="Hướng điều trị"
                />
              </label>
              {medicalRecordMutation.isError && (
                <p role="alert" className="text-sm text-danger">{getEncounterErrorMessage(medicalRecordMutation.error)}</p>
              )}
              {medicalRecordMutation.isSuccess && <p role="status" className="text-sm text-success">Hồ sơ khám đã được lưu.</p>}
              <button
                type="submit"
                disabled={medicalRecordMutation.isPending || medicalRecordMutation.isSuccess || !diagnosis.trim()}
                className="rounded-lg bg-primary px-4 py-2 text-sm font-medium text-white disabled:cursor-not-allowed disabled:opacity-50"
              >
                {medicalRecordMutation.isPending ? "Đang lưu..." : medicalRecordMutation.isSuccess ? "Đã gửi hồ sơ" : "Lưu hồ sơ khám"}
              </button>
            </form>
          ) : null}

          {encounterQuery.data.status === "in_progress" && encounterQuery.data.medical_record && (
            <div>
              {completeMutation.isError && (
                <p role="alert" className="mb-3 rounded-lg bg-danger/10 p-3 text-sm text-danger">
                  Không thể hoàn tất encounter: {getEncounterErrorMessage(completeMutation.error)}
                </p>
              )}
              {completeMutation.isSuccess && (
                <p role="status" className="mb-3 text-sm text-success">Yêu cầu hoàn tất đã được xác nhận; hàng đợi và lịch sử đang được cập nhật.</p>
              )}
              <button
                type="button"
                onClick={completeEncounter}
                disabled={completeMutation.isPending || completeMutation.isSuccess}
                className="rounded-lg bg-success px-4 py-2 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50"
              >
                {completeMutation.isPending ? "Đang hoàn tất..." : "Hoàn tất lượt khám"}
              </button>
            </div>
          )}
          {encounterQuery.data.status === "completed" && (
            <div className="space-y-3">
              <p role="status" className="rounded-lg bg-success/10 p-3 text-sm text-success">
                Lượt khám đã hoàn tất{encounterQuery.data.completed_at ? ` lúc ${encounterQuery.data.completed_at}` : ""}.
              </p>

              {encounterQuery.data.medical_record && (
                <div className="space-y-2">
                  {publishMutation.isError && (
                    <p role="alert" className="rounded-lg bg-danger/10 p-3 text-sm text-danger">
                      Không thể công bố hồ sơ: {getEncounterErrorMessage(publishMutation.error)}
                    </p>
                  )}

                  {encounterQuery.data.medical_record.is_published ? (
                    <p role="status" className="text-sm font-medium text-success">
                      Hồ sơ khám đã được công bố.
                    </p>
                  ) : (
                    <button
                      type="button"
                      onClick={publishMedicalRecord}
                      disabled={publishMutation.isPending}
                      className="rounded-lg bg-primary px-4 py-2 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50"
                    >
                      {publishMutation.isPending ? "Đang công bố..." : "Công bố kết quả khám"}
                    </button>
                  )}
                </div>
              )}
            </div>
          )}
        </div>
      )}
    </section>
  );
}

function getEncounterErrorMessage(error: unknown): string {
  if (!isAxiosError<{ error?: unknown }>(error)) {
    return "Không thể hoàn tất thao tác lượt khám. Vui lòng thử lại.";
  }
  if (typeof error.response?.data?.error === "string") {
    return error.response.data.error;
  }
  switch (error.response?.status) {
    case 401:
      return "Phiên đăng nhập không hợp lệ hoặc đã hết hạn. Vui lòng đăng nhập lại.";
    case 403:
    case 404:
      return "Không tìm thấy lượt khám trong phạm vi được phân quyền.";
    case 409:
      return "Trạng thái lượt khám đã thay đổi. Hãy tải lại hàng đợi để xác minh.";
    default:
      return "Không thể tải hoặc cập nhật lượt khám. Vui lòng thử lại.";
  }
}

function Info({ label, value }: { label: string; value: string }) {
  return (
    <div className="rounded-lg bg-gray-50 p-3">
      <p className="text-[10px] uppercase tracking-wide text-gray-400">{label}</p>
      <p className="mt-0.5 text-sm font-medium text-gray-800">{value}</p>
    </div>
  );
}
