import { useRef, useState, type ReactNode } from "react";
import { useQuery, useMutation, useQueryClient } from "@tanstack/react-query";
import { useNavigate, useSearchParams } from "react-router-dom";
import { format, formatDistanceToNowStrict, parseISO } from "date-fns";
import { vi } from "date-fns/locale";
import type { LucideIcon } from "lucide-react";
import {
  CalendarDays, FileText, Pill, Activity, HeartPulse, Droplet, Weight, Ruler,
  ShieldAlert, Edit2, X, Star, MapPin, Clock, Bell, Settings, LogOut,
  CheckCircle2, AlertTriangle, Loader2, User as UserIcon, Lock, Gift,
  Plus, Trash2, CalendarCheck, Stethoscope, Camera,
} from "lucide-react";
import { api } from "../../services/api";
import { useAuth } from "../../hooks/authContext";
import { useClinicReviewIdentity } from "../../hooks/useClinicReviewIdentity";
import PublicNavbar from "../../components/PublicNavbar";
import ClinicReviewForm from "../../components/ClinicReviewForm";
import MedicalImagesPanel from "../../components/MedicalImagesPanel";
import PatientHealthHistory from "./PatientHealthHistory";
import type {
  PatientProfile, PatientStats, MedicalRecord, Prescription, AppNotification, Appointment,
  EmergencyContact, PatientAllergy, IconComponent,
} from "../../types";
import { getApiErrorMessage } from "../../utils/apiError";

/**
 * Trang hồ sơ cá nhân bệnh nhân. Toàn bộ số liệu lấy thật từ database:
 * - Thông tin cá nhân/sức khỏe: bảng patients + patient_allergies
 * - Thống kê (đợt khám/đơn thuốc/sắp tới): tính từ appointments/prescriptions thật
 * - Lịch sử khám, chỉ số sinh hiệu, kết quả xét nghiệm, đơn thuốc: từ medical_records
 *   + medical_record_lab_results + prescriptions (bác sĩ nhập khi khám xong)
 * - Thông báo: bảng notifications thật
 *
 * Giới hạn: "Xuất PDF", xác thực 2 bước, quản lý phiên đăng nhập, và tùy
 * chọn bật/tắt loại thông báo hiện CHƯA có backend lưu trữ tương ứng - phần
 * này để ở dạng giao diện tĩnh, có ghi chú "Sắp ra mắt" thay vì giả vờ hoạt động.
 */

type Tab = "overview" | "history" | "health" | "prescriptions" | "notifications" | "settings";

const TABS: { key: Tab; label: string; icon: IconComponent }[] = [
  { key: "overview", label: "Tổng quan", icon: Activity },
  { key: "history", label: "Lịch sử khám", icon: FileText },
  { key: "health", label: "Tiền sử & dị ứng", icon: HeartPulse },
  { key: "prescriptions", label: "Đơn thuốc", icon: Pill },
  { key: "notifications", label: "Thông báo", icon: Bell },
  { key: "settings", label: "Cài đặt", icon: Settings },
];

const GENDER_LABEL: Record<string, string> = { male: "Nam", female: "Nữ", other: "Khác" };

