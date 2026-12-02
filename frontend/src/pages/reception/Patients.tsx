import axios from "axios";
import { useEffect, useState, type FormEvent } from "react";
import { useQuery, useQueryClient } from "@tanstack/react-query";
import { AlertCircle, Plus, RotateCw, Search, UserRound, X } from "lucide-react";
import { api } from "../../services/api";
import { getApiErrorPayload } from "../../utils/apiError";
import PatientCreateDialog from "./PatientCreateDialog";
import PatientEditForm from "./PatientEditForm";
import {
  parsePatientDetail,
  parseSearchResult,
  type Gender,
  type PatientDetailResult,
  type PatientSearchCriteria,
  type PatientSearchResult,
  type ReceptionPatient,
} from "./patientDtos";

interface SearchFields {
  query: string;
  full_name: string;
  patient_code: string;
  date_of_birth: string;
  gender: string;
}

const EMPTY_FIELDS: SearchFields = {
  query: "",
  full_name: "",
  patient_code: "",
  date_of_birth: "",
  gender: "",
};

const GENDER_LABEL: Record<Gender, string> = {
  male: "Nam",
  female: "Nữ",
  other: "Khác",
};

function isValidDate(value: string): boolean {
  const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value);
  if (!match) return false;
  const [, year, month, day] = match;
  const date = new Date(Date.UTC(Number(year), Number(month) - 1, Number(day)));
  return date.getUTCFullYear() === Number(year)
    && date.getUTCMonth() === Number(month) - 1
    && date.getUTCDate() === Number(day);
}

function validateSearch(fields: SearchFields): { criteria: PatientSearchCriteria | null; error: string | null } {
  const query = fields.query.trim();
  const fullName = fields.full_name.trim();
  const patientCode = fields.patient_code.trim();
  const dateOfBirth = fields.date_of_birth.trim();

  if (query.length > 100 || fullName.length > 150 || patientCode.length > 32) {
    return { criteria: null, error: "Một hoặc nhiều tiêu chí tìm kiếm vượt quá độ dài cho phép." };
  }
  if (dateOfBirth && !isValidDate(dateOfBirth)) {
    return { criteria: null, error: "Ngày sinh phải là một ngày hợp lệ." };
  }
  if (fields.gender && !["male", "female", "other"].includes(fields.gender)) {
    return { criteria: null, error: "Giới tính tìm kiếm không hợp lệ." };
  }

  const criteria: PatientSearchCriteria = {
    ...(query ? { query } : {}),
    ...(fullName ? { full_name: fullName } : {}),
    ...(patientCode ? { patient_code: patientCode } : {}),
    ...(dateOfBirth ? { date_of_birth: dateOfBirth } : {}),
    ...(fields.gender === "male" || fields.gender === "female" || fields.gender === "other"
      ? { gender: fields.gender }
      : {}),
  };
  const hasSearchTerm = Boolean(query || fullName || patientCode || dateOfBirth);
  if (!hasSearchTerm && fields.gender) {
    return { criteria: null, error: "Nhập ít nhất một tiêu chí tìm kiếm ngoài giới tính." };
  }
  return {
    criteria: hasSearchTerm ? criteria : null,
    error: null,
  };
}

function sameCriteria(left: PatientSearchCriteria | null, right: PatientSearchCriteria | null): boolean {
  return JSON.stringify(left) === JSON.stringify(right);
}

function formatDate(value: string | null): string {
  if (!value) return "Chưa khai báo";
  const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(value);
  return match ? `${match[3]}/${match[2]}/${match[1]}` : "Chưa khai báo";
}

function searchErrorMessage(error: unknown): string {
  if (axios.isAxiosError(error)) {
    switch (error.response?.status) {
      case 401:
        return "Phiên đăng nhập không hợp lệ hoặc đã hết hạn. Vui lòng đăng nhập lại.";
      case 403:
        return "Tài khoản hiện không có quyền tìm kiếm hồ sơ bệnh nhân.";
      case 422: {
        const message = getApiErrorPayload(error)?.error;
        return typeof message === "string" ? message : "Thông tin tìm kiếm không hợp lệ.";
      }
      default:
        return error.response
          ? "Không thể tải danh sách bệnh nhân. Vui lòng thử lại."
          : "Không thể kết nối đến dịch vụ bệnh nhân. Vui lòng kiểm tra kết nối và thử lại.";
    }
  }
  return error instanceof Error && error.message.includes("API không đúng định dạng")
    ? "API trả về dữ liệu không đúng định dạng. Các trường ngoài danh sách cho phép đã bị ẩn."
    : "Không thể tải danh sách bệnh nhân. Vui lòng thử lại.";
}

