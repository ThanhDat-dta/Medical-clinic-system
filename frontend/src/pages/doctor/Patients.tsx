import { useState, type FormEvent } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { format, parseISO, differenceInYears } from "date-fns";
import { Search, Phone, Mail, AlertTriangle, CheckCircle2 } from "lucide-react";
import { api } from "../../services/api";
import MedicalImagesPanel from "../../components/MedicalImagesPanel";
import type { DoctorPatientSummary, Appointment, PatientProfile } from "../../types";
import { getApiErrorMessage } from "../../utils/apiError";

const GENDER_LABEL: Record<string, string> = { male: "Nam", female: "Nữ", other: "Khác" };
const PATIENT_TABS: { key: "info" | "history"; label: string }[] = [
  { key: "info", label: "Thông tin y tế" },
  { key: "history", label: "Lịch sử khám" },
];

export default function DoctorPatients() {
  const [search, setSearch] = useState("");
  const [selectedId, setSelectedId] = useState<number | null>(null);
  const [tab, setTab] = useState<"info" | "history">("info");
  const [page, setPage] = useState(1);
  const [historyName, setHistoryName] = useState("");
  const [historyType, setHistoryType] = useState("condition");
  const [historyNotes, setHistoryNotes] = useState("");
  const [formError, setFormError] = useState<string | null>(null);
  const queryClient = useQueryClient();

  const directoryQuery = useQuery({
    queryKey: ["doctor", "patients", search, page],
    queryFn: async () => (await api.get<{
      patients: DoctorPatientSummary[];
      pagination: { page: number; page_size: number; total: number; pages: number };
    }>("/doctor/patients", { params: { search: search || undefined, page, page_size: 25 } })).data,
  });
  const patients = directoryQuery.data?.patients ?? [];

  const activeId = selectedId ?? patients[0]?.id;

  const detailQuery = useQuery({
    queryKey: ["doctor", "patients", activeId],
    queryFn: async () =>
      (await api.get<{ patient: PatientProfile; visit_history: Appointment[] }>(`/doctor/patients/${activeId}`)).data,
    enabled: !!activeId,
  });
  const detail = detailQuery.data;
  const patientAllergies = detail?.patient.patient_allergies ?? [];
  const patientMedications = detail?.patient.patient_medications ?? [];

  const addHistoryMutation = useMutation({
    mutationFn: async () => api.post(`/doctor/patients/${activeId}/medical-history`, {
      condition_name: historyName.trim(),
      history_type: historyType,
      notes: historyNotes.trim() || undefined,
    }),
    onSuccess: async () => {
      setHistoryName("");
      setHistoryNotes("");
      setFormError(null);
      await queryClient.invalidateQueries({ queryKey: ["doctor", "patients", activeId] });
    },
    onError: (error: unknown) => setFormError(getApiErrorMessage(error, "Không thể ghi nhận tiền sử y tế.")),
  });
  const verifyHistoryMutation = useMutation({
    mutationFn: async (historyId: number) => api.patch(`/doctor/patients/${activeId}/medical-history/${historyId}/verify`),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ["doctor", "patients", activeId] }),
    onError: (error: unknown) => setFormError(getApiErrorMessage(error, "Không thể xác minh tiền sử.")),
  });
  const verifyAllergyMutation = useMutation({
    mutationFn: async (allergyId: number) => api.patch(`/doctor/patients/${activeId}/allergies/${allergyId}/verify`),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ["doctor", "patients", activeId] }),
    onError: (error: unknown) => setFormError(getApiErrorMessage(error, "Không thể xác minh dị ứng.")),
  });

  function submitHistory(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setFormError(null);
    if (!historyName.trim()) {
      setFormError("Vui lòng nhập thông tin y tế cần ghi nhận.");
      return;
    }
    addHistoryMutation.mutate();
  }

  function age(dob?: string) {
    return dob ? differenceInYears(new Date(), parseISO(dob)) : null;
  }

  return (
    <div className="grid lg:grid-cols-[340px_1fr] gap-6 items-start">
      <div className="bg-white rounded-2xl border border-gray-100 overflow-hidden">
        <div className="p-4 border-b border-gray-100">
          <div className="relative">
            <Search className="w-4 h-4 text-gray-400 absolute left-3 top-1/2 -translate-y-1/2" />
            <input
              value={search}
              onChange={(e) => { setSearch(e.target.value); setPage(1); }}
              placeholder="Tìm tên, số điện thoại..."
              className="w-full rounded-lg border border-gray-200 pl-9 pr-3 py-2 text-sm"
            />
          </div>
          <p className="text-xs text-gray-400 mt-2">{directoryQuery.data?.pagination.total ?? 0} bệnh nhân trong phạm vi khám</p>
        </div>
        <div className="divide-y divide-gray-100 max-h-[75vh] overflow-y-auto">
          {directoryQuery.isLoading ? <p className="px-4 py-8 text-center text-sm text-gray-500" role="status">Đang tải bệnh nhân...</p> : null}
          {directoryQuery.isError ? <p className="px-4 py-8 text-center text-sm text-danger" role="alert">{getApiErrorMessage(directoryQuery.error, "Không thể tải danh sách bệnh nhân.")}</p> : null}
          {patients.map((p) => (
            <button
              key={p.id}
              onClick={() => {
                setSelectedId(p.id);
                setTab("info");
              }}
              className={`w-full text-left flex items-center gap-3 px-4 py-3 ${activeId === p.id ? "bg-primary/5" : "hover:bg-gray-50"}`}
            >
              <div className="w-9 h-9 rounded-full bg-blue-50 text-primary flex items-center justify-center text-xs font-semibold shrink-0">
                {p.full_name.charAt(0)}
              </div>
              <div className="min-w-0">
                <p className="text-sm font-medium text-gray-900 truncate">{p.full_name}</p>
                <p className="text-xs text-gray-400">
                  {age(p.date_of_birth) ? `${age(p.date_of_birth)} tuổi · ` : ""}
                  {p.gender ? `${GENDER_LABEL[p.gender]} · ` : ""}
                  {p.visit_count} lần khám
                </p>
              </div>
            </button>
          ))}
          {!directoryQuery.isLoading && !directoryQuery.isError && patients.length === 0 && <p className="text-center text-gray-400 text-sm py-10">Chưa có bệnh nhân nào.</p>}
          {directoryQuery.data && directoryQuery.data.pagination.pages > 1 && (
            <div className="flex items-center justify-between p-3 text-xs text-gray-500">
              <span>Trang {page}/{directoryQuery.data.pagination.pages}</span>
              <span className="flex gap-2">
                <button type="button" disabled={page <= 1} onClick={() => setPage((current) => current - 1)} className="disabled:opacity-40">Trước</button>
                <button type="button" disabled={page >= directoryQuery.data.pagination.pages} onClick={() => setPage((current) => current + 1)} className="disabled:opacity-40">Sau</button>
              </span>
            </div>
          )}
        </div>
      </div>

      {detailQuery.isError && <p className="rounded-xl bg-red-50 p-4 text-sm text-danger" role="alert">{getApiErrorMessage(detailQuery.error, "Không thể tải hồ sơ bệnh nhân.")}</p>}
      {detailQuery.isLoading && activeId && <p className="rounded-xl bg-white p-8 text-center text-sm text-gray-500" role="status">Đang tải hồ sơ bệnh nhân...</p>}
      {detail && (
        <div className="space-y-4">
          <div className="bg-white rounded-2xl border border-gray-100 p-5">
            <div className="flex items-start justify-between flex-wrap gap-3">
              <div className="flex items-center gap-3">
                <div className="w-14 h-14 rounded-full bg-primary/10 text-primary flex items-center justify-center font-semibold text-lg">
                  {detail.patient.full_name.charAt(0)}
                </div>
                <div>
                  <p className="font-display text-lg font-medium text-gray-900">{detail.patient.full_name}</p>
                  <p className="text-sm text-gray-500">
                    {age(detail.patient.date_of_birth)} tuổi · {detail.patient.gender ? GENDER_LABEL[detail.patient.gender] : ""}
                    {detail.patient.date_of_birth ? ` · Sinh ngày ${format(parseISO(detail.patient.date_of_birth), "dd/MM/yyyy")}` : ""}
                  </p>
                  <div className="flex items-center gap-3 mt-1.5 text-xs text-gray-500">
                    {detail.patient.user?.phone && (
                      <span className="flex items-center gap-1">
                        <Phone className="w-3 h-3" /> {detail.patient.user.phone}
                      </span>
                    )}
                    {detail.patient.user?.email && (
                      <span className="flex items-center gap-1">
                        <Mail className="w-3 h-3" /> {detail.patient.user.email}
                      </span>
                    )}
                  </div>
                </div>
              </div>
              <div className="text-right">
                <p className="text-2xl font-semibold text-primary">{detail.visit_history.length}</p>
                <p className="text-[11px] text-gray-400">lần khám</p>
              </div>
            </div>
          </div>

          <div className="flex gap-2">
            {PATIENT_TABS.map(({ key, label }) => (
              <button
                key={key}
                onClick={() => setTab(key)}
                className={`text-sm font-medium px-4 py-2 rounded-lg ${tab === key ? "bg-primary text-white" : "bg-white border border-gray-200 text-gray-600"}`}
              >
                {label}
              </button>
            ))}
          </div>

          {tab === "info" && (
            <div className="bg-white rounded-2xl border border-gray-100 p-5 space-y-4">
              <p className="text-xs font-semibold text-gray-400 uppercase tracking-wide">Thông tin y tế cơ bản</p>
              <div className="grid sm:grid-cols-2 gap-3">
                <InfoBox label="Nhóm máu" value={detail.patient.blood_type || "—"} />
                <InfoBox label="Dị ứng" value={patientAllergies.map((a) => `${a.allergen}${a.verification_status === "verified" ? "" : " (chưa xác minh)"}`).join(", ") || "Không có"} />
                <InfoBox
                  label="Tiền sử y tế"
                  value={detail.patient.patient_medical_history?.map((h) => `${h.condition_name}${h.verification_status === "verified" ? "" : " (tự khai/chưa xác minh)"}`).join(", ") || "Không có"}
                />
                <InfoBox label="Tổng lần khám" value={String(detail.visit_history.length)} />
              </div>

              {patientAllergies.length > 0 && (
                <div className="space-y-2">
                  {patientAllergies.map((allergy) => (
                    <div key={allergy.id} className="flex items-start justify-between gap-3 rounded-xl border border-danger/10 bg-danger/5 p-3">
                  <AlertTriangle className="w-4 h-4 text-danger mt-0.5 shrink-0" />
                  <div>
                    <p className="text-sm font-semibold text-danger">Dị ứng: {allergy.allergen}</p>
                    <p className="text-xs text-gray-700">{allergy.verification_status === "verified" ? "Đã bác sĩ xác minh" : "Thông tin chưa xác minh; cần kiểm tra trước khi sử dụng lâm sàng."}{allergy.reaction ? ` · Phản ứng: ${allergy.reaction}` : ""}</p>
                  </div>
                      {allergy.verification_status !== "verified" && (
                        <button type="button" disabled={verifyAllergyMutation.isPending} onClick={() => verifyAllergyMutation.mutate(allergy.id)} className="shrink-0 rounded-lg bg-white px-2.5 py-1.5 text-xs font-medium text-primary disabled:opacity-50">
                          <CheckCircle2 className="mr-1 inline h-3.5 w-3.5" />Xác minh
                        </button>
                      )}
                    </div>
                  ))}
                </div>
              )}

              <div className="space-y-3">
                <h3 className="text-xs font-semibold uppercase tracking-wide text-gray-400">Tiền sử y tế</h3>
                {formError && <p className="text-sm text-danger" role="alert">{formError}</p>}
                {(detail.patient.patient_medical_history ?? []).map((entry) => (
                  <div key={entry.id} className="rounded-xl border border-gray-100 bg-gray-50 p-3">
                    <div className="flex flex-wrap items-start justify-between gap-2">
                      <div>
                        <p className="text-sm font-medium text-gray-900">{entry.condition_name}</p>
                        <p className="mt-1 text-xs text-gray-500">{entry.history_type ?? "condition"} · {entry.source === "patient_reported" ? "Bệnh nhân tự khai" : entry.source === "legacy_record" ? "Hồ sơ cũ" : "Bác sĩ ghi nhận"}</p>
                      </div>
                      {entry.verification_status !== "verified" && (
                        <button type="button" disabled={verifyHistoryMutation.isPending} onClick={() => verifyHistoryMutation.mutate(entry.id)} className="rounded-lg bg-white px-2.5 py-1.5 text-xs font-medium text-primary disabled:opacity-50">
                          <CheckCircle2 className="mr-1 inline h-3.5 w-3.5" />Xác minh
                        </button>
                      )}
                    </div>
                    {entry.notes && <p className="mt-2 whitespace-pre-wrap text-sm text-gray-600">{entry.notes}</p>}
                    {entry.verification_status !== "verified" && <p className="mt-2 text-xs text-amber-800">Chưa xác minh — không xem đây là chẩn đoán đã xác nhận.</p>}
                  </div>
                ))}
                {(detail.patient.patient_medical_history ?? []).length === 0 && <p className="text-sm text-gray-500">Chưa có thông tin tiền sử.</p>}
                <form onSubmit={submitHistory} className="grid gap-2 rounded-xl border border-gray-100 p-3 sm:grid-cols-[1fr_180px]">
                  <input value={historyName} onChange={(event) => setHistoryName(event.target.value)} maxLength={255} required placeholder="Bệnh hoặc thông tin y tế" className="rounded-lg border border-gray-200 px-3 py-2 text-sm" />
                  <select value={historyType} onChange={(event) => setHistoryType(event.target.value)} className="rounded-lg border border-gray-200 px-3 py-2 text-sm">
                    <option value="condition">Bệnh/tình trạng</option>
                    <option value="chronic_condition">Bệnh mạn tính</option>
                    <option value="surgical_history">Tiền sử phẫu thuật</option>
                    <option value="family_history">Tiền sử gia đình</option>
                    <option value="medical_note">Ghi chú y tế</option>
                  </select>
                  <textarea value={historyNotes} onChange={(event) => setHistoryNotes(event.target.value)} maxLength={2000} placeholder="Ghi chú" className="rounded-lg border border-gray-200 px-3 py-2 text-sm sm:col-span-2" />
                  {formError && <p className="text-sm text-danger sm:col-span-2" role="alert">{formError}</p>}
                  <button type="submit" disabled={addHistoryMutation.isPending} className="rounded-lg bg-primary px-3 py-2 text-xs font-medium text-white disabled:opacity-50 sm:col-span-2">
                    {addHistoryMutation.isPending ? "Đang lưu..." : "Ghi nhận đã xác minh"}
                  </button>
                </form>
              </div>

              {patientMedications.length > 0 && (
                <div>
                  <p className="text-xs font-semibold text-gray-400 uppercase tracking-wide mb-2">Thuốc đang dùng</p>
                  <div className="flex flex-wrap gap-1.5">
                    {patientMedications.map((m) => (
                      <span key={m.id} className="text-xs px-2.5 py-1 rounded-full bg-primary/5 text-primary border border-primary/10">
                        {m.medication_name}
                      </span>
                    ))}
                  </div>
                </div>
              )}
              <MedicalImagesPanel
                patientId={detail.patient.id}
                appointmentId={detail.visit_history[0]?.id}
                canUpload={detail.visit_history.length > 0}
              />
            </div>
          )}

          {tab === "history" && (
            <div className="bg-white rounded-2xl border border-gray-100 divide-y divide-gray-100">
              {detail.visit_history.map((v) => (
                <div key={v.id} className="p-4 flex items-center justify-between gap-3">
                  <div>
                    <p className="text-sm font-medium text-gray-900">{v.medical_record?.diagnosis || v.specialty?.name || "Lịch khám"}</p>
                    <p className="text-xs text-gray-400">{format(parseISO(v.scheduled_at), "dd/MM/yyyy HH:mm")}</p>
                  </div>
                  <span className="text-[11px] font-medium px-2 py-0.5 rounded-full bg-gray-100 text-gray-500">{v.status}</span>
                </div>
              ))}
              {detail.visit_history.length === 0 && <p className="text-center text-gray-400 text-sm py-10">Chưa có lịch sử khám.</p>}
            </div>
          )}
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