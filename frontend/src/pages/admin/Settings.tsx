import { useState, useEffect } from "react";
import { useQuery, useMutation, useQueryClient } from "@tanstack/react-query";
import { format, parseISO } from "date-fns";
import { Loader2 } from "lucide-react";
import { api } from "../../services/api";
import type { ClinicSettings, PermissionRole, AuditLog } from "../../types";

type Tab = "general" | "clinic" | "permissions" | "logs";

export default function AdminSettings() {
  const [tab, setTab] = useState<Tab>("general");

  return (
    <div>
      <div className="flex gap-2 mb-5 flex-wrap">
        {[
          ["general", "Cài đặt chung"],
          ["clinic", "Thông tin phòng khám"],
          ["permissions", "Phân quyền"],
          ["logs", "Nhật ký hệ thống"],
        ].map(([k, l]) => (
          <button
            key={k}
            onClick={() => setTab(k as Tab)}
            className={`text-sm font-medium px-4 py-2 rounded-lg ${tab === k ? "bg-primary text-white" : "bg-white border border-gray-200 text-gray-600"}`}
          >
            {l}
          </button>
        ))}
      </div>

      {tab === "general" && <GeneralSettingsTab />}
      {tab === "clinic" && <ClinicInfoTab />}
      {tab === "permissions" && <PermissionsTab />}
      {tab === "logs" && <AuditLogsTab />}
    </div>
  );
}

function useSettings() {
  const queryClient = useQueryClient();
  const { data, isLoading } = useQuery({
    queryKey: ["admin", "settings"],
    queryFn: async () => (await api.get<{ settings: ClinicSettings }>("/admin/settings")).data.settings,
  });

  const saveMutation = useMutation({
    mutationFn: async (payload: Partial<ClinicSettings>) => api.patch("/admin/settings", payload),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ["admin", "settings"] }),
  });

  return { data, isLoading, saveMutation };
}

function GeneralSettingsTab() {
  const { data, isLoading, saveMutation } = useSettings();
  const [form, setForm] = useState<Partial<ClinicSettings>>({});
  const [saved, setSaved] = useState(false);

  useEffect(() => {
    if (data) setForm(data);
  }, [data]);

  function handleSave() {
    saveMutation.mutate(form, { onSuccess: () => setSaved(true) });
  }

  if (isLoading || !form) return <div className="skeleton h-64 w-full rounded-2xl" />;

  return (
    <div className="bg-white rounded-2xl border border-gray-100 p-5 max-w-2xl space-y-6">
      {saved && <p className="text-sm text-success bg-success/10 rounded-lg px-3 py-2">Đã lưu cài đặt.</p>}

      <div>
        <p className="text-xs font-semibold text-gray-400 uppercase tracking-wide mb-3">Cài đặt hoạt động</p>
        <div className="grid sm:grid-cols-2 gap-4">
          <Field label="Giờ mở cửa" type="time" value={form.opening_time?.slice(0, 5) ?? ""} onChange={(v) => setForm((f) => ({ ...f, opening_time: v }))} />
          <Field label="Giờ đóng cửa" type="time" value={form.closing_time?.slice(0, 5) ?? ""} onChange={(v) => setForm((f) => ({ ...f, closing_time: v }))} />
          <Field
            label="Số bệnh nhân tối đa / ngày"
            type="number"
            value={String(form.max_patients_per_day ?? "")}
            onChange={(v) => setForm((f) => ({ ...f, max_patients_per_day: Number(v) }))}
          />
          <div>
            <label className="block text-xs font-semibold text-gray-400 uppercase tracking-wide mb-1">Thời gian khám mặc định (phút)</label>
            <select
              value={form.default_slot_duration_minutes ?? 30}
              onChange={(e) => setForm((f) => ({ ...f, default_slot_duration_minutes: Number(e.target.value) }))}
              className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
            >
              {[15, 20, 30, 45, 60].map((m) => (
                <option key={m} value={m}>{m} phút</option>
              ))}
            </select>
          </div>
        </div>
      </div>

      <div>
        <p className="text-xs font-semibold text-gray-400 uppercase tracking-wide mb-3">Đặt lịch trực tuyến</p>
        <div className="space-y-1">
          <Toggle label="Cho phép bệnh nhân đặt lịch trực tuyến" checked={!!form.allow_online_booking} onChange={(v) => setForm((f) => ({ ...f, allow_online_booking: v }))} />
          <Toggle label="Yêu cầu admin xác nhận lịch đặt" checked={!!form.require_admin_approval} onChange={(v) => setForm((f) => ({ ...f, require_admin_approval: v }))} />
          <Toggle label="Gửi email xác nhận tự động" checked={!!form.auto_email_confirmation} onChange={(v) => setForm((f) => ({ ...f, auto_email_confirmation: v }))} />
          <p className="text-xs text-gray-500">Nhắc lịch qua SMS chưa khả dụng vì phòng khám chưa kết nối nhà cung cấp SMS.</p>
        </div>
      </div>

      <button
        onClick={handleSave}
        disabled={saveMutation.isPending}
        className="flex items-center gap-2 bg-primary text-white text-sm font-medium px-5 py-2.5 rounded-lg disabled:opacity-60"
      >
        {saveMutation.isPending && <Loader2 className="w-4 h-4 animate-spin" />}
        Lưu thay đổi
      </button>
    </div>
  );
}