export default function ProfilePage() {
  const { logout } = useAuth();
  const patientUserId = useClinicReviewIdentity();
  const navigate = useNavigate();
  const [searchParams] = useSearchParams();
  const queryClient = useQueryClient();
  const [tab, setTab] = useState<Tab>(() => {
    const requestedTab = searchParams.get("tab");
    return TABS.some(({ key }) => key === requestedTab) ? requestedTab as Tab : "overview";
  });
  const [editOpen, setEditOpen] = useState(false);
  const [detailRecordId, setDetailRecordId] = useState<number | null>(null);
  const [reviewAppointmentId, setReviewAppointmentId] = useState<number | null>(null);
  const [notificationError, setNotificationError] = useState<string | null>(null);
  const avatarInputRef = useRef<HTMLInputElement>(null);
  const [avatarError, setAvatarError] = useState<string | null>(null);

  const { data: me, isLoading: meLoading } = useQuery({
    queryKey: ["patients", "me"],
    queryFn: async () => (await api.get<{ patient: PatientProfile; stats: PatientStats }>("/patients/me")).data,
  });

  const { data: upcomingAppointments } = useQuery({
    queryKey: ["appointments", "upcoming"],
    queryFn: async () =>
      (await api.get<{ appointments: Appointment[] }>("/appointments", { params: { status: "upcoming" } })).data
        .appointments,
  });

  const { data: records } = useQuery({
    queryKey: ["medical-records", "mine"],
    queryFn: async () => (await api.get<{ medical_records: MedicalRecord[] }>("/medical-records")).data.medical_records,
  });

  const { data: reviewEligibleAppointments } = useQuery({
    queryKey: ["clinic-reviews", "eligible", patientUserId],
    queryFn: async ({ signal }) =>
      (await api.get<{ appointments: Appointment[] }>("/reviews/eligible", { signal })).data.appointments,
    enabled: tab === "overview" && patientUserId !== null,
  });

  const { data: prescriptions } = useQuery({
    queryKey: ["prescriptions", "mine"],
    queryFn: async () => (await api.get<{ prescriptions: Prescription[] }>("/patients/me/prescriptions")).data.prescriptions,
    enabled: tab === "prescriptions",
  });

  const {
    data: notifications,
    isLoading: notificationsLoading,
    isError: notificationsFailed,
    refetch: reloadNotifications,
  } = useQuery({
    queryKey: ["notifications", "mine"],
    queryFn: async () => (await api.get<{ notifications: AppNotification[] }>("/notifications")).data.notifications,
  });

  const markAllReadMutation = useMutation({
    mutationFn: async () => api.patch("/notifications/mark-all-read"),
    onSuccess: () => {
      setNotificationError(null);
      queryClient.invalidateQueries({ queryKey: ["notifications", "mine"] });
    },
    onError: (error: unknown) => setNotificationError(getApiErrorMessage(error, "Không thể cập nhật thông báo. Vui lòng thử lại.")),
  });
  const markReadMutation = useMutation({
    mutationFn: async (notificationId: number) => api.patch(`/notifications/${notificationId}/read`),
    onSuccess: () => {
      setNotificationError(null);
      queryClient.invalidateQueries({ queryKey: ["notifications", "mine"] });
    },
    onError: (error: unknown) => setNotificationError(getApiErrorMessage(error, "Không thể cập nhật thông báo. Vui lòng thử lại.")),
  });
  const uploadAvatarMutation = useMutation({
    mutationFn: async (file: File) => {
      const formData = new FormData();
      formData.append("image", file);
      return api.post<{ avatar: string }>("/patients/me/avatar", formData, {
        headers: { "Content-Type": "multipart/form-data" },
      });
    },
    onSuccess: async () => {
      setAvatarError(null);
      await queryClient.invalidateQueries({ queryKey: ["patients", "me"] });
    },
    onError: (error: unknown) => setAvatarError(getApiErrorMessage(error, "Không thể cập nhật ảnh đại diện. Vui lòng thử lại.")),
  });

  const patient = me?.patient;
  const stats = me?.stats;
  const nextAppointment = upcomingAppointments?.[0];
  const latestRecord = records?.[0];
  const unreadCount = notifications?.filter((n) => !n.is_read).length ?? 0;
  const apiOrigin = new URL(api.defaults.baseURL ?? window.location.origin, window.location.origin).origin;
  const avatarUrl = patient?.avatar ? new URL(patient.avatar, apiOrigin).toString() : null;

  function handleLogout() {
    logout();
    navigate("/");
  }

  return (
    <div className="min-h-screen bg-gray-50">
      <PublicNavbar />

      <div className="max-w-6xl mx-auto px-4 lg:px-8 py-6 grid lg:grid-cols-[300px_1fr] gap-6 items-start">
        {/* ---- SIDEBAR ---- */}
        <div className="lg:sticky lg:top-6 space-y-5">
          <div className="relative rounded-2xl border border-gray-100 bg-white">
            <div className="h-20 rounded-t-2xl bg-gradient-to-br from-darkbg to-blue-950 relative overflow-hidden">
              <div className="absolute -right-6 -top-6 w-24 h-24 rounded-full bg-white/5" />
            </div>
            <div className="relative z-10 px-5 pb-5 -mt-9">
              <div className="relative z-20 h-16 w-16">
                <div className="h-16 w-16 overflow-hidden rounded-full border-4 border-white bg-primary text-2xl font-semibold text-white shadow-sm">
                  {avatarUrl ? (
                    <img src={avatarUrl} alt={`Ảnh đại diện ${patient?.full_name ?? ""}`} className="h-full w-full object-cover" />
                  ) : (
                    <span className="flex h-full w-full items-center justify-center">{patient?.full_name?.charAt(0) ?? "?"}</span>
                  )}
                </div>
                <button
                  type="button"
                  onClick={() => avatarInputRef.current?.click()}
                  disabled={uploadAvatarMutation.isPending}
                  aria-label="Đổi ảnh đại diện"
                  title="Đổi ảnh đại diện"
                  className="absolute -bottom-0.5 -right-1 flex h-7 w-7 items-center justify-center rounded-full border-2 border-white bg-primary text-white shadow hover:bg-primary/90 disabled:opacity-60"
                >
                  {uploadAvatarMutation.isPending
                    ? <Loader2 className="h-3.5 w-3.5 animate-spin" />
                    : <Camera className="h-3.5 w-3.5" />}
                </button>
              </div>
              <input
                ref={avatarInputRef}
                type="file"
                accept="image/jpeg,image/png,image/gif,image/webp"
                className="hidden"
                onChange={(event) => {
                  const file = event.target.files?.[0];
                  event.target.value = "";
                  if (!file) return;
                  if (!file.type.startsWith("image/")) {
                    setAvatarError("Vui lòng chọn tệp ảnh hợp lệ.");
                    return;
                  }
                  if (file.size > 8 * 1024 * 1024) {
                    setAvatarError("Ảnh không được vượt quá 8 MB.");
                    return;
                  }
                  setAvatarError(null);
                  uploadAvatarMutation.mutate(file);
                }}
              />
              {avatarError && <p role="alert" className="mt-2 text-xs text-danger">{avatarError}</p>}
              <p className="font-display text-lg font-medium text-gray-900 mt-2">
                {meLoading ? "Đang tải..." : patient?.full_name}
              </p>
              <p className="text-sm text-gray-400">{patient?.user?.email ?? patient?.user?.phone}</p>

              <div className="grid grid-cols-3 divide-x divide-gray-100 border-t border-gray-100 mt-4 pt-3">
                <div className="text-center">
                  <p className="font-semibold text-gray-900">{stats?.completed_appointments ?? "—"}</p>
                  <p className="text-[11px] text-gray-400">Đợt khám</p>
                </div>
                <div className="text-center">
                  <p className="font-semibold text-gray-900">{stats?.prescription_count ?? "—"}</p>
                  <p className="text-[11px] text-gray-400">Đơn thuốc</p>
                </div>
                <div className="text-center">
                  <p className="font-semibold text-primary">{stats?.upcoming_appointments ?? "—"}</p>
                  <p className="text-[11px] text-gray-400">Sắp tới</p>
                </div>
              </div>

              <button
                onClick={() => setEditOpen(true)}
                className="w-full flex items-center justify-center gap-1.5 mt-4 border border-gray-200 rounded-lg py-2 text-sm font-medium text-gray-700 hover:bg-gray-50"
              >
                <Edit2 className="w-3.5 h-3.5" /> Chỉnh sửa hồ sơ
              </button>
            </div>
          </div>

          <div className="bg-white rounded-2xl border border-gray-100 p-5">
            <p className="text-[11px] font-semibold text-gray-400 uppercase tracking-widest mb-3">Thông tin sức khỏe</p>
            <div className="space-y-3 text-sm">
              <HealthRow icon={Droplet} color="text-red-500 bg-red-50" label="Nhóm máu" value={patient?.blood_type || "—"} />
              <HealthRow icon={Weight} color="text-violet-500 bg-violet-50" label="Cân nặng" value={patient?.weight_kg ? `${patient.weight_kg} kg` : "—"} />
              <HealthRow icon={Ruler} color="text-amber-500 bg-amber-50" label="Chiều cao" value={patient?.height_cm ? `${patient.height_cm} cm` : "—"} />
              <HealthRow
                icon={ShieldAlert}
                color="text-emerald-500 bg-emerald-50"
                label="Dị ứng"
                value={patient?.patient_allergies?.length ? patient.patient_allergies.map((a) => a.allergen).join(", ") : "Không có"}
              />
            </div>
          </div>

          <div className="bg-white rounded-2xl border border-gray-100 p-2">
            {TABS.map((t) => {
              const Icon = t.icon;
              const active = tab === t.key;
              return (
                <button
                  key={t.key}
                  onClick={() => setTab(t.key)}
                  className={`w-full flex items-center gap-2.5 px-3 py-2.5 rounded-xl text-sm font-medium transition-colors ${
                    active ? "bg-primary/10 text-primary" : "text-gray-600 hover:bg-gray-50"
                  }`}
                >
                  <Icon className="w-4 h-4" />
                  {t.label}
                  {t.key === "notifications" && unreadCount > 0 && (
                    <span className="ml-auto w-5 h-5 rounded-full bg-danger text-white text-[10px] flex items-center justify-center">
                      {unreadCount}
                    </span>
                  )}
                </button>
              );
            })}
            <div className="border-t border-gray-100 mt-2 pt-2">
              <button
                onClick={handleLogout}
                className="w-full flex items-center gap-2.5 px-3 py-2.5 rounded-xl text-sm font-medium text-danger hover:bg-red-50"
              >
                <LogOut className="w-4 h-4" /> Đăng xuất
              </button>
            </div>
          </div>
        </div>

        {/* ---- MAIN CONTENT ---- */}
        <div>
          {tab === "overview" && (
            <OverviewTab
              stats={stats}
              nextAppointment={nextAppointment}
              reviewAppointment={reviewEligibleAppointments?.[0]}
              records={records}
              latestRecord={latestRecord}
              patient={patient}
              onViewAllHistory={() => setTab("history")}
              onOpenRecord={(id) => setDetailRecordId(id)}
              onReview={(id) => setReviewAppointmentId(id)}
            />
          )}
          {tab === "history" && (
            <div className="space-y-5">
              <MedicalImagesPanel patientId={patient?.id} canUpload />
              <HistoryTab records={records} onOpenRecord={(id) => setDetailRecordId(id)} />
            </div>
          )}
          {tab === "health" && <PatientHealthHistory />}
          {tab === "prescriptions" && <PrescriptionsTab prescriptions={prescriptions} />}
          {tab === "notifications" && (
            <NotificationsTab
              notifications={notifications}
              isLoading={notificationsLoading}
              error={notificationError ?? (notificationsFailed ? "Không thể tải thông báo. Vui lòng thử lại." : null)}
              isUpdating={markAllReadMutation.isPending || markReadMutation.isPending}
              onRetry={() => reloadNotifications()}
              onMarkAllRead={() => {
                setNotificationError(null);
                markAllReadMutation.mutate();
              }}
              onMarkRead={(id) => {
                setNotificationError(null);
                markReadMutation.mutate(id);
              }}
            />
          )}
          {tab === "settings" && <SettingsTab patient={patient} onEdit={() => setEditOpen(true)} />}
        </div>
      </div>

      {editOpen && patient && (
        <EditProfileModal
          patient={patient}
          onClose={() => setEditOpen(false)}
          onSaved={() => {
            setEditOpen(false);
            queryClient.invalidateQueries({ queryKey: ["patients", "me"] });
          }}
          onUpdated={() => queryClient.invalidateQueries({ queryKey: ["patients", "me"] })}
        />
      )}

      {detailRecordId && <RecordDetailModal recordId={detailRecordId} onClose={() => setDetailRecordId(null)} />}
      {reviewAppointmentId !== null && (
        <div
          className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/70 p-4 backdrop-blur-sm"
          onMouseDown={(event) => {
            if (event.target === event.currentTarget) setReviewAppointmentId(null);
          }}
        >
          <section role="dialog" aria-modal="true" aria-labelledby="profile-review-title" className="flex max-h-[92vh] w-full max-w-3xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl">
            <div className="flex items-center justify-between border-b border-gray-100 px-5 py-4">
              <h2 id="profile-review-title" className="font-display text-lg font-semibold text-gray-900">Đánh giá sau khám</h2>
              <button onClick={() => setReviewAppointmentId(null)} className="rounded-lg p-2 text-gray-400 hover:bg-gray-100 hover:text-gray-700" aria-label="Đóng">
                <X className="h-5 w-5" />
              </button>
            </div>
            <div className="overflow-y-auto p-5">
              <div className="rounded-2xl bg-darkbg p-5">
                <ClinicReviewForm
                  appointmentId={reviewAppointmentId}
                  onCancel={() => setReviewAppointmentId(null)}
                />
              </div>
            </div>
          </section>
        </div>
      )}
    </div>
  );
}

