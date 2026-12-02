import { useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Bell, CheckCheck } from "lucide-react";
import { format, parseISO } from "date-fns";
import { api } from "../services/api";
import type { AppNotification } from "../types";
import { getApiErrorMessage } from "../utils/apiError";

export default function NotificationBell() {
  const queryClient = useQueryClient();
  const [open, setOpen] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const { data: notifications, isError } = useQuery({
    queryKey: ["notifications", "mine"],
    queryFn: async () =>
      (await api.get<{ notifications: AppNotification[] }>("/notifications")).data.notifications,
    refetchInterval: 30_000,
  });
  const markReadMutation = useMutation({
    mutationFn: async (id: number) => api.patch(`/notifications/${id}/read`),
    onSuccess: async () => {
      setError(null);
      await queryClient.invalidateQueries({ queryKey: ["notifications", "mine"] });
    },
    onError: (requestError: unknown) =>
      setError(getApiErrorMessage(requestError, "Không thể cập nhật thông báo.")),
  });
  const markAllMutation = useMutation({
    mutationFn: async () => api.patch("/notifications/mark-all-read"),
    onSuccess: async () => {
      setError(null);
      await queryClient.invalidateQueries({ queryKey: ["notifications", "mine"] });
    },
    onError: (requestError: unknown) =>
      setError(getApiErrorMessage(requestError, "Không thể cập nhật thông báo.")),
  });
  const unreadCount = notifications?.filter((notification) => !notification.is_read).length ?? 0;

  return (
    <div className="relative">
      <button
        type="button"
        aria-label={`Thông báo${unreadCount ? `, ${unreadCount} chưa đọc` : ""}`}
        aria-expanded={open}
        onClick={() => setOpen((current) => !current)}
        className="relative flex h-9 w-9 items-center justify-center rounded-full text-gray-400 hover:bg-gray-50"
      >
        <Bell className="h-4 w-4" />
        {unreadCount > 0 && (
          <span className="absolute -right-0.5 -top-0.5 flex min-h-4 min-w-4 items-center justify-center rounded-full bg-danger px-1 text-[9px] font-bold text-white">
            {unreadCount > 99 ? "99+" : unreadCount}
          </span>
        )}
      </button>
      {open && (
        <div className="absolute right-0 top-11 z-50 w-80 overflow-hidden rounded-xl border border-gray-100 bg-white shadow-xl">
          <div className="flex items-center justify-between border-b border-gray-100 px-4 py-3">
            <p className="text-sm font-semibold text-gray-900">Thông báo</p>
            <button
              type="button"
              onClick={() => markAllMutation.mutate()}
              disabled={!unreadCount || markAllMutation.isPending}
              className="flex items-center gap-1 text-xs font-medium text-primary disabled:opacity-40"
            >
              <CheckCheck className="h-3.5 w-3.5" /> Đọc tất cả
            </button>
          </div>
          {error && <p role="alert" className="px-4 py-2 text-xs text-danger">{error}</p>}
          {isError && <p role="alert" className="px-4 py-2 text-xs text-danger">Không thể tải thông báo.</p>}
          <div className="max-h-96 divide-y divide-gray-100 overflow-y-auto">
            {notifications?.map((notification) => (
              <button
                key={notification.id}
                type="button"
                onClick={() => {
                  if (!notification.is_read) markReadMutation.mutate(notification.id);
                }}
                className={`w-full px-4 py-3 text-left hover:bg-gray-50 ${notification.is_read ? "" : "bg-blue-50/60"}`}
              >
                <span className="flex items-start gap-2">
                  {!notification.is_read && <span className="mt-1.5 h-2 w-2 shrink-0 rounded-full bg-primary" />}
                  <span className="min-w-0 flex-1">
                    <span className="block text-sm font-medium text-gray-800">{notification.title}</span>
                    {notification.content && <span className="mt-0.5 block text-xs text-gray-500">{notification.content}</span>}
                    <span className="mt-1 block text-[10px] text-gray-400">
                      {format(parseISO(notification.created_at), "dd/MM/yyyy HH:mm")}
                    </span>
                  </span>
                </span>
              </button>
            ))}
            {!notifications?.length && (
              <p className="px-4 py-8 text-center text-sm text-gray-400">Chưa có thông báo.</p>
            )}
          </div>
        </div>
      )}
    </div>
  );
}
