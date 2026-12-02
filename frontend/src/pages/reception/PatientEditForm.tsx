import axios from "axios";
import { useRef, useState, type FormEvent } from "react";
import { LoaderCircle, RotateCw } from "lucide-react";
import { api } from "../../services/api";
import { getApiErrorPayload } from "../../utils/apiError";
import {
  parsePatientDetail,
  type PatientDetailResult,
  type ReceptionPatient,
} from "./patientDtos";

type EditableField = "full_name" | "date_of_birth" | "gender" | "address" | "contact_phone" | "contact_email";
type PatientPatch = Partial<Record<EditableField, string | null>>;

interface EditFields {
  full_name: string;
  date_of_birth: string;
  gender: string;
  address: string;
  contact_phone: string;
  contact_email: string;
}

const EDITABLE_FIELDS: EditableField[] = [
  "full_name",
  "date_of_birth",
  "gender",
  "address",
  "contact_phone",
  "contact_email",
];

function toEditFields(patient: ReceptionPatient): EditFields {
  return {
    full_name: patient.full_name,
    date_of_birth: patient.date_of_birth ?? "",
    gender: patient.gender ?? "",
    address: patient.address ?? "",
    contact_phone: patient.contact_phone ?? "",
    contact_email: patient.contact_email ?? "",
  };
}

function validDate(value: string): boolean {
  const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value);
  if (!match) return false;
  const [, year, month, day] = match;
  const date = new Date(Date.UTC(Number(year), Number(month) - 1, Number(day)));
  return date.getUTCFullYear() === Number(year)
    && date.getUTCMonth() === Number(month) - 1
    && date.getUTCDate() === Number(day)
    && value <= localToday();
}

function localToday(): string {
  const today = new Date();
  return [
    today.getFullYear(),
    String(today.getMonth() + 1).padStart(2, "0"),
    String(today.getDate()).padStart(2, "0"),
  ].join("-");
}

function validate(fields: EditFields): string | null {
  if (!fields.full_name.trim() || fields.full_name.trim().length > 150) {
    return "Họ tên là bắt buộc và không quá 150 ký tự.";
  }
  if (fields.date_of_birth && !validDate(fields.date_of_birth)) {
    return "Ngày sinh phải hợp lệ và không ở tương lai.";
  }
  if (fields.gender && !["male", "female", "other"].includes(fields.gender)) {
    return "Giới tính không hợp lệ.";
  }
  const phone = fields.contact_phone.trim();
  if (phone && !/^\+?[0-9][0-9 ()-]{6,19}$/.test(phone)) {
    return "Số điện thoại liên hệ không hợp lệ.";
  }
  const email = fields.contact_email.trim();
  if (email && (email.length > 255 || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email))) {
    return "Email liên hệ không hợp lệ.";
  }
  if (fields.address.trim().length > 255) {
    return "Địa chỉ không được vượt quá 255 ký tự.";
  }
  return null;
}

function buildPatch(fields: EditFields, patient: ReceptionPatient): PatientPatch {
  const values: Record<EditableField, string | null> = {
    full_name: fields.full_name.trim(),
    date_of_birth: fields.date_of_birth || null,
    gender: fields.gender || null,
    address: fields.address.trim() || null,
    contact_phone: fields.contact_phone.trim() || null,
    contact_email: fields.contact_email.trim() || null,
  };
  const original: Record<EditableField, string | null> = {
    full_name: patient.full_name,
    date_of_birth: patient.date_of_birth,
    gender: patient.gender,
    address: patient.address,
    contact_phone: patient.contact_phone,
    contact_email: patient.contact_email,
  };
  const patch: PatientPatch = {};
  for (const field of EDITABLE_FIELDS) {
    if (values[field] !== original[field]) {
      patch[field] = values[field];
    }
  }
  return patch;
}

function hasPatientChanged(current: ReceptionPatient, original: ReceptionPatient): boolean {
  return EDITABLE_FIELDS.some((field) => current[field] !== original[field]);
}

function saveErrorMessage(error: unknown): string {
  if (axios.isAxiosError(error)) {
    const apiMessage = getApiErrorPayload(error)?.error;
    if (typeof apiMessage === "string") return apiMessage;
    switch (error.response?.status) {
      case 401:
        return "Phiên đăng nhập không hợp lệ hoặc đã hết hạn. Vui lòng đăng nhập lại.";
      case 403:
        return "Tài khoản hiện không có quyền cập nhật hồ sơ này.";
      case 404:
        return "Không tìm thấy hồ sơ bệnh nhân.";
      case 409:
        return "Thông tin đã xung đột với dữ liệu hiện có. Kiểm tra lại liên hệ và tải lại hồ sơ trước khi thử lại.";
      case 422:
        return "Dữ liệu không hợp lệ hoặc chứa trường không được phép. Hãy kiểm tra thông tin; nội dung đã nhập được giữ lại.";
      default:
        return error.response
          ? "Không thể cập nhật hồ sơ. Vui lòng thử lại."
          : "Mất kết nối với dịch vụ bệnh nhân. Kiểm tra kết nối rồi thử lưu lại.";
    }
  }
  return error instanceof Error ? error.message : "Không thể cập nhật hồ sơ.";
}