function HealthRow({ icon: Icon, color, label, value }: { icon: IconComponent; color: string; label: string; value: string }) {
  return (
    <div className="flex items-center justify-between gap-3">
      <span className="flex items-center gap-2 text-gray-500">
        <span className={`w-7 h-7 rounded-lg flex items-center justify-center ${color}`}>
          <Icon className="w-3.5 h-3.5" />
        </span>
        {label}
      </span>
      <span className="font-medium text-gray-900 text-right">{value}</span>
    </div>
  );
}

function vitalEvaluation(kind: "bp" | "hr" | "spo2", value: string | number | undefined) {
  if (value === undefined || value === null || value === "") return null;
  if (kind === "bp" && typeof value === "string") {
    const [sys, dia] = value.split("/").map(Number);
    return sys >= 140 || dia >= 90
      ? { label: "Cần theo dõi", cls: "text-danger" }
      : { label: "Bình thường", cls: "text-success" };
  }
  if (kind === "hr" && typeof value === "number") {
    return value >= 60 && value <= 100
      ? { label: "Bình thường", cls: "text-success" }
      : { label: "Cần theo dõi", cls: "text-danger" };
  }
  if (kind === "spo2" && typeof value === "number") {
    return value >= 95 ? { label: "Bình thường", cls: "text-success" } : { label: "Cần theo dõi", cls: "text-danger" };
  }
  return null;
}

function OverviewTab({
  stats, nextAppointment, reviewAppointment, records, latestRecord, patient, onViewAllHistory, onOpenRecord, onReview,
}: {
  stats?: PatientStats;
  nextAppointment?: Appointment;
  reviewAppointment?: Appointment;
  records?: MedicalRecord[];
  latestRecord?: MedicalRecord;
  patient?: PatientProfile;
  onViewAllHistory: () => void;
  onOpenRecord: (id: number) => void;
  onReview: (id: number) => void;
}) {
  const bpEval = vitalEvaluation("bp", latestRecord?.blood_pressure);
  const hrEval = vitalEvaluation("hr", latestRecord?.heart_rate);
  const spo2Eval = vitalEvaluation("spo2", latestRecord?.spo2);

  return (
    <div className="space-y-6">
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <ProfileStatCard
          icon={CalendarCheck}
          label="Lượt khám hoàn tất"
          value={stats?.completed_appointments}
          tone="text-emerald-600 bg-emerald-50"
        />
        <ProfileStatCard
          icon={Pill}
          label="Đơn thuốc"
          value={stats?.prescription_count}
          tone="text-violet-600 bg-violet-50"
        />
        <ProfileStatCard
          icon={CalendarDays}
          label="Lịch sắp tới"
          value={stats?.upcoming_appointments}
          tone="text-blue-600 bg-blue-50"
        />
      </div>

      {reviewAppointment && (
        <div className="flex flex-col gap-4 rounded-2xl border border-amber-200 bg-amber-50 p-5 sm:flex-row sm:items-center">
          <span className="flex h-12 w-12 shrink-0 items-center justify-center rounded-xl bg-white text-amber-500">
            <Star className="h-6 w-6" />
          </span>
          <div className="min-w-0 flex-1">
            <p className="font-semibold text-gray-900">Bạn có một lượt khám đang chờ đánh giá</p>
            <p className="mt-1 text-sm text-gray-600">
              {reviewAppointment.doctor?.doctor_profile?.display_name ?? "Bác sĩ"}
              {reviewAppointment.specialty?.name ? ` · ${reviewAppointment.specialty.name}` : ""}
              {" · "}{format(parseISO(reviewAppointment.scheduled_at), "dd/MM/yyyy", { locale: vi })}
            </p>
          </div>
          <button
            onClick={() => onReview(reviewAppointment.id)}
            className="inline-flex shrink-0 items-center justify-center gap-2 rounded-lg bg-amber-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-amber-600"
          >
            <Star className="h-4 w-4" /> Đánh giá ngay
          </button>
        </div>
      )}

      {nextAppointment && (
        <div className="relative overflow-hidden rounded-2xl bg-gradient-to-br from-darkbg via-slate-900 to-blue-950 p-5 text-white sm:p-6">
          <div className="absolute -right-12 -top-16 h-48 w-48 rounded-full border-[24px] border-white/5" />
          <div className="relative flex flex-col gap-5 sm:flex-row sm:items-center">
            <div className="flex h-14 w-14 shrink-0 items-center justify-center rounded-2xl bg-white/10 text-emerald-300">
              <Stethoscope className="h-7 w-7" />
            </div>
            <div className="min-w-0 flex-1">
              <span className="inline-flex items-center gap-1.5 rounded-full bg-emerald-400/10 px-2.5 py-1 text-[11px] font-semibold tracking-wide text-emerald-300">
                <span className="h-1.5 w-1.5 rounded-full bg-emerald-300" /> LỊCH KHÁM SẮP TỚI
              </span>
              <p className="mt-2 font-display text-xl font-semibold">
                {nextAppointment.doctor?.specialty?.name
                  ?? nextAppointment.specialty?.name
                  ?? "Lịch khám"}
              </p>
              <p className="mt-1 text-sm text-slate-300">
                {nextAppointment.doctor?.doctor_profile?.display_name ?? "Bác sĩ"}
              </p>
              <p className="mt-3 flex flex-wrap items-center gap-x-4 gap-y-2 text-xs text-slate-300">
                <span className="inline-flex items-center gap-1.5">
                  <CalendarDays className="h-4 w-4 text-emerald-300" />
                  {format(parseISO(nextAppointment.scheduled_at), "EEEE, dd/MM/yyyy", { locale: vi })}
                </span>
                <span className="inline-flex items-center gap-1.5">
                  <Clock className="h-4 w-4 text-emerald-300" />
                  {format(parseISO(nextAppointment.scheduled_at), "HH:mm")}
                </span>
                {nextAppointment.doctor?.doctor_profile?.hospital_name && (
                  <span className="inline-flex items-center gap-1.5">
                    <MapPin className="h-4 w-4 text-emerald-300" />
                    {nextAppointment.doctor.doctor_profile.hospital_name}
                  </span>
                )}
              </p>
            </div>
            <div className="shrink-0 rounded-xl border border-white/10 bg-white/5 px-4 py-3 sm:text-right">
              <p className="text-xs text-slate-400">Thời gian còn lại</p>
              <p className="mt-1 font-semibold text-emerald-300">
                {formatDistanceToNowStrict(parseISO(nextAppointment.scheduled_at), { locale: vi, addSuffix: true })}
              </p>
            </div>
          </div>
        </div>
      )}

      <div>
        <div className="flex items-center justify-between mb-3">
          <div>
            <h2 className="font-display text-xl font-medium text-gray-900">Lịch sử khám gần đây</h2>
            <p className="mt-0.5 text-sm text-gray-500">Kết quả từ các lần khám đã lưu</p>
          </div>
          <button onClick={onViewAllHistory} className="text-sm font-medium text-primary">
            Xem tất cả →
          </button>
        </div>
        <div className="bg-white rounded-2xl border border-gray-100 divide-y divide-gray-100">
          {(records ?? []).slice(0, 3).map((r) => (
            <div key={r.id} className="flex items-center gap-4 p-4">
              <div className="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-blue-50 text-primary">
                {r.doctor?.doctor_profile?.avatar ? (
                  <img
                    src={r.doctor.doctor_profile.avatar}
                    alt={r.doctor.doctor_profile.display_name}
                    className="h-11 w-11 rounded-full object-cover"
                  />
                ) : (
                  <UserIcon className="h-5 w-5" />
                )}
              </div>
              <div className="flex-1 min-w-0">
                <p className="font-medium text-gray-900 text-sm">{r.diagnosis || r.appointment?.specialty?.name || "Kết quả khám"}</p>
                <p className="text-xs text-gray-400">
                  {r.doctor?.doctor_profile?.display_name ?? "Bác sĩ"}
                  {r.appointment?.specialty?.name ? ` · ${r.appointment.specialty.name}` : ""}
                  {" · "}{format(parseISO(r.created_at), "dd/MM/yyyy", { locale: vi })}
                </p>
              </div>
              <button
                onClick={() => onOpenRecord(r.id)}
                className="text-xs font-medium px-3 py-1.5 rounded-lg border border-gray-200 text-gray-600 shrink-0"
              >
                Xem kết quả
              </button>
            </div>
          ))}
          {(!records || records.length === 0) && (
            <p className="text-center text-gray-400 text-sm py-8">Chưa có lịch sử khám nào.</p>
          )}
        </div>
      </div>

      {latestRecord && (latestRecord.blood_pressure || latestRecord.heart_rate || latestRecord.spo2 || patient?.weight_kg) && (
        <div>
          <div className="mb-3">
            <h2 className="font-display text-xl font-medium text-gray-900">Chỉ số sức khỏe</h2>
            <p className="mt-0.5 text-sm text-gray-500">
              {latestRecord.created_at
                ? `Cập nhật từ lần khám ${format(parseISO(latestRecord.created_at), "dd/MM/yyyy", { locale: vi })}`
                : "Chỉ số ghi nhận gần nhất"}
            </p>
          </div>
          <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
            {latestRecord.blood_pressure && (
              <VitalCard label="Huyết áp" value={latestRecord.blood_pressure} unit="mmHg" evaluation={bpEval} icon={HeartPulse} />
            )}
            {latestRecord.heart_rate && (
              <VitalCard label="Nhịp tim" value={String(latestRecord.heart_rate)} unit="bpm" evaluation={hrEval} icon={Activity} />
            )}
            {latestRecord.spo2 && (
              <VitalCard label="SpO2" value={String(latestRecord.spo2)} unit="%" evaluation={spo2Eval} icon={Activity} />
            )}
            {patient?.weight_kg && (
              <VitalCard label="Cân nặng" value={String(patient.weight_kg)} unit="kg" evaluation={null} icon={Weight} />
            )}
          </div>
        </div>
      )}
    </div>
  );
}

