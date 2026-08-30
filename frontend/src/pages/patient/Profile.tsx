import { useState, useMemo, type ReactNode } from "react";
import { useQuery, useMutation, useQueryClient } from "@tanstack/react-query";
import { useNavigate } from "react-router-dom";
import { format, parseISO } from "date-fns";
import { vi } from "date-fns/locale";
import {
  CalendarDays, FileText, Pill, Activity, HeartPulse, Droplet, Weight, Ruler,
  ShieldAlert, Edit2, X, Star, MapPin, Clock, Bell, Settings, LogOut,
  CheckCircle2, AlertTriangle, Loader2, User as UserIcon, Lock, Gift,
} from "lucide-react";
import { api } from "../../services/api";
import { useAuth } from "../../hooks/useAuth";
import PublicNavbar from "../../components/PublicNavbar";
import type {
  PatientProfile, PatientStats, MedicalRecord, Prescription, AppNotification, Appointment,
} from "../../types";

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

type Tab = "overview" | "history" | "prescriptions" | "notifications" | "settings";

const TABS: { key: Tab; label: string; icon: any }[] = [
  { key: "overview", label: "Tổng quan", icon: Activity },
  { key: "history", label: "Lịch sử khám", icon: FileText },
  { key: "prescriptions", label: "Đơn thuốc", icon: Pill },
  { key: "notifications", label: "Thông báo", icon: Bell },
  { key: "settings", label: "Cài đặt", icon: Settings },
];

const GENDER_LABEL: Record<string, string> = { male: "Nam", female: "Nữ", other: "Khác" };

export default function ProfilePage() {
  const { logout } = useAuth();
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const [tab, setTab] = useState<Tab>("overview");
  const [editOpen, setEditOpen] = useState(false);
  const [detailRecordId, setDetailRecordId] = useState<number | null>(null);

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

  const { data: prescriptions } = useQuery({
    queryKey: ["prescriptions", "mine"],
    queryFn: async () => (await api.get<{ prescriptions: Prescription[] }>("/patients/me/prescriptions")).data.prescriptions,
    enabled: tab === "prescriptions",
  });

  const { data: notifications } = useQuery({
    queryKey: ["notifications", "mine"],
    queryFn: async () => (await api.get<{ notifications: AppNotification[] }>("/notifications")).data.notifications,
    enabled: tab === "notifications",
  });

  const markAllReadMutation = useMutation({
    mutationFn: async () => api.patch("/notifications/mark-all-read"),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ["notifications", "mine"] }),
  });

  const patient = me?.patient;
  const stats = me?.stats;
  const nextAppointment = upcomingAppointments?.[0];
  const latestRecord = records?.[0];
  const unreadCount = notifications?.filter((n) => !n.is_read).length ?? 0;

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
          <div className="bg-white rounded-2xl border border-gray-100 overflow-hidden">
            <div className="h-20 bg-gradient-to-br from-darkbg to-blue-950 relative overflow-hidden">
              <div className="absolute -right-6 -top-6 w-24 h-24 rounded-full bg-white/5" />
            </div>
            <div className="px-5 pb-5 -mt-9">
              <div className="w-16 h-16 rounded-full bg-primary text-white flex items-center justify-center text-2xl font-semibold border-4 border-white">
                {patient?.full_name?.charAt(0) ?? "?"}
              </div>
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
              nextAppointment={nextAppointment}
              records={records}
              latestRecord={latestRecord}
              patient={patient}
              onViewAllHistory={() => setTab("history")}
              onOpenRecord={(id) => setDetailRecordId(id)}
            />
          )}
          {tab === "history" && <HistoryTab records={records} onOpenRecord={(id) => setDetailRecordId(id)} />}
          {tab === "prescriptions" && <PrescriptionsTab prescriptions={prescriptions} />}
          {tab === "notifications" && (
            <NotificationsTab notifications={notifications} onMarkAllRead={() => markAllReadMutation.mutate()} />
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
        />
      )}

      {detailRecordId && <RecordDetailModal recordId={detailRecordId} onClose={() => setDetailRecordId(null)} />}
    </div>
  );
}