export default function PatientEditForm({
  patient,
  onCancel,
  onPatientNotFound,
  onPatientRefreshed,
  onUpdated,
}: {
  patient: ReceptionPatient;
  onCancel: () => void;
  onPatientNotFound: () => void;
  onPatientRefreshed: (result: PatientDetailResult) => void;
  onUpdated: (result: PatientDetailResult) => void;
}) {
  const [originalPatient] = useState(patient);
  const [fields, setFields] = useState(() => toEditFields(patient));
  const [error, setError] = useState<string | null>(null);
  const [validationError, setValidationError] = useState<string | null>(null);
  const [isSaving, setIsSaving] = useState(false);
  const [serverChanged, setServerChanged] = useState(false);
  const saveLock = useRef(false);

  const patch = buildPatch(fields, originalPatient);
  const hasChanges = Object.keys(patch).length > 0;

  function updateField(field: keyof EditFields, value: string) {
    setFields((current) => ({ ...current, [field]: value }));
    setError(null);
    setValidationError(null);
  }

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (saveLock.current || isSaving) return;
    const issue = validate(fields);
    if (issue) {
      setValidationError(issue);
      return;
    }
    const nextPatch = buildPatch(fields, originalPatient);
    if (Object.keys(nextPatch).length === 0) {
      setValidationError("Không có thay đổi để lưu.");
      return;
    }

    saveLock.current = true;
    setIsSaving(true);
    setError(null);
    try {
      const { data: currentData } = await api.get<unknown>(`/admin/patients/${patient.id}`);
      const current = parsePatientDetail(currentData);
      if (hasPatientChanged(current.patient, originalPatient)) {
        setServerChanged(true);
        setError("Hồ sơ đã được cập nhật sau khi bạn mở biểu mẫu. Thay đổi của bạn chưa được gửi; hủy và mở lại để tránh ghi đè dữ liệu mới.");
        onPatientRefreshed(current);
        return;
      }
      const { data } = await api.patch<unknown>(`/admin/patients/${patient.id}`, nextPatch);
      const result = parsePatientDetail(data);
      if (result.patient.id !== patient.id) {
        throw new Error("API trả về hồ sơ bệnh nhân không khớp.");
      }
      onUpdated(result);
    } catch (requestError: unknown) {
      if (axios.isAxiosError(requestError) && requestError.response?.status === 404) {
        onPatientNotFound();
        onCancel();
        return;
      }
      setError(saveErrorMessage(requestError));
    } finally {
      saveLock.current = false;
      setIsSaving(false);
    }
  }

  return (
    <form onSubmit={submit} className="space-y-4">
      <div className="rounded-lg border border-blue-100 bg-blue-50/50 p-3 text-sm text-blue-900">
        Chỉ chỉnh sửa thông tin hành chính. Điện thoại/email tài khoản là chỉ đọc và không được gửi trong PATCH.
      </div>
      {serverChanged && (
        <p className="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900" role="alert">
          Dữ liệu mới nhất đã được tải. Nội dung bạn nhập vẫn còn trong biểu mẫu; không thể lưu phiên bản cũ.
        </p>
      )}
      <div className="grid gap-3 sm:grid-cols-2">
        <label className="text-sm text-gray-700">
          Họ và tên
          <input
            value={fields.full_name}
            onChange={(event) => updateField("full_name", event.target.value)}
            maxLength={150}
            disabled={isSaving}
            autoComplete="off"
            className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2"
          />
        </label>
        <label className="text-sm text-gray-700">
          Ngày sinh
          <input
            type="date"
            value={fields.date_of_birth}
            onChange={(event) => updateField("date_of_birth", event.target.value)}
            max={localToday()}
            disabled={isSaving}
            className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2"
          />
        </label>
        <label className="text-sm text-gray-700">
          Giới tính
          <select
            value={fields.gender}
            onChange={(event) => updateField("gender", event.target.value)}
            disabled={isSaving}
            className="mt-1 w-full rounded-lg border border-gray-200 bg-white px-3 py-2"
          >
            <option value="">Chưa khai báo</option>
            <option value="female">Nữ</option>
            <option value="male">Nam</option>
            <option value="other">Khác</option>
          </select>
        </label>
        <label className="text-sm text-gray-700">
          Điện thoại liên hệ hành chính
          <input
            type="tel"
            value={fields.contact_phone}
            onChange={(event) => updateField("contact_phone", event.target.value)}
            maxLength={21}
            disabled={isSaving}
            autoComplete="off"
            className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2"
          />
        </label>
        <label className="text-sm text-gray-700">
          Email liên hệ hành chính
          <input
            type="email"
            value={fields.contact_email}
            onChange={(event) => updateField("contact_email", event.target.value)}
            maxLength={255}
            disabled={isSaving}
            autoComplete="off"
            className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2"
          />
        </label>
        <label className="text-sm text-gray-700 sm:col-span-2">
          Địa chỉ
          <textarea
            value={fields.address}
            onChange={(event) => updateField("address", event.target.value)}
            maxLength={255}
            disabled={isSaving}
            rows={2}
            className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2"
          />
        </label>
      </div>
      {validationError && <p className="text-sm text-danger" role="alert">{validationError}</p>}
      {error && <p className="rounded-lg bg-red-50 px-3 py-2 text-sm text-danger" role="alert">{error}</p>}
      <div className="flex flex-wrap justify-end gap-2 border-t border-gray-100 pt-4">
        <button
          type="button"
          onClick={onCancel}
          disabled={isSaving}
          className="rounded-lg border border-gray-200 px-4 py-2 text-sm font-medium text-gray-700 disabled:opacity-50"
        >
          Hủy
        </button>
        <button
          type="submit"
          disabled={!hasChanges || isSaving || serverChanged}
          className="inline-flex items-center gap-2 rounded-lg bg-primary px-4 py-2 text-sm font-medium text-white disabled:cursor-not-allowed disabled:opacity-50"
        >
          {isSaving && <LoaderCircle className="h-4 w-4 animate-spin" aria-hidden="true" />}
          {error && !isSaving && <RotateCw className="h-4 w-4" aria-hidden="true" />}
          {error ? "Thử lưu lại" : "Lưu thay đổi"}
        </button>
      </div>
    </form>
  );
}
