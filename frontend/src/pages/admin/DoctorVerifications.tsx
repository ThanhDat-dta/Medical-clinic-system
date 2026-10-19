import { useState } from "react";
import { useQuery, useMutation, useQueryClient } from "@tanstack/react-query";
import { Check, ExternalLink, X } from "lucide-react";
import { api } from "../../services/api";
import type { DoctorQualification } from "../../types";

const STATUS_TABS = [
  { key: "pending", label: "Chờ xử lý" },
  { key: "verified", label: "Đã duyệt" },
  { key: "rejected", label: "Từ chối" },
  { key: "all", label: "Tất cả" },
] as const;

export default function AdminDoctorVerifications() {
  const queryClient = useQueryClient();
  const [tab, setTab] = useState<(typeof STATUS_TABS)[number]["key"]>("pending");
  const [selectedId, setSelectedId] = useState<number | null>(null);
  const [documentError, setDocumentError] = useState<string | null>(null);

  const { data: items, isLoading } = useQuery({
    queryKey: ["admin", "doctor-verifications", tab],
    queryFn: async () =>
      (await api.get<{ qualifications: DoctorQualification[] }>("/admin/doctor-verifications", { params: { status: tab } }))
        .data.qualifications,
  });

  const activeId = selectedId ?? items?.[0]?.id;
  const active = items?.find((q) => q.id === activeId);

  const approveMutation = useMutation({
    mutationFn: async (id: number) => api.patch(`/admin/doctor-verifications/${id}/approve`),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ["admin", "doctor-verifications"] }),
  });
  const rejectMutation = useMutation({
    mutationFn: async (id: number) => api.patch(`/admin/doctor-verifications/${id}/reject`),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ["admin", "doctor-verifications"] }),
  });

  async function openDocument(id: number) {
    setDocumentError(null);
    const preview = window.open("about:blank", "_blank");
    if (!preview) {
      setDocumentError("Trình duyệt đã chặn cửa sổ xem tài liệu. Hãy cho phép mở cửa sổ bật lên rồi thử lại.");
      return;
    }
    preview.opener = null;
    try {
      const { data } = await api.get<{ url: string }>(`/admin/doctor-verifications/${id}/document`);
      preview.location.href = data.url;
    } catch (error: any) {
      preview.close();
      setDocumentError(error?.response?.data?.error ?? "Không thể mở tài liệu xác minh.");
    }
  }

  return (
    <div className="grid lg:grid-cols-[360px_1fr] gap-6 items-start">
      <div className="bg-white rounded-2xl border border-gray-100 overflow-hidden">
        <div className="p-4 border-b border-gray-100">
          <p className="font-semibold text-gray-900 mb-3">Hàng đợi xác nhận</p>
          <div className="flex gap-1.5 flex-wrap">
            {STATUS_TABS.map((t) => (
              <button
                key={t.key}
                onClick={() => setTab(t.key)}
                className={`text-xs font-medium px-2.5 py-1.5 rounded-full border ${
                  tab === t.key ? "border-primary text-primary bg-primary/5" : "border-gray-200 text-gray-500"
                }`}
              >
                {t.label}
              </button>
            ))}
          </div>
        </div>
        <div className="divide-y divide-gray-100 max-h-[65vh] overflow-y-auto">
          {items?.map((q) => (
            <button
              key={q.id}
              onClick={() => setSelectedId(q.id)}
              className={`w-full text-left px-4 py-3 ${activeId === q.id ? "bg-primary/5" : "hover:bg-gray-50"}`}
            >
              <p className="text-sm font-medium text-gray-900">{q.doctor?.doctor_profile?.display_name}</p>
              <p className="text-xs text-gray-400">{q.qualification_type}</p>
            </button>
          ))}
          {!isLoading && (!items || items.length === 0) && (
            <p className="text-center text-gray-400 text-sm py-10">Không có hồ sơ nào.</p>
          )}
        </div>
      </div>

      {active && (
        <div className="bg-white rounded-2xl border border-gray-100 p-5">
          <div className="flex items-start justify-between flex-wrap gap-3">
            <div>
              <span className="text-[11px] font-medium px-2 py-0.5 rounded-full bg-blue-50 text-primary">
                {active.qualification_type}
              </span>
              <p className="font-display text-lg font-medium text-gray-900 mt-2">{active.doctor?.doctor_profile?.display_name}</p>
              <p className="text-sm text-gray-500">{active.doctor?.specialty?.name}</p>
            </div>
            {active.verified_status === "pending" && (
              <div className="flex gap-2">
                <button
                  onClick={() => approveMutation.mutate(active.id)}
                  disabled={!active.has_certificate_file || approveMutation.isPending}
                  className="flex items-center gap-1.5 text-sm font-medium px-3 py-2 rounded-lg bg-success text-white disabled:opacity-50"
                >
                  <Check className="w-4 h-4" /> Xác nhận
                </button>
                <button
                  onClick={() => rejectMutation.mutate(active.id)}
                  className="flex items-center gap-1.5 text-sm font-medium px-3 py-2 rounded-lg border border-danger/30 text-danger"
                >
                  <X className="w-4 h-4" /> Từ chối
                </button>
              </div>
            )}
          </div>

          <p className="text-xs font-semibold text-gray-400 uppercase tracking-wide mt-5 mb-3">Thông tin chi tiết</p>
          <div className="grid sm:grid-cols-2 gap-3">
            <InfoBox label="Chuyên khoa" value={active.doctor?.specialty?.name || "—"} />
            <InfoBox label="Năm" value={active.year ? String(active.year) : "—"} />
            <InfoBox label="Trường đào tạo / Cơ sở" value={active.institution || "—"} />
            <InfoBox label="Chức danh / Bằng cấp" value={active.title || "—"} />
          </div>

          <div className="mt-5 flex flex-wrap items-center gap-3 border-t border-gray-100 pt-5">
            {active.has_certificate_file ? (
              <button
                type="button"
                onClick={() => void openDocument(active.id)}
                className="flex items-center gap-2 rounded-lg border border-primary/20 px-3 py-2 text-sm font-medium text-primary"
              >
                <ExternalLink className="h-4 w-4" /> Xem tài liệu gốc
              </button>
            ) : (
              <p className="text-sm text-amber-700">Chưa có tệp gốc; yêu cầu bác sĩ tải tài liệu trước khi xác minh.</p>
            )}
            {documentError && <p role="alert" className="w-full text-sm text-danger">{documentError}</p>}
            {(approveMutation.isError || rejectMutation.isError) && (
              <p role="alert" className="w-full text-sm text-danger">
                {(approveMutation.error as any)?.response?.data?.error
                  ?? (rejectMutation.error as any)?.response?.data?.error
                  ?? "Không thể cập nhật trạng thái xác minh."}
              </p>
            )}
          </div>
        </div>
      )}
    </div>
  );
}

function InfoBox({ label, value }: { label: string; value: string }) {
  return (
    <div className="bg-gray-50 rounded-lg p-3">
      <p className="text-[10px] text-gray-400 uppercase tracking-wide">{label}</p>
      <p className="text-sm font-medium text-gray-800 mt-0.5">{value}</p>
    </div>
  );
}