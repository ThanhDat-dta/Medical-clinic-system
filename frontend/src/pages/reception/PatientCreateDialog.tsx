import axios from "axios";
import { useEffect, useRef, useState, type ChangeEvent } from "react";
import { CheckCircle2, LoaderCircle, RotateCw, X } from "lucide-react";
import { api } from "../../services/api";
import { getApiErrorPayload } from "../../utils/apiError";
import {
  parsePatientCreateResult,
  parseReviewResult,
  type DuplicateWarning,
  type Gender,
  type PatientCandidate,
  type PatientCreateResult,
  type PatientReviewResult,
  type ReceptionPatient,
} from "./patientDtos";

interface PatientFields {
  full_name: string;
  date_of_birth: string;
  gender: string;
  address: string;
  contact_phone: string;
  contact_email: string;
}

interface ReviewCriteria {
  full_name: string;
  date_of_birth: string;
  contact_phone?: string;
  contact_email?: string;
}

interface CreateRequestBody extends PatientFields {
  review_criteria: ReviewCriteria;
  review_token: string;
  reviewed_candidate_ids: number[];
  identity_verification: {
    patient_identity_confirmed: boolean;
    representative?: {
      identity_confirmed: boolean;
      relationship_confirmed: boolean;
    };
  };
}

interface PendingAttempt {
  signature: string;
  idempotencyKey: string;
}

const EMPTY_FIELDS: PatientFields = {
  full_name: "",
  date_of_birth: "",
  gender: "",
  address: "",
  contact_phone: "",
  contact_email: "",
};

const GENDER_LABEL: Record<Gender, string> = {
  male: "Nam",
  female: "Nữ",
  other: "Khác",
};

const MATCH_REASON_LABEL: Record<string, string> = {
  name_dob: "Họ tên và ngày sinh",
  patient_code: "Mã bệnh nhân",
  contact_phone: "Số điện thoại",
  contact_email: "Email",
  full_name: "Họ và tên",
  date_of_birth: "Ngày sinh",
  query: "Tìm kiếm tự do",
};

