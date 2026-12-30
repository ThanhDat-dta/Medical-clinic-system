import { useEffect, useRef, useState, type FormEvent } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { isAxiosError } from "axios";
import { format, parseISO } from "date-fns";
import { api } from "../../services/api";
import type {
  Appointment,
  PatientProfile,
  Medication,
  Prescription,
} from "../../types";

interface EncounterMedicalRecord {
  id: number;
  record_status: string;
  diagnosis: string;
  clinical_notes: string | null;
  treatment_plan: string | null;
  blood_pressure: string | null;
  heart_rate: number | null;
  spo2: number | null;
  weight_at_visit: number | null;
  advice_note: string | null;
  follow_up_note: string | null;
  is_published: boolean;
  prescriptions?: Prescription[];
}

type PrescriptionDraft = {
  id?: number;
  medication_id: string;
  dosage: string;
  quantity_mode: "scheduled" | "manual";
  units_per_dose: string;
  frequency_per_day: string;
  duration_days: string;
  total_quantity: string;
  instructions: string;
};

const emptyPrescription: PrescriptionDraft = {
  medication_id: "",
  dosage: "",
  quantity_mode: "scheduled",
  units_per_dose: "1",
  frequency_per_day: "",
  duration_days: "",
  total_quantity: "",
  instructions: "",
};

