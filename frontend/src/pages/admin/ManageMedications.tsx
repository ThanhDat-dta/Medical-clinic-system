import { useState } from "react";
import { useQuery, useMutation, useQueryClient } from "@tanstack/react-query";
import { Search, Plus, Star, X, Loader2 } from "lucide-react";
import { api } from "../../services/api";
import type { Doctor, Specialty } from "../../types";
import { getApiErrorMessage } from "../../utils/apiError";

const STATUS_LABEL: Record<string, { label: string; cls: string }> = {
  active: { label: "Hoạt động", cls: "bg-success/10 text-success" },
  on_leave: { label: "Tạm nghỉ", cls: "bg-amber-100 text-amber-700" },
  inactive: { label: "Ngừng hoạt động", cls: "bg-gray-100 text-gray-500" },
};

interface DoctorForm {
  display_name: string;
  email: string;
  phone: string;
  primary_specialty_id: string;
  license_number: string;
  years_of_experience: string;
  consultation_fee: string;
  hospital_name: string;
  default_room: string;
  biography: string;
}

const EMPTY_FORM: DoctorForm = {
  display_name: "", email: "", phone: "", primary_specialty_id: "", license_number: "",
  years_of_experience: "", consultation_fee: "300000", hospital_name: "", default_room: "", biography: "",
};
const DOCTOR_STATUS_FILTERS = [
  { key: "all", label: "Tất cả" },
  { key: "active", label: "Hoạt động" },
  { key: "on_leave", label: "Tạm nghỉ" },
  { key: "inactive", label: "Ngừng" },
] as const;
type DoctorStatusFilter = (typeof DOCTOR_STATUS_FILTERS)[number]["key"];