function isValidDate(value: string): boolean {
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

function isMinor(dateOfBirth: string): boolean {
  const today = new Date();
  const birth = new Date(`${dateOfBirth}T00:00:00`);
  let age = today.getFullYear() - birth.getFullYear();
  const beforeBirthday = today.getMonth() < birth.getMonth()
    || (today.getMonth() === birth.getMonth() && today.getDate() < birth.getDate());
  if (beforeBirthday) age -= 1;
  return age < 18;
}

function validateFields(fields: PatientFields): string | null {
  const fullName = fields.full_name.trim();
  if (!fullName || fullName.length > 150) {
    return "Họ tên là bắt buộc và không quá 150 ký tự.";
  }
  if (!fields.date_of_birth || !isValidDate(fields.date_of_birth)) {
    return "Ngày sinh phải là ngày hợp lệ, không ở tương lai.";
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

function makeReviewCriteria(fields: PatientFields): ReviewCriteria {
  return {
    full_name: fields.full_name.trim(),
    date_of_birth: fields.date_of_birth,
    ...(fields.contact_phone.trim() ? { contact_phone: fields.contact_phone.trim() } : {}),
    ...(fields.contact_email.trim() ? { contact_email: fields.contact_email.trim() } : {}),
  };
}

function toCreateBody(
  fields: PatientFields,
  review: PatientReviewResult,
  reviewedIds: number[],
  patientIdentityConfirmed: boolean,
  representativeIdentityConfirmed: boolean,
  representativeRelationshipConfirmed: boolean,
  requiresRepresentative: boolean,
  isRepresented: boolean,
): CreateRequestBody {
  const includeRepresentative = requiresRepresentative || isRepresented;
  return {
    ...fields,
    full_name: fields.full_name.trim(),
    date_of_birth: fields.date_of_birth,
    gender: fields.gender,
    address: fields.address,
    contact_phone: fields.contact_phone,
    contact_email: fields.contact_email,
    review_criteria: makeReviewCriteria(fields),
    review_token: review.reviewToken,
    reviewed_candidate_ids: [...reviewedIds].sort((left, right) => left - right),
    identity_verification: {
      patient_identity_confirmed: patientIdentityConfirmed,
      ...(includeRepresentative ? {
        representative: {
          identity_confirmed: representativeIdentityConfirmed,
          relationship_confirmed: representativeRelationshipConfirmed,
        },
      } : {}),
    },
  };
}

function errorMessage(error: unknown, fallback: string): string {
  if (axios.isAxiosError(error)) {
    const apiMessage = getApiErrorPayload(error)?.error;
    if (typeof apiMessage === "string") return apiMessage;
    if (!error.response) return "Không thể kết nối dịch vụ bệnh nhân. Dữ liệu đã nhập được giữ lại.";
    switch (error.response.status) {
      case 401:
        return "Phiên đăng nhập không hợp lệ hoặc đã hết hạn. Vui lòng đăng nhập lại.";
      case 403:
        return "Tài khoản hiện không có quyền thực hiện thao tác này.";
      case 404:
        return "Không tìm thấy hồ sơ bệnh nhân.";
      case 409:
        return "Dữ liệu hoặc phiên rà soát đã thay đổi. Hãy tìm kiếm và đối chiếu lại trước khi tạo.";
      case 422:
        return "Dữ liệu không hợp lệ hoặc phiên rà soát đã hết hạn. Hãy kiểm tra thông tin và rà soát lại.";
      default:
        return "Dịch vụ bệnh nhân gặp lỗi. Vui lòng thử lại.";
    }
  }
  return error instanceof Error ? error.message : fallback;
}

function matchReasonLabel(reason: string): string {
  return MATCH_REASON_LABEL[reason] ?? "Tiêu chí bổ sung";
}

function closeIsBlocked(searching: boolean, submitting: boolean, uncertain: boolean): boolean {
  return searching || submitting || uncertain;
}

export default function PatientCreateDialog({
  onClose,
  onCreated,
}: {
  onClose: () => void;
  onCreated: (patient: ReceptionPatient) => void;
}) {
  const [fields, setFields] = useState<PatientFields>(EMPTY_FIELDS);
  const [review, setReview] = useState<PatientReviewResult | null>(null);
  const [reviewedIds, setReviewedIds] = useState<number[]>([]);
  const [noMatchesConfirmed, setNoMatchesConfirmed] = useState(false);
  const [identityConfirmed, setIdentityConfirmed] = useState(false);
  const [isRepresented, setIsRepresented] = useState(false);
  const [representativeIdentityConfirmed, setRepresentativeIdentityConfirmed] = useState(false);
  const [representativeRelationshipConfirmed, setRepresentativeRelationshipConfirmed] = useState(false);
  const [isSearching, setIsSearching] = useState(false);
  const [isCreating, setIsCreating] = useState(false);
  const [unknownOutcome, setUnknownOutcome] = useState(false);
  const [fieldError, setFieldError] = useState<string | null>(null);
  const [reviewError, setReviewError] = useState<string | null>(null);
  const [createError, setCreateError] = useState<string | null>(null);
  const [created, setCreated] = useState<PatientCreateResult | null>(null);
  const [pendingAttempt, setPendingAttempt] = useState<PendingAttempt | null>(null);
  const [now, setNow] = useState(0);
  const submitLock = useRef(false);

  const requiresRepresentative = fields.date_of_birth !== "" && isValidDate(fields.date_of_birth)
    && isMinor(fields.date_of_birth);
  const reviewedAllCandidates = review !== null
    && (review.candidates.length === 0
      ? noMatchesConfirmed
      : review.candidates.every((candidate) => reviewedIds.includes(candidate.id)));
  const reviewExpired = review !== null && Date.parse(review.expiresAt) <= now;
  const canCreate = review !== null
    && !reviewExpired
    && reviewedAllCandidates
    && identityConfirmed
    && (!requiresRepresentative || (representativeIdentityConfirmed && representativeRelationshipConfirmed))
    && (!isRepresented || (representativeIdentityConfirmed && representativeRelationshipConfirmed));
  const blockClose = closeIsBlocked(isSearching, isCreating, unknownOutcome);

  useEffect(() => {
    if (!review) return;
    const timer = window.setInterval(() => setNow(Date.now()), 1000);
    return () => window.clearInterval(timer);
  }, [review]);

  function resetReview() {
    setReview(null);
    setReviewedIds([]);
    setNoMatchesConfirmed(false);
    setIdentityConfirmed(false);
    setIsRepresented(false);
    setRepresentativeIdentityConfirmed(false);
    setRepresentativeRelationshipConfirmed(false);
    setReviewError(null);
    setCreateError(null);
    setPendingAttempt(null);
    setUnknownOutcome(false);
  }

  function updateField(event: ChangeEvent<HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement>) {
    const { name, value } = event.target;
    setFields((current) => ({ ...current, [name]: value }));
    setFieldError(null);
    resetReview();
  }

  async function searchForReview() {
    const validationError = validateFields(fields);
    if (validationError) {
      setFieldError(validationError);
      return;
    }
    setFieldError(null);
    setReviewError(null);
    setCreateError(null);
    setReview(null);
    setReviewedIds([]);
    setNoMatchesConfirmed(false);
    setIdentityConfirmed(false);
    setIsRepresented(false);
    setRepresentativeIdentityConfirmed(false);
    setRepresentativeRelationshipConfirmed(false);
    setIsSearching(true);
    try {
      const criteria = makeReviewCriteria(fields);
      const { data } = await api.post<unknown>("/admin/patients/search", {
        ...criteria,
        page: 1,
        limit: 100,
      });
      setReview(parseReviewResult(data));
    } catch (error: unknown) {
      setReviewError(errorMessage(error, "Không thể tìm hồ sơ trùng. Vui lòng thử lại."));
    } finally {
      setIsSearching(false);
    }
  }

  async function submitCreate(retry = false) {
    const canRetryUncertainRequest = retry && pendingAttempt !== null;
    if (submitLock.current || !review
      || ((!canRetryUncertainRequest) && (reviewExpired || !canCreate))) {
      if (reviewExpired && !canRetryUncertainRequest) {
        setReviewError("Phiên rà soát đã hết hạn. Hãy tìm kiếm và đối chiếu lại.");
        setReview(null);
        setPendingAttempt(null);
      }
      return;
    }
    const validationError = validateFields(fields);
    if (validationError) {
      setFieldError(validationError);
      return;
    }
    const body = toCreateBody(
      fields,
      review,
      reviewedIds,
      identityConfirmed,
      representativeIdentityConfirmed,
      representativeRelationshipConfirmed,
      requiresRepresentative,
      isRepresented,
    );
    const signature = JSON.stringify(body);
    const idempotencyKey = retry && pendingAttempt?.signature === signature
      ? pendingAttempt.idempotencyKey
      : pendingAttempt?.signature === signature
        ? pendingAttempt.idempotencyKey
        : window.crypto.randomUUID();

    submitLock.current = true;
    setIsCreating(true);
    setCreateError(null);
    setUnknownOutcome(false);
    setPendingAttempt({ signature, idempotencyKey });
    try {
      const { data } = await api.post<unknown>("/admin/patients", body, {
        headers: { "Idempotency-Key": idempotencyKey },
      });
      let result: PatientCreateResult;
      try {
        result = parsePatientCreateResult(data);
      } catch {
        setUnknownOutcome(true);
        setCreateError("Máy chủ đã phản hồi nhưng kết quả không đúng định dạng. Hãy thử lại cùng Idempotency-Key để nhận lại kết quả, không gửi yêu cầu mới.");
        return;
      }
      setCreated(result);
      setPendingAttempt(null);
      setUnknownOutcome(false);
      onCreated(result.patient);
    } catch (error: unknown) {
      if (axios.isAxiosError(error)
        && (!error.response || (error.response.status !== undefined && error.response.status >= 500))) {
        setUnknownOutcome(true);
        setCreateError("Chưa xác định được máy chủ đã lưu hồ sơ hay chưa. Không thay đổi thông tin; hãy thử lại để dùng cùng Idempotency-Key.");
      } else {
        const status = axios.isAxiosError(error) ? error.response?.status : undefined;
        setCreateError(errorMessage(error, "Không thể tạo hồ sơ bệnh nhân."));
        setPendingAttempt(null);
        if (status === 409 || status === 422) {
          setReview(null);
          setReviewedIds([]);
          setNoMatchesConfirmed(false);
          setIdentityConfirmed(false);
          setIsRepresented(false);
          setRepresentativeIdentityConfirmed(false);
          setRepresentativeRelationshipConfirmed(false);
          setReviewError("Cần tìm kiếm lại và rà soát toàn bộ ứng viên trước khi gửi yêu cầu mới.");
        }
      }
    } finally {
      submitLock.current = false;
      setIsCreating(false);
    }
  }

  function toggleCandidate(candidateId: number, checked: boolean) {
    setReviewedIds((current) => checked
      ? [...new Set([...current, candidateId])]
      : current.filter((id) => id !== candidateId));
  }

  function handleClose() {
    if (!blockClose) onClose();
  }

  return (
    <div
      className="fixed inset-0 z-[60] flex items-center justify-center bg-black/40 p-3 sm:p-5"
      role="presentation"
      onMouseDown={(event) => {
        if (event.target === event.currentTarget && !blockClose && !created) handleClose();
      }}
    >
      <section
        role="dialog"
        aria-modal="true"
        aria-labelledby="create-patient-title"
        className="max-h-[95vh] w-full max-w-4xl overflow-y-auto rounded-2xl bg-white p-4 shadow-xl sm:p-6"
      >
        <div className="mb-5 flex items-start justify-between gap-3">
          <div>
            <h2 id="create-patient-title" className="text-xl font-semibold text-gray-900">
              {created ? "Đã tạo hồ sơ bệnh nhân" : "Tạo hồ sơ bệnh nhân"}
            </h2>
            {!created && (
              <p className="mt-1 text-sm text-gray-600">
                Trước khi tạo, hãy rà soát hồ sơ hiện có theo họ tên đầy đủ và ngày sinh.
              </p>
            )}
          </div>
          <button
            type="button"
            aria-label="Đóng"
            onClick={handleClose}
            disabled={blockClose}
            className="rounded-lg p-2 text-gray-500 hover:bg-gray-100 disabled:cursor-not-allowed disabled:opacity-40"
          >
            <X className="h-4 w-4" aria-hidden="true" />
          </button>
        </div>

        {created ? (
          <CreateSuccess result={created} onClose={onClose} />
        ) : (
          <div className="space-y-5">
            <section className="rounded-xl border border-gray-100 p-4">
              <h3 className="text-sm font-semibold text-gray-800">Thông tin hành chính</h3>
              <div className="mt-3 grid gap-3 sm:grid-cols-2">
                <label className="text-sm text-gray-700">
                  Họ và tên đầy đủ <span className="text-danger">*</span>
                  <input
                    name="full_name"
                    value={fields.full_name}
                    onChange={updateField}
                    maxLength={150}
                    required
                    disabled={unknownOutcome}
                    autoComplete="off"
                    className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2"
                  />
                </label>
                <label className="text-sm text-gray-700">
                  Ngày sinh <span className="text-danger">*</span>
                  <input
                    type="date"
                    name="date_of_birth"
                    value={fields.date_of_birth}
                    onChange={updateField}
                    required
                    max={localToday()}
                    disabled={unknownOutcome}
                    className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2"
                  />
                </label>
                <label className="text-sm text-gray-700">
                  Giới tính
                  <select
                    name="gender"
                    value={fields.gender}
                    onChange={updateField}
                    disabled={unknownOutcome}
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
                    name="contact_phone"
                    value={fields.contact_phone}
                    onChange={updateField}
                    maxLength={21}
                    disabled={unknownOutcome}
                    autoComplete="off"
                    className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2"
                  />
                  <span className="mt-1 block text-xs text-gray-500">Thông tin bổ sung; số điện thoại không dùng để xác minh danh tính.</span>
                </label>
                <label className="text-sm text-gray-700">
                  Email liên hệ hành chính
                  <input
                    type="email"
                    name="contact_email"
                    value={fields.contact_email}
                    onChange={updateField}
                    maxLength={255}
                    disabled={unknownOutcome}
                    autoComplete="off"
                    className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2"
                  />
                </label>
                <label className="text-sm text-gray-700 sm:col-span-2">
                  Địa chỉ
                  <textarea
                    name="address"
                    value={fields.address}
                    onChange={updateField}
                    maxLength={255}
                    disabled={unknownOutcome}
                    rows={2}
                    className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2"
                  />
                </label>
              </div>
              {fieldError && <p className="mt-3 text-sm text-danger" role="alert">{fieldError}</p>}
              <div className="mt-4 flex flex-wrap items-center gap-3">
                <button
                  type="button"
                  onClick={() => void searchForReview()}
                  disabled={isSearching || isCreating || unknownOutcome}
                  className="inline-flex items-center gap-2 rounded-lg border border-primary px-4 py-2 text-sm font-medium text-primary disabled:opacity-50"
                >
                  {isSearching ? <LoaderCircle className="h-4 w-4 animate-spin" aria-hidden="true" /> : <RotateCw className="h-4 w-4" aria-hidden="true" />}
                  {isSearching ? "Đang rà soát..." : "Tìm hồ sơ hiện có"}
                </button>
                <span className="text-xs text-gray-500">Mã bệnh nhân được cấp bởi hệ thống sau khi tạo.</span>
              </div>
            </section>

            {reviewError && <p className="rounded-lg bg-red-50 px-3 py-2 text-sm text-danger" role="alert">{reviewError}</p>}
            {review && (
              <section className="space-y-3 rounded-xl border border-blue-100 bg-blue-50/40 p-4" aria-labelledby="duplicate-review-title">
                <div>
                  <h3 id="duplicate-review-title" className="font-semibold text-gray-900">Rà soát hồ sơ có thể trùng</h3>
                  <p className="mt-1 text-sm text-gray-600">
                    So sánh họ tên và ngày sinh trước tiên. Mã bệnh nhân, điện thoại và email chỉ là thông tin bổ sung; kết quả không tự kết luận trùng danh tính.
                  </p>
                </div>
                {review.hasUnexpectedFields && (
                  <p className="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900" role="alert">
                    API trả thêm trường ngoài danh sách cho phép; các trường đó đã bị ẩn.
                  </p>
                )}
                {reviewExpired ? (
                  <div className="rounded-lg bg-amber-50 p-3 text-sm text-amber-900" role="alert">
                    Phiên rà soát đã hết hạn. Hãy tìm kiếm lại để nhận phiên mới.
                  </div>
                ) : review.candidates.length === 0 ? (
                  <div className="rounded-lg border border-green-200 bg-green-50 p-3">
                    <p className="text-sm font-medium text-green-800">Không tìm thấy ứng viên theo tiêu chí Backend.</p>
                    <label className="mt-3 flex items-start gap-2 text-sm text-green-900">
                      <input
                        type="checkbox"
                        checked={noMatchesConfirmed}
                        onChange={(event) => setNoMatchesConfirmed(event.target.checked)}
                        disabled={isCreating}
                        className="mt-0.5"
                      />
                      Tôi đã xem kết quả rà soát và xác nhận không có hồ sơ cần đối chiếu.
                    </label>
                  </div>
                ) : (
                  <div className="space-y-3">
                    <p className="text-sm font-medium text-amber-800">
                      Có {review.candidates.length} hồ sơ cần xem xét. Phải xác nhận từng hồ sơ; không có hồ sơ nào được tự chọn.
                    </p>
                    {review.candidates.map((candidate) => (
                      <CandidateReviewCard
                        key={candidate.id}
                        candidate={candidate}
                        checked={reviewedIds.includes(candidate.id)}
                        disabled={isCreating}
                        onChecked={(checked) => toggleCandidate(candidate.id, checked)}
                      />
                    ))}
                  </div>
                )}

                <fieldset className="space-y-3 border-t border-blue-100 pt-4" disabled={isCreating}>
                  <legend className="font-medium text-gray-900">Xác nhận danh tính</legend>
                  <label className="flex items-start gap-2 text-sm text-gray-800">
                    <input
                      type="checkbox"
                      checked={identityConfirmed}
                      onChange={(event) => setIdentityConfirmed(event.target.checked)}
                      className="mt-0.5"
                    />
                    Tôi đã xác minh danh tính bệnh nhân dựa trên cả họ tên đầy đủ và ngày sinh.
                  </label>
                  {requiresRepresentative && (
                    <p className="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900">
                      Theo ngày sinh đã nhập, bệnh nhân dưới 18 tuổi; cần xác minh bệnh nhân, người đại diện và mối quan hệ. Số điện thoại người đại diện không thay thế việc xác minh.
                    </p>
                  )}
                  {!requiresRepresentative && (
                    <label className="flex items-start gap-2 text-sm text-gray-800">
                      <input
                        type="checkbox"
                        checked={isRepresented}
                        onChange={(event) => {
                          setIsRepresented(event.target.checked);
                          if (!event.target.checked) {
                            setRepresentativeIdentityConfirmed(false);
                            setRepresentativeRelationshipConfirmed(false);
                          }
                        }}
                        className="mt-0.5"
                      />
                      Bệnh nhân được người đại diện hỗ trợ xác minh.
                    </label>
                  )}
                  {(requiresRepresentative || isRepresented) && (
                    <div className="space-y-2 rounded-lg border border-gray-200 bg-white p-3">
                      <p className="text-sm font-medium text-gray-800">Xác nhận người đại diện</p>
                      <label className="flex items-start gap-2 text-sm text-gray-700">
                        <input
                          type="checkbox"
                          checked={representativeIdentityConfirmed}
                          onChange={(event) => setRepresentativeIdentityConfirmed(event.target.checked)}
                          className="mt-0.5"
                        />
                        Tôi đã kiểm tra danh tính người đại diện.
                      </label>
                      <label className="flex items-start gap-2 text-sm text-gray-700">
                        <input
                          type="checkbox"
                          checked={representativeRelationshipConfirmed}
                          onChange={(event) => setRepresentativeRelationshipConfirmed(event.target.checked)}
                          className="mt-0.5"
                        />
                        Tôi đã xác minh mối quan hệ giữa người đại diện và bệnh nhân.
                      </label>
                      <p className="text-xs text-gray-500">Thông tin nhận dạng hoặc liên hệ của người đại diện không được thu thập trong bước này.</p>
                    </div>
                  )}
                </fieldset>

                <div className="flex flex-wrap items-center justify-between gap-3 border-t border-blue-100 pt-4">
                  <p className="text-xs text-gray-500">
                    Phiên rà soát hết hạn: {new Date(review.expiresAt).toLocaleString("vi-VN")}
                  </p>
                  <button
                    type="button"
                    onClick={() => void submitCreate()}
                    disabled={!canCreate || isCreating || unknownOutcome}
                    className="inline-flex items-center gap-2 rounded-lg bg-primary px-4 py-2 text-sm font-medium text-white hover:bg-primary/90 disabled:cursor-not-allowed disabled:opacity-50"
                  >
                    {isCreating && <LoaderCircle className="h-4 w-4 animate-spin" aria-hidden="true" />}
                    Tạo hồ sơ bệnh nhân
                  </button>
                </div>
              </section>
            )}

            {unknownOutcome && pendingAttempt && (
              <div className="rounded-lg border border-amber-200 bg-amber-50 p-3">
                <p className="text-sm text-amber-900" role="alert">{createError}</p>
                <button
                  type="button"
                  onClick={() => void submitCreate(true)}
                  disabled={isCreating}
                  className="mt-3 inline-flex items-center gap-2 rounded-lg bg-amber-800 px-3 py-2 text-sm font-medium text-white disabled:opacity-50"
                >
                  <RotateCw className="h-4 w-4" aria-hidden="true" />
                  Thử lại cùng Idempotency-Key
                </button>
              </div>
            )}
            {createError && !unknownOutcome && (
              <p className="rounded-lg bg-red-50 px-3 py-2 text-sm text-danger" role="alert">{createError}</p>
            )}
            <div className="flex justify-end border-t border-gray-100 pt-4">
              <button
                type="button"
                onClick={handleClose}
                disabled={blockClose}
                className="rounded-lg border border-gray-200 px-4 py-2 text-sm font-medium text-gray-700 disabled:opacity-40"
              >
                Đóng
              </button>
            </div>
          </div>
        )}
      </section>
    </div>
  );
}

function CandidateReviewCard({
  candidate,
  checked,
  disabled,
  onChecked,
}: {
  candidate: PatientCandidate;
  checked: boolean;
  disabled: boolean;
  onChecked: (checked: boolean) => void;
}) {
  return (
    <article className="rounded-lg border border-amber-200 bg-white p-3">
      <div className="flex items-start gap-3">
        <label className="flex min-w-0 flex-1 items-start gap-2">
          <input
            type="checkbox"
            checked={checked}
            onChange={(event) => onChecked(event.target.checked)}
            disabled={disabled}
            className="mt-1"
          />
          <span className="min-w-0">
            <span className="block font-medium text-gray-900">{candidate.full_name}</span>
            <span className="mt-1 block text-xs text-gray-500">{candidate.patient_code}</span>
          </span>
        </label>
        <span className="shrink-0 rounded-full bg-amber-50 px-2 py-1 text-xs text-amber-800">Cần đối chiếu</span>
      </div>
      <dl className="mt-3 grid gap-x-4 gap-y-2 border-t border-gray-100 pt-3 text-sm sm:grid-cols-2">
        <CandidateField label="Ngày sinh" value={candidate.date_of_birth ?? "Chưa khai báo"} />
        <CandidateField label="Giới tính" value={candidate.gender ? GENDER_LABEL[candidate.gender] : "Chưa khai báo"} />
        <CandidateField label="Liên hệ hành chính · điện thoại" value={candidate.contact_phone ?? "Chưa khai báo"} />
        <CandidateField label="Liên hệ hành chính · email" value={candidate.contact_email ?? "Chưa khai báo"} />
        <CandidateField
          label="Tài khoản · điện thoại"
          value={candidate.user.has_account ? candidate.user.phone ?? "Chưa khai báo" : "Chưa có tài khoản"}
        />
        <CandidateField
          label="Tài khoản · email"
          value={candidate.user.has_account ? candidate.user.email ?? "Chưa khai báo" : "Chưa có tài khoản"}
        />
      </dl>
      <p className="mt-3 text-xs text-gray-500">
        Backend ghi nhận trùng theo: {candidate.match_reasons.map(matchReasonLabel).join(", ")}.
      </p>
      <p className="mt-1 text-xs text-gray-500">
        Đã xác nhận: chỉ đánh dấu sau khi đã so sánh hồ sơ này; không tự động gộp hoặc thay đổi hồ sơ.
      </p>
    </article>
  );
}

function CandidateField({ label, value }: { label: string; value: string }) {
  return (
    <div className="min-w-0">
      <dt className="text-xs text-gray-500">{label}</dt>
      <dd className="mt-0.5 break-words text-gray-900">{value}</dd>
    </div>
  );
}

function CreateSuccess({ result, onClose }: { result: PatientCreateResult; onClose: () => void }) {
  return (
    <div className="space-y-4">
      <div className="flex items-start gap-3 rounded-lg bg-green-50 p-4 text-green-800">
        <CheckCircle2 className="mt-0.5 h-5 w-5 shrink-0" aria-hidden="true" />
        <div>
          <p className="font-medium">Tạo hồ sơ thành công</p>
          <p className="mt-1 text-sm">{result.patient.full_name} · {result.patient.patient_code}</p>
        </div>
      </div>
      {result.hasUnexpectedFields && (
        <p className="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900" role="alert">
          API trả thêm trường ngoài danh sách cho phép; các trường đó đã bị ẩn.
        </p>
      )}
      {!result.warning_snapshot_available ? (
        <p className="rounded-lg bg-amber-50 p-3 text-sm text-amber-900" role="status">
          Backend không cung cấp snapshot cảnh báo cho kết quả này. Không tính toán lại cảnh báo ở Frontend.
        </p>
      ) : result.possible_duplicates.length > 0 ? (
        <section className="rounded-lg border border-amber-200 bg-amber-50 p-4" aria-labelledby="created-duplicate-warning">
          <h3 id="created-duplicate-warning" className="font-semibold text-amber-900">
            Cảnh báo: Backend ghi nhận {result.possible_duplicates.length} hồ sơ có thể liên quan
          </h3>
          <p className="mt-1 text-sm text-amber-800">Đây là snapshot trả về từ Backend, không phải kết luận trùng hoặc yêu cầu gộp hồ sơ.</p>
          <ul className="mt-3 space-y-2">
            {result.possible_duplicates.map((warning) => (
              <li key={warning.id} className="rounded-md bg-white p-3 text-sm">
                <WarningDetails warning={warning} />
              </li>
            ))}
          </ul>
        </section>
      ) : (
        <p className="rounded-lg bg-green-50 p-3 text-sm text-green-800" role="status">
          Backend đã lưu snapshot cảnh báo rỗng; Frontend không tự tính lại danh sách trùng.
        </p>
      )}
      <div className="flex justify-end border-t border-gray-100 pt-4">
        <button type="button" onClick={onClose} className="rounded-lg bg-primary px-4 py-2 text-sm font-medium text-white">
          Hoàn tất
        </button>
      </div>
    </div>
  );
}

function WarningDetails({ warning }: { warning: DuplicateWarning }) {
  return (
    <>
      <p className="font-medium text-gray-900">{warning.full_name} · {warning.patient_code}</p>
      <p className="mt-1 text-gray-600">Ngày sinh: {warning.date_of_birth ?? "Chưa khai báo"}</p>
      <p className="mt-1 text-xs text-gray-500">
        Tiêu chí: {warning.match_reasons.map(matchReasonLabel).join(", ")}
      </p>
    </>
  );
}
