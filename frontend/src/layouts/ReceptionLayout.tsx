import { useState } from "react";
import { CalendarDays, LayoutDashboard, LogOut, Menu, UsersRound, X } from "lucide-react";
import { NavLink, Outlet, useLocation, useNavigate } from "react-router-dom";
import { useAuth } from "../hooks/authContext";

const NAV = [
  { to: "/reception", label: "Tổng quan", icon: LayoutDashboard, end: true },
  { to: "/reception/patients", label: "Bệnh nhân", icon: UsersRound, end: false },
  { to: "/reception/schedules", label: "Lịch bác sĩ", icon: CalendarDays, end: false },
];

export default function ReceptionLayout() {
  const { user, logout } = useAuth();
  const navigate = useNavigate();
  const location = useLocation();
  const [sidebarOpen, setSidebarOpen] = useState(false);
  const pageTitle = location.pathname === "/reception/patients"
    ? "Quản lý bệnh nhân"
    : location.pathname === "/reception/schedules"
      ? "Lịch bác sĩ"
      : "Tổng quan tiếp nhận";

  function handleLogout() {
    logout();
    navigate("/login", { replace: true });
  }

  return (
    <div className="min-h-screen bg-gray-50 text-gray-900">
      {sidebarOpen && (
        <button
          type="button"
          aria-label="Đóng menu"
          className="fixed inset-0 z-30 bg-black/40 lg:hidden"
          onClick={() => setSidebarOpen(false)}
        />
      )}

      <aside
        className={`fixed inset-y-0 left-0 z-40 flex w-72 flex-col bg-darkbg text-white transition-transform lg:translate-x-0 ${
          sidebarOpen ? "translate-x-0" : "-translate-x-full"
        }`}
      >
        <div className="flex h-20 items-center gap-2.5 border-b border-white/10 px-5">
          <img src="/clinic-logo.svg" alt="" className="h-9 w-9 shrink-0 rounded-xl" />
          <div className="min-w-0 flex-1">
            <p className="text-sm font-semibold">Phòng Khám Master</p>
            <p className="text-[11px] text-gray-400">Khu vực lễ tân</p>
          </div>
          <button
            type="button"
            aria-label="Đóng menu"
            className="rounded-lg p-2 text-gray-300 hover:bg-white/10 lg:hidden"
            onClick={() => setSidebarOpen(false)}
          >
            <X className="h-5 w-5" />
          </button>
        </div>

        <nav aria-label="Điều hướng lễ tân" className="flex-1 space-y-1 overflow-y-auto p-3">
          {NAV.map(({ to, label, icon: Icon, end }) => (
            <NavLink
              key={to}
              to={to}
              end={end}
              onClick={() => setSidebarOpen(false)}
              className={({ isActive }) =>
                `flex items-center gap-3 rounded-xl px-3.5 py-2.5 text-sm font-medium transition-colors ${
                  isActive ? "bg-primary text-white" : "text-gray-300 hover:bg-white/5"
                }`
              }
            >
              <Icon className="h-4 w-4" />
              {label}
            </NavLink>
          ))}
        </nav>

        <div className="border-t border-white/10 p-3">
          <div className="flex items-center gap-2.5 px-2 py-2">
            <div className="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-primary text-xs font-semibold">
              {(user?.email ?? user?.phone ?? "LT").charAt(0).toUpperCase()}
            </div>
            <div className="min-w-0 flex-1">
              <p className="truncate text-sm font-medium">Lễ tân</p>
              <p className="truncate text-[11px] text-gray-400">{user?.email ?? user?.phone}</p>
            </div>
          </div>
          <button
            type="button"
            onClick={handleLogout}
            className="mt-1 flex w-full items-center gap-2.5 rounded-xl px-3.5 py-2.5 text-sm font-medium text-red-300 hover:bg-red-500/10"
          >
            <LogOut className="h-4 w-4" />
            Đăng xuất
          </button>
        </div>
      </aside>

      <div className="flex min-h-screen min-w-0 flex-col lg:pl-72">
        <header className="flex h-16 items-center gap-3 border-b border-gray-100 bg-white px-4 sm:px-6">
          <button
            type="button"
            aria-label="Mở menu"
            className="rounded-lg p-2 text-gray-600 hover:bg-gray-100 lg:hidden"
            onClick={() => setSidebarOpen(true)}
          >
            <Menu className="h-5 w-5" />
          </button>
          <p className="text-sm font-semibold text-gray-900">{pageTitle}</p>
          <div className="ml-auto hidden text-sm text-gray-500 sm:block">
            {user?.email ?? user?.phone}
          </div>
        </header>

        <main className="flex-1 p-4 sm:p-6 lg:p-8">
          <Outlet />
        </main>
      </div>
    </div>
  );
}