function getPrescriptionTotalQuantity(item: PrescriptionDraft): number {
  const total =
    item.quantity_mode === "manual"
      ? Number(item.total_quantity)
      : Number(item.units_per_dose) *
        Number(item.frequency_per_day) *
        Number(item.duration_days);

  return Number.isFinite(total) && total > 0 ? total : 0;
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
  const [prescriptions, setPrescriptions] = useState<PrescriptionDraft[]>([]);
  const [hydratedKey, setHydratedKey] = useState<string | null>(null);
  const [apiPrescriptionWarnings, setApiPrescriptionWarnings] =
  useState<string[]>([]);

  const recordWriteLock = useRef(false);
  const completionLock = useRef(false);
  const publishLock = useRef(false);
  useEffect(() => {
    setApiPrescriptionWarnings([]);
  }, [encounterId]);

  const encounterQuery = useQuery({
    queryKey: ["doctor", "encounter", encounterId],
    queryFn: async () => (await api.get<{ encounter: DoctorEncounter }>(`/doctor/encounters/${encounterId}`)).data.encounter,
  });

  const encounter = encounterQuery.data;
  const record = encounter?.medical_record;

  const hydrationKey = encounter
    ? `${encounter.id}:${record?.id ?? "new"}`
    : null;

  if (hydrationKey !== null && hydratedKey !== hydrationKey) {
    setHydratedKey(hydrationKey);

    if (!record) {
      setDiagnosis("");
      setClinicalNotes("");
      setTreatmentPlan("");
      setPrescriptions([]);
    } else {
      setDiagnosis(record.diagnosis ?? "");
      setClinicalNotes(record.clinical_notes ?? "");
      setTreatmentPlan(record.treatment_plan ?? "");

      const savedPrescriptions = record.prescriptions ?? [];

      setPrescriptions(
        savedPrescriptions.length > 1
          ? []
          : (savedPrescriptions[0]?.prescription_items ?? []).map((item) => ({
              id: item.id,
              medication_id:
                item.medication_id == null ? "" : String(item.medication_id),
              dosage: item.dosage ?? "",
              quantity_mode: item.quantity_mode ?? "scheduled",
              units_per_dose: String(item.units_per_dose ?? "1"),
              frequency_per_day: String(item.frequency_per_day ?? ""),
              duration_days: String(item.duration_days ?? ""),
              total_quantity: String(item.total_quantity ?? ""),
              instructions: item.instructions ?? "",
            })),
      );
    }
  }

  const patientQuery = useQuery({
    queryKey: ["doctor", "patients", encounterQuery.data?.patient_id],
    queryFn: async () => (await api.get<DoctorPatientDetail>(`/doctor/patients/${encounterQuery.data!.patient_id}`)).data,
    enabled: encounterQuery.data !== undefined,
  });

  const medicationsQuery = useQuery({
    queryKey: ["doctor", "medications"],
    queryFn: async () =>
      (await api.get<{ medications: Medication[] }>("/doctor/medications"))
        .data.medications,
  });

  const medications = medicationsQuery.data ?? [];
  const patientAllergies =
    patientQuery.data?.patient.patient_allergies ?? [];

  const plannedQuantityByMedication = new Map<number, number>();

  for (const item of prescriptions) {
    const medicationId = Number(item.medication_id);
    const total = getPrescriptionTotalQuantity(item);

    if (!Number.isInteger(medicationId) || medicationId <= 0 || total <= 0) {
      continue;
    }

    plannedQuantityByMedication.set(
      medicationId,
      (plannedQuantityByMedication.get(medicationId) ?? 0) + total,
    );
  }

  const livePrescriptionWarnings: string[] = [];

  // Cảnh báo tồn kho: cộng tổng các dòng cùng một thuốc.
  for (const [medicationId, plannedQuantity] of plannedQuantityByMedication) {
    const medication = medications.find(
      (entry) => entry.id === medicationId,
    );

    if (!medication) continue;

    if (plannedQuantity > medication.stock_quantity) {
      livePrescriptionWarnings.push(
        `Tồn kho ${medication.name} không đủ: cần ${plannedQuantity} ${
          medication.dispensing_unit ?? "đơn vị"
        }, hiện còn ${medication.stock_quantity}.`,
      );
    }
  }

  // Cảnh báo dị ứng: đối chiếu allergen với tên, generic name và mô tả thuốc.
  for (const item of prescriptions) {
    const medication = medications.find(
      (entry) => entry.id === Number(item.medication_id),
    );

    if (!medication) continue;

    const searchableMedication = [
      medication.name,
      medication.generic_name ?? "",
      medication.description ?? "",
    ]
      .join(" ")
      .toLocaleLowerCase("vi");

    for (const allergy of patientAllergies) {
      const allergen = allergy.allergen.trim().toLocaleLowerCase("vi");

      if (allergen && searchableMedication.includes(allergen)) {
        livePrescriptionWarnings.push(
          `Cảnh báo dị ứng: bệnh nhân khai dị ứng "${allergy.allergen}", có thể liên quan đến ${medication.name}.`,
        );
      }
    }
  }

  const prescriptionWarnings = [
    ...new Set([
      ...livePrescriptionWarnings,
      ...apiPrescriptionWarnings,
    ]),
  ];

  const medicalRecordMutation = useMutation({
    mutationFn: async () => {
      const encounter = encounterQuery.data;

      if (!encounter || encounter.status !== "in_progress") {
        throw new Error("Encounter không còn ở trạng thái đang khám.");
      }

      const record = encounter.medical_record;
      const savedPrescriptions = record?.prescriptions ?? [];

      if (record) {
        const canEdit =
          record.record_status === "draft" &&
          record.is_published === false &&
          savedPrescriptions.length <= 1 &&
          (
            savedPrescriptions.length === 0 ||
            savedPrescriptions[0].dispensing_status === "prescribed"
          );

        if (!canEdit) {
          throw new Error("Hồ sơ hoặc đơn thuốc không còn được phép chỉnh sửa.");
        }
      }

      const prescriptionItems = prescriptions.map((item) => ({
        ...(item.id !== undefined ? { id: item.id } : {}),
        medication_id: Number(item.medication_id),
        dosage: item.dosage.trim(),
        quantity_mode: item.quantity_mode,
        units_per_dose:
          item.quantity_mode === "scheduled"
            ? Number(item.units_per_dose)
            : null,
        frequency_per_day:
          item.quantity_mode === "scheduled"
            ? Number(item.frequency_per_day)
            : null,
        duration_days:
          item.quantity_mode === "scheduled"
            ? Number(item.duration_days)
            : null,
        total_quantity:
          item.quantity_mode === "manual"
            ? Number(item.total_quantity)
            : null,
        instructions: item.instructions.trim() || null,
      }));

      const payload = {
        encounter_id: encounter.id,
        diagnosis: diagnosis.trim(),
        clinical_notes: clinicalNotes.trim() || null,
        treatment_plan: treatmentPlan.trim() || null,
        prescription_items: prescriptionItems,
      };

      if (record) {
        return api.patch<{ prescription_warnings?: string[] }>(
          `/doctor/medical-records/${record.id}`,
          payload,
        );
      }

      return api.post<{ prescription_warnings?: string[] }>(
        "/doctor/medical-records",
        payload,
      );
    },

    onSuccess: async (response) => {
      const warnings = response.data?.prescription_warnings;

      setApiPrescriptionWarnings(
        Array.isArray(warnings)
          ? warnings.filter(
              (warning): warning is string =>
                typeof warning === "string",
            )
          : [],
      );

      await Promise.all([
        queryClient.invalidateQueries({
          queryKey: ["doctor", "encounter", encounterId],
        }),
        queryClient.invalidateQueries({
          queryKey: ["doctor", "queue", serviceDate],
        }),
        queryClient.invalidateQueries({
          queryKey: ["doctor", "appointments", serviceDate],
        }),
        queryClient.invalidateQueries({
          queryKey: ["doctor", "patients", encounterQuery.data?.patient_id],
        }),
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

  const currentEncounter = encounterQuery.data;
  const currentRecord = currentEncounter?.medical_record;
  const currentPrescriptions = currentRecord?.prescriptions ?? [];
  const prescriptionEditBlocked = currentPrescriptions.length > 1;

  const canEditMedicalRecord =
    currentEncounter?.status === "in_progress" &&
    currentRecord?.record_status === "draft" &&
    currentRecord.is_published === false &&
    currentPrescriptions.length <= 1 &&
    (
      currentPrescriptions.length === 0 ||
      currentPrescriptions[0].dispensing_status === "prescribed"
    );

  const canCreateMedicalRecord =
    currentEncounter?.status === "in_progress" &&
    !currentRecord;

  const canWriteMedicalRecord =
    canCreateMedicalRecord || canEditMedicalRecord;

  function updatePrescription(
    index: number,
    patch: Partial<PrescriptionDraft>,
  ) {
    setPrescriptions((current) =>
      current.map((item, i) =>
        i === index ? { ...item, ...patch } : item,
      ),
    );
  }

  function isPositiveNumber(value: string): boolean {
    const number = Number(value);
    return value.trim() !== "" && Number.isFinite(number) && number > 0;
  }

  function isValidPrescription(item: PrescriptionDraft): boolean {
    const medications = medicationsQuery.data ?? [];
    const medicationId = Number(item.medication_id);

    if (
      !Number.isInteger(medicationId) ||
      medicationId <= 0 ||
      !medications.some((medication) => medication.id === medicationId) ||
      !item.dosage.trim()
    ) {
      return false;
    }

    if (item.quantity_mode === "scheduled") {
      return (
        isPositiveNumber(item.units_per_dose) &&
        isPositiveNumber(item.frequency_per_day) &&
        Number.isInteger(Number(item.frequency_per_day)) &&
        isPositiveNumber(item.duration_days) &&
        Number.isInteger(Number(item.duration_days))
      );
    }

    return isPositiveNumber(item.total_quantity);
  }

  function saveMedicalRecord(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();

    if (!canWriteMedicalRecord || !diagnosis.trim()) {
      return;
    }

    if (prescriptions.length > 0) {
      if (medicationsQuery.isLoading || medicationsQuery.isError) {
        return;
      }

      if (prescriptions.some((item) => !isValidPrescription(item))) {
        return;
      }
    }

    if (
      !recordWriteLock.current &&
      !medicalRecordMutation.isPending
    ) {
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

          {prescriptionEditBlocked && (
            <p role="alert" className="mb-3 text-sm text-danger">
              Hồ sơ có nhiều đơn thuốc. Không thể chỉnh sửa đơn thuốc tại màn hình này.
              Vui lòng kiểm tra dữ liệu trước khi tiếp tục.
            </p>
          )}

          {record && (
            <div className="rounded-xl border border-gray-100 p-4">
              <h3 className="font-semibold text-gray-900">
                Sinh hiệu và ghi chú đã lưu
              </h3>

              <div className="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <Info
                  label="Huyết áp"
                  value={record.blood_pressure || "Chưa ghi nhận"}
                />
                <Info
                  label="Nhịp tim"
                  value={
                    record.heart_rate == null
                      ? "Chưa ghi nhận"
                      : `${record.heart_rate} lần/phút`
                  }
                />
                <Info
                  label="SpO₂"
                  value={
                    record.spo2 == null
                      ? "Chưa ghi nhận"
                      : `${record.spo2}%`
                  }
                />
                <Info
                  label="Cân nặng"
                  value={
                    record.weight_at_visit == null
                      ? "Chưa ghi nhận"
                      : `${record.weight_at_visit} kg`
                  }
                />
              </div>

              {record.advice_note && (
                <p className="mt-3 text-sm text-gray-700">
                  <strong>Lời dặn:</strong> {record.advice_note}
                </p>
              )}

              {record.follow_up_note && (
                <p className="mt-2 text-sm text-gray-700">
                  <strong>Hướng dẫn tái khám:</strong>{" "}
                  {record.follow_up_note}
                </p>
              )}
            </div>
          )}

          {encounterQuery.data.medical_record && !canEditMedicalRecord ? (
            <div className="rounded-xl border border-success/20 bg-success/5 p-4">
              <p className="text-xs font-semibold uppercase text-success">Hồ sơ khám đã lưu · {encounterQuery.data.medical_record.record_status}</p>
              <p className="mt-2 text-sm text-gray-800"><strong>Chẩn đoán:</strong> {encounterQuery.data.medical_record.diagnosis}</p>
              {encounterQuery.data.medical_record.clinical_notes && (
                <p className="mt-1 text-sm text-gray-700"><strong>Ghi chú lâm sàng:</strong> {encounterQuery.data.medical_record.clinical_notes}</p>
              )}
              {encounterQuery.data.medical_record.treatment_plan && (
                <p className="mt-1 text-sm text-gray-700"><strong>Điều trị:</strong> {encounterQuery.data.medical_record.treatment_plan}</p>
              )}
              {encounterQuery.data.medical_record.prescriptions?.map(
                (prescription) => (
                  <div
                    key={prescription.id}
                    className="mt-3 border-t border-success/20 pt-3"
                  >
                    <p className="text-sm font-semibold text-gray-800">
                      Đơn thuốc
                    </p>

                    {prescription.prescription_items?.map((item) => (
                      <div
                        key={item.id}
                        className="mt-2 rounded-lg bg-white p-3 text-sm"
                      >
                        <p className="font-medium text-gray-800">
                          {item.medication_name ||
                            item.medication?.name ||
                            `Thuốc #${item.medication_id}`}
                        </p>

                        <p className="text-gray-600">
                          Liều dùng: {item.dosage}
                        </p>

                        {item.quantity_mode === "scheduled" ? (
                          <p className="text-gray-600">
                            {item.units_per_dose} đơn vị/lần ·
                            {` ${item.frequency_per_day} lần/ngày · `}
                            {item.duration_days} ngày
                          </p>
                        ) : (
                          <p className="text-gray-600">
                            Tổng số lượng: {item.total_quantity}
                          </p>
                        )}

                        {item.instructions && (
                          <p className="text-gray-600">
                            Hướng dẫn: {item.instructions}
                          </p>
                        )}
                      </div>
                    ))}
                  </div>
                ),
              )}
            </div>
          ) : canWriteMedicalRecord ? (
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

              <div className="space-y-3 rounded-lg border border-gray-200 p-3">
                <div className="flex items-center justify-between gap-2">
                  <h4 className="text-sm font-semibold text-gray-900">
                    Đơn thuốc
                  </h4>

                  <button
                    type="button"
                    onClick={() =>
                      setPrescriptions((current) => [
                        ...current,
                        { ...emptyPrescription },
                      ])
                    }
                    disabled={
                      medicationsQuery.isLoading ||
                      medicationsQuery.isError
                    }
                    className="rounded-lg border border-primary px-3 py-1.5 text-xs font-medium text-primary disabled:opacity-50"
                  >
                    Thêm thuốc
                  </button>
                </div>

                {medicationsQuery.isLoading && (
                  <p role="status" className="text-sm text-gray-500">
                    Đang tải danh mục thuốc...
                  </p>
                )}

                {medicationsQuery.isError && (
                  <p role="alert" className="text-sm text-danger">
                    Không tải được danh mục thuốc. Không thể kê đơn lúc này.
                  </p>
                )}

                {prescriptions.map((item, index) => (
                  <div
                    key={index}
                    className="space-y-3 rounded-lg bg-gray-50 p-3"
                  >
                    <div className="flex items-center justify-between">
                      <p className="text-sm font-medium text-gray-800">
                        Thuốc #{index + 1}
                      </p>

                      <button
                        type="button"
                        onClick={() =>
                          setPrescriptions((current) =>
                            current.filter((_, i) => i !== index),
                          )
                        }
                        className="text-xs font-medium text-danger"
                      >
                        Xóa
                      </button>
                    </div>

                    <label className="block text-sm text-gray-700">
                      Thuốc *
                      <select
                        value={item.medication_id}
                        onChange={(event) =>
                          updatePrescription(index, {
                            medication_id: event.target.value,
                          })
                        }
                        required
                        className="mt-1 block w-full rounded-lg border border-gray-200 bg-white px-3 py-2"
                      >
                        <option value="">Chọn thuốc</option>
                        {(medicationsQuery.data ?? []).map((medication) => (
                          <option
                            key={medication.id}
                            value={medication.id}
                          >
                            {medication.name}
                            {medication.generic_name
                              ? ` (${medication.generic_name})`
                              : ""}
                            {" · Tồn kho: "}
                            {medication.stock_quantity}
                            {" "}
                            {medication.dispensing_unit ?? "đơn vị"}
                          </option>
                        ))}
                      </select>
                    </label>

                    {(() => {
                      const medication = medications.find(
                        (entry) => entry.id === Number(item.medication_id),
                      );

                      if (!medication) return null;

                      const total = getPrescriptionTotalQuantity(item);

                      return (
                        <div className="rounded-lg bg-white p-3 text-xs text-gray-700">
                          {medication.indication && (
                            <p>
                              <strong>Công dụng:</strong> {medication.indication}
                            </p>
                          )}

                          {medication.category && (
                            <p className="mt-1">
                              <strong>Nhóm thuốc:</strong> {medication.category}
                            </p>
                          )}

                          {medication.contraindications && (
                            <p className="mt-1 text-amber-700">
                              <strong>Chống chỉ định:</strong>{" "}
                              {medication.contraindications}
                            </p>
                          )}

                          {medication.common_side_effects && (
                            <p className="mt-1">
                              <strong>Tác dụng phụ thường gặp:</strong>{" "}
                              {medication.common_side_effects}
                            </p>
                          )}

                          <p className="mt-1">
                            <strong>Tồn kho:</strong> {medication.stock_quantity}{" "}
                            {medication.dispensing_unit ?? "đơn vị"}
                          </p>

                          {total > 0 && (
                            <p className="mt-1 font-semibold">
                              Tổng lượng dự kiến: {total}{" "}
                              {medication.dispensing_unit ?? "đơn vị"}
                              {" (chưa trừ kho)"}
                            </p>
                          )}
                        </div>
                      );
                    })()}

                    <label className="block text-sm text-gray-700">
                      Liều dùng *
                      <input
                        value={item.dosage}
                        onChange={(event) =>
                          updatePrescription(index, {
                            dosage: event.target.value,
                          })
                        }
                        required
                        className="mt-1 block w-full rounded-lg border border-gray-200 bg-white px-3 py-2"
                        placeholder="Nhập liều dùng"
                      />
                    </label>

                    <label className="block text-sm text-gray-700">
                      Cách tính số lượng
                      <select
                        value={item.quantity_mode}
                        onChange={(event) =>
                          updatePrescription(index, {
                            quantity_mode: event.target.value as
                              | "scheduled"
                              | "manual",
                          })
                        }
                        className="mt-1 block w-full rounded-lg border border-gray-200 bg-white px-3 py-2"
                      >
                        <option value="scheduled">
                          Theo số lần dùng
                        </option>
                        <option value="manual">
                          Nhập tổng số lượng
                        </option>
                      </select>
                    </label>

                    {item.quantity_mode === "scheduled" ? (
                      <div className="grid gap-3 sm:grid-cols-3">
                        <label className="text-sm text-gray-700">
                          Số đơn vị mỗi lần *
                          <input
                            type="number"
                            min="0.01"
                            step="any"
                            value={item.units_per_dose}
                            onChange={(event) =>
                              updatePrescription(index, {
                                units_per_dose: event.target.value,
                              })
                            }
                            required
                            className="mt-1 block w-full rounded-lg border border-gray-200 bg-white px-3 py-2"
                          />
                        </label>

                        <label className="text-sm text-gray-700">
                          Số lần mỗi ngày *
                          <input
                            type="number"
                            min="1"
                            step="1"
                            value={item.frequency_per_day}
                            onChange={(event) =>
                              updatePrescription(index, {
                                frequency_per_day: event.target.value,
                              })
                            }
                            required
                            className="mt-1 block w-full rounded-lg border border-gray-200 bg-white px-3 py-2"
                          />
                        </label>

                        <label className="text-sm text-gray-700">
                          Số ngày *
                          <input
                            type="number"
                            min="1"
                            step="1"
                            value={item.duration_days}
                            onChange={(event) =>
                              updatePrescription(index, {
                                duration_days: event.target.value,
                              })
                            }
                            required
                            className="mt-1 block w-full rounded-lg border border-gray-200 bg-white px-3 py-2"
                          />
                        </label>
                      </div>
                    ) : (
                      <label className="block text-sm text-gray-700">
                        Tổng số lượng *
                        <input
                          type="number"
                          min="0.001"
                          step="0.001"
                          value={item.total_quantity}
                          onChange={(event) =>
                            updatePrescription(index, {
                              total_quantity: event.target.value,
                            })
                          }
                          required
                          className="mt-1 block w-full rounded-lg border border-gray-200 bg-white px-3 py-2"
                        />
                      </label>
                    )}

                    <label className="block text-sm text-gray-700">
                      Hướng dẫn sử dụng
                      <textarea
                        value={item.instructions}
                        onChange={(event) =>
                          updatePrescription(index, {
                            instructions: event.target.value,
                          })
                        }
                        rows={2}
                        className="mt-1 block w-full rounded-lg border border-gray-200 bg-white px-3 py-2"
                        placeholder="Hướng dẫn sử dụng"
                      />
                    </label>

                    {!isValidPrescription(item) && (
                      <p className="text-xs text-amber-700">
                        Vui lòng nhập đầy đủ thông tin thuốc và số lượng hợp lệ.
                      </p>
                    )}
                  </div>
                ))}
              </div>

              {prescriptionWarnings.length > 0 && (
                <div
                  role="alert"
                  className="space-y-1 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800"
                >
                  {prescriptionWarnings.map((warning) => (
                    <p key={warning}>• {warning}</p>
                  ))}

                  <p className="pt-1 text-xs">
                    Số lượng kê đơn chưa được trừ khỏi kho.
                  </p>
                </div>
              )}

              {medicalRecordMutation.isError && (
                <p role="alert" className="text-sm text-danger">{getEncounterErrorMessage(medicalRecordMutation.error)}</p>
              )}
              {medicalRecordMutation.isSuccess && <p role="status" className="text-sm text-success">Hồ sơ khám đã được lưu.</p>}
              <button
                type="submit"
                disabled={
                  medicalRecordMutation.isPending ||
                  !canWriteMedicalRecord ||
                  !diagnosis.trim() ||
                  (prescriptions.length > 0 &&
                    (
                      medicationsQuery.isLoading ||
                      medicationsQuery.isError ||
                      prescriptions.some((item) => !isValidPrescription(item))
                    ))
                }
                className="rounded-lg bg-primary px-4 py-2 text-sm font-medium text-white disabled:cursor-not-allowed disabled:opacity-50"
              >
                {medicalRecordMutation.isPending
                  ? "Đang lưu..."
                  : currentRecord
                    ? "Cập nhật hồ sơ khám"
                    : "Lưu hồ sơ khám"}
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