function HealthRow({ icon: Icon, color, label, value }: { icon: any; color: string; label: string; value: string }) {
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
  nextAppointment, records, latestRecord, patient, onViewAllHistory, onOpenRecord,
}: {
  nextAppointment?: Appointment;
  records?: MedicalRecord[];
  latestRecord?: MedicalRecord;
  patient?: PatientProfile;
  onViewAllHistory: () => void;
  onOpenRecord: (id: number) => void;
}) {
  const bpEval = vitalEvaluation("bp", latestRecord?.blood_pressure);
  const hrEval = vitalEvaluation("hr", latestRecord?.heart_rate);
  const spo2Eval = vitalEvaluation("spo2", latestRecord?.spo2);

  return (
    <div className="space-y-6">
      {nextAppointment && (
        <div className="bg-darkbg rounded-2xl p-5 flex items-center gap-4">
          <div className="w-14 h-14 rounded-full bg-white/10 flex items-center justify-center text-white shrink-0">
            <UserIcon className="w-6 h-6" />
          </div>
          <div className="flex-1 min-w-0">
            <span className="text-[11px] font-medium text-emerald-300 bg-emerald-500/10 rounded-full px-2 py-0.5">
              ● SẮP TỚI
            </span>
            <p className="font-display text-lg font-medium text-white mt-1.5">
              {nextAppointment.specialty?.name ?? "Lịch tái khám"}
            </p>
            <p className="text-sm text-gray-300">{nextAppointment.doctor?.doctor_profile?.display_name}</p>
            <p className="flex items-center gap-3 text-xs text-gray-400 mt-1">
              <span className="flex items-center gap-1">
                <CalendarDays className="w-3.5 h-3.5" /> {format(parseISO(nextAppointment.scheduled_at), "dd/MM/yyyy")}
              </span>
              <span className="flex items-center gap-1">
                <Clock className="w-3.5 h-3.5" /> {format(parseISO(nextAppointment.scheduled_at), "HH:mm")}
              </span>
              {nextAppointment.doctor?.doctor_profile?.hospital_name && (
                <span className="flex items-center gap-1">
                  <MapPin className="w-3.5 h-3.5" /> {nextAppointment.doctor.doctor_profile.hospital_name}
                </span>
              )}
            </p>
          </div>
        </div>
      )}

      <div>
        <div className="flex items-center justify-between mb-3">
          <h2 className="font-display text-xl font-medium text-gray-900">Lịch sử khám gần đây</h2>
          <button onClick={onViewAllHistory} className="text-sm font-medium text-primary">
            Xem tất cả →
          </button>
        </div>
        <div className="bg-white rounded-2xl border border-gray-100 divide-y divide-gray-100">
          {(records ?? []).slice(0, 3).map((r) => (
            <div key={r.id} className="flex items-center gap-4 p-4">
              <div className="w-11 h-11 rounded-full bg-gray-100 flex items-center justify-center text-gray-400 shrink-0">
                <UserIcon className="w-5 h-5" />
              </div>
              <div className="flex-1 min-w-0">
                <p className="font-medium text-gray-900 text-sm">{r.diagnosis || r.appointment?.specialty?.name || "Kết quả khám"}</p>
                <p className="text-xs text-gray-400">
                  {r.doctor?.doctor_profile?.display_name} · {format(parseISO(r.created_at), "dd/MM/yyyy")}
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
          <h2 className="font-display text-xl font-medium text-gray-900 mb-3">Chỉ số sức khỏe theo dõi</h2>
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

function VitalCard({ label, value, unit, evaluation, icon: Icon }: any) {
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
                      {item.frequency_per_day ? `${item.frequency_per_day} lần/ngày` : ""}
                      {item.duration_days ? ` · ${item.duration_days} ngày` : ""}
                    </p>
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
  notifications, onMarkAllRead,
}: {
  notifications?: AppNotification[];
  onMarkAllRead: () => void;
}) {
  const unread = notifications?.filter((n) => !n.is_read).length ?? 0;
  return (
    <div>
      <div className="flex items-center justify-between mb-1">
        <h2 className="font-display text-2xl font-medium text-gray-900">Thông báo</h2>
        {unread > 0 && (
          <button onClick={onMarkAllRead} className="text-sm font-medium text-primary">
            Đánh dấu tất cả đã đọc
          </button>
        )}
      </div>
      <p className="text-sm text-gray-500 mb-4">{unread} thông báo chưa đọc</p>

      <div className="space-y-3">
        {notifications?.map((n) => (
          <div
            key={n.id}
            className={`flex items-start gap-3 p-4 rounded-xl border ${
              n.is_read ? "border-gray-100 bg-white" : "border-primary/20 bg-primary/5"
            }`}
          >
            <span className="w-9 h-9 rounded-lg bg-blue-50 text-primary flex items-center justify-center shrink-0">
              {n.type.includes("cancel") ? <AlertTriangle className="w-4 h-4" /> : <Bell className="w-4 h-4" />}
            </span>
            <div className="flex-1">
              <p className="text-sm font-medium text-gray-900">{n.title}</p>
              {n.content && <p className="text-xs text-gray-500 mt-0.5">{n.content}</p>}
              <p className="text-xs text-gray-400 mt-1">{format(parseISO(n.created_at), "dd/MM/yyyy HH:mm")}</p>
            </div>
            {!n.is_read && <span className="w-2 h-2 rounded-full bg-primary mt-1.5 shrink-0" />}
          </div>
        ))}
        {(!notifications || notifications.length === 0) && (
          <p className="text-center text-gray-400 py-16">Không có thông báo nào.</p>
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
    onError: (err: any) => setPwMsg({ type: "error", text: err?.response?.data?.error ?? "Đổi mật khẩu thất bại." }),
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
  patient, onClose, onSaved,
}: {
  patient: PatientProfile;
  onClose: () => void;
  onSaved: () => void;
}) {
  const [form, setForm] = useState({
    full_name: patient.full_name ?? "",
    phone: patient.user?.phone ?? "",
    date_of_birth: patient.date_of_birth?.slice(0, 10) ?? "",
    blood_type: patient.blood_type ?? "",
    address: patient.address ?? "",
    weight_kg: patient.weight_kg ?? "",
    height_cm: patient.height_cm ?? "",
    allergies: patient.patient_allergies?.map((a) => a.allergen).join(", ") ?? "",
  });
  const [error, setError] = useState<string | null>(null);

  const saveMutation = useMutation({
    mutationFn: async () => api.patch("/patients/me", form),
    onSuccess: onSaved,
    onError: (err: any) => setError(err?.response?.data?.error ?? "Lưu thất bại, vui lòng thử lại."),
  });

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
            <label className="block text-xs font-semibold text-gray-400 uppercase tracking-wide mb-1">Nhóm máu</label>
            <select
              value={form.blood_type}
              onChange={(e) => setForm((f) => ({ ...f, blood_type: e.target.value }))}
              className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
            >
              <option value="">-- Chưa biết --</option>
              {["A", "B", "AB", "O"].map((b) => (
                <option key={b} value={b}>{b}+</option>
              ))}
            </select>
          </div>
          <Field label="Cân nặng (kg)" type="number" value={String(form.weight_kg)} onChange={(v) => setForm((f) => ({ ...f, weight_kg: v }))} />
          <Field label="Chiều cao (cm)" type="number" value={String(form.height_cm)} onChange={(v) => setForm((f) => ({ ...f, height_cm: v }))} />
          <div className="sm:col-span-2">
            <Field label="Địa chỉ" value={form.address} onChange={(v) => setForm((f) => ({ ...f, address: v }))} />
          </div>
          <div className="sm:col-span-2">
            <label className="block text-xs font-semibold text-gray-400 uppercase tracking-wide mb-1">
              Dị ứng (phân cách bởi dấu phẩy)
            </label>
            <textarea
              rows={2}
              value={form.allergies}
              onChange={(e) => setForm((f) => ({ ...f, allergies: e.target.value }))}
              className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
            />
          </div>
        </div>

        <div className="flex items-center justify-end gap-3 mt-6">
          <button onClick={onClose} className="px-4 py-2.5 rounded-lg border border-gray-200 text-sm font-medium text-gray-600">
            Huỷ
          </button>
          <button
            onClick={() => saveMutation.mutate()}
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
                          {item.frequency_per_day ? `${item.frequency_per_day} viên/ngày` : ""}
                          {item.duration_days ? ` · ${item.duration_days} ngày` : ""}
                        </p>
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