function ProfileStatCard({
  icon: Icon, label, value, tone,
}: { icon: LucideIcon; label: string; value?: number; tone: string }) {
  return (
    <div className="flex items-center gap-3 rounded-2xl border border-gray-100 bg-white p-4">
      <span className={`flex h-11 w-11 shrink-0 items-center justify-center rounded-xl ${tone}`}>
        <Icon className="h-5 w-5" />
      </span>
      <div className="min-w-0">
        <p className="text-xs text-gray-500">{label}</p>
        <p className="mt-0.5 text-xl font-semibold text-gray-900">{value ?? "—"}</p>
      </div>
    </div>
  );
}

function VitalCard({
  label, value, unit, evaluation, icon: Icon,
}: {
  label: string;
  value: string;
  unit: string;
  evaluation: { label: string; cls: string } | null;
  icon: LucideIcon;
}) {
  return (
    <div className="bg-white rounded-xl border border-gray-100 p-4">
      <p className="text-[10px] text-gray-400 uppercase tracking-wide flex items-center gap-1">
        <Icon className="w-3 h-3" /> {label}
      </p>
      <p className="text-xl font-semibold text-gray-900 mt-1">
        {value} <span className="text-xs font-normal text-gray-400">{unit}</span>
      </p>
      {evaluation && <p className={`text-xs font-medium mt-1 ${evaluation.cls}`}>{evaluation.label}</p>}
    </div>
  );
}

function HistoryTab({ records, onOpenRecord }: { records?: MedicalRecord[]; onOpenRecord: (id: number) => void }) {
  return (
    <div>
      <div className="flex items-center justify-between mb-4">
        <div>
          <h2 className="font-display text-2xl font-medium text-gray-900">Lịch sử khám bệnh</h2>
          <p className="text-sm text-gray-500">Tất cả {records?.length ?? 0} lần khám</p>
        </div>
      </div>

      <div className="space-y-4">
        {records?.map((r) => (
          <div key={r.id} className="bg-white rounded-2xl border border-gray-100 p-5">
            <div className="flex items-start gap-4">
              <div className="w-12 h-12 rounded-full bg-gray-100 flex items-center justify-center text-gray-400 shrink-0">
                <UserIcon className="w-5 h-5" />
              </div>
              <div className="flex-1 min-w-0">
                <div className="flex items-center gap-2 flex-wrap">
                  {r.appointment?.specialty?.name && (
                    <span className="text-[11px] font-medium px-2 py-0.5 rounded-full bg-primary/10 text-primary">
                      {r.appointment.specialty.name}
                    </span>
                  )}
                  <span className="text-[11px] font-medium px-2 py-0.5 rounded-full bg-success/10 text-success flex items-center gap-1">
                    <CheckCircle2 className="w-3 h-3" /> Hoàn thành
                  </span>
                  <span className="ml-auto text-xs text-gray-400">{format(parseISO(r.created_at), "dd/MM/yyyy")}</span>
                </div>
                <p className="font-semibold text-gray-900 mt-1.5">{r.diagnosis || "Kết quả khám"}</p>
                <p className="text-xs text-gray-500">{r.doctor?.doctor_profile?.display_name}</p>
                {r.doctor?.doctor_profile?.hospital_name && (
                  <p className="flex items-center gap-1 text-xs text-gray-400 mt-1">
                    <MapPin className="w-3 h-3" /> {r.doctor.doctor_profile.hospital_name}
                  </p>
                )}
                <div className="flex items-center justify-between mt-3">
                  {typeof r.overall_rating === "number" ? (
                    <div className="flex gap-0.5 text-amber-400">
                      {Array.from({ length: 5 }).map((_, i) => (
                        <Star key={i} className={`w-4 h-4 ${i < r.overall_rating! ? "fill-current" : "text-gray-200"}`} />
                      ))}
                    </div>
                  ) : (
                    <span />
                  )}
                  <button
                    onClick={() => onOpenRecord(r.id)}
                    className="text-xs font-medium px-3 py-1.5 rounded-lg bg-primary text-white"
                  >
                    Xem kết quả
                  </button>
                </div>
              </div>
            </div>
          </div>
        ))}
        {(!records || records.length === 0) && (
          <p className="text-center text-gray-400 py-16">Chưa có lịch sử khám nào.</p>
        )}
      </div>
    </div>
  );
}

function PrescriptionsTab({ prescriptions }: { prescriptions?: Prescription[] }) {
  return (
    <div>
      <h2 className="font-display text-2xl font-medium text-gray-900">Đơn thuốc của tôi</h2>
      <p className="text-sm text-gray-500 mb-4">Tất cả đơn thuốc từ các lần khám</p>

      <div className="space-y-4">
        {prescriptions?.map((p) => (
          <div key={p.id} className="bg-white rounded-2xl border border-gray-100 p-5">
            <div className="flex items-center justify-between mb-3">
              <div>
                <p className="font-semibold text-gray-900">{p.medical_record?.doctor?.doctor_profile?.display_name}</p>
                <p className="text-xs text-gray-400">
                  Kê đơn ngày {format(parseISO(p.created_at), "dd/MM/yyyy")}
                  {p.medical_record?.appointment?.specialty?.name ? ` · ${p.medical_record.appointment.specialty.name}` : ""}
                </p>
              </div>
              <span className={`rounded-full px-2.5 py-1 text-xs font-medium ${
                p.dispensing_status === "dispensed" ? "bg-emerald-50 text-emerald-700" : "bg-amber-50 text-amber-700"
              }`}>
                {p.dispensing_status === "dispensed" ? "Đã phát thuốc" : "Đã kê · Chưa phát"}
              </span>
            </div>
            <div className="space-y-2">
              {p.prescription_items?.map((item) => (
                <div key={item.id} className="border border-gray-100 rounded-xl p-3 flex items-start gap-3">
                  <span className="w-8 h-8 rounded-lg bg-blue-50 text-primary flex items-center justify-center shrink-0">
                    <Pill className="w-4 h-4" />
                  </span>
                  <div>
                    <p className="font-medium text-gray-900 text-sm">{item.medication_name}</p>
                    <p className="text-xs text-gray-500">
                      {item.frequency_per_day
                        ? `${item.units_per_dose ?? 1} ${item.medication?.dispensing_unit ?? "đơn vị"}/lần × ${item.frequency_per_day} lần/ngày`
                        : ""}
                      {item.duration_days ? ` · ${item.duration_days} ngày` : ""}
                      {item.total_quantity ? ` · Tổng ${item.total_quantity} ${item.medication?.dispensing_unit ?? "đơn vị"}` : ""}
                    </p>
                    {item.medication?.indication && <p className="mt-1 text-xs text-gray-600">Công dụng: {item.medication.indication}</p>}
                    {item.medication?.contraindications && <p className="mt-1 text-xs text-amber-700">Chống chỉ định: {item.medication.contraindications}</p>}
                    {item.medication?.common_side_effects && <p className="mt-1 text-xs text-gray-500">Tác dụng phụ thường gặp: {item.medication.common_side_effects}</p>}
                    {item.instructions && <p className="text-xs text-gray-400 mt-0.5">{item.instructions}</p>}
                  </div>
                </div>
              ))}
            </div>
          </div>
        ))}
        {(!prescriptions || prescriptions.length === 0) && (
          <p className="text-center text-gray-400 py-16">Chưa có đơn thuốc nào.</p>
        )}
      </div>
    </div>
  );
}

