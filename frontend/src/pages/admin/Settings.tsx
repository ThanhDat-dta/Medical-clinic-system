import { useState, type FormEvent } from "react";
import { useQuery, useMutation, useQueryClient } from "@tanstack/react-query";
import { format, parseISO } from "date-fns";
import { Loader2 } from "lucide-react";
import { api } from "../../services/api";
import type { ClinicSettings, PermissionRole, AuditLog } from "../../types";
import { getApiErrorMessage } from "../../utils/apiError";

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
  const query = useQuery({
    queryKey: ["admin", "settings"],
    queryFn: async () => (await api.get<{ settings: ClinicSettings }>("/admin/settings")).data.settings,
  });

  const saveMutation = useMutation({
    mutationFn: async (payload: Partial<ClinicSettings>) => api.patch("/admin/settings", payload),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ["admin", "settings"] }),
  });

  return { ...query, saveMutation };
}

function GeneralSettingsTab() {
  const { data, isLoading, isError, error, refetch, saveMutation } = useSettings();
  const [form, setForm] = useState<Partial<ClinicSettings>>({});
  const [saved, setSaved] = useState(false);
  const currentForm = { ...data, ...form };

  function updateForm(values: Partial<ClinicSettings>) {
    setForm((current) => ({ ...current, ...values }));
    setSaved(false);
  }

  function handleSave(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const opening = currentForm.opening_time?.slice(0, 5) ?? "";
    const closing = currentForm.closing_time?.slice(0, 5) ?? "";
    if (!opening || !closing || opening >= closing || Object.keys(form).length === 0) return;
    saveMutation.mutate(form, { onSuccess: () => setSaved(true) });
  }

  if (isLoading) return <div role="status" className="skeleton h-64 w-full rounded-2xl" />;
  if (isError || !data) return (
    <div role="alert" className="max-w-2xl rounded-lg bg-danger/10 px-4 py-3 text-sm text-danger">
      {getApiErrorMessage(error, "Không thể tải cài đặt phòng khám.")}
      <button type="button" onClick={() => void refetch()} className="ml-2 underline">Thử lại</button>
    </div>
  );

  return (
    <form onSubmit={handleSave} className="bg-white rounded-2xl border border-gray-100 p-5 max-w-2xl space-y-6">
      {saved && <p className="text-sm text-success bg-success/10 rounded-lg px-3 py-2">Đã lưu cài đặt.</p>}
      {saveMutation.error && <p role="alert" className="text-sm text-danger bg-danger/10 rounded-lg px-3 py-2">{getApiErrorMessage(saveMutation.error, "Không thể lưu cài đặt.")}</p>}

      <div>
        <p className="text-xs font-semibold text-gray-400 uppercase tracking-wide mb-3">Cài đặt hoạt động</p>
        <div className="grid sm:grid-cols-2 gap-4">
          <Field label="Giờ mở cửa" type="time" required value={currentForm.opening_time?.slice(0, 5) ?? ""} onChange={(v) => updateForm({ opening_time: v })} />
          <Field label="Giờ đóng cửa" type="time" required value={currentForm.closing_time?.slice(0, 5) ?? ""} onChange={(v) => updateForm({ closing_time: v })} />
          {openingTimeInvalid(currentForm.opening_time, currentForm.closing_time) && <p role="alert" className="text-sm text-danger sm:col-span-2">Giờ đóng cửa phải sau giờ mở cửa trong cùng ngày.</p>}
          <Field
            label="Số bệnh nhân tối đa / ngày"
            type="number"
            min={1}
            max={10000}
            required
            value={String(currentForm.max_patients_per_day ?? "")}
            onChange={(v) => updateForm({ max_patients_per_day: v === "" ? undefined : Number(v) })}
          />
          <div>
            <label className="block text-xs font-semibold text-gray-400 uppercase tracking-wide mb-1">Thời gian khám mặc định (phút)</label>
            <select
              value={currentForm.default_slot_duration_minutes ?? 30}
              onChange={(e) => updateForm({ default_slot_duration_minutes: Number(e.target.value) })}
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
          <Toggle label="Cho phép bệnh nhân đặt lịch trực tuyến" checked={!!currentForm.allow_online_booking} onChange={(v) => updateForm({ allow_online_booking: v })} />
          <Toggle label="Yêu cầu admin xác nhận lịch đặt" checked={!!currentForm.require_admin_approval} onChange={(v) => updateForm({ require_admin_approval: v })} />
          <Toggle label="Gửi email xác nhận tự động" checked={!!currentForm.auto_email_confirmation} onChange={(v) => updateForm({ auto_email_confirmation: v })} />
          <p className="text-xs text-gray-500">Nhắc lịch qua SMS chưa khả dụng vì phòng khám chưa kết nối nhà cung cấp SMS.</p>
        </div>
      </div>

      <button
        type="submit"
        disabled={saveMutation.isPending || Object.keys(form).length === 0 || openingTimeInvalid(currentForm.opening_time, currentForm.closing_time)}
        className="flex items-center gap-2 bg-primary text-white text-sm font-medium px-5 py-2.5 rounded-lg disabled:opacity-60"
      >
        {saveMutation.isPending && <Loader2 className="w-4 h-4 animate-spin" />}
        Lưu thay đổi
      </button>
    </form>
  );
}

