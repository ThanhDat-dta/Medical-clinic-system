import { useState, type FormEvent } from "react";
import { useQuery, useMutation, useQueryClient } from "@tanstack/react-query";
import { Pencil, Plus, Search, Stethoscope, UserRoundX } from "lucide-react";
import { api } from "../../services/api";
import { getApiErrorMessage, getApiErrorPayload, getApiHttpStatus } from "../../utils/apiError";
import type { Specialty } from "../../types";

interface CreatedDoctorCredentials {
  login: string;
  temporary_password: string;
}

interface DoctorRow {
  id: number;
  license_number: string;
  primary_specialty_id: number;
  employment_status: string;
  user: { email?: string; phone?: string };
  specialty?: { name: string };
  doctor_profile?: {
    display_name: string;
    years_of_experience: number;
    consultation_fee?: number;
    hospital_name?: string;
    specialty_tags?: string;
  };
}

export default function ManageDoctors() {
  const queryClient = useQueryClient();
  const [showAdd, setShowAdd] = useState(false);
  const [editingDoctor, setEditingDoctor] = useState<DoctorRow | null>(null);
  const [deactivatingDoctor, setDeactivatingDoctor] = useState<DoctorRow | null>(null);
  const [search, setSearch] = useState("");
  const [createdCredentials, setCreatedCredentials] = useState<CreatedDoctorCredentials | null>(null);
  const [verificationPendingDoctorId, setVerificationPendingDoctorId] = useState<number | null>(null);
  const [verificationPendingEmail, setVerificationPendingEmail] = useState<string | null>(null);
  const [isResendingVerification, setIsResendingVerification] = useState(false);
  const [resendVerificationMessage, setResendVerificationMessage] = useState<string | null>(null);
  const [resendVerificationError, setResendVerificationError] = useState<string | null>(null);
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

  const { data, isLoading, isError, error, refetch } = useQuery({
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
      void refetch();
      setCreatedCredentials(credentials);
      setVerificationPendingDoctorId(null);
      setVerificationPendingEmail(null);
      setResendVerificationMessage(null);
      setResendVerificationError(null);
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
    onError: (error: unknown, variables) => {
      const payload = getApiErrorPayload(error);
      const httpStatus = getApiHttpStatus(error);
      const message = getApiErrorMessage(
        error,
        "Không thể tạo bác sĩ. Vui lòng kiểm tra lại thông tin.",
      );

      const doctorId = payload?.doctor_id;

      if (
        httpStatus === 503 &&
        payload?.verification_required === true &&
        typeof doctorId === "number" &&
        Number.isSafeInteger(doctorId) &&
        doctorId > 0
      ) {
        const email = String(variables.email ?? "").trim();

        setCreatedCredentials({
          login: email,
          temporary_password: String(variables.temporary_password ?? ""),
        });
        setVerificationPendingEmail(email);
        setVerificationPendingDoctorId(doctorId);
        setResendVerificationMessage(null);
        setResendVerificationError(null);
        setFormError(null);

        // Bác sĩ đã được tạo; xóa dữ liệu form để tránh gửi lại nhầm.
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

        void refetch();
        return;
      }

      setFormError(message);
    },
  });

  const editMutation = useMutation({
    mutationFn: async ({ doctorId, payload }: { doctorId: number; payload: Record<string, string | number> }) =>
      api.patch(`/admin/doctors/${doctorId}`, payload),
    onSuccess: async () => {
      await queryClient.invalidateQueries({ queryKey: ["admin-doctors"] });
      setEditingDoctor(null);
      setFormError(null);
    },
    onError: (mutationError: unknown) =>
      setFormError(getApiErrorMessage(mutationError, "Không thể cập nhật thông tin bác sĩ.")),
  });
  const deactivateMutation = useMutation({
    mutationFn: async (doctor: DoctorRow) => api.delete(`/admin/doctors/${doctor.id}`),
    onSuccess: async () => {
      await queryClient.invalidateQueries({ queryKey: ["admin-doctors"] });
      setDeactivatingDoctor(null);
    },
    onError: (mutationError: unknown) =>
      setFormError(getApiErrorMessage(mutationError, "Không thể ngừng hoạt động bác sĩ.")),
  });

  const filteredDoctors = (data ?? []).filter((doctor) => [
    doctor.doctor_profile?.display_name,
    doctor.license_number,
    doctor.specialty?.name,
    doctor.user?.email,
    doctor.user?.phone,
  ].some((value) => value?.toLocaleLowerCase("vi").includes(search.trim().toLocaleLowerCase("vi"))));

  function handleSubmit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault();
    setFormError(null);

    const displayName = form.display_name.trim();
    const licenseNumber = form.license_number.trim();
    const email = form.email.trim();
    const phone = form.phone.trim();
    const yearsText = form.years_of_experience.trim();
    const feeText = form.consultation_fee.trim();

    if (!displayName || displayName.length > 150) {
      setFormError("Tên hiển thị không được để trống và tối đa 150 ký tự.");
      return;
    }
    if (!licenseNumber || licenseNumber.length > 100) {
      setFormError("Số chứng chỉ hành nghề không được để trống và tối đa 100 ký tự.");
      return;
    }
    if (!email) {
      setFormError("Vui lòng nhập email cho bác sĩ.");
      return;
    }
    if (!form.primary_specialty_id || !/^[1-9]\d*$/.test(form.primary_specialty_id)) {
      setFormError("Vui lòng chọn chuyên khoa hợp lệ.");
      return;
    }
    if (form.temporary_password.length < 8) {
      setFormError("Mật khẩu tạm phải có ít nhất 8 ký tự.");
      return;
    }
    if (phone && !/^0[0-9]{9,10}$/.test(phone)) {
      setFormError("Số điện thoại phải gồm 10 hoặc 11 chữ số và bắt đầu bằng 0.");
      return;
    }
    if (yearsText && (!/^\d+$/.test(yearsText) || Number(yearsText) > 32767)) {
      setFormError("Số năm kinh nghiệm phải là số nguyên từ 0 đến 32767.");
      return;
    }
    if (feeText && !/^\d{1,10}(?:\.\d{1,2})?$/.test(feeText)) {
      setFormError("Phí khám phải là số không âm, tối đa 10 chữ số phần nguyên và 2 chữ số thập phân.");
      return;
    }

    addMutation.mutate({
      display_name: displayName,
      email,
      phone: phone || null,
      temporary_password: form.temporary_password,
      license_number: licenseNumber,
      primary_specialty_id: Number(form.primary_specialty_id),
      years_of_experience: yearsText ? Number(yearsText) : undefined,
      consultation_fee: feeText || undefined,
      hospital_name: form.hospital_name.trim() || undefined,
      specialty_tags: form.specialty_tags.trim() || undefined,
    });
  }

  async function handleResendVerification() {
    const email = verificationPendingEmail;

    if (!email || isResendingVerification) {
      return;
    }

    setIsResendingVerification(true);
    setResendVerificationMessage(null);
    setResendVerificationError(null);

    try {
      const response = await api.post("/auth/resend-email-verification", {
        email,
      });

      setResendVerificationMessage(
        response.data?.message ??
          "Yêu cầu đã được xử lý. Vui lòng kiểm tra hộp thư."
      );
    } catch (error: unknown) {
      setResendVerificationError(
        getApiErrorMessage(
          error,
          "Không thể xử lý yêu cầu gửi lại email. Vui lòng thử lại sau."
        )
      );
    } finally {
      setIsResendingVerification(false);
    }
  }

  function openEdit(doctor: DoctorRow) {
    setFormError(null);
    setCreatedCredentials(null);
    setEditingDoctor(doctor);
    setForm({
      display_name: doctor.doctor_profile?.display_name ?? "",
      email: "",
      phone: "",
      temporary_password: "",
      license_number: doctor.license_number,
      primary_specialty_id: String(doctor.primary_specialty_id ?? ""),
      years_of_experience: String(doctor.doctor_profile?.years_of_experience ?? ""),
      consultation_fee: String(doctor.doctor_profile?.consultation_fee ?? ""),
      hospital_name: doctor.doctor_profile?.hospital_name ?? "",
      specialty_tags: doctor.doctor_profile?.specialty_tags ?? "",
    });
  }

  function handleEditSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setFormError(null);
    if (!editingDoctor || !form.display_name.trim() || !form.license_number.trim() || !form.primary_specialty_id) {
      setFormError("Vui lòng nhập tên, số chứng chỉ và chuyên khoa.");
      return;
    }
    editMutation.mutate({
      doctorId: editingDoctor.id,
      payload: {
        display_name: form.display_name.trim(),
        license_number: form.license_number.trim(),
        primary_specialty_id: Number(form.primary_specialty_id),
        years_of_experience: form.years_of_experience ? Number(form.years_of_experience) : 0,
        consultation_fee: form.consultation_fee ? Number(form.consultation_fee) : 300000,
        hospital_name: form.hospital_name.trim(),
        specialty_tags: form.specialty_tags.trim(),
      },
    });
  }

  function closeAddModal() {
    if (addMutation.isPending || isResendingVerification) {
      return;
    }

    addMutation.reset();

    setShowAdd(false);
    setCreatedCredentials(null);
    setVerificationPendingDoctorId(null);
    setVerificationPendingEmail(null);
    setIsResendingVerification(false);
    setResendVerificationMessage(null);
    setResendVerificationError(null);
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
  }

  return (
    <div className="max-w-5xl mx-auto space-y-6">
      <div className="flex items-center justify-between flex-wrap gap-3">
        <div>
          <h1 className="text-xl font-bold text-gray-900 dark:text-white">Quản lý bác sĩ</h1>
          <p className="text-sm text-gray-500 dark:text-gray-400">Tạo và quản lý tài khoản bác sĩ trong hệ thống</p>
        </div>
        <button
          type="button"
          onClick={() => {
            addMutation.reset();

            setFormError(null);
            setCreatedCredentials(null);
            setVerificationPendingDoctorId(null);
            setVerificationPendingEmail(null);
            setIsResendingVerification(false);
            setResendVerificationMessage(null);
            setResendVerificationError(null);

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

            setShowAdd(true);
          }}
          className="inline-flex items-center gap-2 bg-primary hover:bg-primary/90 text-white text-sm font-medium px-4 py-2.5 rounded-lg"
        >
          <Plus className="w-4 h-4" /> Thêm bác sĩ
        </button>
      </div>

      {isError && (
        <div role="alert" className="rounded-lg bg-danger/10 p-3 text-sm text-danger">
          {getApiErrorMessage(error, "Không thể tải danh sách bác sĩ.")}
          <button type="button" onClick={() => void refetch()} className="ml-2 font-semibold underline">Thử lại</button>
        </div>
      )}
      {formError && !showAdd && !editingDoctor && (
        <p role="alert" className="rounded-lg bg-danger/10 p-3 text-sm text-danger">{formError}</p>
      )}

      <label className="relative block max-w-lg">
        <Search className="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-gray-400" />
        <input
          value={search}
          onChange={(event) => setSearch(event.target.value)}
          placeholder="Tìm bác sĩ, chuyên khoa, CCHN, email hoặc điện thoại..."
          className="w-full rounded-lg border border-gray-200 py-2.5 pl-10 pr-3 text-sm"
        />
      </label>

      <div className="bg-white dark:bg-darksurface rounded-xl border border-gray-100 dark:border-gray-800 overflow-x-auto">
        <table className="w-full text-sm">
          <thead className="bg-gray-50 dark:bg-gray-800 text-gray-500 dark:text-gray-400 text-left">
            <tr>
              <th className="px-4 py-3 font-medium">Bác sĩ</th>
              <th className="px-4 py-3 font-medium">Chuyên khoa</th>
              <th className="px-4 py-3 font-medium">Số CCHN</th>
              <th className="px-4 py-3 font-medium">Liên hệ</th>
              <th className="px-4 py-3 font-medium">Trạng thái</th>
              <th className="px-4 py-3 font-medium">Thao tác</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-gray-100 dark:divide-gray-800">
            {isLoading &&
              [1, 2, 3].map((i) => (
                <tr key={i}>
                  <td colSpan={6} className="px-4 py-3">
                    <div className="skeleton h-6 w-full" />
                  </td>
                </tr>
              ))}
            {filteredDoctors.map((d) => (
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
                <td className="px-4 py-3">
                  <div className="flex items-center gap-2">
                    <button
                      type="button"
                      onClick={() => openEdit(d)}
                      className="inline-flex items-center gap-1 rounded border border-gray-200 px-2 py-1 text-xs font-medium text-gray-700"
                    >
                      <Pencil className="h-3 w-3" /> Sửa
                    </button>
                    {d.employment_status === "active" && (
                      <button
                        type="button"
                        onClick={() => { setFormError(null); setDeactivatingDoctor(d); }}
                        className="inline-flex items-center gap-1 rounded border border-danger/30 px-2 py-1 text-xs font-medium text-danger"
                      >
                        <UserRoundX className="h-3 w-3" /> Ngừng
                      </button>
                    )}
                  </div>
                </td>
              </tr>
            ))}
            {!isLoading && !isError && filteredDoctors.length === 0 && (
              <tr><td colSpan={6} className="px-4 py-8 text-center text-sm text-gray-500">Không có bác sĩ phù hợp.</td></tr>
            )}
          </tbody>
        </table>
      </div>

      {showAdd && (
        <div className="fixed inset-0 z-50 flex items-center justify-center">
          <button
            type="button"
            aria-label="Đóng cửa sổ thêm bác sĩ"
            className="absolute inset-0 bg-black/40"
            disabled={addMutation.isPending || isResendingVerification}
            onClick={closeAddModal}
          />
          {createdCredentials && verificationPendingDoctorId === null ? (
            <div className="relative bg-white rounded-xl p-6 w-[560px] max-w-[calc(100%-2rem)] z-10">
              <h3 className="text-lg font-semibold mb-2">Đã tạo tài khoản bác sĩ</h3>
              <p className="text-sm text-gray-600 mb-4">Gửi thông tin đăng nhập này cho bác sĩ. Mật khẩu chỉ hiển thị ở lần này.</p>
              <div className="space-y-3 rounded-lg bg-gray-50 p-4 text-sm">
                <p><span className="text-gray-500">Tên đăng nhập:</span> <strong className="select-all">{createdCredentials.login}</strong></p>
                <p><span className="text-gray-500">Mật khẩu tạm:</span> <strong className="select-all">{createdCredentials.temporary_password}</strong></p>
              </div>
              <p className="mt-3 text-xs text-amber-700">Hãy bàn giao mật khẩu tạm qua kênh an toàn. Thông tin này sẽ không hiển thị lại sau khi đóng cửa sổ.</p>
              <div className="mt-5 flex justify-end">
                <button
                  type="button"
                  onClick={closeAddModal}
                  className="px-4 py-2 rounded bg-primary text-white"
                >
                  Đã lưu thông tin
                </button>
              </div>
            </div>
          ) : verificationPendingDoctorId !== null ? (
            <div
              role="dialog"
              aria-modal="true"
              aria-labelledby="verification-pending-title"
              className="relative z-10 w-[560px] max-w-[calc(100%-2rem)] rounded-xl bg-white p-6"
            >
              <h3
                id="verification-pending-title"
                className="mb-2 text-lg font-semibold"
              >
                Đã tạo bác sĩ nhưng chưa gửi được email xác thực
              </h3>

              <p role="alert" className="mb-3 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">
                Tài khoản bác sĩ đã được tạo nhưng email xác minh chưa được gửi thành công.
                Không tạo lại tài khoản này.
              </p>

              <p className="text-sm text-gray-600">
                Mã bác sĩ: <strong>{verificationPendingDoctorId}</strong>
              </p>

              {createdCredentials && (
                <div className="mt-3 space-y-2 rounded-lg bg-gray-50 p-4 text-sm">
                  <p>
                    <span className="text-gray-500">Tên đăng nhập:</span>{" "}
                    <strong className="select-all">{createdCredentials.login}</strong>
                  </p>
                  <p>
                    <span className="text-gray-500">Mật khẩu tạm:</span>{" "}
                    <strong className="select-all">{createdCredentials.temporary_password}</strong>
                  </p>
                  <p className="text-xs text-amber-700">
                    Hãy lưu thông tin này trước khi đóng cửa sổ. Mật khẩu chỉ hiển thị một lần.
                  </p>
                </div>
              )}

              {resendVerificationMessage && (
                <p role="status" className="mt-3 rounded-lg bg-blue-50 p-3 text-sm text-blue-800">
                  {resendVerificationMessage}
                  <br />
                  Vui lòng kiểm tra hộp thư và thư mục spam. Nếu chưa nhận được mã, hãy đợi ít nhất một phút trước khi yêu cầu gửi lại.
                </p>
              )}

              {resendVerificationError && (
                <p role="alert" className="mt-3 rounded-lg bg-danger/10 p-3 text-sm text-danger">
                  {resendVerificationError}
                </p>
              )}

              <div className="mt-5 flex justify-end gap-2">
                <button
                  type="button"
                  disabled={isResendingVerification || !verificationPendingEmail}
                  onClick={() => void handleResendVerification()}
                  className="rounded border border-primary px-4 py-2 text-primary disabled:opacity-60"
                >
                  {isResendingVerification ? "Đang xử lý..." : "Gửi lại email xác thực"}
                </button>

                <button
                  type="button"
                  disabled={isResendingVerification}
                  onClick={closeAddModal}
                  className="rounded bg-primary px-4 py-2 text-white disabled:opacity-60"
                >
                  Đóng
                </button>
              </div>
            </div>
          ) : (
          <form onSubmit={handleSubmit} className="relative bg-white rounded-xl p-6 w-[720px] max-w-[calc(100%-2rem)] z-10">
            <h3 className="text-lg font-semibold mb-4">Thêm bác sĩ &amp; tạo tài khoản</h3>
            {formError && (
              <p
                role="alert"
                className="mb-3 rounded-lg bg-danger/10 px-3 py-2 text-sm text-danger"
              >
                {formError}
              </p>
            )}
            <div className="grid grid-cols-2 gap-3">
              <label className="text-sm text-gray-700">Tên hiển thị <span className="text-danger">*</span>
                <input required value={form.display_name} onChange={(e) => setForm({ ...form, display_name: e.target.value })} placeholder="Nguyễn Văn A" className="mt-1 w-full border p-2 rounded" />
              </label>
              <label className="text-sm text-gray-700">
                Email <span className="text-danger">*</span>
                <input
                  type="email"
                  required
                  autoComplete="email"
                  value={form.email}
                  onChange={(e) => setForm({ ...form, email: e.target.value })}
                  placeholder="Nhập email của bác sĩ"
                  className="mt-1 w-full border p-2 rounded"
                />
              </label>
              <label className="text-sm text-gray-700">
                Số điện thoại (không bắt buộc)
                <input
                  value={form.phone}
                  onChange={(e) => setForm({ ...form, phone: e.target.value })}
                  placeholder="Nhập số điện thoại bổ sung"
                  className="mt-1 w-full border p-2 rounded"
                />
              </label>
              <p className="col-span-2 -mt-1 text-xs text-gray-500">* Email dùng để xác minh tài khoản. Thông tin đăng nhập chỉ hiển thị một lần sau khi tạo.</p>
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
                <input type="number" min="0" max="32767" step="1" value={form.years_of_experience} onChange={(e) => setForm({ ...form, years_of_experience: e.target.value })} placeholder="0" className="mt-1 w-full border p-2 rounded" />
              </label>
              <label className="text-sm text-gray-700">Phí khám (VND)
                <input
                  type="number"
                  min="0"
                  max="9999999999.99"
                  step="0.01"
                  value={form.consultation_fee}
                  onChange={(e) => setForm({ ...form, consultation_fee: e.target.value })}
                  placeholder="300000"
                  className="border p-2 rounded"
                />
              </label>
              <input value={form.hospital_name} onChange={(e) => setForm({ ...form, hospital_name: e.target.value })} placeholder="Tên cơ sở" className="border p-2 rounded col-span-2" />
              <input value={form.specialty_tags} onChange={(e) => setForm({ ...form, specialty_tags: e.target.value })} placeholder="Tags chuyên môn, cách nhau bởi dấu phẩy" className="border p-2 rounded col-span-2" />
            </div>
            <div className="mt-4 flex justify-end gap-2">
              <button
                type="button"
                disabled={addMutation.isPending}
                onClick={closeAddModal}
                className="px-4 py-2 rounded border disabled:opacity-60"
              >
                Hủy
              </button>
              <button type="submit" disabled={addMutation.isPending} className="px-4 py-2 bg-primary text-white rounded disabled:opacity-60">
                {addMutation.isPending ? "Đang tạo..." : "Tạo"}
              </button>
            </div>
          </form>
          )}
        </div>
      )}
      {editingDoctor && (
        <div className="fixed inset-0 z-50 flex items-center justify-center">
          <button
            type="button"
            aria-label="Đóng sửa bác sĩ"
            className="absolute inset-0 bg-black/40"
            onClick={() => setEditingDoctor(null)}
          />
          <form onSubmit={handleEditSubmit} className="relative z-10 max-h-[90vh] w-[720px] max-w-[calc(100%-2rem)] overflow-y-auto rounded-xl bg-white p-6">
            <h3 className="mb-4 text-lg font-semibold">Cập nhật bác sĩ</h3>
            {formError && <p role="alert" className="mb-3 rounded-lg bg-danger/10 px-3 py-2 text-sm text-danger">{formError}</p>}
            <div className="grid grid-cols-2 gap-3">
              <label className="text-sm text-gray-700">Tên hiển thị
                <input required value={form.display_name} onChange={(event) => setForm({ ...form, display_name: event.target.value })} className="mt-1 w-full rounded border p-2" />
              </label>
              <label className="text-sm text-gray-700">Số chứng chỉ hành nghề
                <input required value={form.license_number} onChange={(event) => setForm({ ...form, license_number: event.target.value })} className="mt-1 w-full rounded border p-2" />
              </label>
              <label className="text-sm text-gray-700">Chuyên khoa
                <select required value={form.primary_specialty_id} onChange={(event) => setForm({ ...form, primary_specialty_id: event.target.value })} className="mt-1 w-full rounded border bg-white p-2">
                  <option value="">-- Chọn chuyên khoa --</option>
                  {specialties.map((specialty) => <option key={specialty.id} value={specialty.id}>{specialty.name}</option>)}
                </select>
              </label>
              <label className="text-sm text-gray-700">Số năm kinh nghiệm
                <input type="number" min="0" value={form.years_of_experience} onChange={(event) => setForm({ ...form, years_of_experience: event.target.value })} className="mt-1 w-full rounded border p-2" />
              </label>
              <label className="text-sm text-gray-700">Phí khám (VND)
                <input type="number" min="0" value={form.consultation_fee} onChange={(event) => setForm({ ...form, consultation_fee: event.target.value })} className="mt-1 w-full rounded border p-2" />
              </label>
              <label className="text-sm text-gray-700">Cơ sở
                <input value={form.hospital_name} onChange={(event) => setForm({ ...form, hospital_name: event.target.value })} className="mt-1 w-full rounded border p-2" />
              </label>
              <label className="col-span-2 text-sm text-gray-700">Tags chuyên môn
                <input value={form.specialty_tags} onChange={(event) => setForm({ ...form, specialty_tags: event.target.value })} className="mt-1 w-full rounded border p-2" />
              </label>
            </div>
            <div className="mt-4 flex justify-end gap-2">
              <button type="button" onClick={() => setEditingDoctor(null)} className="rounded border px-4 py-2">Hủy</button>
              <button type="submit" disabled={editMutation.isPending} className="rounded bg-primary px-4 py-2 text-white disabled:opacity-60">
                {editMutation.isPending ? "Đang lưu..." : "Lưu thay đổi"}
              </button>
            </div>
          </form>
        </div>
      )}
      {deactivatingDoctor && (
        <div className="fixed inset-0 z-50 flex items-center justify-center">
          <div className="absolute inset-0 bg-black/40" />
          <div role="dialog" aria-modal="true" aria-labelledby="deactivate-doctor-title" className="relative z-10 w-[460px] max-w-[calc(100%-2rem)] rounded-xl bg-white p-6">
            <h3 id="deactivate-doctor-title" className="text-lg font-semibold">Ngừng hoạt động bác sĩ?</h3>
            <p className="mt-2 text-sm text-gray-600">
              Tài khoản của {deactivatingDoctor.doctor_profile?.display_name} sẽ được vô hiệu hóa theo API hiện có. Dữ liệu lịch sử không bị xóa.
            </p>
            {deactivateMutation.isError && <p role="alert" className="mt-3 text-sm text-danger">{getApiErrorMessage(deactivateMutation.error, "Không thể ngừng hoạt động bác sĩ.")}</p>}
            <div className="mt-5 flex justify-end gap-2">
              <button type="button" onClick={() => setDeactivatingDoctor(null)} className="rounded border px-4 py-2">Hủy</button>
              <button
                type="button"
                onClick={() => deactivateMutation.mutate(deactivatingDoctor)}
                disabled={deactivateMutation.isPending}
                className="rounded bg-danger px-4 py-2 text-white disabled:opacity-60"
              >
                {deactivateMutation.isPending ? "Đang cập nhật..." : "Xác nhận ngừng"}
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  );
}
