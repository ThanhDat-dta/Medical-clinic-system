import { useRef, useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { ExternalLink, FileText, Loader2, Upload } from "lucide-react";
import { format, parseISO } from "date-fns";
import { api } from "../services/api";
import { getApiErrorMessage } from "../utils/apiError";

interface MedicalImage {
  id: number;
  patient_id: number;
  appointment_id: number | null;
  uploaded_by: "patient" | "doctor";
  image_type: "wound_photo" | "lab_result" | "prescription_scan" | "other";
  file_size_kb: number;
  visibility: string;
  created_at: string;
}

const IMAGE_TYPE_LABELS: Record<MedicalImage["image_type"], string> = {
  wound_photo: "Ảnh tổn thương",
  lab_result: "Kết quả xét nghiệm",
  prescription_scan: "Ảnh đơn thuốc",
  other: "Tài liệu khác",
};

export default function MedicalImagesPanel({
  patientId,
  canUpload,
  appointmentId,
}: {
  patientId?: number;
  canUpload: boolean;
  appointmentId?: number;
}) {
  const queryClient = useQueryClient();
  const fileRef = useRef<HTMLInputElement>(null);
  const [imageType, setImageType] = useState<MedicalImage["image_type"]>("other");
  const [error, setError] = useState<string | null>(null);

  const { data: images, isLoading, isError } = useQuery({
    queryKey: ["medical-images", patientId],
    queryFn: async () =>
      (await api.get<{ medical_images: MedicalImage[] }>("/medical-images", {
        params: { patient_id: patientId },
      })).data.medical_images,
    enabled: !!patientId,
  });

  const uploadMutation = useMutation({
    mutationFn: async (file: File) => {
      const formData = new FormData();
      formData.append("file", file);
      formData.append("image_type", imageType);
      if (patientId) formData.append("patient_id", String(patientId));
      if (appointmentId) formData.append("appointment_id", String(appointmentId));
      return api.post("/medical-images", formData, {
        headers: { "Content-Type": "multipart/form-data" },
      });
    },
    onSuccess: async () => {
      setError(null);
      await queryClient.invalidateQueries({ queryKey: ["medical-images", patientId] });
    },
    onError: (uploadError: unknown) =>
      setError(getApiErrorMessage(uploadError, "Không thể tải tệp y tế lên. Vui lòng thử lại.")),
  });

  async function openImage(id: number) {
    setError(null);
    const preview = window.open("about:blank", "_blank");
    if (!preview) {
      setError("Trình duyệt đã chặn cửa sổ xem tài liệu. Hãy cho phép mở cửa sổ bật lên rồi thử lại.");
      return;
    }
    preview.opener = null;
    try {
      const { data } = await api.get<{ url: string }>(`/medical-images/${id}/url`);
      preview.location.href = data.url;
    } catch (openError: unknown) {
      preview.close();
      setError(getApiErrorMessage(openError, "Không thể mở tệp y tế."));
    }
  }

  function selectFile(file?: File) {
    if (!file) return;
    const allowedTypes = ["image/jpeg", "image/png", "image/gif", "image/webp", "application/pdf"];
    if (!allowedTypes.includes(file.type)) {
      setError("Chỉ chấp nhận ảnh JPEG, PNG, GIF, WebP hoặc PDF.");
      return;
    }
    if (file.size > 30 * 1024 * 1024) {
      setError("Tệp y tế không được vượt quá 30 MB.");
      return;
    }
    setError(null);
    uploadMutation.mutate(file);
  }

  return (
    <section className="rounded-2xl border border-gray-100 bg-white p-5">
      <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
        <div>
          <h2 className="font-semibold text-gray-900">Ảnh và tài liệu y tế</h2>
          <p className="mt-1 text-xs text-gray-500">Tệp được lưu riêng tư và chỉ mở bằng liên kết có thời hạn.</p>
        </div>
        {canUpload && (
          <div className="flex items-center gap-2">
            <select
              aria-label="Loại tài liệu y tế"
              value={imageType}
              onChange={(event) => setImageType(event.target.value as MedicalImage["image_type"])}
              className="rounded-lg border border-gray-200 px-2.5 py-2 text-xs"
            >
              {Object.entries(IMAGE_TYPE_LABELS).map(([value, label]) => (
                <option key={value} value={value}>{label}</option>
              ))}
            </select>
            <input
              ref={fileRef}
              type="file"
              accept="image/jpeg,image/png,image/gif,image/webp,application/pdf"
              className="hidden"
              onChange={(event) => {
                const file = event.target.files?.[0];
                event.target.value = "";
                selectFile(file);
              }}
            />
            <button
              type="button"
              onClick={() => fileRef.current?.click()}
              disabled={uploadMutation.isPending}
              className="flex items-center gap-2 rounded-lg bg-primary px-3 py-2 text-xs font-medium text-white disabled:opacity-60"
            >
              {uploadMutation.isPending
                ? <Loader2 className="h-3.5 w-3.5 animate-spin" />
                : <Upload className="h-3.5 w-3.5" />}
              Tải tệp lên
            </button>
          </div>
        )}
      </div>

      {error && <p role="alert" className="mb-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-danger">{error}</p>}
      {isError && <p role="alert" className="text-sm text-danger">Không thể tải danh sách tệp y tế.</p>}
      {isLoading && <p className="text-sm text-gray-400">Đang tải tài liệu...</p>}
      {!isLoading && !isError && images?.length === 0 && (
        <p className="rounded-lg bg-gray-50 py-6 text-center text-sm text-gray-400">Chưa có ảnh hoặc tài liệu y tế.</p>
      )}
      {!!images?.length && (
        <ul className="divide-y divide-gray-100">
          {images.map((image) => (
            <li key={image.id} className="flex items-center gap-3 py-3">
              <FileText className="h-5 w-5 shrink-0 text-primary" />
              <div className="min-w-0 flex-1">
                <p className="truncate text-sm font-medium text-gray-800">{IMAGE_TYPE_LABELS[image.image_type]}</p>
                <p className="text-xs text-gray-400">
                  {format(parseISO(image.created_at), "dd/MM/yyyy HH:mm")} · {(image.file_size_kb / 1024).toFixed(1)} MB
                </p>
              </div>
              <button
                type="button"
                onClick={() => void openImage(image.id)}
                className="flex items-center gap-1 text-xs font-medium text-primary"
              >
                Mở <ExternalLink className="h-3.5 w-3.5" />
              </button>
            </li>
          ))}
        </ul>
      )}
    </section>
  );
}
