import { useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { Download, Loader2 } from "lucide-react";
import { format, startOfMonth } from "date-fns";
import { api } from "../../services/api";

interface AppointmentReport {
  from: string;
  to: string;
  total: number;
  by_status: Record<string, number>;
}

interface NoShowReport {
  total_appointments: number;
  no_show_count: number;
  no_show_rate: number;
}

const STATUS_LABELS: Record<string, string> = {
  pending: "Chờ xác nhận",
  confirmed: "Đã xác nhận",
  checked_in: "Đã check-in",
  late: "Trễ hẹn",
  in_progress: "Đang khám",
  completed: "Hoàn thành",
  cancelled: "Đã hủy",
  no_show: "Không đến",
};

export default function AdminReports() {
  const today = format(new Date(), "yyyy-MM-dd");
  const [from, setFrom] = useState(format(startOfMonth(new Date()), "yyyy-MM-dd"));
  const [to, setTo] = useState(today);
  const [exporting, setExporting] = useState(false);
  const [exportError, setExportError] = useState<string | null>(null);
  const queryEnabled = !!from && !!to && from <= to;
  const { data: appointments, isLoading: appointmentsLoading, isError: appointmentsError } = useQuery({
    queryKey: ["admin", "reports", "appointments", from, to],
    queryFn: async () =>
      (await api.get<AppointmentReport>("/admin/reports/appointments", { params: { from, to } })).data,
    enabled: queryEnabled,
  });
  const { data: noShow, isLoading: noShowLoading, isError: noShowError } = useQuery({
    queryKey: ["admin", "reports", "no-show", from, to],
    queryFn: async () =>
      (await api.get<NoShowReport>("/admin/reports/no-show", { params: { from, to } })).data,
    enabled: queryEnabled,
  });

  async function exportReport() {
    setExporting(true);
    setExportError(null);
    try {
      const response = await api.get("/admin/reports/export", {
        params: { type: "appointments", from, to },
        responseType: "blob",
      });
      const objectUrl = URL.createObjectURL(response.data);
      const link = document.createElement("a");
      link.href = objectUrl;
      link.download = `bao-cao-lich-hen-${from}-${to}.xlsx`;
      link.click();
      URL.revokeObjectURL(objectUrl);
    } catch (error: any) {
      setExportError("Không thể xuất báo cáo. Hãy thử khoảng ngày ngắn hơn hoặc tải lại trang.");
    } finally {
      setExporting(false);
    }
  }

  const statusEntries = Object.entries(appointments?.by_status ?? {});

  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="font-display text-2xl font-medium text-gray-900">Báo cáo hoạt động</h1>
          <p className="text-sm text-gray-500">Thống kê theo ngày khám, có thể xuất danh sách Excel.</p>
        </div>
        <div className="flex flex-wrap items-end gap-2">
          <label className="text-xs text-gray-500">
            Từ ngày
            <input
              type="date"
              value={from}
              max={to || undefined}
              onChange={(event) => setFrom(event.target.value)}
              className="mt-1 block rounded-lg border border-gray-200 px-3 py-2 text-sm text-gray-800"
            />
          </label>
          <label className="text-xs text-gray-500">
            Đến ngày
            <input
              type="date"
              value={to}
              min={from}
              onChange={(event) => setTo(event.target.value)}
              className="mt-1 block rounded-lg border border-gray-200 px-3 py-2 text-sm text-gray-800"
            />
          </label>
          <button
            type="button"
            onClick={() => void exportReport()}
            disabled={!queryEnabled || exporting}
            className="flex items-center gap-2 rounded-lg bg-primary px-4 py-2 text-sm font-medium text-white disabled:opacity-50"
          >
            {exporting ? <Loader2 className="h-4 w-4 animate-spin" /> : <Download className="h-4 w-4" />}
            Xuất Excel
          </button>
        </div>
      </div>

      {!queryEnabled && <p role="alert" className="text-sm text-danger">Chọn khoảng ngày hợp lệ.</p>}
      {appointmentsError && <p role="alert" className="text-sm text-danger">Không thể tải báo cáo. Kiểm tra quyền truy cập và khoảng ngày (tối đa 366 ngày).</p>}
      {exportError && <p role="alert" className="text-sm text-danger">{exportError}</p>}

      <div className="grid gap-4 sm:grid-cols-3">
        <MetricCard
          title="Tổng lịch trong kỳ"
          value={appointmentsLoading ? "…" : appointmentsError ? "Lỗi tải" : appointments?.total ?? 0}
        />
        <MetricCard
          title="Không đến khám"
          value={noShowLoading ? "…" : noShowError ? "Lỗi tải" : noShow?.no_show_count ?? 0}
        />
        <MetricCard
          title="Tỷ lệ không đến"
          value={noShowLoading ? "…" : noShowError ? "Lỗi tải" : `${noShow?.no_show_rate ?? 0}%`}
          detail={noShow ? `Mẫu số: ${noShow.total_appointments} lịch, không tính lịch đã hủy` : undefined}
        />
      </div>

      <section className="overflow-hidden rounded-2xl border border-gray-100 bg-white">
        <div className="border-b border-gray-100 px-5 py-4">
          <h2 className="font-semibold text-gray-900">Phân bổ theo trạng thái</h2>
          <p className="mt-1 text-xs text-gray-500">{from} — {to}</p>
        </div>
        {appointmentsError && <p role="alert" className="p-5 text-sm text-danger">Không thể tải báo cáo lịch hẹn.</p>}
        {appointmentsLoading && <p className="p-5 text-sm text-gray-400">Đang tải báo cáo...</p>}
        {!appointmentsError && !appointmentsLoading && (
          <div className="divide-y divide-gray-100">
            {statusEntries.map(([status, count]) => (
              <div key={status} className="flex items-center justify-between px-5 py-3">
                <span className="text-sm text-gray-600">{STATUS_LABELS[status] ?? status}</span>
                <span className="text-sm font-semibold text-gray-900">{count}</span>
              </div>
            ))}
            {statusEntries.length === 0 && <p className="px-5 py-8 text-center text-sm text-gray-400">Không có lịch khám trong kỳ này.</p>}
          </div>
        )}
      </section>
    </div>
  );
}

function MetricCard({ title, value, detail }: { title: string; value: string | number; detail?: string }) {
  return (
    <div className="rounded-2xl border border-gray-100 bg-white p-5">
      <p className="text-sm text-gray-500">{title}</p>
      <p className="mt-2 text-3xl font-semibold text-gray-900">{value}</p>
      {detail && <p className="mt-1 text-xs text-gray-400">{detail}</p>}
    </div>
  );
}