function ClinicInfoTab() {
  const { data, isLoading, isError, error, refetch, saveMutation } = useSettings();
  const [form, setForm] = useState<Partial<ClinicSettings>>({});
  const [saved, setSaved] = useState(false);
  const currentForm = { ...data, ...form };

  if (isLoading) return <div role="status" className="skeleton h-64 w-full rounded-2xl" />;
  if (isError || !data) return (
    <div role="alert" className="max-w-2xl rounded-lg bg-danger/10 px-4 py-3 text-sm text-danger">
      {getApiErrorMessage(error, "Không thể tải thông tin phòng khám.")}
      <button type="button" onClick={() => void refetch()} className="ml-2 underline">Thử lại</button>
    </div>
  );

  return (
    <form
      noValidate
      onSubmit={(event) => {
        event.preventDefault();
        const clinicName = (form.clinic_name ?? data.clinic_name).trim();
        const clinicEmail = form.clinic_email?.trim() ?? data.clinic_email ?? "";
        if (!clinicName || clinicName.length > 255 || (clinicEmail !== "" && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(clinicEmail))) return;
        const payload: Partial<ClinicSettings> = {};
        if (form.clinic_name !== undefined) payload.clinic_name = form.clinic_name.trim();
        if (form.clinic_address !== undefined) payload.clinic_address = form.clinic_address.trim();
        if (form.clinic_phone !== undefined) payload.clinic_phone = form.clinic_phone.trim();
        if (form.clinic_email !== undefined) payload.clinic_email = form.clinic_email.trim();
        if (Object.keys(payload).length === 0) return;
        saveMutation.mutate(payload, { onSuccess: () => setSaved(true) });
      }}
      className="bg-white rounded-2xl border border-gray-100 p-5 max-w-2xl space-y-4"
    >
      {saved && <p className="text-sm text-success bg-success/10 rounded-lg px-3 py-2">Đã lưu thông tin phòng khám.</p>}
      {saveMutation.error && <p role="alert" className="text-sm text-danger bg-danger/10 rounded-lg px-3 py-2">{getApiErrorMessage(saveMutation.error, "Không thể lưu thông tin phòng khám.")}</p>}
      <Field label="Tên phòng khám" required maxLength={255} value={currentForm.clinic_name ?? ""} onChange={(v) => { setForm((f) => ({ ...f, clinic_name: v })); setSaved(false); }} />
      <Field label="Địa chỉ" maxLength={255} value={currentForm.clinic_address ?? ""} onChange={(v) => { setForm((f) => ({ ...f, clinic_address: v })); setSaved(false); }} />
      <div className="grid sm:grid-cols-2 gap-4">
        <Field label="Số điện thoại" maxLength={20} value={currentForm.clinic_phone ?? ""} onChange={(v) => { setForm((f) => ({ ...f, clinic_phone: v })); setSaved(false); }} />
        <Field label="Email liên hệ" type="email" maxLength={255} value={currentForm.clinic_email ?? ""} onChange={(v) => { setForm((f) => ({ ...f, clinic_email: v })); setSaved(false); }} />
      </div>
      {((form.clinic_name ?? data.clinic_name).trim() === "" || (form.clinic_name ?? data.clinic_name).length > 255) && <p role="alert" className="text-sm text-danger">Tên phòng khám là bắt buộc và tối đa 255 ký tự.</p>}
      {((form.clinic_email ?? data.clinic_email ?? "").trim() !== "" && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test((form.clinic_email ?? data.clinic_email ?? "").trim())) && <p role="alert" className="text-sm text-danger">Email liên hệ không hợp lệ.</p>}
      <button
        type="submit"
        disabled={saveMutation.isPending || Object.keys(form).length === 0 || (form.clinic_name ?? data.clinic_name).trim() === "" || ((form.clinic_email ?? data.clinic_email ?? "").trim() !== "" && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test((form.clinic_email ?? data.clinic_email ?? "").trim()))}
        className="flex items-center gap-2 bg-primary text-white text-sm font-medium px-5 py-2.5 rounded-lg disabled:opacity-60"
      >
        {saveMutation.isPending && <Loader2 className="w-4 h-4 animate-spin" />}
        Lưu thay đổi
      </button>
    </form>
  );
}

