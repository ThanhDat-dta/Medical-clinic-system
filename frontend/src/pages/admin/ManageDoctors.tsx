import { useState, type FormEvent } from "react";
import { useQuery, useMutation } from "@tanstack/react-query";
import { Plus, Stethoscope } from "lucide-react";
import { api } from "../../services/api";
import type { Specialty } from "../../types";

interface CreatedDoctorCredentials {
  login: string;
  temporary_password: string;
}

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
  const [createdCredentials, setCreatedCredentials] = useState<CreatedDoctorCredentials | null>(null);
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
  const [formError, setFormError] = useState<string | null>(null);

  const { data, isLoading, refetch } = useQuery({
    queryKey: ["admin-doctors"],
    queryFn: async () => (await api.get<{ doctors: DoctorRow[] }>("/admin/doctors")).data.doctors,
  });

  const { data: specialties = [] } = useQuery({
    queryKey: ["specialties"],
    queryFn: async () => (await api.get<{ specialties: Specialty[] }>("/specialties")).data.specialties,
  });

  const addMutation = useMutation({
    mutationFn: async (payload: Record<string, string | number | null | undefined>) =>
      (await api.post<{ credentials: CreatedDoctorCredentials }>("/admin/doctors", payload)).data,
    onSuccess: ({ credentials }) => {
      refetch();
      setCreatedCredentials(credentials);
      setFormError(null);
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
    onError: (error: any) => {
      const status = error?.response?.status;
      const message = error?.response?.data?.error;
      setFormError(
        status === 409
          ? message ?? "Email hoặc số điện thoại đã tồn tại. Vui lòng dùng thông tin khác."
          : message ?? "Không thể tạo bác sĩ. Vui lòng kiểm tra lại thông tin."
      );
    },
  });

  function handleSubmit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault();
    setFormError(null);

    if (!form.email.trim() && !form.phone.trim()) {
      setFormError("Vui lòng nhập email hoặc số điện thoại để bác sĩ đăng nhập.");
      return;
    }
    if (!form.primary_specialty_id) {
      setFormError("Vui lòng chọn chuyên khoa.");
      return;
    }
    if (form.temporary_password.length < 8) {
      setFormError("Mật khẩu tạm phải có ít nhất 8 ký tự.");
      return;
    }
    if (form.phone && !/^0[0-9]{9,10}$/.test(form.phone.trim())) {
      setFormError("Số điện thoại phải gồm 10 hoặc 11 chữ số và bắt đầu bằng 0.");
      return;
    }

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
        <button onClick={() => { setFormError(null); setCreatedCredentials(null); setShowAdd(true); }} className="inline-flex items-center gap-2 bg-primary hover:bg-primary/90 text-white text-sm font-medium px-4 py-2.5 rounded-lg">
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
          <div className="absolute inset-0 bg-black/40" onClick={() => { setShowAdd(false); setCreatedCredentials(null); }} />
          {createdCredentials ? (
            <div className="relative bg-white rounded-xl p-6 w-[560px] max-w-[calc(100%-2rem)] z-10">
              <h3 className="text-lg font-semibold mb-2">Đã tạo tài khoản bác sĩ</h3>
              <p className="text-sm text-gray-600 mb-4">Gửi thông tin đăng nhập này cho bác sĩ. Mật khẩu chỉ hiển thị ở lần này.</p>
              <div className="space-y-3 rounded-lg bg-gray-50 p-4 text-sm">
                <p><span className="text-gray-500">Tên đăng nhập:</span> <strong className="select-all">{createdCredentials.login}</strong></p>
                <p><span className="text-gray-500">Mật khẩu tạm:</span> <strong className="select-all">{createdCredentials.temporary_password}</strong></p>
              </div>
              <p className="mt-3 text-xs text-amber-700">Nhắc bác sĩ đổi mật khẩu ngay sau lần đăng nhập đầu tiên.</p>
              <div className="mt-5 flex justify-end">
                <button type="button" onClick={() => { setShowAdd(false); setCreatedCredentials(null); }} className="px-4 py-2 rounded bg-primary text-white">Đã lưu thông tin</button>
              </div>
            </div>
          ) : (
          <form onSubmit={handleSubmit} className="relative bg-white rounded-xl p-6 w-[720px] max-w-[calc(100%-2rem)] z-10">
            <h3 className="text-lg font-semibold mb-4">Thêm bác sĩ &amp; tạo tài khoản</h3>
            {formError && <p className="mb-3 rounded-lg bg-danger/10 px-3 py-2 text-sm text-danger">{formError}</p>}
            <div className="grid grid-cols-2 gap-3">
              <label className="text-sm text-gray-700">Tên hiển thị <span className="text-danger">*</span>
                <input required value={form.display_name} onChange={(e) => setForm({ ...form, display_name: e.target.value })} placeholder="Nguyễn Văn A" className="mt-1 w-full border p-2 rounded" />
              </label>
              <label className="text-sm text-gray-700">Email (không bắt buộc)
                <input type="email" value={form.email} onChange={(e) => setForm({ ...form, email: e.target.value })} placeholder="Nhập email hoặc dùng ô điện thoại" className="mt-1 w-full border p-2 rounded" />
              </label>
              <label className="text-sm text-gray-700">Số điện thoại (không bắt buộc)
                <input value={form.phone} onChange={(e) => setForm({ ...form, phone: e.target.value })} placeholder="Nhập số điện thoại nếu không dùng email" className="mt-1 w-full border p-2 rounded" />
              </label>
              <p className="col-span-2 -mt-1 text-xs text-gray-500">* Cần nhập ít nhất email hoặc số điện thoại. Thông tin đăng nhập sẽ hiển thị một lần sau khi tạo.</p>
              <label className="text-sm text-gray-700">Mật khẩu tạm <span className="text-danger">*</span>
                <input type="password" autoComplete="new-password" required minLength={8} value={form.temporary_password} onChange={(e) => setForm({ ...form, temporary_password: e.target.value })} placeholder="Ít nhất 8 ký tự" className="mt-1 w-full border p-2 rounded" />
              </label>
              <label className="col-span-2 text-sm text-gray-700">Số chứng chỉ hành nghề <span className="text-danger">*</span>
                <input required value={form.license_number} onChange={(e) => setForm({ ...form, license_number: e.target.value })} placeholder="Số chứng chỉ hành nghề" className="mt-1 w-full border p-2 rounded" />
              </label>
              <label className="text-sm text-gray-700">Chuyên khoa <span className="text-danger">*</span>
              <select required value={form.primary_specialty_id} onChange={(e) => setForm({ ...form, primary_specialty_id: e.target.value })} className="mt-1 w-full border p-2 rounded bg-white">
                <option value="">-- Chọn chuyên khoa --</option>
                {specialties.map((specialty) => (
                  <option key={specialty.id} value={specialty.id}>{specialty.name}</option>
                ))}
              </select>
              </label>
              <label className="text-sm text-gray-700">Số năm kinh nghiệm
                <input type="number" min="0" value={form.years_of_experience} onChange={(e) => setForm({ ...form, years_of_experience: e.target.value })} placeholder="0" className="mt-1 w-full border p-2 rounded" />
              </label>
              <input value={form.consultation_fee} onChange={(e) => setForm({ ...form, consultation_fee: e.target.value })} placeholder="Phí khám (VND)" className="border p-2 rounded" />
              <input value={form.hospital_name} onChange={(e) => setForm({ ...form, hospital_name: e.target.value })} placeholder="Tên cơ sở" className="border p-2 rounded col-span-2" />
              <input value={form.specialty_tags} onChange={(e) => setForm({ ...form, specialty_tags: e.target.value })} placeholder="Tags chuyên môn, cách nhau bởi dấu phẩy" className="border p-2 rounded col-span-2" />
            </div>
            <div className="mt-4 flex justify-end gap-2">
              <button type="button" onClick={() => setShowAdd(false)} className="px-4 py-2 rounded border">Hủy</button>
              <button type="submit" disabled={addMutation.isPending} className="px-4 py-2 bg-primary text-white rounded disabled:opacity-60">
                {addMutation.isPending ? "Đang tạo..." : "Tạo"}
              </button>
            </div>
          </form>
          )}
        </div>
      )}
    </div>
  );
}