function detailErrorMessage(error: unknown): string {
  if (axios.isAxiosError(error)) {
    switch (error.response?.status) {
      case 401:
        return "Phiên đăng nhập không hợp lệ hoặc đã hết hạn. Vui lòng đăng nhập lại.";
      case 403:
        return "Tài khoản hiện không có quyền xem hồ sơ này.";
      case 404:
        return "Không tìm thấy hồ sơ bệnh nhân.";
      default:
        return error.response
          ? "Không thể tải chi tiết hồ sơ. Vui lòng thử lại."
          : "Không thể kết nối đến dịch vụ bệnh nhân. Vui lòng thử lại.";
    }
  }
  return "API trả về chi tiết bệnh nhân không đúng định dạng.";
}

function shouldRetry(failureCount: number, error: unknown): boolean {
  if (failureCount >= 1) return false;
  if (!axios.isAxiosError(error)) return false;
  const status = error.response?.status;
  return status === undefined || status >= 500;
}

export default function ReceptionPatients() {
  const queryClient = useQueryClient();
  const [fields, setFields] = useState<SearchFields>(EMPTY_FIELDS);
  const [appliedCriteria, setAppliedCriteria] = useState<PatientSearchCriteria | null>(null);
  const [searchError, setSearchError] = useState<string | null>(null);
  const [page, setPage] = useState(1);
  const [limit, setLimit] = useState(25);
  const [selectedId, setSelectedId] = useState<number | null>(null);
  const [missingPatientId, setMissingPatientId] = useState<number | null>(null);
  const [createOpen, setCreateOpen] = useState(false);
  const draftSearch = validateSearch(fields);
  const isDebouncing = !sameCriteria(draftSearch.criteria, appliedCriteria);

  useEffect(() => {
    const timer = window.setTimeout(() => {
      const result = validateSearch(fields);
      setSearchError(result.error);
      setAppliedCriteria(result.criteria);
    }, 350);
    return () => window.clearTimeout(timer);
  }, [fields]);

  const listQuery = useQuery({
    queryKey: ["reception", "patients", "search", appliedCriteria, page, limit],
    queryFn: async (): Promise<PatientSearchResult> => {
      if (!appliedCriteria) {
        throw new Error("Thiếu tiêu chí tìm kiếm.");
      }
      const { data } = await api.post<unknown>("/admin/patients/search", {
        ...appliedCriteria,
        page,
        limit,
      });
      return parseSearchResult(data);
    },
    enabled: appliedCriteria !== null,
    retry: shouldRetry,
  });

  const detailQuery = useQuery({
    queryKey: ["reception", "patients", "detail", selectedId],
    queryFn: async () => {
      if (selectedId === null) {
        throw new Error("Thiếu mã hồ sơ bệnh nhân.");
      }
      const { data } = await api.get<unknown>(`/admin/patients/${selectedId}`);
      return parsePatientDetail(data);
    },
    enabled: selectedId !== null,
    retry: shouldRetry,
  });

  function updateField(field: keyof SearchFields, value: string) {
    setFields((current) => ({ ...current, [field]: value }));
    setPage(1);
    setSearchError(null);
  }

  function submitSearch(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const result = validateSearch(fields);
    if (result.error) {
      setSearchError(result.error);
      setAppliedCriteria(null);
      return;
    }
    if (!result.criteria) {
      setSearchError("Nhập ít nhất một tiêu chí tìm kiếm ngoài giới tính.");
      setAppliedCriteria(null);
      return;
    }
    setSearchError(null);
    setAppliedCriteria(result.criteria);
    setPage(1);
  }

  function clearSearch() {
    setFields(EMPTY_FIELDS);
    setAppliedCriteria(null);
    setSearchError(null);
    setPage(1);
  }

  const isWaitingForSearch = isDebouncing || (appliedCriteria !== null && listQuery.isPending);
  const detail = detailQuery.data?.patient.id === selectedId ? detailQuery.data : undefined;

  return (
    <div className="mx-auto max-w-7xl space-y-6">
      <header>
        <div className="flex flex-wrap items-start justify-between gap-3">
          <div>
            <h1 className="text-2xl font-semibold text-gray-900">Danh sách bệnh nhân</h1>
            <p className="mt-1 text-sm text-gray-500">
              Tra cứu thông tin hành chính và tài khoản. Hồ sơ lâm sàng không hiển thị tại khu vực lễ tân.
            </p>
          </div>
          <button
            type="button"
            onClick={() => setCreateOpen(true)}
            className="inline-flex items-center gap-2 rounded-lg bg-primary px-4 py-2 text-sm font-medium text-white hover:bg-primary/90"
          >
            <Plus className="h-4 w-4" aria-hidden="true" />
            Tạo bệnh nhân
          </button>
        </div>
      </header>

      <form onSubmit={submitSearch} className="space-y-4 rounded-2xl border border-gray-100 bg-white p-4 sm:p-5">
        <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
          <label className="text-sm text-gray-700">
            Tìm kiếm tự do
            <span className="relative mt-1 block">
              <Search className="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-gray-400" aria-hidden="true" />
              <input
                value={fields.query}
                onChange={(event) => updateField("query", event.target.value)}
                maxLength={100}
                placeholder="Tên, mã, điện thoại hoặc email"
                className="w-full rounded-lg border border-gray-200 py-2 pl-9 pr-3 text-sm"
              />
            </span>
          </label>
          <label className="text-sm text-gray-700">
            Họ và tên
            <input
              value={fields.full_name}
              onChange={(event) => updateField("full_name", event.target.value)}
              maxLength={150}
              className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2 text-sm"
            />
          </label>
          <label className="text-sm text-gray-700">
            Mã bệnh nhân
            <input
              value={fields.patient_code}
              onChange={(event) => updateField("patient_code", event.target.value)}
              maxLength={32}
              className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2 text-sm"
            />
          </label>
          <label className="text-sm text-gray-700">
            Ngày sinh
            <input
              type="date"
              value={fields.date_of_birth}
              onChange={(event) => updateField("date_of_birth", event.target.value)}
              className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2 text-sm"
            />
          </label>
          <label className="text-sm text-gray-700">
            Giới tính
            <select
              value={fields.gender}
              onChange={(event) => updateField("gender", event.target.value)}
              className="mt-1 w-full rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm"
            >
              <option value="">Không lọc giới tính</option>
              <option value="female">Nữ</option>
              <option value="male">Nam</option>
              <option value="other">Khác</option>
            </select>
          </label>
        </div>
        <div className="flex flex-wrap items-center justify-between gap-3">
          <p className="text-xs text-gray-500">Tìm kiếm cần ít nhất một tiêu chí ngoài giới tính.</p>
          <div className="flex gap-2">
            <button
              type="button"
              onClick={clearSearch}
              disabled={Object.values(fields).every((value) => value === "")}
              className="rounded-lg border border-gray-200 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-50"
            >
              Xóa điều kiện
            </button>
            <button
              type="submit"
              className="inline-flex items-center gap-2 rounded-lg bg-primary px-4 py-2 text-sm font-medium text-white hover:bg-primary/90"
            >
              <Search className="h-4 w-4" aria-hidden="true" />
              Tìm bệnh nhân
            </button>
          </div>
        </div>
        {searchError && <p className="text-sm text-danger" role="alert">{searchError}</p>}
      </form>

      <section className="overflow-hidden rounded-2xl border border-gray-100 bg-white">
        {isWaitingForSearch ? (
          <p className="p-8 text-center text-sm text-gray-500" role="status">Đang tìm bệnh nhân...</p>
        ) : searchError ? (
          <div className="p-8 text-center text-sm text-gray-500">Sửa tiêu chí tìm kiếm để tiếp tục.</div>
        ) : appliedCriteria === null ? (
          <div className="p-10 text-center">
            <UserRound className="mx-auto h-8 w-8 text-gray-300" aria-hidden="true" />
            <p className="mt-2 text-sm text-gray-600">Nhập tiêu chí để tìm hồ sơ bệnh nhân.</p>
          </div>
        ) : listQuery.isError ? (
          <div className="p-8 text-center">
            <AlertCircle className="mx-auto h-6 w-6 text-danger" aria-hidden="true" />
            <p className="mt-2 text-sm text-danger" role="alert">{searchErrorMessage(listQuery.error)}</p>
            <button
              type="button"
              onClick={() => void listQuery.refetch()}
              disabled={listQuery.isFetching}
              className="mt-3 inline-flex items-center gap-2 text-sm font-medium text-primary disabled:opacity-50"
            >
              <RotateCw className={`h-4 w-4 ${listQuery.isFetching ? "animate-spin" : ""}`} aria-hidden="true" />
              Thử lại
            </button>
          </div>
        ) : listQuery.data ? (
          <>
            {listQuery.data.hasUnexpectedFields && (
              <p className="border-b border-amber-100 bg-amber-50 px-4 py-3 text-sm text-amber-900" role="alert">
                API có trường ngoài danh sách cho phép. Các trường đó đã bị ẩn.
              </p>
            )}
            {listQuery.data.patients.length === 0 ? (
              <div className="p-10 text-center">
                <UserRound className="mx-auto h-8 w-8 text-gray-300" aria-hidden="true" />
                <p className="mt-2 text-sm text-gray-600">Không tìm thấy bệnh nhân phù hợp.</p>
              </div>
            ) : (
              <div className="overflow-x-auto">
                <table className="min-w-[1050px] w-full text-left text-sm">
                  <thead className="bg-gray-50 text-xs uppercase tracking-wide text-gray-500">
                    <tr>
                      <th rowSpan={2} className="px-4 py-3 font-medium">Bệnh nhân</th>
                      <th rowSpan={2} className="px-4 py-3 font-medium">Ngày sinh</th>
                      <th rowSpan={2} className="px-4 py-3 font-medium">Giới tính</th>
                      <th colSpan={2} className="border-l border-gray-200 px-4 py-2 text-center font-medium">Liên hệ hành chính</th>
                      <th colSpan={3} className="border-l border-gray-200 px-4 py-2 text-center font-medium">Tài khoản đăng nhập · chỉ xem</th>
                    </tr>
                    <tr>
                      <th className="border-l border-gray-200 px-4 py-2 font-medium">Điện thoại</th>
                      <th className="px-4 py-2 font-medium">Email</th>
                      <th className="border-l border-gray-200 px-4 py-2 font-medium">Điện thoại</th>
                      <th className="px-4 py-2 font-medium">Email</th>
                      <th className="px-4 py-2 font-medium">Trạng thái</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-gray-100">
                    {listQuery.data.patients.map((patient) => (
                      <tr key={patient.id} className="align-top hover:bg-gray-50">
                        <td className="px-4 py-4">
                          <button
                            type="button"
                            onClick={() => setSelectedId(patient.id)}
                            className="text-left"
                          >
                            <span className="block font-medium text-primary hover:underline">{patient.full_name}</span>
                            <span className="mt-1 block text-xs text-gray-500">{patient.patient_code}</span>
                          </button>
                        </td>
                        <td className="whitespace-nowrap px-4 py-4 text-gray-600">{formatDate(patient.date_of_birth)}</td>
                        <td className="px-4 py-4 text-gray-600">{patient.gender ? GENDER_LABEL[patient.gender] : "Chưa khai báo"}</td>
                        <td className="border-l border-gray-100 px-4 py-4 text-gray-600">{patient.contact_phone ?? "Chưa khai báo"}</td>
                        <td className="px-4 py-4 text-gray-600">{patient.contact_email ?? "Chưa khai báo"}</td>
                        <td className="border-l border-gray-100 px-4 py-4 text-gray-600">
                          {patient.user.has_account ? patient.user.phone ?? "Chưa khai báo" : "Chưa có tài khoản"}
                        </td>
                        <td className="px-4 py-4 text-gray-600">
                          {patient.user.has_account ? patient.user.email ?? "Chưa khai báo" : "Chưa có tài khoản"}
                        </td>
                        <td className="px-4 py-4">
                          <span className={`rounded-full px-2.5 py-1 text-xs font-medium ${patient.user.has_account ? "bg-green-50 text-green-700" : "bg-gray-100 text-gray-600"}`}>
                            {patient.user.has_account ? "Có tài khoản" : "Chưa có tài khoản"}
                          </span>
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
            <div className="flex flex-wrap items-center justify-between gap-3 border-t border-gray-100 px-4 py-3 text-sm">
              <span className="text-gray-500">
                {listQuery.data.patients.length > 0
                  ? `${listQuery.data.pagination.total} kết quả · Trang ${listQuery.data.pagination.page} / ${Math.max(1, listQuery.data.pagination.pages)}`
                  : "0 kết quả"}
              </span>
              <div className="flex flex-wrap items-center gap-2">
                <label className="flex items-center gap-2 text-gray-600">
                  Mỗi trang
                  <select
                    value={limit}
                    onChange={(event) => { setLimit(Number(event.target.value)); setPage(1); }}
                    className="rounded-lg border border-gray-200 bg-white px-2 py-1.5"
                  >
                    <option value={25}>25</option>
                    <option value={50}>50</option>
                    <option value={100}>100</option>
                  </select>
                </label>
                <button
                  type="button"
                  disabled={page <= 1 || listQuery.isFetching}
                  onClick={() => setPage((current) => current - 1)}
                  className="rounded-lg border border-gray-200 px-3 py-1.5 disabled:opacity-40"
                >
                  Trước
                </button>
                <button
                  type="button"
                  disabled={page >= listQuery.data.pagination.pages || listQuery.isFetching}
                  onClick={() => setPage((current) => current + 1)}
                  className="rounded-lg border border-gray-200 px-3 py-1.5 disabled:opacity-40"
                >
                  Sau
                </button>
              </div>
            </div>
          </>
        ) : null}
      </section>

      {selectedId !== null && (
        <PatientDetailDialog
          selectedId={selectedId}
          isPatientMissing={missingPatientId === selectedId}
          detail={detail}
          isLoading={detailQuery.isPending}
          isError={detailQuery.isError}
          error={detailQuery.error}
          onRetry={() => void detailQuery.refetch()}
          onClose={() => {
            setSelectedId(null);
            setMissingPatientId(null);
          }}
          onPatientNotFound={() => {
            setMissingPatientId(selectedId);
            void queryClient.invalidateQueries({
              queryKey: ["reception", "patients", "detail", selectedId],
              exact: true,
            });
            void queryClient.invalidateQueries({ queryKey: ["reception", "patients", "search"] });
          }}
          onPatientUpdated={(result) => {
            queryClient.setQueryData(["reception", "patients", "detail", result.patient.id], result);
            void queryClient.invalidateQueries({ queryKey: ["reception", "patients", "search"] });
          }}
          onPatientRefreshed={(result) => {
            queryClient.setQueryData(["reception", "patients", "detail", result.patient.id], result);
            void queryClient.invalidateQueries({ queryKey: ["reception", "patients", "search"] });
          }}
        />
      )}
      {createOpen && (
        <PatientCreateDialog
          onClose={() => setCreateOpen(false)}
          onCreated={(patient) => {
            queryClient.setQueryData(["reception", "patients", "detail", patient.id], {
              patient,
              hasUnexpectedFields: false,
            });
            void queryClient.invalidateQueries({ queryKey: ["reception", "patients", "search"] });
          }}
        />
      )}
    </div>
  );
}

function PatientDetailDialog({
  selectedId,
  isPatientMissing,
  detail,
  isLoading,
  isError,
  error,
  onRetry,
  onClose,
  onPatientNotFound,
  onPatientRefreshed,
  onPatientUpdated,
}: {
  selectedId: number;
  isPatientMissing: boolean;
  detail: { patient: ReceptionPatient; hasUnexpectedFields: boolean } | undefined;
  isLoading: boolean;
  isError: boolean;
  error: unknown;
  onRetry: () => void;
  onClose: () => void;
  onPatientNotFound: () => void;
  onPatientRefreshed: (result: PatientDetailResult) => void;
  onPatientUpdated: (result: PatientDetailResult) => void;
}) {
  const [isEditing, setIsEditing] = useState(false);

  useEffect(() => {
    function closeOnEscape(event: KeyboardEvent) {
      if (event.key === "Escape" && !isEditing) onClose();
    }
    window.addEventListener("keydown", closeOnEscape);
    return () => window.removeEventListener("keydown", closeOnEscape);
  }, [isEditing, onClose]);

  return (
    <div
      className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4"
      role="presentation"
      onMouseDown={(event) => { if (event.target === event.currentTarget && !isEditing) onClose(); }}
    >
      <section
        role="dialog"
        aria-modal="true"
        aria-labelledby="reception-patient-detail-title"
        className="max-h-[90vh] w-full max-w-2xl overflow-y-auto rounded-2xl bg-white p-5 shadow-xl sm:p-6"
      >
        <div className="mb-5 flex items-start justify-between gap-3">
          <div>
            <h2 id="reception-patient-detail-title" className="text-lg font-semibold text-gray-900">Chi tiết bệnh nhân</h2>
            {!isPatientMissing && detail?.patient.id === selectedId && <p className="mt-1 text-xs text-gray-500">{detail.patient.patient_code}</p>}
          </div>
          <div className="flex items-center gap-2">
            {!isPatientMissing && detail?.patient.id === selectedId && !isEditing && (
              <button
                type="button"
                onClick={() => setIsEditing(true)}
                className="rounded-lg border border-gray-200 px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50"
              >
                Chỉnh sửa
              </button>
            )}
            <button type="button" aria-label="Đóng" onClick={onClose} disabled={isEditing} className="rounded-lg p-2 text-gray-500 hover:bg-gray-100 disabled:opacity-40">
              <X className="h-4 w-4" aria-hidden="true" />
            </button>
          </div>
        </div>

        {isPatientMissing ? (
          <div className="py-6 text-center">
            <p className="text-sm text-danger" role="alert">
              Không tìm thấy hồ sơ bệnh nhân. Không có thay đổi nào được lưu.
            </p>
            <button type="button" onClick={onClose} className="mt-3 text-sm text-gray-600">Đóng</button>
          </div>
        ) : isLoading ? (
          <p className="py-10 text-center text-sm text-gray-500" role="status">Đang tải hồ sơ...</p>
        ) : isError ? (
          <div className="py-6 text-center">
            <p className="text-sm text-danger" role="alert">{detailErrorMessage(error)}</p>
            {!(axios.isAxiosError(error) && error.response?.status === 404) && (
              <button type="button" onClick={onRetry} className="mt-3 text-sm font-medium text-primary">Thử lại</button>
            )}
            <button type="button" onClick={onClose} className="ml-4 mt-3 text-sm text-gray-600">Đóng</button>
          </div>
        ) : detail?.patient.id === selectedId && isEditing ? (
          <PatientEditForm
            key={detail.patient.id}
            patient={detail.patient}
            onCancel={() => setIsEditing(false)}
            onPatientNotFound={onPatientNotFound}
            onPatientRefreshed={onPatientRefreshed}
            onUpdated={(result) => {
              onPatientUpdated(result);
              setIsEditing(false);
            }}
          />
        ) : detail?.patient.id === selectedId ? (
          <>
            {detail.hasUnexpectedFields && (
              <p className="mb-4 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900" role="alert">
                API có trường ngoài danh sách cho phép. Các trường đó đã bị ẩn.
              </p>
            )}
            <section aria-labelledby="administrative-info-title">
              <h3 id="administrative-info-title" className="border-b border-gray-100 pb-2 text-sm font-semibold text-gray-800">Thông tin hành chính</h3>
              <dl className="mt-3 grid gap-x-6 gap-y-4 sm:grid-cols-2">
                <DetailField label="Họ và tên" value={detail.patient.full_name} />
                <DetailField label="Mã bệnh nhân" value={detail.patient.patient_code} />
                <DetailField label="Ngày sinh" value={formatDate(detail.patient.date_of_birth)} />
                <DetailField label="Giới tính" value={detail.patient.gender ? GENDER_LABEL[detail.patient.gender] : "Chưa khai báo"} />
                <DetailField label="Địa chỉ" value={detail.patient.address ?? "Chưa khai báo"} />
                <DetailField label="Điện thoại liên hệ hành chính" value={detail.patient.contact_phone ?? "Chưa khai báo"} />
                <DetailField label="Email liên hệ hành chính" value={detail.patient.contact_email ?? "Chưa khai báo"} />
              </dl>
            </section>
            <section aria-labelledby="account-info-title" className="mt-6 rounded-xl border border-blue-100 bg-blue-50/50 p-4">
              <div className="flex flex-wrap items-center justify-between gap-2 border-b border-blue-100 pb-2">
                <h3 id="account-info-title" className="text-sm font-semibold text-gray-800">Thông tin tài khoản đăng nhập</h3>
                <span className="rounded-full bg-white px-2.5 py-1 text-xs font-medium text-blue-700">Chỉ xem</span>
              </div>
              {detail.patient.user.has_account ? (
                <dl className="mt-3 grid gap-x-6 gap-y-4 sm:grid-cols-2">
                  <DetailField label="Số điện thoại tài khoản" value={detail.patient.user.phone ?? "Chưa khai báo"} />
                  <DetailField label="Email tài khoản" value={detail.patient.user.email ?? "Chưa khai báo"} />
                </dl>
              ) : (
                <p className="mt-3 text-sm text-gray-600">Bệnh nhân chưa liên kết tài khoản đăng nhập.</p>
              )}
            </section>
          </>
        ) : (
          <p className="py-10 text-center text-sm text-gray-500" role="status">Đang tải hồ sơ...</p>
        )}
      </section>
    </div>
  );
}

function DetailField({ label, value }: { label: string; value: string }) {
  return (
    <div className="min-w-0">
      <dt className="text-xs text-gray-500">{label}</dt>
      <dd className="mt-1 break-words text-sm text-gray-900">{value}</dd>
    </div>
  );
}
