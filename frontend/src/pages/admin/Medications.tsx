import { useState } from "react";
import { useQuery, useMutation, useQueryClient } from "@tanstack/react-query";
import { Search, Plus, X, Loader2, PackagePlus, History, AlertTriangle, CheckCircle2 } from "lucide-react";
import { api } from "../../services/api";
import type { Medication, StockMovement } from "../../types";
import { getApiErrorMessage } from "../../utils/apiError";

const CATEGORIES = ["Tim mạch", "Tiêu hóa", "Thần kinh", "Kháng sinh", "Nội tiết", "Giảm đau", "Dị ứng", "Vitamin"];
const OTHER_CATEGORY_VALUE = "__other__";

interface MedForm {
  name: string; generic_name: string; category: string; description: string;
  indication: string; contraindications: string; common_side_effects: string;
  dispensing_unit: string; package_name: string; units_per_package: string;
  initial_package_quantity: string; unit_price: string; expiry_date: string; low_stock_threshold: string;
}

const EMPTY_FORM: MedForm = {
  name: "", generic_name: "", category: "", description: "", indication: "",
  contraindications: "", common_side_effects: "", dispensing_unit: "viên",
  package_name: "đơn vị nhập", units_per_package: "1", initial_package_quantity: "0",
  unit_price: "0", expiry_date: "", low_stock_threshold: "50",
};

type PendingPrescription = {
  id: number;
  created_at: string;
  dispensing_status: "prescribed" | "dispensed" | "cancelled";
  patient_name: string;
  doctor_name: string | null;
  specialty_name: string | null;
  scheduled_at: string | null;
  allergy_warnings: string[];
  prescription_items: {
    id: number;
    medication_id: number | null;
    medication_name: string;
    dosage: string | null;
    instructions: string | null;
    total_quantity: number | string | null;
    medication: { indication: string | null; dispensing_unit: string | null } | null;
  }[];
};

const MOVEMENT_LABEL: Record<string, string> = {
  opening_balance: "Tồn đầu kỳ",
  received: "Nhập kho",
  dispensed: "Đã phát",
  returned: "Hoàn kho",
  adjustment: "Điều chỉnh",
};

function numericValue(value: number | string | null | undefined): number {
  const numberValue = Number(value);
  return Number.isFinite(numberValue) ? numberValue : 0;
}

function formatNumber(value: number | string | null | undefined): string {
  return numericValue(value).toLocaleString("vi-VN");
}

function stockStatus(m: Medication): { label: string; cls: string } {
  if (!m.is_active) return { label: "Ngừng KD", cls: "bg-gray-100 text-gray-500" };
  const stockQuantity = numericValue(m.stock_quantity);
  const lowStockThreshold = numericValue(m.low_stock_threshold);
  if (stockQuantity <= 0) return { label: "Hết hàng", cls: "bg-danger/10 text-danger" };
  if (stockQuantity <= lowStockThreshold) return { label: "Sắp hết", cls: "bg-amber-100 text-amber-700" };
  return { label: "Còn hàng", cls: "bg-success/10 text-success" };
}

