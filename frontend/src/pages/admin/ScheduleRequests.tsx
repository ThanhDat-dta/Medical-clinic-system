import { useRef, useState } from "react";
import { useQuery, useMutation, useQueryClient } from "@tanstack/react-query";
import { Check, X, Clock } from "lucide-react";
import { api } from "../../services/api";
import type { ScheduleRequestGroup } from "../../types";
import { getApiErrorMessage } from "../../utils/apiError";

const WEEKDAY_LABEL = ["CN", "T2", "T3", "T4", "T5", "T6", "T7"];
const SHIFT_LABEL: Record<string, string> = { morning: "Ca sáng", afternoon: "Ca chiều", evening: "Ca tối" };

type ReviewAction =
  | { kind: "approve-all" | "reject-all"; group: ScheduleRequestGroup }
  | { kind: "approve" | "reject"; id: number };

export default function AdminScheduleRequests() {
  const queryClient = useQueryClient();
  const [selectedKey, setSelectedKey] = useState<string | null>(null);
  const [mutationError, setMutationError] = useState<string | null>(null);
  const submissionLock = useRef(false);

  const { data: requests, isLoading, isError, error } = useQuery({
    queryKey: ["admin", "schedule-requests"],
    queryFn: async () => (await api.get<{ requests: ScheduleRequestGroup[] }>("/admin/schedule-requests")).data.requests,
  });

  const activeKey = selectedKey ?? requests?.[0]?.group_key;
  const active = requests?.find((g) => g.group_key === activeKey);

  const reviewMutation = useMutation({
    mutationFn: async (action: ReviewAction) => {
      if ("group" in action) {
        return api.patch(`/admin/schedule-requests/${action.kind}`, {
          doctor_id: action.group.doctor_id,
          submitted_date: action.group.submitted_date,
        });
      }
      return api.patch(`/admin/schedules/${action.id}/${action.kind}`);
    },
    retry: false,
    onSuccess: async () => {
      setMutationError(null);
      await queryClient.invalidateQueries({ queryKey: ["admin", "schedule-requests"] });
    },
    onError: (failure) => {
      setMutationError(getApiErrorMessage(failure, "Không thể xử lý yêu cầu ca làm việc."));
    },
    onSettled: () => {
      submissionLock.current = false;
    },
  });

  function submit(action: ReviewAction) {
    if (submissionLock.current) return;
    submissionLock.current = true;
    setMutationError(null);
    reviewMutation.mutate(action);
  }

  return (
    <div className="grid lg:grid-cols-[360px_1fr] gap-6 items-start">
      {(mutationError || isError) && (
        <p role="alert" className="lg:col-span-2 text-sm text-danger">
          {mutationError || getApiErrorMessage(error, "Không thể tải yêu cầu ca làm việc.")}
        </p>
      )}
      <div className="bg-white rounded-2xl border border-gray-100 overflow-hidden">
        <div className="p-4 border-b border-gray-100">
          <p className="font-semibold text-gray-900">
            Yêu cầu ca làm <span className="text-primary">{requests?.length ?? 0} chờ</span>
          </p>
        </div>
        <div className="divide-y divide-gray-100 max-h-[70vh] overflow-y-auto">
          {requests?.map((g) => (
            <button
              key={g.group_key}
              onClick={() => setSelectedKey(g.group_key)}
              className={`w-full text-left px-4 py-3 ${activeKey === g.group_key ? "bg-primary/5" : "hover:bg-gray-50"}`}
            >
              <p className="text-sm font-medium text-gray-900">{g.doctor.doctor_profile?.display_name}</p>
              <p className="text-xs text-gray-400">
                {g.doctor.specialty?.name} · {g.rows.length} ca đăng ký
              </p>
              <span className="inline-block text-[11px] font-medium px-2 py-0.5 rounded-full bg-amber-100 text-amber-700 mt-1">
                Chờ duyệt
              </span>
            </button>
          ))}
          {!isLoading && !isError && (!requests || requests.length === 0) && (
            <p className="text-center text-gray-400 text-sm py-10">Không có yêu cầu nào đang chờ duyệt.</p>
          )}
        </div>
      </div>

      {active && (
        <div className="bg-white rounded-2xl border border-gray-100 p-5">
          <div className="flex items-start justify-between flex-wrap gap-3">
            <div>
              <p className="font-display text-lg font-medium text-gray-900">{active.doctor.doctor_profile?.display_name}</p>
              <p className="text-sm text-gray-500">{active.doctor.specialty?.name}</p>
              <p className="text-xs text-gray-400 mt-1">Nộp ngày: {new Date(active.submitted_date).toLocaleDateString("vi-VN")}</p>
            </div>
            <div className="flex gap-2">
              <button
                onClick={() => submit({ kind: "approve-all", group: active })}
                disabled={reviewMutation.isPending}
                className="flex items-center gap-1.5 text-sm font-medium px-3 py-2 rounded-lg bg-success text-white"
              >
                <Check className="w-4 h-4" /> Duyệt tất cả
              </button>
              <button
                onClick={() => submit({ kind: "reject-all", group: active })}
                disabled={reviewMutation.isPending}
                className="flex items-center gap-1.5 text-sm font-medium px-3 py-2 rounded-lg border border-danger/30 text-danger"
              >
                <X className="w-4 h-4" /> Từ chối
              </button>
            </div>
          </div>

          <p className="text-xs font-semibold text-gray-400 uppercase tracking-wide mt-5 mb-2">
            {active.rows.length} ca đăng ký
          </p>
          <div className="space-y-2">
            {active.rows.map((r) => (
              <div key={r.id} className="flex items-center justify-between gap-3 border border-gray-100 rounded-xl px-4 py-3">
                <div className="flex items-center gap-3 text-sm flex-wrap">
                  <span className="font-medium text-gray-900 w-10">{WEEKDAY_LABEL[r.day_of_week]}</span>
                  <span className="text-gray-500">{SHIFT_LABEL[r.shift]}</span>
                  <span className="text-gray-700">{r.start_time.slice(0, 5)}–{r.end_time.slice(0, 5)}</span>
                  {r.room && (
                    <span className="text-xs font-medium px-2 py-0.5 rounded-full bg-blue-50 text-primary">{r.room}</span>
                  )}
                </div>
                <div className="flex gap-2 shrink-0">
                  <button aria-label={`Duyệt ca ${r.id}`} disabled={reviewMutation.isPending} onClick={() => submit({ kind: "approve", id: r.id })} className="w-7 h-7 rounded-lg bg-success/10 text-success flex items-center justify-center">
                    <Check className="w-3.5 h-3.5" />
                  </button>
                  <button aria-label={`Từ chối ca ${r.id}`} disabled={reviewMutation.isPending} onClick={() => submit({ kind: "reject", id: r.id })} className="w-7 h-7 rounded-lg bg-danger/10 text-danger flex items-center justify-center">
                    <X className="w-3.5 h-3.5" />
                  </button>
                </div>
              </div>
            ))}
          </div>

          {active.note && (
            <div className="mt-4 bg-amber-50 rounded-xl p-3 flex items-start gap-2">
              <Clock className="w-4 h-4 text-amber-600 mt-0.5 shrink-0" />
              <div>
                <p className="text-xs font-semibold text-amber-700 uppercase tracking-wide">Ghi chú của bác sĩ</p>
                <p className="text-sm text-gray-700">{active.note}</p>
              </div>
            </div>
          )}
        </div>
      )}
    </div>
  );
}