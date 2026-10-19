import { useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { format, parseISO, differenceInYears } from "date-fns";
import { Search, Phone, Mail, AlertTriangle, User as UserIcon } from "lucide-react";
import { api } from "../../services/api";
import MedicalImagesPanel from "../../components/MedicalImagesPanel";
import type { DoctorPatientSummary, Appointment } from "../../types";

const GENDER_LABEL: Record<string, string> = { male: "Nam", female: "Nữ", other: "Khác" };

export default function DoctorPatients() {
  const [search, setSearch] = useState("");
  const [selectedId, setSelectedId] = useState<number | null>(null);
  const [tab, setTab] = useState<"info" | "history">("info");

  const { data: patients } = useQuery({
    queryKey: ["doctor", "patients"],
    queryFn: async () => (await api.get<{ patients: DoctorPatientSummary[] }>("/doctor/patients")).data.patients,
  });

  const filtered = (patients ?? []).filter(
    (p) => p.full_name.toLowerCase().includes(search.toLowerCase()) || p.user?.phone?.includes(search)
  );

  const activeId = selectedId ?? filtered[0]?.id;

  const { data: detail } = useQuery({
    queryKey: ["doctor", "patients", activeId],
    queryFn: async () =>
      (await api.get<{ patient: any; visit_history: Appointment[] }>(`/doctor/patients/${activeId}`)).data,
    enabled: !!activeId,
  });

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
              onChange={(e) => setSearch(e.target.value)}
              placeholder="Tìm tên, số điện thoại..."
              className="w-full rounded-lg border border-gray-200 pl-9 pr-3 py-2 text-sm"
            />
          </div>
          <p className="text-xs text-gray-400 mt-2">{filtered.length} bệnh nhân</p>
        </div>
        <div className="divide-y divide-gray-100 max-h-[75vh] overflow-y-auto">
          {filtered.map((p) => (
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
          {filtered.length === 0 && <p className="text-center text-gray-400 text-sm py-10">Chưa có bệnh nhân nào.</p>}
        </div>
      </div>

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
            {[
              ["info", "Thông tin y tế"],
              ["history", "Lịch sử khám"],
            ].map(([k, l]) => (
              <button
                key={k}
                onClick={() => setTab(k as any)}
                className={`text-sm font-medium px-4 py-2 rounded-lg ${tab === k ? "bg-primary text-white" : "bg-white border border-gray-200 text-gray-600"}`}
              >
                {l}
              </button>
            ))}
          </div>

          {tab === "info" && (
            <div className="bg-white rounded-2xl border border-gray-100 p-5 space-y-4">
              <p className="text-xs font-semibold text-gray-400 uppercase tracking-wide">Thông tin y tế cơ bản</p>
              <div className="grid sm:grid-cols-2 gap-3">
                <InfoBox label="Nhóm máu" value={detail.patient.blood_type || "—"} />
                <InfoBox label="Dị ứng" value={detail.patient.patient_allergies?.map((a: any) => a.allergen).join(", ") || "Không có"} />
                <InfoBox
                  label="Bệnh mãn tính"
                  value={detail.patient.patient_medical_history?.map((h: any) => h.condition_name).join(", ") || "Không có"}
                />
                <InfoBox label="Tổng lần khám" value={String(detail.visit_history.length)} />
              </div>

              {detail.patient.patient_allergies?.length > 0 && (
                <div className="flex items-start gap-2 bg-danger/5 border border-danger/10 rounded-xl p-3">
                  <AlertTriangle className="w-4 h-4 text-danger mt-0.5 shrink-0" />
                  <div>
                    <p className="text-sm font-semibold text-danger">Cảnh báo dị ứng</p>
                    <p className="text-sm text-gray-700">
                      {detail.patient.patient_allergies.map((a: any) => a.allergen).join(", ")} – Không kê đơn thuốc chứa thành phần này
                    </p>
                  </div>
                </div>
              )}

              {detail.patient.patient_medications?.length > 0 && (
                <div>
                  <p className="text-xs font-semibold text-gray-400 uppercase tracking-wide mb-2">Thuốc đang dùng</p>
                  <div className="flex flex-wrap gap-1.5">
                    {detail.patient.patient_medications.map((m: any) => (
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