export default function AdminManageMedications() {
  const queryClient = useQueryClient();
  const [search, setSearch] = useState("");
  const [category, setCategory] = useState<string | null>(null);
  const [formOpen, setFormOpen] = useState(false);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [form, setForm] = useState<MedForm>(EMPTY_FORM);
  const [newCategoryName, setNewCategoryName] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [section, setSection] = useState<"catalog" | "dispensing" | "history">("catalog");
  const [receiveMedication, setReceiveMedication] = useState<Medication | null>(null);
  const [packageQuantity, setPackageQuantity] = useState("1");
  const [receiveReason, setReceiveReason] = useState("");
  const [stockError, setStockError] = useState<string | null>(null);
  const [historyMedicationId, setHistoryMedicationId] = useState<number | null>(null);

  const { data: medications, isLoading } = useQuery({
    queryKey: ["admin", "medications"],
    queryFn: async () => (await api.get<{ medications: Medication[] }>("/admin/medications")).data.medications,
  });

  const availableCategories = [
    ...new Set([
      ...CATEGORIES,
      ...(medications ?? [])
        .map((m) => m.category?.trim())
        .filter((value): value is string => Boolean(value)),
    ]),
  ];

  const {
    data: pendingPrescriptions,
    isLoading: prescriptionsLoading,
    isError: prescriptionsFailed,
  } = useQuery({
    queryKey: ["admin", "pending-prescriptions"],
    queryFn: async () => (await api.get<{ prescriptions: PendingPrescription[] }>("/admin/medications/prescriptions")).data.prescriptions,
    enabled: section === "dispensing",
  });

  const { data: prescriptionHistory, isLoading: historyLoading } = useQuery({
    queryKey: ["admin", "prescription-history"],
    queryFn: async () => (await api.get<{ prescriptions: PendingPrescription[] }>("/admin/medications/prescriptions/history")).data.prescriptions,
    enabled: section === "history",
  });

  const { data: stockMovements, isLoading: movementsLoading, isError: movementsError } = useQuery({
    queryKey: ["admin", "stock-movements", historyMedicationId],
    queryFn: async () => (await api.get<{ movements: StockMovement[] }>(`/admin/medications/${historyMedicationId}/stock-movements`)).data.movements,
    enabled: historyMedicationId !== null,
  });

  const filtered = (medications ?? []).filter((m) => {
    const matchesSearch =
      m.name?.toLowerCase().includes(search.toLowerCase()) || m.generic_name?.toLowerCase().includes(search.toLowerCase());
    const matchesCategory = !category || m.category === category;
    return matchesSearch && matchesCategory;
  });

  const attentionCount = (medications ?? []).filter(
    (m) => numericValue(m.stock_quantity) <= numericValue(m.low_stock_threshold)
  ).length;

  const saveMutation = useMutation({
    mutationFn: async () => {
      const normalizedCategory = newCategoryName.trim();

      const selectedCategory =
        form.category === OTHER_CATEGORY_VALUE
          ? normalizedCategory
          : form.category;
      const payload = {
        name: form.name,
        generic_name: form.generic_name,
        category: selectedCategory,
        description: form.description,
        indication: form.indication,
        contraindications: form.contraindications,
        common_side_effects: form.common_side_effects,
        dispensing_unit: form.dispensing_unit,
        package_name: form.package_name,
        units_per_package: Number(form.units_per_package),
        unit_price: Number(form.unit_price) || 0,
        expiry_date: form.expiry_date || null,
        low_stock_threshold: Number(form.low_stock_threshold) || 50,
      };
      if (editingId) return api.patch(`/admin/medications/${editingId}`, payload);
      return api.post("/admin/medications", { ...payload, initial_package_quantity: Number(form.initial_package_quantity) || 0 });
    },
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ["admin", "medications"] });
      setFormOpen(false);
      setEditingId(null);
      setForm(EMPTY_FORM);
      setNewCategoryName("");
      setError(null);
    },
    onError: (err: unknown) => setError(getApiErrorMessage(err, "Lưu thất bại.")),
  });

  const receiveMutation = useMutation({
    mutationFn: async () => {
      if (!receiveMedication) throw new Error("Chưa chọn thuốc cần nhập kho.");
      return api.post(`/admin/medications/${receiveMedication.id}/receive-stock`, {
        package_quantity: Number(packageQuantity),
        reason: receiveReason,
      });
    },
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ["admin", "medications"] });
      queryClient.invalidateQueries({ queryKey: ["admin", "stock-movements"] });
      setReceiveMedication(null);
      setPackageQuantity("1");
      setReceiveReason("");
      setStockError(null);
    },
    onError: (err: unknown) => setStockError(getApiErrorMessage(err, "Không thể nhập kho.")),
  });

  const dispenseMutation = useMutation({
    mutationFn: async (id: number) => api.patch(`/admin/medications/prescriptions/${id}/dispense`),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ["admin", "pending-prescriptions"] });
      queryClient.invalidateQueries({ queryKey: ["admin", "medications"] });
      queryClient.invalidateQueries({ queryKey: ["admin", "stock-movements"] });
    },
  });

  const cancelPrescriptionMutation = useMutation({
    mutationFn: async ({ id, returnStock }: { id: number; returnStock: boolean }) =>
      api.patch(`/admin/medications/prescriptions/${id}/cancel`, { confirm_return: returnStock }),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ["admin", "pending-prescriptions"] });
      queryClient.invalidateQueries({ queryKey: ["admin", "prescription-history"] });
      queryClient.invalidateQueries({ queryKey: ["admin", "medications"] });
      queryClient.invalidateQueries({ queryKey: ["admin", "stock-movements"] });
    },
  });

  const deleteMutation = useMutation({
    mutationFn: async (id: number) => api.delete(`/admin/medications/${id}`),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ["admin", "medications"] }),
  });

  function openEdit(m: Medication) {
    setEditingId(m.id);
    setForm({
      name: m.name,
      generic_name: m.generic_name ?? "",
      category: m.category ?? "",
      description: m.description ?? "",
      indication: m.indication ?? "",
      contraindications: m.contraindications ?? "",
      common_side_effects: m.common_side_effects ?? "",
      dispensing_unit: m.dispensing_unit ?? "viên",
      package_name: m.package_name ?? "đơn vị nhập",
      units_per_package: String(m.units_per_package ?? 1),
      initial_package_quantity: "0",
      unit_price: String(m.unit_price),
      expiry_date: m.expiry_date?.slice(0, 10) ?? "",
      low_stock_threshold: String(m.low_stock_threshold),
    });
    setFormOpen(true);
  }

  return (
    <div className="space-y-4">
      <div className="flex items-center justify-between flex-wrap gap-3">
        <div>
          <h1 className="font-display text-2xl font-medium text-gray-900">Quản lý thuốc</h1>
          <p className="text-sm text-gray-500">
            {attentionCount} thuốc cần chú ý · Tồn kho theo đơn vị nhỏ nhất, nhập kho quy đổi từ bao bì.
          </p>
        </div>
        {section === "catalog" && <button
          onClick={() => {
            setEditingId(null);
            setForm(EMPTY_FORM);
            setFormOpen(true);
          }}
          className="flex items-center gap-1.5 bg-primary text-white text-sm font-medium px-4 py-2.5 rounded-lg"
        >
          <Plus className="w-4 h-4" /> Thêm thuốc
        </button>}
      </div>

      <div className="flex gap-2 border-b border-gray-200">
        <button onClick={() => setSection("catalog")} className={`border-b-2 px-4 py-2 text-sm font-medium ${section === "catalog" ? "border-primary text-primary" : "border-transparent text-gray-500"}`}>
          Danh mục ({medications?.length ?? "—"})
        </button>
        <button onClick={() => setSection("dispensing")} className={`border-b-2 px-4 py-2 text-sm font-medium ${section === "dispensing" ? "border-primary text-primary" : "border-transparent text-gray-500"}`}>
          Đơn chờ phát ({pendingPrescriptions?.length ?? "—"})
        </button>
        <button onClick={() => setSection("history")} className={`border-b-2 px-4 py-2 text-sm font-medium ${section === "history" ? "border-primary text-primary" : "border-transparent text-gray-500"}`}>
          Lịch sử phát/hủy
        </button>
      </div>

      {section === "dispensing" ? (
        <div className="space-y-3">
          {dispenseMutation.isError && <p role="alert" className="rounded-lg bg-red-50 p-3 text-sm text-red-700">{getApiErrorMessage(dispenseMutation.error, "Không thể phát thuốc.")}</p>}
          {cancelPrescriptionMutation.isError && <p role="alert" className="rounded-lg bg-red-50 p-3 text-sm text-red-700">{getApiErrorMessage(cancelPrescriptionMutation.error, "Không thể hủy đơn thuốc.")}</p>}
          {prescriptionsLoading && <p className="py-10 text-center text-sm text-gray-500">Đang tải đơn chờ phát...</p>}
          {prescriptionsFailed && <p role="alert" className="py-10 text-center text-sm text-danger">Không thể tải danh sách đơn chờ phát.</p>}
          {!prescriptionsLoading && !prescriptionsFailed && pendingPrescriptions?.map((prescription) => {
            const matchedWarnings = prescription.allergy_warnings.map(
              (name) => `${name} có thể liên quan đến dị ứng đã ghi nhận.`,
            );
            return (
              <article key={prescription.id} className="rounded-2xl border border-gray-100 bg-white p-5">
                <div className="flex flex-wrap items-start justify-between gap-4">
                  <div>
                    <p className="font-semibold text-gray-900">Đơn #{prescription.id} · {prescription.patient_name}</p>
                    <p className="mt-1 text-xs text-gray-500">
                      {prescription.doctor_name ?? "Bác sĩ"}
                      {prescription.specialty_name ? ` · ${prescription.specialty_name}` : ""}
                      {prescription.scheduled_at ? ` · ${new Date(prescription.scheduled_at).toLocaleDateString("vi-VN")}` : ""}
                    </p>
                  </div>
                  <div className="flex gap-2">
                    <button
                      onClick={() => {
                        if (window.confirm("Hủy đơn chưa phát? Tồn kho sẽ không thay đổi.")) {
                          cancelPrescriptionMutation.mutate({ id: prescription.id, returnStock: false });
                        }
                      }}
                      disabled={cancelPrescriptionMutation.isPending}
                      className="rounded-lg border border-gray-200 px-3 py-2 text-sm font-medium text-gray-600 disabled:opacity-50"
                    >
                      Hủy đơn
                    </button>
                    <button
                      onClick={() => dispenseMutation.mutate(prescription.id)}
                      disabled={dispenseMutation.isPending}
                      className="inline-flex items-center gap-2 rounded-lg bg-primary px-4 py-2 text-sm font-semibold text-white disabled:opacity-50"
                    >
                      {dispenseMutation.isPending ? <Loader2 className="h-4 w-4 animate-spin" /> : <CheckCircle2 className="h-4 w-4" />}
                      Đã phát thuốc
                    </button>
                  </div>
                </div>
                {matchedWarnings.length > 0 && (
                  <div role="alert" className="mt-3 flex gap-2 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800">
                    <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0" />
                    <div>{matchedWarnings.map((warning) => <p key={warning}>{warning}</p>)}</div>
                  </div>
                )}
                <div className="mt-4 divide-y divide-gray-100">
                  {prescription.prescription_items?.map((item) => (
                    <div key={item.id} className="flex flex-wrap justify-between gap-2 py-2 text-sm">
                      <div>
                        <p className="font-medium text-gray-800">{item.medication_name}{item.dosage ? ` · ${item.dosage}` : ""}</p>
                        {item.medication?.indication && <p className="text-xs text-gray-500">{item.medication.indication}</p>}
                        {item.instructions && <p className="text-xs text-gray-500">{item.instructions}</p>}
                      </div>
                      <span className="font-semibold text-gray-700">
                        {item.total_quantity ?? "Chưa tính"} {item.medication?.dispensing_unit ?? "đơn vị"}
                      </span>
                    </div>
                  ))}
                </div>
                {prescription.prescription_items?.some((item) => !item.medication_id || !item.total_quantity) && (
                  <p className="mt-3 text-sm text-danger">Đơn cũ chưa có đủ số lượng/thuốc trong danh mục; không thể xác nhận phát.</p>
                )}
              </article>
            );
          })}
          {!prescriptionsLoading && !prescriptionsFailed && pendingPrescriptions?.length === 0 && (
            <p className="rounded-2xl border border-dashed border-gray-200 py-14 text-center text-sm text-gray-500">Không có đơn thuốc chờ phát.</p>
          )}
        </div>
      ) : section === "history" ? (
        <div className="space-y-3">
          {cancelPrescriptionMutation.isError && <p role="alert" className="rounded-lg bg-red-50 p-3 text-sm text-red-700">{getApiErrorMessage(cancelPrescriptionMutation.error, "Không thể hủy đơn thuốc.")}</p>}
          {historyLoading && <p className="py-10 text-center text-sm text-gray-500">Đang tải lịch sử đơn thuốc...</p>}
          {!historyLoading && prescriptionHistory?.map((prescription) => {
            const canReturn = prescription.dispensing_status === "dispensed";
            return (
              <article key={prescription.id} className="rounded-2xl border border-gray-100 bg-white p-5">
                <div className="flex flex-wrap items-start justify-between gap-3">
                  <div>
                    <p className="font-semibold text-gray-900">
                      Đơn #{prescription.id} · {prescription.patient_name}
                    </p>
                    <p className="mt-1 text-xs text-gray-500">
                      {prescription.doctor_name ?? "Bác sĩ"}
                      {prescription.created_at ? ` · Kê ngày ${new Date(prescription.created_at).toLocaleDateString("vi-VN")}` : ""}
                    </p>
                  </div>
                  <span className={`rounded-full px-2.5 py-1 text-xs font-medium ${canReturn ? "bg-emerald-50 text-emerald-700" : "bg-gray-100 text-gray-600"}`}>
                    {canReturn ? "Đã phát" : "Đã hủy"}
                  </span>
                </div>
                <div className="mt-3 divide-y divide-gray-100">
                  {prescription.prescription_items?.map((item) => (
                    <p key={item.id} className="py-2 text-sm text-gray-700">
                      {item.medication_name}: {item.total_quantity ?? "—"} {item.medication?.dispensing_unit ?? "đơn vị"}
                    </p>
                  ))}
                </div>
                {canReturn && (
                  <button
                    onClick={() => {
                      if (window.confirm("Chỉ xác nhận khi toàn bộ thuốc của đơn còn nguyên, chưa sử dụng và đang được hoàn trả về kho. Tiếp tục hủy đơn và cộng lại tồn kho?")) {
                        cancelPrescriptionMutation.mutate({ id: prescription.id, returnStock: true });
                      }
                    }}
                    disabled={cancelPrescriptionMutation.isPending}
                    className="mt-3 rounded-lg border border-danger/30 px-3 py-2 text-sm font-medium text-danger disabled:opacity-50"
                  >
                    Hủy đơn và hoàn kho
                  </button>
                )}
              </article>
            );
          })}
          {!historyLoading && prescriptionHistory?.length === 0 && <p className="rounded-2xl border border-dashed border-gray-200 py-14 text-center text-sm text-gray-500">Chưa có lịch sử phát thuốc.</p>}
        </div>
      ) : (
      <>
      <div className="flex items-center gap-2 flex-wrap">
        <div className="relative">
          <Search className="w-4 h-4 text-gray-400 absolute left-3 top-1/2 -translate-y-1/2" />
          <input
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="Tìm tên thuốc, hoạt chất..."
            className="rounded-lg border border-gray-200 pl-9 pr-3 py-2 text-sm w-64"
          />
        </div>
        <button
          onClick={() => setCategory(null)}
          className={`text-sm font-medium px-3 py-2 rounded-lg ${!category ? "bg-primary text-white" : "bg-white border border-gray-200 text-gray-600"}`}
        >
          Tất cả
        </button>
        {availableCategories.map((c) => (
          <button
            key={c}
            onClick={() => setCategory(c)}
            className={`text-sm font-medium px-3 py-2 rounded-lg ${category === c ? "bg-primary text-white" : "bg-white border border-gray-200 text-gray-600"}`}
          >
            {c}
          </button>
        ))}
      </div>

      <div className="bg-white rounded-2xl border border-gray-100 overflow-x-auto">
        <table className="w-full text-sm min-w-[1050px]">
          <thead>
            <tr className="border-b border-gray-100 text-left text-gray-400 text-xs uppercase">
              <th className="px-4 py-3 font-medium">Tên thuốc</th>
              <th className="px-4 py-3 font-medium">Hoạt chất</th>
              <th className="px-4 py-3 font-medium">Nhóm</th>
              <th className="px-4 py-3 font-medium">Tồn kho</th>
              <th className="px-4 py-3 font-medium">Đơn giá</th>
              <th className="px-4 py-3 font-medium">Hạn dùng</th>
              <th className="px-4 py-3 font-medium">Trạng thái</th>
              <th className="px-4 py-3 font-medium">Thao tác</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-gray-100">
            {filtered.map((m) => {
              const status = stockStatus(m);
              return (
                <tr key={m.id}>
                  <td className="px-4 py-3 font-medium text-gray-900">
                    {m.name}
                    {m.indication && <span className="mt-1 block max-w-xs truncate text-xs font-normal text-gray-500">{m.indication}</span>}
                  </td>
                  <td className="px-4 py-3 text-gray-500">{m.generic_name}</td>
                  <td className="px-4 py-3">
                    {m.category && <span className="text-xs px-2 py-0.5 rounded-full bg-gray-100 text-gray-600">{m.category}</span>}
                  </td>
                  <td className={`px-4 py-3 font-medium ${numericValue(m.stock_quantity) <= numericValue(m.low_stock_threshold) ? "text-amber-600" : "text-gray-700"}`}>
                    <>
  <span>{formatNumber(m.stock_quantity)}</span>
  {" "}
  <span>{"viên"}</span>
</>
                    <span className="mt-1 block text-xs font-normal text-gray-400">
                      1 {m.package_name ?? "đơn vị nhập"} = {formatNumber(m.units_per_package ?? 1)} {m.dispensing_unit ?? "đơn vị"}
                    </span>
                  </td>
                  <td className="px-4 py-3 text-gray-700">{formatNumber(m.unit_price)}đ</td>
                  <td className="px-4 py-3 text-gray-500">{m.expiry_date ? new Date(m.expiry_date).toLocaleDateString("vi-VN", { month: "2-digit", year: "numeric" }) : "—"}</td>
                  <td className="px-4 py-3">
                    <span className={`text-[11px] font-medium px-2.5 py-1 rounded-full ${status.cls}`}>{status.label}</span>
                  </td>
                  <td className="px-4 py-3">
                    <div className="flex gap-2">
                      <button onClick={() => { setReceiveMedication(m); setStockError(null); }} className="text-xs font-medium text-emerald-700">Nhập</button>
                      <button onClick={() => setHistoryMedicationId(m.id)} className="text-xs font-medium text-gray-600" title="Lịch sử kho"><History className="h-4 w-4" /></button>
                      <button onClick={() => openEdit(m)} className="text-xs font-medium text-primary">Sửa</button>
                      <button onClick={() => deleteMutation.mutate(m.id)} className="text-xs font-medium text-danger">Xóa</button>
                    </div>
                  </td>
                </tr>
              );
            })}
          </tbody>
        </table>
        {!isLoading && filtered.length === 0 && <p className="text-center text-gray-400 text-sm py-10">Không tìm thấy thuốc phù hợp.</p>}
      </div>

      {formOpen && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-black/40" onClick={() => setFormOpen(false)} />
          <div className="relative bg-white rounded-2xl w-full max-w-lg max-h-[90vh] overflow-y-auto p-6">
            <div className="flex items-center justify-between mb-4">
              <h3 className="font-display text-xl font-medium text-gray-900">{editingId ? "Sửa thuốc" : "Thêm thuốc mới"}</h3>
              <button onClick={() => setFormOpen(false)}>
                <X className="w-5 h-5 text-gray-400" />
              </button>
            </div>

            {error && <div className="mb-4 text-sm text-danger bg-danger/10 rounded-lg px-3 py-2">{error}</div>}

            <div className="grid sm:grid-cols-2 gap-4">
              <Field label="Tên thuốc" value={form.name} onChange={(v) => setForm((f) => ({ ...f, name: v }))} />
              <Field label="Hoạt chất" value={form.generic_name} onChange={(v) => setForm((f) => ({ ...f, generic_name: v }))} />
              <div>
                <label className="block text-xs font-semibold text-gray-400 uppercase tracking-wide mb-1">
                  Nhóm thuốc
                </label>

                <select
                  value={form.category}
                  onChange={(e) => {
                    const value = e.target.value;

                    setForm((f) => ({ ...f, category: value }));

                    if (value === OTHER_CATEGORY_VALUE) {
                      setNewCategoryName("");
                    }
                  }}
                  className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
                >
                  <option value="">Chọn nhóm</option>

                  {availableCategories.map((c) => (
                    <option key={c} value={c}>
                      {c}
                    </option>
                  ))}

                  <option value={OTHER_CATEGORY_VALUE}>Nhóm khác</option>
                </select>

                {form.category === OTHER_CATEGORY_VALUE && (
                  <div className="mt-2">
                    <label className="block text-xs font-semibold text-gray-500 mb-1">
                      Tên nhóm thuốc mới
                    </label>

                    <input
                      type="text"
                      value={newCategoryName}
                      onChange={(e) => setNewCategoryName(e.target.value)}
                      maxLength={50}
                      placeholder="Nhập tên nhóm thuốc..."
                      className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
                    />

                    <p className="mt-1 text-xs text-gray-400">
                      Tối đa 50 ký tự.
                    </p>
                  </div>
                )}
              </div>
              <Field label="Hạn dùng" type="date" value={form.expiry_date} onChange={(v) => setForm((f) => ({ ...f, expiry_date: v }))} />
              <Field label="Đơn vị xuất nhỏ nhất" value={form.dispensing_unit} onChange={(v) => setForm((f) => ({ ...f, dispensing_unit: v }))} />
              <Field label="Tên bao bì nhập" value={form.package_name} onChange={(v) => setForm((f) => ({ ...f, package_name: v }))} />
              <Field label={`Số ${form.dispensing_unit || "đơn vị"} trong 1 ${form.package_name || "bao bì"}`} type="number" value={form.units_per_package} onChange={(v) => setForm((f) => ({ ...f, units_per_package: v }))} />
              <p className="sm:col-span-2 -mt-2 text-xs text-gray-500">
                Tồn kho lưu theo đơn vị nhỏ nhất. Hãy khai báo đúng quy đổi trên nhãn thuốc trước khi nhập kho.
              </p>
              {!editingId && (
                <Field label={`Nhập tồn ban đầu (${form.package_name || "bao bì"})`} type="number" value={form.initial_package_quantity} onChange={(v) => setForm((f) => ({ ...f, initial_package_quantity: v }))} />
              )}
              <Field label="Đơn giá (đ)" type="number" value={form.unit_price} onChange={(v) => setForm((f) => ({ ...f, unit_price: v }))} />
              <Field label={`Ngưỡng cảnh báo (${form.dispensing_unit || "đơn vị"})`} type="number" value={form.low_stock_threshold} onChange={(v) => setForm((f) => ({ ...f, low_stock_threshold: v }))} />
              <div className="sm:col-span-2">
                <label className="block text-xs font-semibold text-gray-400 uppercase tracking-wide mb-1">Mô tả</label>
                <textarea
                  rows={2}
                  value={form.description}
                  onChange={(e) => setForm((f) => ({ ...f, description: e.target.value }))}
                  className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
                />
              </div>
              <div className="sm:col-span-2">
                <label className="block text-xs font-semibold text-gray-400 uppercase tracking-wide mb-1">Công dụng</label>
                <textarea rows={2} value={form.indication} onChange={(e) => setForm((f) => ({ ...f, indication: e.target.value }))} className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm" />
              </div>
              <div className="sm:col-span-2">
                <label className="block text-xs font-semibold text-gray-400 uppercase tracking-wide mb-1">Chống chỉ định</label>
                <textarea rows={2} value={form.contraindications} onChange={(e) => setForm((f) => ({ ...f, contraindications: e.target.value }))} className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm" />
              </div>
              <div className="sm:col-span-2">
                <label className="block text-xs font-semibold text-gray-400 uppercase tracking-wide mb-1">Tác dụng phụ thường gặp</label>
                <textarea rows={2} value={form.common_side_effects} onChange={(e) => setForm((f) => ({ ...f, common_side_effects: e.target.value }))} className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm" />
              </div>
            </div>

            <div className="flex items-center justify-end gap-3 mt-6">
              <button onClick={() => setFormOpen(false)} className="px-4 py-2.5 rounded-lg border border-gray-200 text-sm font-medium text-gray-600">
                Hủy
              </button>
              <button
                onClick={() => saveMutation.mutate()}
                disabled={
                  saveMutation.isPending ||
                  (form.category === OTHER_CATEGORY_VALUE &&
                    (!newCategoryName.trim() || newCategoryName.trim().length > 50))
                }
                className="px-4 py-2.5 rounded-lg bg-primary text-white text-sm font-medium flex items-center gap-2 disabled:opacity-60"
              >
                {saveMutation.isPending && <Loader2 className="w-4 h-4 animate-spin" />}
                {editingId ? "Lưu thay đổi" : "Thêm thuốc"}
              </button>
            </div>
          </div>
        </div>
      )}
      </>
      )}

      {receiveMedication && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <button aria-label="Đóng hộp thoại nhập kho" className="absolute inset-0 bg-black/40" onClick={() => setReceiveMedication(null)} />
          <div className="relative w-full max-w-md rounded-2xl bg-white p-6 shadow-xl">
            <div className="flex items-center justify-between">
              <h3 className="font-display text-xl font-medium text-gray-900">Nhập kho</h3>
              <button onClick={() => setReceiveMedication(null)} aria-label="Đóng"><X className="h-5 w-5 text-gray-400" /></button>
            </div>
            <p className="mt-2 text-sm font-medium text-gray-700">{receiveMedication.name}</p>
            <p className="mt-1 text-xs text-gray-500">
              Tồn hiện tại {formatNumber(receiveMedication.stock_quantity)} {receiveMedication.dispensing_unit ?? "đơn vị"}.
              {" "}1 {receiveMedication.package_name ?? "bao bì"} = {formatNumber(receiveMedication.units_per_package ?? 1)} {receiveMedication.dispensing_unit ?? "đơn vị"}.
            </p>
            {stockError && <p role="alert" className="mt-3 rounded-lg bg-red-50 p-3 text-sm text-red-700">{stockError}</p>}
            <div className="mt-4 space-y-3">
              <Field label={`Số ${receiveMedication.package_name ?? "bao bì"} nhập`} type="number" value={packageQuantity} onChange={setPackageQuantity} />
              <div>
                <label className="mb-1 block text-xs font-semibold uppercase tracking-wide text-gray-400">Ghi chú</label>
                <textarea value={receiveReason} onChange={(event) => setReceiveReason(event.target.value)} maxLength={500} rows={2} className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm" placeholder="Số hóa đơn, nhà cung cấp..." />
              </div>
              <p className="text-xs text-gray-500">
                Sẽ cộng {formatNumber(numericValue(packageQuantity) * numericValue(receiveMedication.units_per_package))} {receiveMedication.dispensing_unit ?? "đơn vị"} vào tồn kho.
              </p>
            </div>
            <div className="mt-5 flex justify-end gap-2">
              <button onClick={() => setReceiveMedication(null)} className="rounded-lg border border-gray-200 px-4 py-2 text-sm">Hủy</button>
              <button onClick={() => receiveMutation.mutate()} disabled={receiveMutation.isPending || numericValue(packageQuantity) <= 0} className="inline-flex items-center gap-2 rounded-lg bg-primary px-4 py-2 text-sm font-medium text-white disabled:opacity-50">
                {receiveMutation.isPending ? <Loader2 className="h-4 w-4 animate-spin" /> : <PackagePlus className="h-4 w-4" />} Xác nhận nhập
              </button>
            </div>
          </div>
        </div>
      )}

      {historyMedicationId !== null && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <button aria-label="Đóng lịch sử kho" className="absolute inset-0 bg-black/40" onClick={() => setHistoryMedicationId(null)} />
          <div className="relative max-h-[85vh] w-full max-w-2xl overflow-y-auto rounded-2xl bg-white p-6 shadow-xl">
            <div className="flex items-center justify-between">
              <div>
                <h3 className="font-display text-xl font-medium text-gray-900">Lịch sử kho</h3>
                <p className="text-sm text-gray-500">{medications?.find((medication) => medication.id === historyMedicationId)?.name}</p>
              </div>
              <button onClick={() => setHistoryMedicationId(null)} aria-label="Đóng"><X className="h-5 w-5 text-gray-400" /></button>
            </div>
            <div className="mt-4 divide-y divide-gray-100">
              {movementsLoading && <p className="py-8 text-center text-sm text-gray-500">Đang tải lịch sử kho...</p>}
              {movementsError && <p role="alert" className="py-8 text-center text-sm text-danger">Không thể tải lịch sử kho.</p>}
              {!movementsLoading && !movementsError && stockMovements?.map((movement) => (
                <div key={movement.id} className="flex flex-wrap items-center justify-between gap-3 py-3 text-sm">
                  <div>
                    <p className="font-medium text-gray-800">{MOVEMENT_LABEL[movement.movement_type] ?? movement.movement_type}</p>
                    <p className="text-xs text-gray-500">
                      {movement.reason ?? "—"} · {new Date(movement.created_at).toLocaleString("vi-VN")}
                      {movement.user?.email ? ` · ${movement.user.email}` : ""}
                    </p>
                  </div>
                  <span className={`font-semibold ${movement.quantity_delta > 0 ? "text-emerald-700" : "text-red-600"}`}>
                    {movement.quantity_delta > 0 ? "+" : ""}{formatNumber(movement.quantity_delta)} {medications?.find((medication) => medication.id === historyMedicationId)?.dispensing_unit ?? "đơn vị"}
                  </span>
                </div>
              ))}
              {!movementsLoading && !movementsError && !stockMovements?.length && <p className="py-10 text-center text-sm text-gray-500">Chưa có lịch sử kho.</p>}
            </div>
          </div>
        </div>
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