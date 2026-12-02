export type Gender = "male" | "female" | "other";

export interface ReceptionPatient {
  id: number;
  patient_code: string;
  full_name: string;
  date_of_birth: string | null;
  gender: Gender | null;
  address: string | null;
  contact_phone: string | null;
  contact_email: string | null;
  user: {
    phone: string | null;
    email: string | null;
    has_account: boolean;
  };
}

export interface PatientSearchCriteria {
  query?: string;
  full_name?: string;
  patient_code?: string;
  date_of_birth?: string;
  gender?: Gender;
}

export interface PatientSearchResult {
  patients: ReceptionPatient[];
  pagination: {
    page: number;
    limit: number;
    total: number;
    pages: number;
  };
  hasUnexpectedFields: boolean;
}

export interface PatientCandidate extends ReceptionPatient {
  match_reasons: string[];
}

export interface PatientReviewResult {
  candidates: PatientCandidate[];
  reviewToken: string;
  expiresAt: string;
  hasUnexpectedFields: boolean;
}

export interface DuplicateWarning {
  id: number;
  patient_code: string;
  full_name: string;
  date_of_birth: string | null;
  match_reasons: string[];
}

export interface PatientCreateResult {
  patient: ReceptionPatient;
  possible_duplicates: DuplicateWarning[];
  warning_snapshot_available: boolean;
  hasUnexpectedFields: boolean;
}

export interface PatientDetailResult {
  patient: ReceptionPatient;
  hasUnexpectedFields: boolean;
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === "object" && value !== null && !Array.isArray(value);
}

function hasUnexpectedKeys(value: Record<string, unknown>, allowed: string[]): boolean {
  return Object.keys(value).some((key) => !allowed.includes(key));
}

function requiredString(value: unknown): string {
  if (typeof value !== "string") {
    throw new Error("Dữ liệu bệnh nhân từ API không đúng định dạng.");
  }
  return value;
}

function nullableString(value: unknown): string | null {
  if (value === null || typeof value === "string") {
    return value;
  }
  throw new Error("Dữ liệu bệnh nhân từ API không đúng định dạng.");
}

function parseGender(value: unknown): Gender | null {
  if (value === null) return null;
  if (value === "male" || value === "female" || value === "other") return value;
  throw new Error("Dữ liệu bệnh nhân từ API không đúng định dạng.");
}

export function parsePatient(value: unknown): {
  patient: ReceptionPatient;
  hasUnexpectedFields: boolean;
} {
  if (!isRecord(value) || !isRecord(value.user)) {
    throw new Error("Dữ liệu bệnh nhân từ API không đúng định dạng.");
  }
  if (!Number.isSafeInteger(value.id) || typeof value.user.has_account !== "boolean") {
    throw new Error("Dữ liệu bệnh nhân từ API không đúng định dạng.");
  }

  const patient: ReceptionPatient = {
    id: Number(value.id),
    patient_code: requiredString(value.patient_code),
    full_name: requiredString(value.full_name),
    date_of_birth: nullableString(value.date_of_birth),
    gender: parseGender(value.gender),
    address: nullableString(value.address),
    contact_phone: nullableString(value.contact_phone),
    contact_email: nullableString(value.contact_email),
    user: {
      phone: nullableString(value.user.phone),
      email: nullableString(value.user.email),
      has_account: value.user.has_account,
    },
  };

  return {
    patient,
    hasUnexpectedFields:
      hasUnexpectedKeys(value, [
        "id", "patient_code", "full_name", "date_of_birth", "gender", "address",
        "contact_phone", "contact_email", "user", "match_reasons",
      ]) || hasUnexpectedKeys(value.user, ["phone", "email", "has_account"]),
  };
}

function parsePagination(value: unknown): PatientSearchResult["pagination"] {
  if (!isRecord(value)) {
    throw new Error("Thông tin phân trang từ API không đúng định dạng.");
  }
  const { page, limit, total, pages } = value;
  if (![page, limit, total, pages].every(Number.isSafeInteger)
    || Number(page) < 1 || Number(limit) < 1 || Number(total) < 0 || Number(pages) < 0) {
    throw new Error("Thông tin phân trang từ API không đúng định dạng.");
  }
  return {
    page: Number(page),
    limit: Number(limit),
    total: Number(total),
    pages: Number(pages),
  };
}

