import { useState, type FormEvent } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api } from "../../services/api";
import { getApiErrorMessage } from "../../utils/apiError";

type HistoryType = "condition" | "chronic_condition" | "surgical_history" | "family_history" | "medical_note";
type VerificationStatus = "unverified" | "verified";

interface MedicalHistoryEntry {
  id: number;
  condition_name: string;
  history_type: HistoryType;
  diagnosed_at?: string | null;
  status?: string | null;
  notes?: string | null;
  source: "patient_reported" | "clinician_recorded" | "legacy_record";
  verification_status: VerificationStatus;
  created_at: string;
  updated_at?: string;
}

interface PatientAllergyEntry {
  id: number;
  allergen: string;
  reaction?: string | null;
  severity?: "mild" | "moderate" | "severe" | null;
  source: "patient_reported" | "clinician_recorded" | "legacy_record";
  verification_status: VerificationStatus;
}

interface EncounterEntry {
  id: number;
  scheduled_at: string;
  status: string;
  reason?: string | null;
  doctor?: { name?: string | null };
  specialty?: { name?: string | null };
  medical_record?: {
    diagnosis?: string | null;
    treatment_plan?: string | null;
    advice_note?: string | null;
    follow_up_note?: string | null;
    published_at?: string | null;
    lab_results?: Array<{
      test_name: string;
      result_value: string;
      reference_range?: string | null;
      evaluation?: string | null;
    }>;
  } | null;
}

const HISTORY_TYPE_LABEL: Record<HistoryType, string> = {
  condition: "Bệnh/tình trạng",
  chronic_condition: "Bệnh mạn tính",
  surgical_history: "Tiền sử phẫu thuật",
  family_history: "Tiền sử gia đình",
  medical_note: "Ghi chú y tế",
};

const SOURCE_LABEL: Record<MedicalHistoryEntry["source"], string> = {
  patient_reported: "Bệnh nhân tự khai",
  clinician_recorded: "Bác sĩ ghi nhận",
  legacy_record: "Hồ sơ cũ",
};

function QueryState({ loading, error, empty }: { loading: boolean; error?: string | null; empty: boolean }) {
  if (loading) return <p className="py-6 text-center text-sm text-gray-500" role="status">Đang tải dữ liệu...</p>;
  if (error) return <p className="py-4 text-sm text-danger" role="alert">{error}</p>;
  if (empty) return <p className="py-6 text-center text-sm text-gray-500">Chưa có dữ liệu.</p>;
  return null;
}

