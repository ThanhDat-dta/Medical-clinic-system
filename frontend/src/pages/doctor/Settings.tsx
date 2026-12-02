import { useState, useRef } from "react";
import { useQuery, useMutation, useQueryClient } from "@tanstack/react-query";
import { FileText, Loader2, Upload } from "lucide-react";
import { api } from "../../services/api";
import type { Doctor, DoctorQualification, Specialty } from "../../types";
import { getApiErrorMessage } from "../../utils/apiError";

type DoctorSettingsTab = "profile" | "qualifications" | "schedule" | "notifications" | "security";
interface DoctorSettingsForm {
  display_name: string;
  primary_specialty_id: string;
  phone: string;
  years_of_experience: string;
  default_room: string;
  biography: string;
}

const SETTINGS_TABS: { key: DoctorSettingsTab; label: string }[] = [
  { key: "profile", label: "Hồ sơ bác sĩ" },
  { key: "qualifications", label: "Bằng cấp" },
  { key: "schedule", label: "Cài đặt lịch" },
  { key: "notifications", label: "Thông báo" },
  { key: "security", label: "Bảo mật" },
];

export default function DoctorSettings() {
  const queryClient = useQueryClient();
  const [tab, setTab] = useState<DoctorSettingsTab>("profile");
  const [msg, setMsg] = useState<{ type: "ok" | "error"; text: string } | null>(null);
  const qualificationFileRef = useRef<HTMLInputElement>(null);
  const [qualificationFile, setQualificationFile] = useState<File | null>(null);
  const [qualificationError, setQualificationError] = useState<string | null>(null);
  const [qualificationForm, setQualificationForm] = useState({
    qualification_type: "",
    institution: "",
    title: "",
    year: String(new Date().getFullYear()),
  });

  const { data: doctor, isLoading } = useQuery({
    queryKey: ["doctor", "profile"],
    queryFn: async () => (await api.get<{ doctor: Doctor }>("/doctor/profile")).data.doctor,
  });

  const { data: specialties } = useQuery({
    queryKey: ["specialties"],
    queryFn: async () => (await api.get<{ specialties: Specialty[] }>("/specialties")).data.specialties,
  });

  const { data: qualifications } = useQuery({
    queryKey: ["doctor", "qualifications"],
    queryFn: async () =>
      (await api.get<{ qualifications: DoctorQualification[] }>("/doctor/qualifications")).data.qualifications,
  });

  const [formOverrides, setFormOverrides] = useState<Partial<DoctorSettingsForm>>({});
  const form: DoctorSettingsForm = {
    display_name: doctor?.doctor_profile?.display_name ?? "",
    primary_specialty_id: String(doctor?.primary_specialty_id ?? ""),
    phone: doctor?.user?.phone ?? "",
    years_of_experience: String(doctor?.doctor_profile?.years_of_experience ?? ""),
    default_room: doctor?.doctor_profile?.default_room ?? "",
    biography: doctor?.doctor_profile?.biography ?? "",
    ...formOverrides,
  };

  const saveMutation = useMutation({
    mutationFn: async () => api.patch("/doctor/profile", form),
    onSuccess: () => {
      setMsg({ type: "ok", text: "Đã lưu thay đổi thành công." });
      queryClient.invalidateQueries({ queryKey: ["doctor", "profile"] });
      queryClient.invalidateQueries({ queryKey: ["doctor", "profile-mini"] });
    },
    onError: (err: unknown) => setMsg({ type: "error", text: getApiErrorMessage(err, "Lưu thất bại.") }),
  });

  const submitQualificationMutation = useMutation({
    mutationFn: async () => {
      if (!qualificationFile) throw new Error("Chọn tệp bằng cấp hoặc giấy phép hành nghề.");
      const data = new FormData();
      Object.entries(qualificationForm).forEach(([key, value]) => data.append(key, value));
      data.append("certificate", qualificationFile);
      return api.post("/doctor/qualifications", data, {
        headers: { "Content-Type": "multipart/form-data" },
      });
    },
    onSuccess: async () => {
      setQualificationError(null);
      setQualificationFile(null);
      setQualificationForm({
        qualification_type: "",
        institution: "",
        title: "",
        year: String(new Date().getFullYear()),
      });
      if (qualificationFileRef.current) qualificationFileRef.current.value = "";
      await queryClient.invalidateQueries({ queryKey: ["doctor", "qualifications"] });
    },
    onError: (error: unknown) =>
      setQualificationError(getApiErrorMessage(error, "Không thể gửi hồ sơ xác minh.")),
  });

  const uploadQualificationDocumentMutation = useMutation({
    mutationFn: async ({ id, file }: { id: number; file: File }) => {
      const data = new FormData();
      data.append("certificate", file);
      return api.post(`/doctor/qualifications/${id}/document`, data, {
        headers: { "Content-Type": "multipart/form-data" },
      });
    },
    onSuccess: async () => {
      setQualificationError(null);
      await queryClient.invalidateQueries({ queryKey: ["doctor", "qualifications"] });
    },
    onError: (error: unknown) =>
      setQualificationError(getApiErrorMessage(error, "Không thể tải tài liệu xác minh lên.")),
  });

  const initials = (doctor?.doctor_profile?.display_name ?? "BS").replace(/^BS\.?\s*/i, "").charAt(0).toUpperCase();

  return (
    <div>
      <div className="flex gap-2 mb-5">
        {SETTINGS_TABS.map(({ key, label }) => (
          <button
            key={key}
            onClick={() => setTab(key)}
            className={`text-sm font-medium px-4 py-2 rounded-lg ${tab === key ? "bg-primary text-white" : "bg-white border border-gray-200 text-gray-600"}`}
          >
            {label}
          </button>
        ))}
      </div>

      {tab === "profile" && (
        <div className="space-y-5 max-w-2xl">
          <div className="bg-white rounded-2xl border border-gray-100 p-5 flex items-center gap-4">
            <div className="w-16 h-16 rounded-full bg-primary text-white flex items-center justify-center text-xl font-semibold">
              {initials}
            </div>
            <div>
              <p className="font-semibold text-gray-900">Ảnh đại diện</p>
              <p className="text-xs text-gray-400">JPG, PNG tối đa 2MB</p>
              <button disabled className="text-xs font-medium border border-gray-200 rounded-lg px-3 py-1.5 mt-2 text-gray-400 cursor-not-allowed">
                Tải ảnh lên (sắp ra mắt)
              </button>
            </div>
          </div>

          <div className="bg-white rounded-2xl border border-gray-100 p-5">
            <p className="text-xs font-semibold text-gray-400 uppercase tracking-wide mb-4">Thông tin cá nhân</p>
            {msg && (
              <p className={`text-sm rounded-lg px-3 py-2 mb-4 ${msg.type === "ok" ? "text-success bg-success/10" : "text-danger bg-danger/10"}`}>
                {msg.text}
              </p>
            )}
            <div className="grid sm:grid-cols-2 gap-4">
              <Field label="Họ và tên" value={form.display_name} onChange={(v) => setFormOverrides((f) => ({ ...f, display_name: v }))} />
              <div>
                <label className="block text-xs font-semibold text-gray-400 uppercase tracking-wide mb-1">Chuyên khoa</label>
                <select
                  value={form.primary_specialty_id}
                  onChange={(e) => setFormOverrides((f) => ({ ...f, primary_specialty_id: e.target.value }))}
                  className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
                >
                  {specialties?.map((s) => (
                    <option key={s.id} value={s.id}>{s.name}</option>
                  ))}
                </select>
              </div>
              <Field label="Số điện thoại" value={form.phone} onChange={(v) => setFormOverrides((f) => ({ ...f, phone: v }))} />
              <Field label="Email" value={doctor?.user?.email ?? ""} onChange={() => {}} disabled />
              <Field label="Số năm kinh nghiệm" type="number" value={form.years_of_experience} onChange={(v) => setFormOverrides((f) => ({ ...f, years_of_experience: v }))} />
              <Field label="Phòng khám mặc định" value={form.default_room} onChange={(v) => setFormOverrides((f) => ({ ...f, default_room: v }))} />
              <div className="sm:col-span-2">
                <label className="block text-xs font-semibold text-gray-400 uppercase tracking-wide mb-1">Giới thiệu bản thân</label>
                <textarea
                  rows={3}
                  value={form.biography}
                  onChange={(e) => setFormOverrides((f) => ({ ...f, biography: e.target.value }))}
                  className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
                />
              </div>
              <Field label="Số giấy phép hành nghề" value={doctor?.license_number ?? ""} onChange={() => {}} disabled />
            </div>

            <div className="flex justify-end mt-5">
              <button
                onClick={() => saveMutation.mutate()}
                disabled={saveMutation.isPending || isLoading}
                className="flex items-center gap-2 bg-primary text-white text-sm font-medium px-5 py-2.5 rounded-lg disabled:opacity-60"
              >
                {saveMutation.isPending && <Loader2 className="w-4 h-4 animate-spin" />}
                Lưu thay đổi
              </button>
            </div>
          </div>
        </div>
      )}

      {tab === "qualifications" && (
        <div className="max-w-3xl space-y-5">
          <div className="rounded-2xl border border-gray-100 bg-white p-5">
            <h2 className="font-semibold text-gray-900">Gửi hồ sơ bằng cấp/giấy phép</h2>
            <p className="mt-1 text-xs text-gray-500">Chấp nhận PDF, JPEG, PNG hoặc WebP; tối đa 10 MB.</p>
            {qualificationError && (
              <p role="alert" className="mt-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-danger">{qualificationError}</p>
            )}
            <div className="mt-4 grid gap-3 sm:grid-cols-2">
              <Field label="Loại bằng cấp" value={qualificationForm.qualification_type} onChange={(value) => setQualificationForm((form) => ({ ...form, qualification_type: value }))} />
              <Field label="Cơ sở đào tạo" value={qualificationForm.institution} onChange={(value) => setQualificationForm((form) => ({ ...form, institution: value }))} />
              <Field label="Tên bằng cấp / giấy phép" value={qualificationForm.title} onChange={(value) => setQualificationForm((form) => ({ ...form, title: value }))} />
              <Field label="Năm cấp" type="number" value={qualificationForm.year} onChange={(value) => setQualificationForm((form) => ({ ...form, year: value }))} />
            </div>
            <input
              ref={qualificationFileRef}
              type="file"
              accept="application/pdf,image/jpeg,image/png,image/webp"
              className="hidden"
              onChange={(event) => {
                const file = event.target.files?.[0] ?? null;
                if (file && file.size > 10 * 1024 * 1024) {
                  setQualificationError("Tài liệu không được vượt quá 10 MB.");
                  setQualificationFile(null);
                  event.target.value = "";
                  return;
                }
                if (file && !["application/pdf", "image/jpeg", "image/png", "image/webp"].includes(file.type)) {
                  setQualificationError("Chỉ chấp nhận tệp PDF, JPEG, PNG hoặc WebP.");
                  setQualificationFile(null);
                  event.target.value = "";
                  return;
                }
                setQualificationError(null);
                setQualificationFile(file);
              }}
            />
            <div className="mt-4 flex flex-wrap items-center gap-3">
              <button
                type="button"
                onClick={() => qualificationFileRef.current?.click()}
                className="flex items-center gap-2 rounded-lg border border-gray-200 px-3 py-2 text-sm text-gray-700"
              >
                <Upload className="h-4 w-4" />
                {qualificationFile?.name ?? "Chọn tệp"}
              </button>
              <button
                type="button"
                onClick={() => submitQualificationMutation.mutate()}
                disabled={submitQualificationMutation.isPending || !qualificationFile}
                className="flex items-center gap-2 rounded-lg bg-primary px-4 py-2 text-sm font-medium text-white disabled:opacity-50"
              >
                {submitQualificationMutation.isPending && <Loader2 className="h-4 w-4 animate-spin" />}
                Gửi xác minh
              </button>
            </div>
          </div>

          <div className="rounded-2xl border border-gray-100 bg-white p-5">
            <h2 className="mb-3 font-semibold text-gray-900">Hồ sơ đã gửi</h2>
            <div className="divide-y divide-gray-100">
              {qualifications?.map((qualification) => (
                <div key={qualification.id} className="flex flex-wrap items-center gap-3 py-3">
                  <FileText className="h-5 w-5 text-primary" />
                  <div className="min-w-0 flex-1">
                    <p className="text-sm font-medium text-gray-800">{qualification.title}</p>
                    <p className="text-xs text-gray-500">
                      {qualification.qualification_type} · {qualification.institution} · {qualification.year}
                    </p>
                    <p className="mt-0.5 text-xs text-gray-400">
                      {qualification.verified_status === "verified" ? "Đã xác minh" : qualification.verified_status === "rejected" ? "Bị từ chối" : "Đang chờ xác minh"}
                    </p>
                  </div>
                  <label className="cursor-pointer text-xs font-medium text-primary">
                    {qualification.has_certificate_file ? "Tải lại tài liệu" : "Tải tài liệu"}
                    <input
                      type="file"
                      accept="application/pdf,image/jpeg,image/png,image/webp"
                      className="hidden"
                      disabled={uploadQualificationDocumentMutation.isPending}
                      onChange={(event) => {
                        const file = event.target.files?.[0];
                        event.target.value = "";
                        if (!file) return;
                        if (file.size > 10 * 1024 * 1024) {
                          setQualificationError("Tài liệu không được vượt quá 10 MB.");
                          return;
                        }
                        uploadQualificationDocumentMutation.mutate({ id: qualification.id, file });
                      }}
                    />
                  </label>
                </div>
              ))}
              {!qualifications?.length && (
                <p className="py-6 text-center text-sm text-gray-400">Chưa có hồ sơ bằng cấp nào.</p>
              )}
            </div>
          </div>
        </div>
      )}

      {tab === "schedule" && (
        <div className="bg-white rounded-2xl border border-gray-100 p-5 max-w-2xl">
          <p className="text-sm text-gray-500">
            Quản lý ca làm việc và phòng khám thực hiện tại mục{" "}
            <a href="/doctor/schedule" className="text-primary font-medium">Lịch làm việc</a> ở menu bên trái.
          </p>
        </div>
      )}

      {tab === "notifications" && (
        <div className="bg-white rounded-2xl border border-gray-100 p-5 max-w-2xl">
          <p className="text-sm text-gray-400">Tính năng tùy chọn thông báo đang được phát triển.</p>
        </div>
      )}

      {tab === "security" && (
        <div className="bg-white rounded-2xl border border-gray-100 p-5 max-w-2xl">
          <p className="text-sm text-gray-400">
            Đổi mật khẩu và bảo mật 2 bước cho tài khoản bác sĩ sẽ được bổ sung trong bản cập nhật tiếp theo.
          </p>
        </div>
      )}
    </div>
  );
}

function Field({
  label, value, onChange, type = "text", disabled = false,
}: { label: string; value: string; onChange: (v: string) => void; type?: string; disabled?: boolean }) {
  return (
    <div>
      <label className="block text-xs font-semibold text-gray-400 uppercase tracking-wide mb-1">{label}</label>
      <input
        type={type}
        value={value}
        disabled={disabled}
        onChange={(e) => onChange(e.target.value)}
        className={`w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm ${disabled ? "bg-gray-50 text-gray-400" : ""}`}
      />
    </div>
  );
}