function NotificationsTab({
  notifications, isLoading, error, isUpdating, onRetry, onMarkAllRead, onMarkRead,
}: {
  notifications?: AppNotification[];
  isLoading: boolean;
  error: string | null;
  isUpdating: boolean;
  onRetry: () => void;
  onMarkAllRead: () => void;
  onMarkRead: (id: number) => void;
}) {
  const unread = notifications?.filter((n) => !n.is_read).length ?? 0;
  return (
    <div>
      <div className="flex items-center justify-between mb-1">
        <div>
          <h2 className="font-display text-2xl font-medium text-gray-900">Thông báo</h2>
          <p className="text-sm text-gray-500">{unread} thông báo chưa đọc</p>
        </div>
        {unread > 0 && (
          <button
            onClick={onMarkAllRead}
            disabled={isUpdating}
            className="inline-flex items-center gap-2 rounded-lg px-3 py-2 text-sm font-medium text-primary hover:bg-primary/5 disabled:cursor-not-allowed disabled:opacity-50"
          >
            {isUpdating && <Loader2 className="h-4 w-4 animate-spin" />}
            Đánh dấu tất cả đã đọc
          </button>
        )}
      </div>

      {error && (
        <div role="alert" className="my-4 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
          <span>{error}</span>
          {notifications === undefined && (
            <button onClick={onRetry} className="font-semibold underline underline-offset-2">Thử lại</button>
          )}
        </div>
      )}

      <div className="mt-4 space-y-3">
        {isLoading && <p className="py-12 text-center text-sm text-gray-500">Đang tải thông báo...</p>}
        {!isLoading && notifications?.map((n) => {
          const type = n.type.toLowerCase();
          const NotificationIcon = type.includes("cancel")
            ? AlertTriangle
            : type.includes("result") || type.includes("medical")
              ? FileText
              : type.includes("confirm") || type.includes("appointment")
                ? CalendarDays
                : Bell;
          const iconTone = type.includes("cancel")
            ? "bg-red-50 text-red-600"
            : type.includes("result") || type.includes("medical")
              ? "bg-violet-50 text-violet-600"
              : "bg-blue-50 text-primary";

          return (
            <button
              key={n.id}
              type="button"
              onClick={() => !n.is_read && onMarkRead(n.id)}
              disabled={n.is_read || isUpdating}
              className={`flex w-full items-start gap-3 rounded-xl border p-4 text-left transition-colors ${
                n.is_read
                  ? "border-gray-100 bg-white"
                  : "border-primary/20 bg-primary/[0.04] hover:border-primary/40 hover:bg-primary/[0.07]"
              } disabled:cursor-default`}
            >
              <span className={`flex h-10 w-10 shrink-0 items-center justify-center rounded-xl ${iconTone}`}>
                <NotificationIcon className="h-5 w-5" />
              </span>
              <span className="min-w-0 flex-1">
                <span className="flex items-start justify-between gap-3">
                  <span className={`text-sm ${n.is_read ? "font-medium" : "font-semibold"} text-gray-900`}>{n.title}</span>
                  {!n.is_read && <span className="mt-1.5 h-2 w-2 shrink-0 rounded-full bg-primary" />}
                </span>
                {n.content && <span className="mt-1 block text-sm leading-5 text-gray-600">{n.content}</span>}
                <span
                  title={format(parseISO(n.created_at), "dd/MM/yyyy HH:mm", { locale: vi })}
                  className="mt-2 block text-xs text-gray-400"
                >
                  {formatDistanceToNowStrict(parseISO(n.created_at), { addSuffix: true, locale: vi })}
                </span>
              </span>
            </button>
          );
        })}
        {!isLoading && notifications?.length === 0 && (
          <div className="rounded-2xl border border-dashed border-gray-200 bg-white py-16 text-center">
            <Bell className="mx-auto mb-3 h-8 w-8 text-gray-300" />
            <p className="text-sm text-gray-500">Không có thông báo nào.</p>
          </div>
        )}
      </div>
    </div>
  );
}

function SettingsTab({ patient, onEdit }: { patient?: PatientProfile; onEdit: () => void }) {
  const [pwOpen, setPwOpen] = useState(false);
  const [currentPw, setCurrentPw] = useState("");
  const [newPw, setNewPw] = useState("");
  const [pwMsg, setPwMsg] = useState<{ type: "ok" | "error"; text: string } | null>(null);

  const changePwMutation = useMutation({
    mutationFn: async () => api.patch("/patients/me/password", { current_password: currentPw, new_password: newPw }),
    onSuccess: () => {
      setPwMsg({ type: "ok", text: "Đã đổi mật khẩu thành công." });
      setCurrentPw("");
      setNewPw("");
    },
    onError: (err: unknown) => setPwMsg({ type: "error", text: getApiErrorMessage(err, "Đổi mật khẩu thất bại.") }),
  });

  return (
    <div className="space-y-5">
      <h2 className="font-display text-2xl font-medium text-gray-900">Cài đặt tài khoản</h2>

      <div className="bg-white rounded-2xl border border-gray-100 p-5">
        <div className="flex items-center justify-between mb-4">
          <p className="font-semibold text-gray-900 flex items-center gap-2">
            <UserIcon className="w-4 h-4 text-primary" /> Thông tin cá nhân
          </p>
          <button onClick={onEdit} className="text-xs font-medium px-3 py-1.5 rounded-lg border border-gray-200 flex items-center gap-1">
            <Edit2 className="w-3 h-3" /> Chỉnh sửa
          </button>
        </div>
        <div className="divide-y divide-gray-100 text-sm">
          {[
            ["Họ và tên", patient?.full_name],
            ["Email", patient?.user?.email],
            ["Số điện thoại", patient?.user?.phone],
            ["Ngày sinh", patient?.date_of_birth ? format(parseISO(patient.date_of_birth), "dd/MM/yyyy") : "—"],
            ["Giới tính", patient?.gender ? GENDER_LABEL[patient.gender] : "—"],
            ["Địa chỉ", patient?.address || "—"],
          ].map(([label, value]) => (
            <div key={label} className="flex justify-between py-2.5">
              <span className="text-gray-400">{label}</span>
              <span className="font-medium text-gray-900">{value || "—"}</span>
            </div>
          ))}
        </div>
      </div>

      <div className="bg-white rounded-2xl border border-gray-100 p-5">
        <p className="font-semibold text-gray-900 flex items-center gap-2 mb-4">
          <Lock className="w-4 h-4 text-violet-500" /> Bảo mật &amp; Quyền riêng tư
        </p>
        <div className="divide-y divide-gray-100">
          <SettingRow title="Đổi mật khẩu" desc="Cập nhật mật khẩu định kỳ để bảo vệ tài khoản" action={<button onClick={() => setPwOpen(!pwOpen)} className="text-xs font-medium px-3 py-1.5 rounded-lg border border-gray-200">Cập nhật</button>} />
          {pwOpen && (
            <div className="py-4 space-y-3">
              {pwMsg && (
                <p className={`text-xs rounded-lg px-3 py-2 ${pwMsg.type === "ok" ? "text-success bg-success/10" : "text-danger bg-danger/10"}`}>
                  {pwMsg.text}
                </p>
              )}
              <input
                type="password"
                placeholder="Mật khẩu hiện tại"
                value={currentPw}
                onChange={(e) => setCurrentPw(e.target.value)}
                className="w-full rounded-lg border border-gray-200 px-3 py-2 text-sm"
              />
              <input
                type="password"
                placeholder="Mật khẩu mới (tối thiểu 8 ký tự)"
                value={newPw}
                onChange={(e) => setNewPw(e.target.value)}
                className="w-full rounded-lg border border-gray-200 px-3 py-2 text-sm"
              />
              <button
                onClick={() => changePwMutation.mutate()}
                disabled={changePwMutation.isPending || !currentPw || newPw.length < 8}
                className="bg-primary text-white text-sm font-medium px-4 py-2 rounded-lg disabled:opacity-50 flex items-center gap-2"
              >
                {changePwMutation.isPending && <Loader2 className="w-3.5 h-3.5 animate-spin" />}
                Lưu mật khẩu mới
              </button>
            </div>
          )}
          <SettingRow title="Xác thực 2 bước" desc="Bảo mật bổ sung qua SMS hoặc ứng dụng authenticator" action={<span className="text-xs text-gray-400 italic">Sắp ra mắt</span>} />
          <SettingRow title="Phiên đăng nhập" desc="Quản lý các thiết bị đang đăng nhập tài khoản" action={<span className="text-xs text-gray-400 italic">Sắp ra mắt</span>} />
        </div>
      </div>

      <div className="bg-white rounded-2xl border border-gray-100 p-5">
        <p className="font-semibold text-gray-900 flex items-center gap-2 mb-1">
          <Gift className="w-4 h-4 text-amber-500" /> Tuỳ chọn thông báo
        </p>
        <p className="text-xs text-gray-400 mb-3">Tính năng đang phát triển - hiện tại hệ thống luôn gửi đầy đủ thông báo quan trọng.</p>
      </div>
    </div>
  );
}

