import { useState, useEffect } from "react";
import { useQuery, useMutation, useQueryClient } from "@tanstack/react-query";
import { Loader2 } from "lucide-react";
import { api } from "../../services/api";
import type { Specialty } from "../../types";

export default function DoctorSettings() {
  const queryClient = useQueryClient();
  const [tab, setTab] = useState<"profile" | "schedule" | "notifications" | "security">("profile");
  const [msg, setMsg] = useState<{ type: "ok" | "error"; text: string } | null>(null);

  const { data: doctor, isLoading } = useQuery({
    queryKey: ["doctor", "profile"],
    queryFn: async () => (await api.get("/doctor/profile")).data.doctor,
  });

  const { data: specialties } = useQuery({
    queryKey: ["specialties"],
    queryFn: async () => (await api.get<{ specialties: Specialty[] }>("/specialties")).data.specialties,
  });

  const [form, setForm] = useState({
    display_name: "", primary_specialty_id: "", phone: "", years_of_experience: "",
    default_room: "", biography: "",
  });

  useEffect(() => {
    if (doctor) {
      setForm({
        display_name: doctor.doctor_profile?.display_name ?? "",
        primary_specialty_id: String(doctor.primary_specialty_id ?? ""),
        phone: doctor.user?.phone ?? "",
        years_of_experience: String(doctor.doctor_profile?.years_of_experience ?? ""),
        default_room: doctor.doctor_profile?.default_room ?? "",
        biography: doctor.doctor_profile?.biography ?? "",
      });
    }
  }, [doctor]);

  const saveMutation = useMutation({
    mutationFn: async () => api.patch("/doctor/profile", form),
    onSuccess: () => {
      setMsg({ type: "ok", text: "Đã lưu thay đổi thành công." });
      queryClient.invalidateQueries({ queryKey: ["doctor", "profile"] });
      queryClient.invalidateQueries({ queryKey: ["doctor", "profile-mini"] });
    },
    onError: (err: any) => setMsg({ type: "error", text: err?.response?.data?.error ?? "Lưu thất bại." }),
  });

  const initials = (doctor?.doctor_profile?.display_name ?? "BS").replace(/^BS\.?\s*/i, "").charAt(0).toUpperCase();

  return (
    <div>
      <div className="flex gap-2 mb-5">
        {[
          ["profile", "Hồ sơ bác sĩ"],
          ["schedule", "Cài đặt lịch"],
          ["notifications", "Thông báo"],
          ["security", "Bảo mật"],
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
              <Field label="Họ và tên" value={form.display_name} onChange={(v) => setForm((f) => ({ ...f, display_name: v }))} />
              <div>
                <label className="block text-xs font-semibold text-gray-400 uppercase tracking-wide mb-1">Chuyên khoa</label>
                <select
                  value={form.primary_specialty_id}
                  onChange={(e) => setForm((f) => ({ ...f, primary_specialty_id: e.target.value }))}
                  className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
                >
                  {specialties?.map((s) => (
                    <option key={s.id} value={s.id}>{s.name}</option>
                  ))}
                </select>
              </div>
              <Field label="Số điện thoại" value={form.phone} onChange={(v) => setForm((f) => ({ ...f, phone: v }))} />
              <Field label="Email" value={doctor?.user?.email ?? ""} onChange={() => {}} disabled />
              <Field label="Số năm kinh nghiệm" type="number" value={form.years_of_experience} onChange={(v) => setForm((f) => ({ ...f, years_of_experience: v }))} />
              <Field label="Phòng khám mặc định" value={form.default_room} onChange={(v) => setForm((f) => ({ ...f, default_room: v }))} />
              <div className="sm:col-span-2">
                <label className="block text-xs font-semibold text-gray-400 uppercase tracking-wide mb-1">Giới thiệu bản thân</label>
                <textarea
                  rows={3}
                  value={form.biography}
                  onChange={(e) => setForm((f) => ({ ...f, biography: e.target.value }))}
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