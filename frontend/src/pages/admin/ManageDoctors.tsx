import { useState } from "react";
import { useQuery, useMutation } from "@tanstack/react-query";
import { Plus, Stethoscope } from "lucide-react";
import { api } from "../../services/api";

interface DoctorRow {
  id: number;
  license_number: string;
  employment_status: string;
  user: { email?: string; phone?: string };
  specialty?: { name: string };
  doctor_profile?: { display_name: string; years_of_experience: number };
}

export default function ManageDoctors() {
  const [showAdd, setShowAdd] = useState(false);
  const [form, setForm] = useState({
    display_name: "",
    email: "",
    phone: "",
    temporary_password: "",
    license_number: "",
    primary_specialty_id: "",
    years_of_experience: "",
    consultation_fee: "",
    hospital_name: "",
    specialty_tags: "",
  });

  const { data, isLoading, refetch } = useQuery({
    queryKey: ["admin-doctors"],
    queryFn: async () => (await api.get<{ doctors: DoctorRow[] }>("/admin/doctors")).data.doctors,
  });

  const addMutation = useMutation({
    mutationFn: async (payload: any) => (await api.post("/admin/doctors", payload)).data.doctor,
    onSuccess: () => {
      refetch();
      setShowAdd(false);
      setForm({
        display_name: "",
        email: "",
        phone: "",
        temporary_password: "",
        license_number: "",
        primary_specialty_id: "",
        years_of_experience: "",
        consultation_fee: "",
        hospital_name: "",
        specialty_tags: "",
      });
    },
  });

  function handleSubmit(e: React.FormEvent) {
    e.preventDefault();
    addMutation.mutate({
      display_name: form.display_name,
      email: form.email || null,
      phone: form.phone || null,
      temporary_password: form.temporary_password || undefined,
      license_number: form.license_number,
      primary_specialty_id: form.primary_specialty_id || undefined,
      years_of_experience: form.years_of_experience ? parseInt(form.years_of_experience, 10) : undefined,
      consultation_fee: form.consultation_fee ? parseInt(form.consultation_fee, 10) : undefined,
      hospital_name: form.hospital_name || undefined,
      specialty_tags: form.specialty_tags || undefined,
    });
  }

  return (
    <div className="max-w-5xl mx-auto space-y-6">
      <div className="flex items-center justify-between flex-wrap gap-3">
        <div>
          <h1 className="text-xl font-bold text-gray-900 dark:text-white">Quản lý bác sĩ</h1>
          <p className="text-sm text-gray-500 dark:text-gray-400">Tạo và quản lý tài khoản bác sĩ trong hệ thống</p>
        </div>
        <button onClick={() => setShowAdd(true)} className="inline-flex items-center gap-2 bg-primary hover:bg-primary/90 text-white text-sm font-medium px-4 py-2.5 rounded-lg">
          <Plus className="w-4 h-4" /> Thêm bác sĩ
        </button>
      </div>

      <div className="bg-white dark:bg-darksurface rounded-xl border border-gray-100 dark:border-gray-800 overflow-hidden">
        <table className="w-full text-sm">
          <thead className="bg-gray-50 dark:bg-gray-800 text-gray-500 dark:text-gray-400 text-left">
            <tr>
              <th className="px-4 py-3 font-medium">Bác sĩ</th>
              <th className="px-4 py-3 font-medium">Chuyên khoa</th>
              <th className="px-4 py-3 font-medium">Số CCHN</th>
              <th className="px-4 py-3 font-medium">Liên hệ</th>
              <th className="px-4 py-3 font-medium">Trạng thái</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-gray-100 dark:divide-gray-800">
            {isLoading &&
              [1, 2, 3].map((i) => (
                <tr key={i}>
                  <td colSpan={5} className="px-4 py-3">
                    <div className="skeleton h-6 w-full" />
                  </td>
                </tr>
              ))}
            {data?.map((d) => (
              <tr key={d.id}>
                <td className="px-4 py-3 flex items-center gap-2">
                  <Stethoscope className="w-4 h-4 text-gray-400" />
                  {d.doctor_profile?.display_name}
                </td>
                <td className="px-4 py-3">{d.specialty?.name}</td>
                <td className="px-4 py-3">{d.license_number}</td>
                <td className="px-4 py-3">{d.user?.email ?? d.user?.phone}</td>
                <td className="px-4 py-3">
                  <span
                    className={`text-xs px-2 py-1 rounded-full ${
                      d.employment_status === "active"
                        ? "bg-success/10 text-success"
                        : "bg-gray-200 text-gray-600"
                    }`}
                  >
                    {d.employment_status === "active" ? "Đang làm việc" : "Ngừng hoạt động"}
                  </span>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>

      {showAdd && (
        <div className="fixed inset-0 z-50 flex items-center justify-center">
          <div className="absolute inset-0 bg-black/40" onClick={() => setShowAdd(false)} />
          <form onSubmit={handleSubmit} className="relative bg-white rounded-xl p-6 w-[720px] max-w-full z-10">
            <h3 className="text-lg font-semibold mb-4">Thêm bác sĩ &amp; tạo tài khoản</h3>
            <div className="grid grid-cols-2 gap-3">
              <input required value={form.display_name} onChange={(e) => setForm({ ...form, display_name: e.target.value })} placeholder="Tên hiển thị" className="border p-2 rounded" />
              <input value={form.email} onChange={(e) => setForm({ ...form, email: e.target.value })} placeholder="Email (tuỳ chọn)" className="border p-2 rounded" />
              <input value={form.phone} onChange={(e) => setForm({ ...form, phone: e.target.value })} placeholder="Số điện thoại (tuỳ chọn)" className="border p-2 rounded" />
              <input value={form.temporary_password} onChange={(e) => setForm({ ...form, temporary_password: e.target.value })} placeholder="Mật khẩu tạm (auto nếu trống)" className="border p-2 rounded" />
              <input value={form.license_number} onChange={(e) => setForm({ ...form, license_number: e.target.value })} placeholder="Số chứng chỉ hành nghề" className="border p-2 rounded col-span-2" />
              <input value={form.primary_specialty_id} onChange={(e) => setForm({ ...form, primary_specialty_id: e.target.value })} placeholder="ID chuyên khoa (primary_specialty_id)" className="border p-2 rounded" />
              <input value={form.years_of_experience} onChange={(e) => setForm({ ...form, years_of_experience: e.target.value })} placeholder="Số năm kinh nghiệm" className="border p-2 rounded" />
              <input value={form.consultation_fee} onChange={(e) => setForm({ ...form, consultation_fee: e.target.value })} placeholder="Phí khám (VND)" className="border p-2 rounded" />
              <input value={form.hospital_name} onChange={(e) => setForm({ ...form, hospital_name: e.target.value })} placeholder="Tên cơ sở" className="border p-2 rounded col-span-2" />
              <input value={form.specialty_tags} onChange={(e) => setForm({ ...form, specialty_tags: e.target.value })} placeholder="Tags chuyên môn, cách nhau bởi dấu phẩy" className="border p-2 rounded col-span-2" />
            </div>
            <div className="mt-4 flex justify-end gap-2">
              <button type="button" onClick={() => setShowAdd(false)} className="px-4 py-2 rounded border">Hủy</button>
              <button type="submit" className="px-4 py-2 bg-primary text-white rounded">Tạo</button>
            </div>
          </form>
        </div>
      )}
    </div>
  );
}