function SettingRow({ title, desc, action }: { title: string; desc: string; action: ReactNode }) {
  return (
    <div className="flex items-center justify-between gap-4 py-3.5">
      <div>
        <p className="text-sm font-medium text-gray-900">{title}</p>
        <p className="text-xs text-gray-400 mt-0.5">{desc}</p>
      </div>
      {action}
    </div>
  );
}

function EditProfileModal({
  patient, onClose, onSaved, onUpdated,
}: {
  patient: PatientProfile;
  onClose: () => void;
  onSaved: () => void;
  onUpdated: () => void;
}) {
  const [form, setForm] = useState({
    full_name: patient.full_name ?? "",
    phone: patient.user?.phone ?? "",
    date_of_birth: patient.date_of_birth?.slice(0, 10) ?? "",
    blood_type: patient.blood_type ?? "",
    address: patient.address ?? "",
    weight_kg: patient.weight_kg ?? "",
    height_cm: patient.height_cm ?? "",
    gender: patient.gender ?? "",
  });
  const [allergies, setAllergies] = useState<PatientAllergy[]>(patient.patient_allergies ?? []);
  const [emergencyContacts, setEmergencyContacts] = useState<EmergencyContact[]>(patient.emergency_contacts ?? []);
  const [error, setError] = useState<string | null>(null);
  const [listError, setListError] = useState<string | null>(null);
  const queryClient = useQueryClient();

  const saveMutation = useMutation({
    mutationFn: async () => api.patch("/patients/me", form),
    onSuccess: onSaved,
    onError: (err: unknown) => setError(getApiErrorMessage(err, "Lưu thất bại, vui lòng thử lại.")),
  });

  const allergyMutation = useMutation({
    mutationFn: async (input: { item: PatientAllergy; index: number }) => {
      const { item } = input;
      const payload = {
        allergen: item.allergen.trim(),
        reaction: item.reaction?.trim() || null,
        severity: item.severity || null,
      };
      return item.id
        ? api.patch(`/patients/me/allergies/${item.id}`, payload)
        : api.post("/patients/me/allergies", payload);
    },
    onSuccess: async (_response, input) => {
      setListError(null);
      if (!input.item.id) {
        setAllergies((items) =>
          items.map((item, index) =>
            index === input.index ? { ...item, id: _response.data.allergy.id } : item
          )
        );
      }
      await queryClient.invalidateQueries({ queryKey: ["patients", "me"] });
      onUpdated();
    },
    onError: (err: unknown) => setListError(getApiErrorMessage(err, "Không lưu được dị ứng.")),
  });

  const deleteAllergyMutation = useMutation({
    mutationFn: async (id: number) => api.delete(`/patients/me/allergies/${id}`),
    onSuccess: async (_response, id) => {
      setAllergies((items) => items.filter((item) => item.id !== id));
      setListError(null);
      await queryClient.invalidateQueries({ queryKey: ["patients", "me"] });
      onUpdated();
    },
    onError: (err: unknown) => setListError(getApiErrorMessage(err, "Không xóa được dị ứng.")),
  });

  const emergencyContactMutation = useMutation({
    mutationFn: async (input: { item: EmergencyContact; index: number }) => {
      const { item } = input;
      const payload = {
        name: item.name.trim(),
        relationship: item.relationship?.trim() || null,
        phone: item.phone.trim(),
      };
      return item.id
        ? api.patch(`/patients/me/emergency-contacts/${item.id}`, payload)
        : api.post("/patients/me/emergency-contacts", payload);
    },
    onSuccess: async (_response, input) => {
      setListError(null);
      if (!input.item.id) {
        setEmergencyContacts((items) =>
          items.map((item, index) =>
            index === input.index
              ? { ...item, id: _response.data.emergency_contact.id }
              : item
          )
        );
      }
      await queryClient.invalidateQueries({ queryKey: ["patients", "me"] });
      onUpdated();
    },
    onError: (err: unknown) => setListError(getApiErrorMessage(err, "Không lưu được người liên hệ.")),
  });

  const deleteEmergencyContactMutation = useMutation({
    mutationFn: async (id: number) => api.delete(`/patients/me/emergency-contacts/${id}`),
    onSuccess: async (_response, id) => {
      setEmergencyContacts((items) => items.filter((item) => item.id !== id));
      setListError(null);
      await queryClient.invalidateQueries({ queryKey: ["patients", "me"] });
      onUpdated();
    },
    onError: (err: unknown) => setListError(getApiErrorMessage(err, "Không xóa được người liên hệ.")),
  });

  function updateAllergy(index: number, values: Partial<PatientAllergy>) {
    setAllergies((items) => items.map((item, itemIndex) => itemIndex === index ? { ...item, ...values } : item));
  }

  function updateEmergencyContact(index: number, values: Partial<EmergencyContact>) {
    setEmergencyContacts((items) =>
      items.map((item, itemIndex) => itemIndex === index ? { ...item, ...values } : item)
    );
  }

  function removeUnsavedItem(kind: "allergy" | "contact", index: number) {
    if (kind === "allergy") {
      setAllergies((items) => items.filter((_, itemIndex) => itemIndex !== index));
    } else {
      setEmergencyContacts((items) => items.filter((_, itemIndex) => itemIndex !== index));
    }
  }

  function saveProfile() {
    setError(null);
    if (!form.full_name.trim() || form.full_name.trim().length > 150) {
      setError("Họ tên là bắt buộc và không quá 150 ký tự.");
      return;
    }
    if (form.phone && !/^0[0-9]{9,10}$/.test(form.phone.trim())) {
      setError("Số điện thoại không hợp lệ.");
      return;
    }
    if (form.date_of_birth && form.date_of_birth > new Date().toISOString().slice(0, 10)) {
      setError("Ngày sinh không thể ở trong tương lai.");
      return;
    }
    for (const [label, value] of [["Cân nặng", form.weight_kg], ["Chiều cao", form.height_cm]] as const) {
      if (value !== "" && (!Number.isFinite(Number(value)) || Number(value) <= 0 || Number(value) > 999.99)) {
        setError(`${label} phải là số lớn hơn 0 và không quá 999,99.`);
        return;
      }
    }
    if (form.address.length > 255) {
      setError("Địa chỉ không được vượt quá 255 ký tự.");
      return;
    }
    saveMutation.mutate();
  }

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
      <div className="absolute inset-0 bg-black/40" onClick={onClose} />
      <div className="relative bg-white rounded-2xl w-full max-w-lg max-h-[90vh] overflow-y-auto p-6">
        <div className="flex items-center justify-between mb-1">
          <h3 className="font-display text-xl font-medium text-gray-900">Chỉnh sửa hồ sơ</h3>
          <button onClick={onClose}>
            <X className="w-5 h-5 text-gray-400" />
          </button>
        </div>
        <p className="text-sm text-gray-500 mb-5">Cập nhật thông tin cá nhân của bạn</p>

        {error && <div className="mb-4 text-sm text-danger bg-danger/10 rounded-lg px-3 py-2">{error}</div>}

        <div className="grid sm:grid-cols-2 gap-4">
          <Field label="Họ và tên" value={form.full_name} onChange={(v) => setForm((f) => ({ ...f, full_name: v }))} />
          <Field label="Số điện thoại" value={form.phone} onChange={(v) => setForm((f) => ({ ...f, phone: v }))} />
          <Field label="Ngày sinh" type="date" value={form.date_of_birth} onChange={(v) => setForm((f) => ({ ...f, date_of_birth: v }))} />
          <div>
            <label className="block text-xs font-semibold text-gray-400 uppercase tracking-wide mb-1">Giới tính</label>
            <select
              value={form.gender}
              onChange={(e) => setForm((f) => ({ ...f, gender: e.target.value }))}
              className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
            >
              <option value="">-- Chưa chọn --</option>
              <option value="male">Nam</option>
              <option value="female">Nữ</option>
              <option value="other">Khác</option>
            </select>
          </div>
          <div>
            <label className="block text-xs font-semibold text-gray-400 uppercase tracking-wide mb-1">Nhóm máu</label>
            <select
              value={form.blood_type}
              onChange={(e) => setForm((f) => ({ ...f, blood_type: e.target.value }))}
              className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
            >
              <option value="">-- Chưa biết --</option>
              {patient.blood_type && ["A", "B", "AB", "O"].includes(patient.blood_type) && (
                <option value={patient.blood_type}>{patient.blood_type} (định dạng cũ)</option>
              )}
              {["A+", "A-", "B+", "B-", "AB+", "AB-", "O+", "O-"].map((bloodType) => (
                <option key={bloodType} value={bloodType}>{bloodType}</option>
              ))}
            </select>
          </div>
          <Field label="Cân nặng (kg)" type="number" value={String(form.weight_kg)} onChange={(v) => setForm((f) => ({ ...f, weight_kg: v }))} />
          <Field label="Chiều cao (cm)" type="number" value={String(form.height_cm)} onChange={(v) => setForm((f) => ({ ...f, height_cm: v }))} />
          <div className="sm:col-span-2">
            <Field label="Địa chỉ" value={form.address} onChange={(v) => setForm((f) => ({ ...f, address: v }))} />
          </div>
          <div className="sm:col-span-2">
            <div className="flex items-center justify-between mb-2">
              <label className="block text-xs font-semibold text-gray-400 uppercase tracking-wide">
                Dị ứng
              </label>
              <button
                type="button"
                onClick={() => setAllergies((items) => [...items, { id: 0, allergen: "", reaction: "", severity: undefined }])}
                className="inline-flex items-center gap-1 text-xs font-medium text-primary"
              >
                <Plus className="w-3.5 h-3.5" /> Thêm dị ứng
              </button>
            </div>
            {allergies.length === 0 && <p className="text-xs text-gray-400">Chưa khai báo dị ứng.</p>}
            <div className="space-y-2">
              {allergies.map((allergy, index) => (
                <div key={allergy.id || `new-allergy-${index}`} className="grid sm:grid-cols-[1fr_1fr_130px_auto] gap-2 items-center">
                  {allergy.id && (
                    <p className="text-xs text-gray-500 sm:col-span-4">
                      {allergy.verification_status === "verified" ? "Đã bác sĩ xác minh" : "Chưa xác minh"}
                      {allergy.source === "patient_reported" ? " · Bệnh nhân tự khai" : allergy.source === "legacy_record" ? " · Hồ sơ cũ" : ""}
                    </p>
                  )}
                  <input
                    value={allergy.allergen}
                    onChange={(e) => updateAllergy(index, { allergen: e.target.value })}
                    placeholder="Tên dị ứng"
                    maxLength={255}
                    disabled={Boolean(allergy.id && (allergy.source !== "patient_reported" || allergy.verification_status === "verified"))}
                    className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
                  />
                  <input
                    value={allergy.reaction ?? ""}
                    onChange={(e) => updateAllergy(index, { reaction: e.target.value })}
                    placeholder="Phản ứng (không bắt buộc)"
                    maxLength={255}
                    disabled={Boolean(allergy.id && (allergy.source !== "patient_reported" || allergy.verification_status === "verified"))}
                    className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
                  />
                  <select
                    value={allergy.severity ?? ""}
                    onChange={(e) => updateAllergy(index, { severity: (e.target.value || undefined) as PatientAllergy["severity"] })}
                    disabled={Boolean(allergy.id && (allergy.source !== "patient_reported" || allergy.verification_status === "verified"))}
                    className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
                  >
                    <option value="">Mức độ</option>
                    <option value="mild">Nhẹ</option>
                    <option value="moderate">Trung bình</option>
                    <option value="severe">Nặng</option>
                  </select>
                  {allergy.id && (allergy.source !== "patient_reported" || allergy.verification_status === "verified") ? (
                    <span className="text-xs text-gray-400">Chỉ bác sĩ cập nhật</span>
                  ) : allergy.id ? (
                    <div className="flex gap-1">
                      <button
                        type="button"
                        onClick={() => allergyMutation.mutate({ item: allergy, index })}
                        disabled={allergyMutation.isPending || !allergy.allergen.trim()}
                        className="text-xs px-2 py-2 rounded-lg bg-primary text-white disabled:opacity-50"
                      >
                        Lưu
                      </button>
                      <button
                        type="button"
                        onClick={() => {
                          if (window.confirm(`Xóa dị ứng "${allergy.allergen}"?`)) deleteAllergyMutation.mutate(allergy.id);
                        }}
                        disabled={deleteAllergyMutation.isPending}
                        aria-label={`Xóa dị ứng ${allergy.allergen}`}
                        className="p-2 text-danger"
                      >
                        <Trash2 className="w-4 h-4" />
                      </button>
                    </div>
                  ) : (
                    <div className="flex gap-1">
                      <button
                        type="button"
                        onClick={() => allergyMutation.mutate({ item: allergy, index })}
                        disabled={allergyMutation.isPending || !allergy.allergen.trim()}
                        className="text-xs px-2 py-2 rounded-lg bg-primary text-white disabled:opacity-50"
                      >
                        Thêm
                      </button>
                      <button type="button" onClick={() => removeUnsavedItem("allergy", index)} aria-label="Bỏ dị ứng mới" className="p-2 text-gray-400">
                        <X className="w-4 h-4" />
                      </button>
                    </div>
                  )}
                </div>
              ))}
            </div>
          </div>
          <div className="sm:col-span-2">
            <div className="flex items-center justify-between mb-2">
              <label className="block text-xs font-semibold text-gray-400 uppercase tracking-wide">
                Người liên hệ khẩn cấp
              </label>
              <button
                type="button"
                onClick={() => setEmergencyContacts((items) => [...items, { id: 0, name: "", relationship: "", phone: "" }])}
                className="inline-flex items-center gap-1 text-xs font-medium text-primary"
              >
                <Plus className="w-3.5 h-3.5" /> Thêm liên hệ
              </button>
            </div>
            {emergencyContacts.length === 0 && <p className="text-xs text-gray-400">Chưa thêm người liên hệ.</p>}
            <div className="space-y-2">
              {emergencyContacts.map((contact, index) => (
                <div key={contact.id || `new-contact-${index}`} className="grid sm:grid-cols-[1fr_1fr_1fr_auto] gap-2 items-center">
                  <input
                    value={contact.name}
                    onChange={(e) => updateEmergencyContact(index, { name: e.target.value })}
                    placeholder="Họ tên"
                    maxLength={150}
                    className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
                  />
                  <input
                    value={contact.relationship ?? ""}
                    onChange={(e) => updateEmergencyContact(index, { relationship: e.target.value })}
                    placeholder="Quan hệ"
                    maxLength={50}
                    className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
                  />
                  <input
                    value={contact.phone}
                    onChange={(e) => updateEmergencyContact(index, { phone: e.target.value })}
                    placeholder="Số điện thoại"
                    inputMode="tel"
                    className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
                  />
                  {contact.id ? (
                    <div className="flex gap-1">
                      <button
                        type="button"
                        onClick={() => emergencyContactMutation.mutate({ item: contact, index })}
                        disabled={emergencyContactMutation.isPending || !contact.name.trim() || !contact.phone.trim()}
                        className="text-xs px-2 py-2 rounded-lg bg-primary text-white disabled:opacity-50"
                      >
                        Lưu
                      </button>
                      <button
                        type="button"
                        onClick={() => {
                          if (window.confirm(`Xóa liên hệ "${contact.name}"?`)) deleteEmergencyContactMutation.mutate(contact.id);
                        }}
                        disabled={deleteEmergencyContactMutation.isPending}
                        aria-label={`Xóa liên hệ ${contact.name}`}
                        className="p-2 text-danger"
                      >
                        <Trash2 className="w-4 h-4" />
                      </button>
                    </div>
                  ) : (
                    <div className="flex gap-1">
                      <button
                        type="button"
                        onClick={() => emergencyContactMutation.mutate({ item: contact, index })}
                        disabled={emergencyContactMutation.isPending || !contact.name.trim() || !contact.phone.trim()}
                        className="text-xs px-2 py-2 rounded-lg bg-primary text-white disabled:opacity-50"
                      >
                        Thêm
                      </button>
                      <button type="button" onClick={() => removeUnsavedItem("contact", index)} aria-label="Bỏ liên hệ mới" className="p-2 text-gray-400">
                        <X className="w-4 h-4" />
                      </button>
                    </div>
                  )}
                </div>
              ))}
            </div>
          </div>
          {listError && (
            <div className="sm:col-span-2 text-sm text-danger bg-danger/10 rounded-lg px-3 py-2">
              {listError}
            </div>
          )}
        </div>

        <div className="flex items-center justify-end gap-3 mt-6">
          <button onClick={onClose} className="px-4 py-2.5 rounded-lg border border-gray-200 text-sm font-medium text-gray-600">
            Huỷ
          </button>
          <button
            onClick={saveProfile}
            disabled={saveMutation.isPending}
            className="px-4 py-2.5 rounded-lg bg-primary text-white text-sm font-medium flex items-center gap-2 disabled:opacity-60"
          >
            {saveMutation.isPending && <Loader2 className="w-4 h-4 animate-spin" />}
            Lưu thay đổi
          </button>
        </div>
      </div>
    </div>
  );
}

