import { useState, type FormEvent } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Search, UserRound, X } from "lucide-react";
import { api } from "../../services/api";
import { getApiErrorMessage } from "../../utils/apiError";

interface PatientDirectoryEntry {
  id: number;
  patient_code: string;
  full_name: string;
  date_of_birth?: string | null;
  gender?: "male" | "female" | "other" | null;
  address?: string | null;
  status: "active" | "inactive";
  user?: { email?: string | null; phone?: string | null };
}

interface PatientDetail extends PatientDirectoryEntry {
  emergency_contacts?: Array<{ id: number; name: string; relationship?: string | null; phone: string }>;
}

interface PatientListResponse {
  patients: PatientDirectoryEntry[];
  pagination: { page: number; page_size: number; total: number; pages: number };
}

const GENDER_LABEL: Record<string, string> = { male: "Nam", female: "Nữ", other: "Khác" };

export default function Patients() {
  const [search, setSearch] = useState("");
  const [gender, setGender] = useState("");
  const [status, setStatus] = useState("");
  const [page, setPage] = useState(1);
  const [selectedId, setSelectedId] = useState<number | null>(null);

  const listQuery = useQuery({
    queryKey: ["admin", "patients", search, gender, status, page],
    queryFn: async () => (await api.get<PatientListResponse>("/admin/patients", {
      params: { search: search || undefined, gender: gender || undefined, status: status || undefined, page, page_size: 25 },
    })).data,
  });
  const detailQuery = useQuery({
    queryKey: ["admin", "patients", selectedId],
    queryFn: async () => (await api.get<{ patient: PatientDetail }>(`/admin/patients/${selectedId}`)).data.patient,
    enabled: selectedId !== null,
  });

  const patients = listQuery.data?.patients ?? [];
  const pagination = listQuery.data?.pagination;

  return (
    <div className="space-y-5">
      <header>
        <h1 className="font-display text-2xl font-semibold text-gray-900">Quản lý bệnh nhân</h1>
        <p className="mt-1 text-sm text-gray-500">Tìm kiếm, lọc và cập nhật thông tin hành chính. Hồ sơ lâm sàng không hiển thị trong khu vực này.</p>
      </header>

      <section className="rounded-2xl border border-gray-100 bg-white p-4">
        <div className="grid gap-3 md:grid-cols-[1fr_180px_180px]">
          <label className="relative block">
            <span className="sr-only">Tìm bệnh nhân</span>
            <Search className="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-gray-400" />
            <input
              value={search}
              onChange={(event) => { setSearch(event.target.value); setPage(1); }}
              maxLength={100}
              placeholder="Tên, mã, email hoặc số điện thoại"
              className="w-full rounded-lg border border-gray-200 py-2 pl-9 pr-3 text-sm"
            />
          </label>
          <select aria-label="Lọc giới tính" value={gender} onChange={(event) => { setGender(event.target.value); setPage(1); }} className="rounded-lg border border-gray-200 px-3 py-2 text-sm">
            <option value="">Tất cả giới tính</option>
            <option value="female">Nữ</option>
            <option value="male">Nam</option>
            <option value="other">Khác</option>
          </select>
          <select aria-label="Lọc trạng thái" value={status} onChange={(event) => { setStatus(event.target.value); setPage(1); }} className="rounded-lg border border-gray-200 px-3 py-2 text-sm">
            <option value="">Tất cả trạng thái</option>
            <option value="active">Đang hoạt động</option>
            <option value="inactive">Ngừng hoạt động</option>
          </select>
        </div>
      </section>

      <section className="overflow-hidden rounded-2xl border border-gray-100 bg-white">
        {listQuery.isLoading ? (
          <p className="p-8 text-center text-sm text-gray-500" role="status">Đang tải danh sách bệnh nhân...</p>
        ) : listQuery.isError ? (
          <div className="p-8 text-center">
            <p className="text-sm text-danger" role="alert">{getApiErrorMessage(listQuery.error, "Không thể tải danh sách bệnh nhân.")}</p>
            <button type="button" onClick={() => listQuery.refetch()} className="mt-3 text-sm font-medium text-primary">Thử lại</button>
          </div>
        ) : patients.length === 0 ? (
          <div className="p-10 text-center">
            <UserRound className="mx-auto h-8 w-8 text-gray-300" />
            <p className="mt-2 text-sm text-gray-500">Không tìm thấy bệnh nhân phù hợp.</p>
          </div>
        ) : (
          <div className="divide-y divide-gray-100">
            {patients.map((patient) => (
              <button
                type="button"
                key={patient.id}
                onClick={() => setSelectedId(patient.id)}
                className="flex w-full flex-wrap items-center justify-between gap-3 px-5 py-4 text-left hover:bg-gray-50"
              >
                <div>
                  <p className="font-medium text-gray-900">{patient.full_name}</p>
                  <p className="mt-1 text-xs text-gray-500">{patient.patient_code} · {patient.gender ? GENDER_LABEL[patient.gender] : "Chưa khai báo"}{patient.date_of_birth ? ` · ${new Date(patient.date_of_birth).toLocaleDateString("vi-VN")}` : ""}</p>
                </div>
                <div className="text-right text-sm text-gray-600">
                  <p>{patient.user?.phone || "Chưa có số điện thoại"}</p>
                  <p className="text-xs text-gray-400">{patient.user?.email || "Chưa có email"} · {patient.status === "active" ? "Hoạt động" : "Ngừng hoạt động"}</p>
                </div>
              </button>
            ))}
          </div>
        )}
        {pagination && pagination.pages > 1 && (
          <div className="flex items-center justify-between border-t border-gray-100 px-5 py-3 text-sm">
            <span className="text-gray-500">{pagination.total} bệnh nhân · Trang {pagination.page}/{pagination.pages}</span>
            <div className="flex gap-2">
              <button type="button" disabled={page <= 1} onClick={() => setPage((current) => current - 1)} className="rounded border px-3 py-1 disabled:opacity-40">Trước</button>
              <button type="button" disabled={page >= pagination.pages} onClick={() => setPage((current) => current + 1)} className="rounded border px-3 py-1 disabled:opacity-40">Sau</button>
            </div>
          </div>
        )}
      </section>

      {selectedId !== null && detailQuery.data && (
        <PatientEditDialog key={detailQuery.data.id} patient={detailQuery.data} onClose={() => setSelectedId(null)} />
      )}
      {selectedId !== null && detailQuery.isLoading && <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4"><p className="rounded-xl bg-white p-6 text-sm text-gray-600" role="status">Đang tải hồ sơ...</p></div>}
      {selectedId !== null && detailQuery.isError && <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" role="alert"><div className="rounded-xl bg-white p-6"><p className="text-sm text-danger">{getApiErrorMessage(detailQuery.error, "Không thể tải hồ sơ bệnh nhân.")}</p><button type="button" onClick={() => setSelectedId(null)} className="mt-3 text-sm text-primary">Đóng</button></div></div>}
    </div>
  );
}

function PatientEditDialog({ patient, onClose }: { patient: PatientDetail; onClose: () => void }) {
  const [fullName, setFullName] = useState(patient.full_name);
  const [dateOfBirth, setDateOfBirth] = useState(patient.date_of_birth?.slice(0, 10) ?? "");
  const [gender, setGender] = useState(patient.gender ?? "");
  const [address, setAddress] = useState(patient.address ?? "");
  const [phone, setPhone] = useState(patient.user?.phone ?? "");
  const [formError, setFormError] = useState<string | null>(null);
  const queryClient = useQueryClient();
  const updatePatient = useMutation({
    mutationFn: async () => api.patch(`/admin/patients/${patient.id}`, {
      full_name: fullName.trim(),
      date_of_birth: dateOfBirth || null,
      gender: gender || null,
      address: address.trim(),
      phone: phone.trim(),
    }),
    onSuccess: async () => {
      await Promise.all([
        queryClient.invalidateQueries({ queryKey: ["admin", "patients"] }),
        queryClient.invalidateQueries({ queryKey: ["admin", "patients", patient.id] }),
      ]);
      onClose();
    },
    onError: (error: unknown) => setFormError(getApiErrorMessage(error, "Không thể cập nhật hồ sơ.")),
  });

  function submitUpdate(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setFormError(null);
    if (!fullName.trim()) {
      setFormError("Vui lòng nhập họ tên.");
      return;
    }
    if (phone && !/^0[0-9]{9,10}$/.test(phone.trim())) {
      setFormError("Số điện thoại không hợp lệ.");
      return;
    }
    updatePatient.mutate();
  }

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" role="presentation" onMouseDown={(event) => { if (event.target === event.currentTarget) onClose(); }}>
      <section role="dialog" aria-modal="true" aria-labelledby="patient-edit-title" className="max-h-[90vh] w-full max-w-2xl overflow-y-auto rounded-2xl bg-white p-6 shadow-xl">
        <div className="mb-5 flex items-start justify-between">
          <div>
            <h2 id="patient-edit-title" className="text-lg font-semibold text-gray-900">Hồ sơ bệnh nhân</h2>
            <p className="mt-1 text-xs text-gray-500">{patient.patient_code}</p>
          </div>
          <button type="button" aria-label="Đóng" onClick={onClose} className="rounded-lg p-2 text-gray-500 hover:bg-gray-100"><X className="h-4 w-4" /></button>
        </div>
        {patient.emergency_contacts && patient.emergency_contacts.length > 0 && (
          <div className="mb-5 rounded-xl bg-amber-50 p-4">
            <h3 className="text-sm font-semibold text-amber-900">Liên hệ khẩn cấp</h3>
            {patient.emergency_contacts.map((contact) => <p key={contact.id} className="mt-1 text-sm text-amber-900">{contact.name}{contact.relationship ? ` (${contact.relationship})` : ""} · {contact.phone}</p>)}
          </div>
        )}
        <form onSubmit={submitUpdate} className="grid gap-4 sm:grid-cols-2">
          <label className="text-sm text-gray-700">Họ tên
            <input value={fullName} onChange={(event) => setFullName(event.target.value)} maxLength={150} required className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2" />
          </label>
          <label className="text-sm text-gray-700">Số điện thoại
            <input value={phone} onChange={(event) => setPhone(event.target.value)} inputMode="tel" className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2" />
          </label>
          <label className="text-sm text-gray-700">Ngày sinh
            <input type="date" max={new Date().toISOString().slice(0, 10)} value={dateOfBirth} onChange={(event) => setDateOfBirth(event.target.value)} className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2" />
          </label>
          <label className="text-sm text-gray-700">Giới tính
            <select value={gender} onChange={(event) => setGender(event.target.value)} className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2">
              <option value="">Chưa khai báo</option><option value="female">Nữ</option><option value="male">Nam</option><option value="other">Khác</option>
            </select>
          </label>
          <label className="text-sm text-gray-700 sm:col-span-2">Địa chỉ
            <input value={address} onChange={(event) => setAddress(event.target.value)} maxLength={255} className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2" />
          </label>
          <div className="sm:col-span-2">
            <p className="text-xs text-gray-500">Email đăng nhập không thể đổi tại đây; email thuộc luồng xác thực tài khoản.</p>
            {formError && <p className="mt-2 text-sm text-danger" role="alert">{formError}</p>}
            <div className="mt-4 flex justify-end gap-2">
              <button type="button" onClick={onClose} className="rounded-lg border border-gray-200 px-4 py-2 text-sm">Đóng</button>
              <button type="submit" disabled={updatePatient.isPending} className="rounded-lg bg-primary px-4 py-2 text-sm font-medium text-white disabled:opacity-60">
                {updatePatient.isPending ? "Đang lưu..." : "Lưu thay đổi"}
              </button>
            </div>
          </div>
        </form>
      </section>
    </div>
  );
}