function ClinicInfoTab() {
  const { data, isLoading, saveMutation } = useSettings();
  const [form, setForm] = useState<Partial<ClinicSettings>>({});
  const [saved, setSaved] = useState(false);

  useEffect(() => {
    if (data) setForm(data);
  }, [data]);

  if (isLoading) return <div className="skeleton h-64 w-full rounded-2xl" />;

  return (
    <div className="bg-white rounded-2xl border border-gray-100 p-5 max-w-2xl space-y-4">
      {saved && <p className="text-sm text-success bg-success/10 rounded-lg px-3 py-2">Đã lưu thông tin phòng khám.</p>}
      <Field label="Tên phòng khám" value={form.clinic_name ?? ""} onChange={(v) => setForm((f) => ({ ...f, clinic_name: v }))} />
      <Field label="Địa chỉ" value={form.clinic_address ?? ""} onChange={(v) => setForm((f) => ({ ...f, clinic_address: v }))} />
      <div className="grid sm:grid-cols-2 gap-4">
        <Field label="Số điện thoại" value={form.clinic_phone ?? ""} onChange={(v) => setForm((f) => ({ ...f, clinic_phone: v }))} />
        <Field label="Email liên hệ" value={form.clinic_email ?? ""} onChange={(v) => setForm((f) => ({ ...f, clinic_email: v }))} />
      </div>
      <button
        onClick={() => saveMutation.mutate(form, { onSuccess: () => setSaved(true) })}
        disabled={saveMutation.isPending}
        className="flex items-center gap-2 bg-primary text-white text-sm font-medium px-5 py-2.5 rounded-lg disabled:opacity-60"
      >
        {saveMutation.isPending && <Loader2 className="w-4 h-4 animate-spin" />}
        Lưu thay đổi
      </button>
    </div>
  );
}

function PermissionsTab() {
  const { data, isLoading } = useQuery({
    queryKey: ["admin", "settings", "permissions"],
    queryFn: async () => (await api.get<{ roles: PermissionRole[] }>("/admin/settings/permissions")).data.roles,
  });

  return (
    <div className="space-y-3 max-w-2xl">
      <p className="text-sm text-gray-500">
        Số lượng tài khoản thật theo từng vai trò. Tạo vai trò tùy chỉnh mới chưa được hỗ trợ trong bản demo này.
      </p>
      {isLoading && <div className="skeleton h-40 w-full rounded-2xl" />}
      {data?.map((r) => (
        <div key={r.key} className="bg-white rounded-2xl border border-gray-100 p-4 flex items-center justify-between gap-3">
          <div>
            <p className="font-semibold text-gray-900">{r.label}</p>
            <p className="text-sm text-gray-500">{r.description}</p>
          </div>
          <span className="text-2xl font-bold text-primary shrink-0">{r.count}</span>
        </div>
      ))}
    </div>
  );
}

function AuditLogsTab() {
  const { data, isLoading } = useQuery({
    queryKey: ["admin", "settings", "audit-logs"],
    queryFn: async () => (await api.get<{ logs: AuditLog[] }>("/admin/settings/audit-logs")).data.logs,
  });

  const ACTION_LABEL: Record<string, string> = {
    create_doctor: "Thêm bác sĩ mới",
    deactivate_doctor: "Vô hiệu hóa bác sĩ",
    cancel_appointment: "Hủy lịch hẹn",
    approve_schedule: "Duyệt ca làm việc",
    update_clinic_settings: "Cập nhật cài đặt hệ thống",
  };

  return (
    <div className="bg-white rounded-2xl border border-gray-100 divide-y divide-gray-100">
      {isLoading && <div className="p-5"><div className="skeleton h-40 w-full" /></div>}
      {data?.map((log) => (
        <div key={log.id} className="p-4 flex items-center justify-between gap-3">
          <div>
            <p className="text-sm font-medium text-gray-900">{ACTION_LABEL[log.action] ?? log.action}</p>
            <p className="text-xs text-gray-400">
              {log.user?.email ?? log.user?.phone ?? `User #${log.user_id}`}
              {log.entity_type ? ` · ${log.entity_type} #${log.entity_id}` : ""}
            </p>
          </div>
          <span className="text-xs text-gray-400 shrink-0">{format(parseISO(log.created_at), "dd/MM/yyyy HH:mm")}</span>
        </div>
      ))}
      {!isLoading && (!data || data.length === 0) && (
        <p className="text-center text-gray-400 text-sm py-10">Chưa có hoạt động nào được ghi lại.</p>
      )}
    </div>
  );
}

function Field({ label, value, onChange, type = "text" }: { label: string; value: string; onChange: (v: string) => void; type?: string }) {
  return (
    <div>
      <label className="block text-xs font-semibold text-gray-400 uppercase tracking-wide mb-1">{label}</label>
      <input type={type} value={value} onChange={(e) => onChange(e.target.value)} className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm" />
    </div>
  );
}

function Toggle({ label, checked, onChange }: { label: string; checked: boolean; onChange: (v: boolean) => void }) {
  return (
    <div className="flex items-center justify-between py-2">
      <span className="text-sm text-gray-700">{label}</span>
      <button
        onClick={() => onChange(!checked)}
        className={`w-10 h-6 rounded-full relative transition-colors ${checked ? "bg-primary" : "bg-gray-200"}`}
      >
        <span className={`absolute top-0.5 w-5 h-5 rounded-full bg-white transition-transform ${checked ? "translate-x-4" : "translate-x-0.5"}`} />
      </button>
    </div>
  );
}