function Field({ label, value, onChange, type = "text" }: { label: string; value: string; onChange: (v: string) => void; type?: string }) {
  return (
    <div>
      <label className="block text-xs font-semibold text-gray-400 uppercase tracking-wide mb-1">{label}</label>
      <input
        type={type}
        value={value}
        onChange={(e) => onChange(e.target.value)}
        className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
      />
    </div>
  );
}

function RecordDetailModal({ recordId, onClose }: { recordId: number; onClose: () => void }) {
  const { data: record, isLoading } = useQuery({
    queryKey: ["medical-records", recordId],
    queryFn: async () => (await api.get<{ medical_record: MedicalRecord }>(`/medical-records/${recordId}`)).data.medical_record,
  });

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
      <div className="absolute inset-0 bg-black/40" onClick={onClose} />
      <div className="relative bg-white rounded-2xl w-full max-w-lg max-h-[90vh] overflow-y-auto">
        <div className="bg-gradient-to-br from-rose-50 to-white p-5 sticky top-0 border-b border-gray-100">
          <button onClick={onClose} className="absolute top-4 right-4 w-8 h-8 rounded-full bg-white flex items-center justify-center shadow">
            <X className="w-4 h-4" />
          </button>
          {record && (
            <>
              {record.appointment?.specialty?.name && (
                <span className="text-[11px] font-medium px-2 py-0.5 rounded-full bg-rose-100 text-rose-600">
                  {record.appointment.specialty.name}
                </span>
              )}
              <p className="font-display text-lg font-medium text-gray-900 mt-2">{record.diagnosis || "Kết quả khám"}</p>
              <p className="text-xs text-gray-500 mt-0.5">
                {record.doctor?.doctor_profile?.display_name} · {format(parseISO(record.created_at), "dd/MM/yyyy")}
              </p>
            </>
          )}
        </div>

        {isLoading && (
          <div className="p-6 space-y-3">
            <div className="skeleton h-6 w-1/2" />
            <div className="skeleton h-20 w-full" />
          </div>
        )}

        {record && (
          <div className="p-5 space-y-5">
            {record.diagnosis && (
              <div className="bg-success/10 rounded-xl p-4 flex items-start gap-2">
                <CheckCircle2 className="w-4 h-4 text-success mt-0.5 shrink-0" />
                <div>
                  <p className="text-[11px] text-success uppercase tracking-wide font-semibold">Chẩn đoán</p>
                  <p className="text-sm font-medium text-gray-900 mt-0.5">{record.diagnosis}</p>
                </div>
              </div>
            )}

            {record.clinical_notes && (
              <div>
                <p className="font-semibold text-gray-900 mb-1.5">Nhận xét của bác sĩ</p>
                <p className="text-sm text-gray-600 leading-relaxed">{record.clinical_notes}</p>
              </div>
            )}

            {(record.blood_pressure || record.heart_rate || record.spo2 || record.weight_at_visit) && (
              <div>
                <p className="font-semibold text-gray-900 mb-2">Chỉ số sinh hiệu</p>
                <div className="grid grid-cols-2 gap-3">
                  {record.blood_pressure && <MiniVital label="Huyết áp" value={record.blood_pressure} unit="mmHg" warn={vitalEvaluation("bp", record.blood_pressure)?.label === "Cần theo dõi"} />}
                  {record.heart_rate && <MiniVital label="Nhịp tim" value={String(record.heart_rate)} unit="bpm" warn={false} />}
                  {record.spo2 && <MiniVital label="SpO2" value={String(record.spo2)} unit="%" warn={false} />}
                  {record.weight_at_visit && <MiniVital label="Cân nặng" value={String(record.weight_at_visit)} unit="kg" warn={false} />}
                </div>
              </div>
            )}

            {record.medical_record_lab_results && record.medical_record_lab_results.length > 0 && (
              <div>
                <p className="font-semibold text-gray-900 mb-2">Kết quả xét nghiệm</p>
                <div className="border border-gray-100 rounded-xl overflow-hidden">
                  <table className="w-full text-sm">
                    <thead className="bg-gray-50 text-gray-400 text-[11px] uppercase">
                      <tr>
                        <th className="text-left px-3 py-2">Chỉ số</th>
                        <th className="text-left px-3 py-2">Kết quả</th>
                        <th className="text-left px-3 py-2">Tham chiếu</th>
                        <th className="text-left px-3 py-2">Đánh giá</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-gray-100">
                      {record.medical_record_lab_results.map((lab) => (
                        <tr key={lab.id}>
                          <td className="px-3 py-2 text-gray-700">{lab.test_name}</td>
                          <td className={`px-3 py-2 font-medium ${lab.evaluation === "high" ? "text-danger" : lab.evaluation === "low" ? "text-amber-500" : "text-gray-900"}`}>
                            {lab.result_value}
                          </td>
                          <td className="px-3 py-2 text-gray-400">{lab.reference_range}</td>
                          <td className="px-3 py-2">
                            <span className={`text-[11px] px-2 py-0.5 rounded-full ${lab.evaluation === "normal" ? "bg-success/10 text-success" : "bg-danger/10 text-danger"}`}>
                              {lab.evaluation === "normal" ? "BT" : lab.evaluation === "high" ? "↑ Cao" : "↓ Thấp"}
                            </span>
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              </div>
            )}

            {record.prescriptions && record.prescriptions.length > 0 && (
              <div>
                <p className="font-semibold text-gray-900 mb-2">Đơn thuốc</p>
                <div className="space-y-2">
                  {record.prescriptions.flatMap((p) => p.prescription_items ?? []).map((item) => (
                    <div key={item.id} className="border border-gray-100 rounded-xl p-3 flex items-start gap-3">
                      <span className="w-8 h-8 rounded-lg bg-blue-50 text-primary flex items-center justify-center shrink-0">
                        <Pill className="w-4 h-4" />
                      </span>
                      <div>
                        <p className="font-medium text-gray-900 text-sm">{item.medication_name}</p>
                        <p className="text-xs text-gray-500">
                          {item.frequency_per_day
                            ? `${item.units_per_dose ?? 1} ${item.medication?.dispensing_unit ?? "đơn vị"}/lần × ${item.frequency_per_day} lần/ngày`
                            : ""}
                          {item.duration_days ? ` · ${item.duration_days} ngày` : ""}
                          {item.total_quantity ? ` · Tổng ${item.total_quantity} ${item.medication?.dispensing_unit ?? "đơn vị"}` : ""}
                        </p>
                        {item.medication?.indication && <p className="mt-1 text-xs text-gray-600">Công dụng: {item.medication.indication}</p>}
                        {item.medication?.contraindications && <p className="mt-1 text-xs text-amber-700">Chống chỉ định: {item.medication.contraindications}</p>}
                        {item.medication?.common_side_effects && <p className="mt-1 text-xs text-gray-500">Tác dụng phụ thường gặp: {item.medication.common_side_effects}</p>}
                        {item.instructions && <p className="text-xs text-gray-400 mt-0.5">{item.instructions}</p>}
                      </div>
                    </div>
                  ))}
                </div>
              </div>
            )}

            {(record.advice_note || record.follow_up_note) && (
              <div className="grid sm:grid-cols-2 gap-3">
                {record.advice_note && (
                  <div className="bg-amber-50 rounded-xl p-3">
                    <p className="text-[11px] text-amber-600 uppercase tracking-wide font-semibold mb-1">Lưu ý</p>
                    <p className="text-sm text-gray-700">{record.advice_note}</p>
                  </div>
                )}
                {record.follow_up_note && (
                  <div className="bg-blue-50 rounded-xl p-3">
                    <p className="text-[11px] text-primary uppercase tracking-wide font-semibold mb-1">Tái khám</p>
                    <p className="text-sm text-gray-700">{record.follow_up_note}</p>
                  </div>
                )}
              </div>
            )}
          </div>
        )}
      </div>
    </div>
  );
}

function MiniVital({ label, value, unit, warn }: { label: string; value: string; unit: string; warn: boolean }) {
  return (
    <div className={`rounded-xl p-3 ${warn ? "bg-danger/5" : "bg-gray-50"}`}>
      <p className="text-[10px] text-gray-400 uppercase tracking-wide">{label}</p>
      <p className={`text-lg font-semibold mt-0.5 ${warn ? "text-danger" : "text-gray-900"}`}>
        {value} <span className="text-xs font-normal text-gray-400">{unit}</span>
      </p>
    </div>
  );
}