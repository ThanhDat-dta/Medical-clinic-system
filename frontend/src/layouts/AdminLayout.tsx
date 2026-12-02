import { NavLink, Outlet, useNavigate, useLocation, Navigate } from "react-router-dom";
import { format } from "date-fns";
import { vi } from "date-fns/locale";
import {
  LayoutGrid, Users, CalendarClock, CalendarDays, CalendarRange, Pill, Newspaper, ShieldCheck, Settings,
  LogOut, MessageSquareText, BarChart3, Bot, UserRound,
} from "lucide-react";
import { useAuth } from "../hooks/authContext";
import NotificationBell from "../components/NotificationBell";

const NAV = [
  { to: "/admin", label: "Tổng quan", icon: LayoutGrid, end: true },
  { to: "/admin/doctors", label: "Quản lý bác sĩ", icon: Users },
  { to: "/admin/schedule-requests", label: "Xác nhận ca làm việc", icon: CalendarClock },
  { to: "/admin/schedules", label: "Khung giờ bác sĩ", icon: CalendarRange },
  { to: "/admin/appointments", label: "Quản lý lịch hẹn", icon: CalendarDays },
  { to: "/admin/patients", label: "Quản lý bệnh nhân", icon: UserRound },
  { to: "/admin/reports", label: "Báo cáo", icon: BarChart3 },
  { to: "/admin/chat-knowledge", label: "Dữ liệu chatbot AI", icon: Bot },
  { to: "/admin/medications", label: "Quản lý thuốc", icon: Pill },
  { to: "/admin/articles", label: "Đăng bài / Tin tức", icon: Newspaper },
  { to: "/admin/reviews", label: "Đánh giá bệnh nhân", icon: MessageSquareText },
  { to: "/admin/verifications", label: "Xác nhận thông tin", icon: ShieldCheck },
  { to: "/admin/settings", label: "Cài đặt hệ thống", icon: Settings },
];

export default function AdminLayout() {
  const { user, logout } = useAuth();
  const navigate = useNavigate();
  const location = useLocation();

  const currentNav = NAV.find((n) => (n.end ? location.pathname === n.to : location.pathname.startsWith(n.to)));
  const visibleNav = user?.role === "receptionist"
    ? NAV.filter((item) => item.to === "/admin/appointments" || item.to === "/admin/patients" || item.to === "/admin/medications")
    : user?.role === "admin"
      ? NAV
      : NAV.filter((item) => item.to !== "/admin/reports" && item.to !== "/admin/reviews" && item.to !== "/admin/chat-knowledge");
  const displayName = user?.email ?? "Admin";
  const initials = displayName.charAt(0).toUpperCase();

  function handleLogout() {
    logout();
    navigate("/");
  }

  if (user?.role === "receptionist" && location.pathname === "/admin") {
    return <Navigate to="/admin/appointments" replace />;
  }

  return (
    <div className="min-h-screen flex bg-gray-50">
      <aside className="w-72 shrink-0 bg-darkbg text-white flex flex-col">
        <div className="h-20 flex items-center gap-2.5 px-5 border-b border-white/10">
          <img src="/clinic-logo.svg" alt="" className="h-9 w-9 shrink-0 rounded-xl" />
          <div>
            <p className="font-semibold text-sm">Phòng Khám Master</p>
            <p className="text-[11px] text-gray-400">{user?.role === "receptionist" ? "Lễ tân" : "Quản trị viên"}</p>
          </div>
        </div>

        <nav className="flex-1 p-3 space-y-1 overflow-y-auto">
          {visibleNav.map(({ to, label, icon: Icon, end }) => (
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
              {initials}
            </div>
            <div className="min-w-0 flex-1">
              <p className="text-sm font-medium truncate">Admin Hệ thống</p>
              <p className="text-[11px] text-gray-400 truncate">{displayName}</p>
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
            <p className="font-semibold text-gray-900 text-sm">{currentNav?.label ?? "Quản trị"}</p>
            <p className="text-xs text-gray-400">{format(new Date(), "EEEE, dd 'Tháng' M, yyyy", { locale: vi })}</p>
          </div>
          <div className="ml-auto flex items-center gap-3">
            <NotificationBell />
            <div className="w-9 h-9 rounded-full bg-primary text-white flex items-center justify-center text-xs font-semibold">
              {initials}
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