function PermissionsTab() {
  const { data, isLoading, isError, error, refetch } = useQuery({
    queryKey: ["admin", "settings", "permissions"],
    queryFn: async () => (await api.get<{ roles: PermissionRole[] }>("/admin/settings/permissions")).data.roles,
  });

  return (
    <div className="space-y-3 max-w-2xl">
      <p className="text-sm text-gray-500">
        Số lượng tài khoản thật theo từng vai trò. Tạo vai trò tùy chỉnh mới chưa được hỗ trợ trong bản demo này.
      </p>
      {isLoading && <div className="skeleton h-40 w-full rounded-2xl" />}
      {isError && <p role="alert" className="rounded-lg bg-danger/10 px-3 py-2 text-sm text-danger">{getApiErrorMessage(error, "Không thể tải thông tin quyền.")}<button type="button" onClick={() => void refetch()} className="ml-2 underline">Thử lại</button></p>}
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
  const { data, isLoading, isError, error, refetch } = useQuery({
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
      {isError && <p role="alert" className="m-4 rounded-lg bg-danger/10 px-3 py-2 text-sm text-danger">{getApiErrorMessage(error, "Không thể tải nhật ký hệ thống.")}<button type="button" onClick={() => void refetch()} className="ml-2 underline">Thử lại</button></p>}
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

function openingTimeInvalid(opening?: string, closing?: string) {
  return !opening || !closing || opening.slice(0, 5) >= closing.slice(0, 5);
}

function Field({
  label,
  value,
  onChange,
  type = "text",
  required = false,
  min,
  max,
  maxLength,
}: {
  label: string;
  value: string;
  onChange: (v: string) => void;
  type?: string;
  required?: boolean;
  min?: number;
  max?: number;
  maxLength?: number;
}) {
  const id = `settings-${label.toLocaleLowerCase().replace(/[^a-z0-9]+/g, "-")}`;
  return (
    <div>
      <label htmlFor={id} className="block text-xs font-semibold text-gray-400 uppercase tracking-wide mb-1">{label}</label>
      <input id={id} type={type} required={required} min={min} max={max} maxLength={maxLength} value={value} onChange={(e) => onChange(e.target.value)} className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm" />
    </div>
  );
}

function Toggle({ label, checked, onChange }: { label: string; checked: boolean; onChange: (v: boolean) => void }) {
  return (
    <div className="flex items-center justify-between py-2">
      <span className="text-sm text-gray-700">{label}</span>
      <button
        type="button"
        aria-pressed={checked}
        onClick={() => onChange(!checked)}
        className={`w-10 h-6 rounded-full relative transition-colors ${checked ? "bg-primary" : "bg-gray-200"}`}
      >
        <span className={`absolute top-0.5 w-5 h-5 rounded-full bg-white transition-transform ${checked ? "translate-x-4" : "translate-x-0.5"}`} />
      </button>
    </div>
  );
}