export default function AdminManageDoctors() {
  const queryClient = useQueryClient();
  const [search, setSearch] = useState("");
  const [statusFilter, setStatusFilter] = useState<DoctorStatusFilter>("all");
  const [selectedId, setSelectedId] = useState<number | null>(null);
  const [formOpen, setFormOpen] = useState(false);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [form, setForm] = useState<DoctorForm>(EMPTY_FORM);
  const [error, setError] = useState<string | null>(null);

  const { data: doctors, isLoading } = useQuery({
    queryKey: ["admin", "doctors"],
    queryFn: async () => (await api.get<{ doctors: Doctor[] }>("/admin/doctors")).data.doctors,
  });

  const { data: specialties } = useQuery({
    queryKey: ["specialties"],
    queryFn: async () => (await api.get<{ specialties: Specialty[] }>("/specialties")).data.specialties,
  });

  const filtered = (doctors ?? []).filter((d) => {
    const matchesSearch = d.doctor_profile?.display_name?.toLowerCase().includes(search.toLowerCase());
    const matchesStatus = statusFilter === "all" || d.employment_status === statusFilter;
    return matchesSearch && matchesStatus;
  });

  const activeId = selectedId ?? filtered[0]?.id;
  const active = doctors?.find((d) => d.id === activeId);

  const saveMutation = useMutation({
    mutationFn: async () => {
      const payload = {
        display_name: form.display_name,
        email: form.email || undefined,
        phone: form.phone || undefined,
        primary_specialty_id: form.primary_specialty_id,
        license_number: form.license_number,
        years_of_experience: Number(form.years_of_experience) || 0,
        consultation_fee: Number(form.consultation_fee) || 0,
        hospital_name: form.hospital_name,
        default_room: form.default_room,
        biography: form.biography,
      };
      if (editingId) {
        return api.patch(`/admin/doctors/${editingId}`, payload);
      }
      return api.post("/admin/doctors", payload);
    },
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ["admin", "doctors"] });
      setFormOpen(false);
      setEditingId(null);
      setForm(EMPTY_FORM);
      setError(null);
    },
    onError: (err: unknown) => setError(getApiErrorMessage(err, "Lưu thất bại, vui lòng kiểm tra lại thông tin.")),
  });

  const deleteMutation = useMutation({
    mutationFn: async (id: number) => api.delete(`/admin/doctors/${id}`),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ["admin", "doctors"] }),
  });

  function openEdit(d: Doctor) {
    setEditingId(d.id);
    setForm({
      display_name: d.doctor_profile?.display_name ?? "",
      email: d.user?.email ?? "",
      phone: d.user?.phone ?? "",
      primary_specialty_id: String(d.primary_specialty_id),
      license_number: d.license_number,
      years_of_experience: String(d.doctor_profile?.years_of_experience ?? ""),
      consultation_fee: String(d.doctor_profile?.consultation_fee ?? ""),
      hospital_name: d.doctor_profile?.hospital_name ?? "",
      default_room: d.doctor_profile?.default_room ?? "",
      biography: d.doctor_profile?.biography ?? "",
    });
    setFormOpen(true);
  }

  function openAdd() {
    setEditingId(null);
    setForm(EMPTY_FORM);
    setFormOpen(true);
  }

  return (
    <div className="grid lg:grid-cols-[380px_1fr] gap-6 items-start">
      <div className="bg-white rounded-2xl border border-gray-100 overflow-hidden">
        <div className="p-4 border-b border-gray-100 space-y-3">
          <div className="relative">
            <Search className="w-4 h-4 text-gray-400 absolute left-3 top-1/2 -translate-y-1/2" />
            <input
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder="Tìm bác sĩ..."
              className="w-full rounded-lg border border-gray-200 pl-9 pr-3 py-2 text-sm"
            />
          </div>
          <div className="flex gap-1.5 flex-wrap">
            {DOCTOR_STATUS_FILTERS.map(({ key, label }) => (
              <button
                key={key}
                onClick={() => setStatusFilter(key)}
                className={`text-xs font-medium px-2.5 py-1.5 rounded-full border ${
                  statusFilter === key ? "border-primary text-primary bg-primary/5" : "border-gray-200 text-gray-500"
                }`}
              >
                {label}
              </button>
            ))}
          </div>
          <button
            onClick={openAdd}
            className="w-full flex items-center justify-center gap-1.5 bg-primary text-white text-sm font-medium py-2.5 rounded-lg"
          >
            <Plus className="w-4 h-4" /> Thêm bác sĩ
          </button>
        </div>

        <div className="divide-y divide-gray-100 max-h-[65vh] overflow-y-auto">
          {filtered.map((d) => {
            const status = STATUS_LABEL[d.employment_status ?? "active"];
            return (
              <button
                key={d.id}
                onClick={() => setSelectedId(d.id)}
                className={`w-full text-left flex items-center gap-3 px-4 py-3 ${activeId === d.id ? "bg-primary/5" : "hover:bg-gray-50"}`}
              >
                <div className="w-9 h-9 rounded-full bg-blue-50 text-primary flex items-center justify-center text-xs font-semibold shrink-0">
                  {d.doctor_profile?.display_name?.charAt(0) ?? "?"}
                </div>
                <div className="min-w-0 flex-1">
                  <p className="text-sm font-medium text-gray-900 truncate">{d.doctor_profile?.display_name}</p>
                  <p className="text-xs text-gray-400 truncate">{d.specialty?.name}</p>
                </div>
                <span className={`text-[11px] font-medium px-2 py-0.5 rounded-full shrink-0 ${status.cls}`}>{status.label}</span>
              </button>
            );
          })}
          {!isLoading && filtered.length === 0 && <p className="text-center text-gray-400 text-sm py-10">Không tìm thấy bác sĩ.</p>}
        </div>
      </div>

      {active && (
        <div className="bg-white rounded-2xl border border-gray-100 p-5">
          <div className="flex items-start justify-between flex-wrap gap-3">
            <div className="flex items-center gap-3">
              <div className="w-14 h-14 rounded-full bg-primary/10 text-primary flex items-center justify-center font-semibold text-lg">
                {active.doctor_profile?.display_name?.charAt(0)}
              </div>
              <div>
                <p className="font-display text-lg font-medium text-gray-900">{active.doctor_profile?.display_name}</p>
                <p className="text-sm text-gray-500">
                  {active.specialty?.name} · {active.doctor_profile?.years_of_experience} năm KN
                </p>
                <span className={`inline-block text-[11px] font-medium px-2 py-0.5 rounded-full mt-1 ${STATUS_LABEL[active.employment_status ?? "active"].cls}`}>
                  {STATUS_LABEL[active.employment_status ?? "active"].label}
                </span>
                {typeof active.rating_average === "number" && (
                  <span className="inline-flex items-center gap-1 text-xs font-medium px-2 py-0.5 rounded-full bg-amber-50 text-amber-600 ml-1">
                    <Star className="w-3 h-3 fill-current" /> {active.rating_average}
                  </span>
                )}
              </div>
            </div>
            <div className="flex gap-2">
              <button onClick={() => openEdit(active)} className="text-sm font-medium px-3 py-1.5 rounded-lg border border-gray-200">
                Sửa
              </button>
              <button
                onClick={() => deleteMutation.mutate(active.id)}
                className="text-sm font-medium px-3 py-1.5 rounded-lg border border-danger/30 text-danger"
              >
                Vô hiệu hóa
              </button>
            </div>
          </div>

          <div className="grid sm:grid-cols-2 gap-3 mt-5">
            <InfoBox label="Số điện thoại" value={active.user?.phone || "—"} />
            <InfoBox label="Email" value={active.user?.email || "—"} />
            <InfoBox label="Giấy phép hành nghề" value={active.license_number} />
            <InfoBox label="Phòng khám" value={active.doctor_profile?.default_room || "—"} />
            <InfoBox label="Bệnh viện" value={active.doctor_profile?.hospital_name || "—"} />
            <InfoBox label="Tổng bệnh nhân" value={String(active.total_patients ?? 0)} />
          </div>

          <div className="grid grid-cols-3 gap-3 mt-5">
            <StatBox value={active.appointments_this_week ?? 0} label="Lịch hẹn tuần này" />
            <StatBox value={active.rating_average ?? "—"} label="Đánh giá" />
            <StatBox value={active.rating_count ?? 0} label="Lượt đánh giá" />
          </div>

          {active.doctor_profile?.biography && (
            <div className="mt-5 pt-5 border-t border-gray-100">
              <p className="text-xs font-semibold text-gray-400 uppercase tracking-wide mb-1.5">Giới thiệu</p>
              <p className="text-sm text-gray-600">{active.doctor_profile.biography}</p>
            </div>
          )}
        </div>
      )}

      {formOpen && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-black/40" onClick={() => setFormOpen(false)} />
          <div className="relative bg-white rounded-2xl w-full max-w-lg max-h-[90vh] overflow-y-auto p-6">
            <div className="flex items-center justify-between mb-4">
              <h3 className="font-display text-xl font-medium text-gray-900">
                {editingId ? "Sửa thông tin bác sĩ" : "Thêm bác sĩ mới"}
              </h3>
              <button onClick={() => setFormOpen(false)}>
                <X className="w-5 h-5 text-gray-400" />
              </button>
            </div>

            {error && <div className="mb-4 text-sm text-danger bg-danger/10 rounded-lg px-3 py-2">{error}</div>}

            <div className="grid sm:grid-cols-2 gap-4">
              <Field label="Họ và tên" value={form.display_name} onChange={(v) => setForm((f) => ({ ...f, display_name: v }))} />
              <div>
                <label className="block text-xs font-semibold text-gray-400 uppercase tracking-wide mb-1">Chuyên khoa</label>
                <select
                  value={form.primary_specialty_id}
                  onChange={(e) => setForm((f) => ({ ...f, primary_specialty_id: e.target.value }))}
                  className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
                >
                  <option value="">Chọn chuyên khoa</option>
                  {specialties?.map((s) => (
                    <option key={s.id} value={s.id}>{s.name}</option>
                  ))}
                </select>
              </div>
              <Field label="Email" value={form.email} onChange={(v) => setForm((f) => ({ ...f, email: v }))} disabled={!!editingId} />
              <Field label="Số điện thoại" value={form.phone} onChange={(v) => setForm((f) => ({ ...f, phone: v }))} disabled={!!editingId} />
              <Field label="Số giấy phép hành nghề" value={form.license_number} onChange={(v) => setForm((f) => ({ ...f, license_number: v }))} />
              <Field label="Số năm kinh nghiệm" type="number" value={form.years_of_experience} onChange={(v) => setForm((f) => ({ ...f, years_of_experience: v }))} />
              <Field label="Phí khám (đ)" type="number" value={form.consultation_fee} onChange={(v) => setForm((f) => ({ ...f, consultation_fee: v }))} />
              <Field label="Phòng khám mặc định" value={form.default_room} onChange={(v) => setForm((f) => ({ ...f, default_room: v }))} />
              <div className="sm:col-span-2">
                <Field label="Bệnh viện / cơ sở khám" value={form.hospital_name} onChange={(v) => setForm((f) => ({ ...f, hospital_name: v }))} />
              </div>
              <div className="sm:col-span-2">
                <label className="block text-xs font-semibold text-gray-400 uppercase tracking-wide mb-1">Giới thiệu</label>
                <textarea
                  rows={3}
                  value={form.biography}
                  onChange={(e) => setForm((f) => ({ ...f, biography: e.target.value }))}
                  className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
                />
              </div>
            </div>

            {!editingId && (
              <p className="text-xs text-gray-400 mt-3">
                Mật khẩu tạm thời sẽ được tạo tự động, bác sĩ có thể đổi lại sau khi đăng nhập.
              </p>
            )}

            <div className="flex items-center justify-end gap-3 mt-6">
              <button onClick={() => setFormOpen(false)} className="px-4 py-2.5 rounded-lg border border-gray-200 text-sm font-medium text-gray-600">
                Hủy
              </button>
              <button
                onClick={() => saveMutation.mutate()}
                disabled={saveMutation.isPending}
                className="px-4 py-2.5 rounded-lg bg-primary text-white text-sm font-medium flex items-center gap-2 disabled:opacity-60"
              >
                {saveMutation.isPending && <Loader2 className="w-4 h-4 animate-spin" />}
                {editingId ? "Lưu thay đổi" : "Thêm bác sĩ"}
              </button>
            </div>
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

function StatBox({ value, label }: { value: string | number; label: string }) {
  return (
    <div className="bg-gray-50 rounded-lg p-3 text-center">
      <p className="text-lg font-semibold text-gray-900">{value}</p>
      <p className="text-[11px] text-gray-400">{label}</p>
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