export function parseSearchResult(value: unknown): PatientSearchResult {
  if (!isRecord(value) || !Array.isArray(value.patients) || !isRecord(value.pagination)) {
    throw new Error("Danh sách bệnh nhân từ API không đúng định dạng.");
  }

  const patients = value.patients.map(parsePatient);
  const pagination = parsePagination(value.pagination);

  return {
    patients: patients.map(({ patient }) => patient),
    pagination,
    hasUnexpectedFields:
      hasUnexpectedKeys(value, ["patients", "pagination", "review_token", "review_token_expires_at"])
      || hasUnexpectedKeys(value.pagination, ["page", "limit", "total", "pages"])
      || patients.some(({ hasUnexpectedFields }) => hasUnexpectedFields),
  };
}

export function parseReviewResult(value: unknown): PatientReviewResult {
  if (!isRecord(value) || !Array.isArray(value.patients) || !isRecord(value.pagination)) {
    throw new Error("Danh sách ứng viên từ API không đúng định dạng.");
  }
  if (typeof value.review_token !== "string" || value.review_token.length === 0
    || typeof value.review_token_expires_at !== "string"
    || !Number.isFinite(Date.parse(value.review_token_expires_at))) {
    throw new Error("API không cấp được phiên rà soát hợp lệ.");
  }

  const parsed = value.patients.map((candidate) => {
    if (!isRecord(candidate) || !Array.isArray(candidate.match_reasons)
      || !candidate.match_reasons.every((reason): reason is string => typeof reason === "string")) {
      throw new Error("Ứng viên từ API không đúng định dạng.");
    }
    const result = parsePatient(candidate);
    return {
      ...result,
      candidate: {
        ...result.patient,
        match_reasons: candidate.match_reasons,
      },
    };
  });
  const pagination = parsePagination(value.pagination);
  if (pagination.limit > 100 || pagination.total !== parsed.length) {
    throw new Error("API không trả đủ danh sách ứng viên để rà soát.");
  }

  return {
    candidates: parsed.map(({ candidate }) => candidate),
    reviewToken: value.review_token,
    expiresAt: value.review_token_expires_at,
    hasUnexpectedFields:
      hasUnexpectedKeys(value, ["patients", "pagination", "review_token", "review_token_expires_at"])
      || hasUnexpectedKeys(value.pagination, ["page", "limit", "total", "pages"])
      || parsed.some(({ hasUnexpectedFields }) => hasUnexpectedFields),
  };
}

export function parsePatientDetail(value: unknown): PatientDetailResult {
  if (!isRecord(value) || !("patient" in value)) {
    throw new Error("Chi tiết bệnh nhân từ API không đúng định dạng.");
  }
  const result = parsePatient(value.patient);
  return {
    ...result,
    hasUnexpectedFields: result.hasUnexpectedFields || hasUnexpectedKeys(value, ["patient"]),
  };
}

export function parsePatientCreateResult(value: unknown): PatientCreateResult {
  if (!isRecord(value) || !("patient" in value) || !Array.isArray(value.possible_duplicates)
    || typeof value.warning_snapshot_available !== "boolean") {
    throw new Error("Kết quả tạo hồ sơ từ API không đúng định dạng.");
  }

  const patientResult = parsePatient(value.patient);
  const warnings = value.possible_duplicates.map((warning) => {
    if (!isRecord(warning) || !Number.isSafeInteger(warning.id)
      || !Array.isArray(warning.match_reasons)
      || !warning.match_reasons.every((reason): reason is string => typeof reason === "string")) {
      throw new Error("Cảnh báo trùng lặp từ API không đúng định dạng.");
    }
    const parsed: DuplicateWarning = {
      id: Number(warning.id),
      patient_code: requiredString(warning.patient_code),
      full_name: requiredString(warning.full_name),
      date_of_birth: nullableString(warning.date_of_birth),
      match_reasons: warning.match_reasons,
    };
    return {
      warning: parsed,
      hasUnexpectedFields: hasUnexpectedKeys(warning, [
        "id", "patient_code", "full_name", "date_of_birth", "match_reasons",
      ]),
    };
  });

  return {
    patient: patientResult.patient,
    possible_duplicates: warnings.map(({ warning }) => warning),
    warning_snapshot_available: value.warning_snapshot_available,
    hasUnexpectedFields:
      patientResult.hasUnexpectedFields
      || hasUnexpectedKeys(value, ["patient", "possible_duplicates", "warning_snapshot_available"])
      || warnings.some(({ hasUnexpectedFields }) => hasUnexpectedFields),
  };
}
