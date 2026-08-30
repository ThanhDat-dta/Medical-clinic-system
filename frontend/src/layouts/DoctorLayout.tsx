import { NavLink, Outlet, useNavigate, useLocation } from "react-router-dom";
import { useQuery } from "@tanstack/react-query";
import { format } from "date-fns";
import { vi } from "date-fns/locale";
import {
  LayoutGrid, CalendarDays, Clock, Users, Settings, HeartPulse, Bell, LogOut,
} from "lucide-react";
import { useAuth } from "../hooks/useAuth";
import { api } from "../services/api";

const NAV = [
  { to: "/doctor", label: "Tổng quan", icon: LayoutGrid, end: true },
  { to: "/doctor/schedule", label: "Lịch làm việc", icon: CalendarDays },
  { to: "/doctor/today", label: "Lịch hẹn hôm nay", icon: Clock },
  { to: "/doctor/patients", label: "Hồ sơ bệnh nhân", icon: Users },
  { to: "/doctor/settings", label: "Cài đặt", icon: Settings },
];

export default function DoctorLayout() {
  const { user, logout } = useAuth();
  const navigate = useNavigate();
  const location = useLocation();

  const { data } = useQuery({
    queryKey: ["doctor", "profile-mini"],
    queryFn: async () => (await api.get("/doctor/profile")).data.doctor,
    staleTime: 60_000,
  });

  const displayName = data?.doctor_profile?.display_name ?? user?.email ?? "Bác sĩ";
  const specialtyName = data?.specialty?.name ?? "";
  const initials = displayName
    .replace(/^BS\.?\s*/i, "")
    .split(" ")
    .slice(-2)
    .map((w: string) => w.charAt(0))
    .join("")
    .toUpperCase();

  const currentNav = NAV.find((n) => (n.end ? location.pathname === n.to : location.pathname.startsWith(n.to)));

  function handleLogout() {
    logout();
    navigate("/");
  }

  return (
    <div className="min-h-screen flex bg-gray-50">
      <aside className="w-72 shrink-0 bg-darkbg text-white flex flex-col">
        <div className="h-20 flex items-center gap-2.5 px-5 border-b border-white/10">
          <div className="w-9 h-9 rounded-xl bg-primary flex items-center justify-center shrink-0">
            <HeartPulse className="w-5 h-5" />
          </div>
          <div>
            <p className="font-semibold text-sm">Phòng Khám ABC</p>
            <p className="text-[11px] text-gray-400">Cổng thông tin bác sĩ</p>
          </div>
        </div>

        <nav className="flex-1 p-3 space-y-1">
          {NAV.map(({ to, label, icon: Icon, end }) => (
            <NavLink
              key={to}
              to={to}
              end={end}
              className={({ isActive }) =>
                `flex items-center gap-3 px-3.5 py-2.5 rounded-xl text-sm font-medium transition-colors ${
                  isActive ? "bg-primary text-white" : "text-gray-300 hover:bg-white/5"
                }`
              }
            >
              <Icon className="w-4 h-4" />
              {label}
            </NavLink>
          ))}
        </nav>

        <div className="p-3 border-t border-white/10">
          <div className="flex items-center gap-2.5 px-2 py-2">
            <div className="w-9 h-9 rounded-full bg-primary flex items-center justify-center text-xs font-semibold shrink-0">
              {initials || "BS"}
            </div>
            <div className="min-w-0 flex-1">
              <p className="text-sm font-medium truncate">{displayName}</p>
              <p className="text-[11px] text-gray-400 truncate">{specialtyName}</p>
            </div>
          </div>
          <button
            onClick={handleLogout}
            className="w-full flex items-center gap-2.5 px-3.5 py-2.5 rounded-xl text-sm font-medium text-danger hover:bg-red-500/10 mt-1"
          >
            <LogOut className="w-4 h-4" /> Đăng xuất
          </button>
        </div>
      </aside>

      <div className="flex-1 flex flex-col min-w-0">
        <header className="h-16 bg-white border-b border-gray-100 flex items-center px-6 gap-3">
          <div>
            <p className="font-semibold text-gray-900 text-sm">{currentNav?.label ?? "Cổng bác sĩ"}</p>
            <p className="text-xs text-gray-400">{format(new Date(), "EEEE, dd 'Tháng' M, yyyy", { locale: vi })}</p>
          </div>
          <div className="ml-auto flex items-center gap-3">
            <button className="w-9 h-9 rounded-full flex items-center justify-center text-gray-400 hover:bg-gray-50 relative">
              <Bell className="w-4 h-4" />
            </button>
            <div className="w-9 h-9 rounded-full bg-primary text-white flex items-center justify-center text-xs font-semibold">
              {initials || "BS"}
            </div>
          </div>
        </header>

        <main className="flex-1 p-6 overflow-y-auto">
          <Outlet />
        </main>
      </div>
    </div>
  );
}