export default function PatientHealthHistory() {
  const [section, setSection] = useState<"history" | "allergies" | "encounters">("history");
  const [conditionName, setConditionName] = useState("");
  const [historyType, setHistoryType] = useState<HistoryType>("condition");
  const [diagnosedAt, setDiagnosedAt] = useState("");
  const [historyNotes, setHistoryNotes] = useState("");
  const [allergen, setAllergen] = useState("");
  const [reaction, setReaction] = useState("");
  const [severity, setSeverity] = useState("");
  const [formError, setFormError] = useState<string | null>(null);
  const queryClient = useQueryClient();

  const historyQuery = useQuery({
    queryKey: ["patients", "me", "medical-history"],
    queryFn: async () => (await api.get<{ medical_history: MedicalHistoryEntry[] }>("/patients/me/medical-history")).data.medical_history,
    enabled: section === "history",
  });
  const patientQuery = useQuery({
    queryKey: ["patients", "me"],
    queryFn: async () => (await api.get<{ patient: { patient_allergies?: PatientAllergyEntry[] } }>("/patients/me")).data,
    enabled: section === "allergies",
  });
  const encountersQuery = useQuery({
    queryKey: ["patients", "me", "encounters"],
    queryFn: async () => (await api.get<{ encounters: EncounterEntry[] }>("/patients/me/encounters")).data.encounters,
    enabled: section === "encounters",
  });

  const addHistory = useMutation({
    mutationFn: async (payload: {
      condition_name: string;
      history_type: HistoryType;
      diagnosed_at?: string;
      notes?: string;
    }) => api.post("/patients/me/medical-history", payload),
    onSuccess: async () => {
      setConditionName("");
      setDiagnosedAt("");
      setHistoryNotes("");
      setFormError(null);
      await queryClient.invalidateQueries({ queryKey: ["patients", "me", "medical-history"] });
    },
    onError: (error: unknown) => setFormError(getApiErrorMessage(error, "Không thể lưu tiền sử y tế.")),
  });
  const addAllergy = useMutation({
    mutationFn: async (payload: { allergen: string; reaction?: string; severity?: string }) =>
      api.post("/patients/me/allergies", payload),
    onSuccess: async () => {
      setAllergen("");
      setReaction("");
      setSeverity("");
      setFormError(null);
      await queryClient.invalidateQueries({ queryKey: ["patients", "me"] });
    },
    onError: (error: unknown) => setFormError(getApiErrorMessage(error, "Không thể lưu thông tin dị ứng.")),
  });

  function submitHistory(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setFormError(null);
    if (!conditionName.trim()) {
      setFormError("Vui lòng nhập bệnh hoặc thông tin y tế.");
      return;
    }
    addHistory.mutate({
      condition_name: conditionName.trim(),
      history_type: historyType,
      diagnosed_at: diagnosedAt || undefined,
      notes: historyNotes.trim() || undefined,
    });
  }

  function submitAllergy(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setFormError(null);
    if (!allergen.trim()) {
      setFormError("Vui lòng nhập tên dị nguyên.");
      return;
    }
    addAllergy.mutate({
      allergen: allergen.trim(),
      reaction: reaction.trim() || undefined,
      severity: severity || undefined,
    });
  }

  const sectionTabs = [
    { key: "history" as const, label: "Tiền sử y tế" },
    { key: "allergies" as const, label: "Dị ứng" },
    { key: "encounters" as const, label: "Lịch sử khám" },
  ];

  return (
    <section className="space-y-4">
      <div>
        <h2 className="font-display text-xl font-semibold text-gray-900">Hồ sơ sức khỏe</h2>
        <p className="mt-1 text-sm text-gray-500">Thông tin bệnh nhân tự khai được phân biệt rõ với thông tin bác sĩ đã xác minh.</p>
      </div>
      <div className="flex flex-wrap gap-2" role="tablist" aria-label="Các mục hồ sơ sức khỏe">
        {sectionTabs.map(({ key, label }) => (
          <button
            key={key}
            type="button"
            role="tab"
            aria-selected={section === key}
            onClick={() => {
              setSection(key);
              setFormError(null);
            }}
            className={`rounded-lg px-4 py-2 text-sm font-medium ${section === key ? "bg-primary text-white" : "border border-gray-200 bg-white text-gray-600"}`}
          >
            {label}
          </button>
        ))}
      </div>

      {section === "history" && (
        <div className="space-y-4">
          <form onSubmit={submitHistory} className="grid gap-3 rounded-2xl border border-gray-100 bg-white p-5 sm:grid-cols-2">
            <label className="text-sm text-gray-700">
              Bệnh/thông tin y tế
              <input value={conditionName} onChange={(event) => setConditionName(event.target.value)} maxLength={255} required className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2" />
            </label>
            <label className="text-sm text-gray-700">
              Loại thông tin
              <select value={historyType} onChange={(event) => setHistoryType(event.target.value as HistoryType)} className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2">
                {Object.entries(HISTORY_TYPE_LABEL).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
              </select>
            </label>
            <label className="text-sm text-gray-700">
              Ngày chẩn đoán/ghi nhận (nếu biết)
              <input type="date" value={diagnosedAt} onChange={(event) => setDiagnosedAt(event.target.value)} max={new Date().toISOString().slice(0, 10)} className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2" />
            </label>
            <label className="text-sm text-gray-700">
              Ghi chú (không quá 2000 ký tự)
              <input value={historyNotes} onChange={(event) => setHistoryNotes(event.target.value)} maxLength={2000} className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2" />
            </label>
            <div className="sm:col-span-2">
              {formError && <p className="mb-2 text-sm text-danger" role="alert">{formError}</p>}
              <button type="submit" disabled={addHistory.isPending} className="rounded-lg bg-primary px-4 py-2 text-sm font-medium text-white disabled:opacity-60">
                {addHistory.isPending ? "Đang lưu..." : "Thêm thông tin"}
              </button>
            </div>
          </form>

          <QueryState
            loading={historyQuery.isLoading}
            error={historyQuery.isError ? getApiErrorMessage(historyQuery.error, "Không thể tải tiền sử y tế.") : null}
            empty={(historyQuery.data?.length ?? 0) === 0}
          />
          {historyQuery.data?.map((entry) => (
            <article key={entry.id} className="rounded-2xl border border-gray-100 bg-white p-5">
              <div className="flex flex-wrap items-start justify-between gap-2">
                <div>
                  <h3 className="font-medium text-gray-900">{entry.condition_name}</h3>
                  <p className="mt-1 text-xs text-gray-500">{HISTORY_TYPE_LABEL[entry.history_type]} · {SOURCE_LABEL[entry.source]} · {new Date(entry.created_at).toLocaleDateString("vi-VN")}</p>
                </div>
                <span className={`rounded-full px-2.5 py-1 text-xs ${entry.verification_status === "verified" ? "bg-emerald-50 text-emerald-700" : "bg-amber-50 text-amber-800"}`}>
                  {entry.verification_status === "verified" ? "Đã bác sĩ xác minh" : "Chưa xác minh"}
                </span>
              </div>
              {entry.status && <p className="mt-2 text-sm text-gray-700">Trạng thái ghi nhận: {entry.status}</p>}
              {entry.diagnosed_at && <p className="mt-1 text-sm text-gray-700">Ngày ghi nhận: {new Date(entry.diagnosed_at).toLocaleDateString("vi-VN")}</p>}
              {entry.notes && <p className="mt-2 whitespace-pre-wrap text-sm text-gray-600">{entry.notes}</p>}
              {entry.verification_status !== "verified" && <p className="mt-3 text-xs text-amber-800">Thông tin tự khai, chưa phải là chẩn đoán được xác nhận.</p>}
            </article>
          ))}
        </div>
      )}

      {section === "allergies" && (
        <div className="space-y-4">
          <form onSubmit={submitAllergy} className="grid gap-3 rounded-2xl border border-gray-100 bg-white p-5 sm:grid-cols-3">
            <label className="text-sm text-gray-700">
              Dị nguyên
              <input value={allergen} onChange={(event) => setAllergen(event.target.value)} maxLength={255} required className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2" />
            </label>
            <label className="text-sm text-gray-700">
              Phản ứng
              <input value={reaction} onChange={(event) => setReaction(event.target.value)} maxLength={255} className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2" />
            </label>
            <label className="text-sm text-gray-700">
              Mức độ (nếu biết)
              <select value={severity} onChange={(event) => setSeverity(event.target.value)} className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2">
                <option value="">Chưa rõ</option>
                <option value="mild">Nhẹ</option>
                <option value="moderate">Trung bình</option>
                <option value="severe">Nặng</option>
              </select>
            </label>
            <div className="sm:col-span-3">
              {formError && <p className="mb-2 text-sm text-danger" role="alert">{formError}</p>}
              <button type="submit" disabled={addAllergy.isPending} className="rounded-lg bg-primary px-4 py-2 text-sm font-medium text-white disabled:opacity-60">
                {addAllergy.isPending ? "Đang lưu..." : "Thêm dị ứng"}
              </button>
            </div>
          </form>
          <QueryState
            loading={patientQuery.isLoading}
            error={patientQuery.isError ? getApiErrorMessage(patientQuery.error, "Không thể tải dị ứng.") : null}
            empty={(patientQuery.data?.patient.patient_allergies?.length ?? 0) === 0}
          />
          {patientQuery.data?.patient.patient_allergies?.map((entry) => (
            <article key={entry.id} className="rounded-xl border border-gray-100 bg-white p-4">
              <div className="flex flex-wrap justify-between gap-2">
                <h3 className="font-medium text-gray-900">{entry.allergen}</h3>
                <span className={`text-xs ${entry.verification_status === "verified" ? "text-emerald-700" : "text-amber-800"}`}>
                  {entry.verification_status === "verified" ? "Đã xác minh" : "Chưa xác minh"}
                  {entry.source === "patient_reported" ? " · Bệnh nhân tự khai" : entry.source === "legacy_record" ? " · Hồ sơ cũ" : " · Bác sĩ ghi nhận"}
                </span>
              </div>
              {entry.reaction && <p className="mt-1 text-sm text-gray-600">Phản ứng: {entry.reaction}</p>}
              {entry.severity && <p className="mt-1 text-sm text-gray-600">Mức độ: {entry.severity}</p>}
            </article>
          ))}
        </div>
      )}

      {section === "encounters" && (
        <div className="space-y-3">
          <QueryState
            loading={encountersQuery.isLoading}
            error={encountersQuery.isError ? getApiErrorMessage(encountersQuery.error, "Không thể tải lịch sử khám.") : null}
            empty={(encountersQuery.data?.length ?? 0) === 0}
          />
          {encountersQuery.data?.map((encounter) => (
            <article key={encounter.id} className="space-y-3 rounded-2xl border border-gray-100 bg-white p-5">
              <div className="flex flex-wrap justify-between gap-2">
                <div>
                  <h3 className="font-medium text-gray-900">{new Date(encounter.scheduled_at).toLocaleString("vi-VN")}</h3>
                  <p className="mt-1 text-sm text-gray-600">{encounter.doctor?.name || "Bác sĩ"} · {encounter.specialty?.name || "Chuyên khoa"}</p>
                </div>
                <span className="h-fit rounded-full bg-gray-100 px-2.5 py-1 text-xs text-gray-600">{encounter.status}</span>
              </div>
              {encounter.reason && <p className="text-sm text-gray-700">Lý do khám: {encounter.reason}</p>}
              {encounter.medical_record && (
                <div className="space-y-2 border-t border-gray-100 pt-3 text-sm text-gray-700">
                  {encounter.medical_record.diagnosis && <p><strong>Kết luận:</strong> {encounter.medical_record.diagnosis}</p>}
                  {encounter.medical_record.treatment_plan && <p><strong>Hướng điều trị:</strong> {encounter.medical_record.treatment_plan}</p>}
                  {encounter.medical_record.advice_note && <p><strong>Lưu ý:</strong> {encounter.medical_record.advice_note}</p>}
                  {encounter.medical_record.follow_up_note && <p><strong>Tái khám:</strong> {encounter.medical_record.follow_up_note}</p>}
                  {encounter.medical_record.lab_results?.map((result, index) => (
                    <p key={`${result.test_name}-${index}`}><strong>{result.test_name}:</strong> {result.result_value}{result.reference_range ? ` (tham chiếu ${result.reference_range})` : ""}</p>
                  ))}
                </div>
              )}
            </article>
          ))}
        </div>
      )}
    </section>
  );
}
