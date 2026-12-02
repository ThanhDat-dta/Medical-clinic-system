import { NavLink, Outlet, useNavigate } from "react-router-dom";
import { useState } from "react";
import {
  CalendarDays, LayoutDashboard, Users, Pill, Stethoscope,
  Moon, Sun, LogOut, Menu, X,
} from "lucide-react";
import type { IconComponent } from "../types";
import { useAuth } from "../hooks/authContext";
import { toggleTheme } from "../utils/theme";
import ChatWidget from "../components/ChatWidget";

const NAV_BY_ROLE: Record<string, { to: string; label: string; icon: IconComponent }[]> = {
  patient: [
    { to: "/", label: "Trang chủ / Lịch khám", icon: CalendarDays },
    { to: "/patient/book", label: "Đặt lịch khám", icon: Stethoscope },
  ],
  doctor: [
    { to: "/doctor", label: "Lịch khám hôm nay", icon: CalendarDays },
  ],
  admin: [
    { to: "/admin", label: "Tổng quan", icon: LayoutDashboard },
    { to: "/admin/doctors", label: "Quản lý bác sĩ", icon: Users },
    { to: "/admin/medications", label: "Danh mục thuốc", icon: Pill },
  ],
  receptionist: [
    { to: "/admin", label: "Tổng quan", icon: LayoutDashboard },
  ],
};

export default function AppLayout() {
  const { user, logout } = useAuth();
  const navigate = useNavigate();
  const [isDark, setIsDark] = useState(document.documentElement.classList.contains("dark"));
  const [sidebarOpen, setSidebarOpen] = useState(false);

  const navItems = user ? NAV_BY_ROLE[user.role] ?? [] : [];

  function handleLogout() {
    logout();
    navigate("/login");
  }

  return (
    <div className="min-h-screen flex bg-gray-50 dark:bg-darkbg">
      {/* Sidebar */}
      <aside
        className={`fixed lg:static z-30 inset-y-0 left-0 w-64 bg-white dark:bg-darksurface border-r border-gray-200 dark:border-gray-800 transform transition-transform lg:translate-x-0 ${
          sidebarOpen ? "translate-x-0" : "-translate-x-full"
        }`}
      >
        <div className="h-16 flex items-center gap-2 px-5 border-b border-gray-200 dark:border-gray-800">
          <img src="/clinic-logo.svg" alt="" className="h-8 w-8 rounded-lg" />
          <span className="font-semibold text-gray-900 dark:text-white">Phòng Khám Master</span>
          <button className="ml-auto lg:hidden" onClick={() => setSidebarOpen(false)}>
            <X className="w-5 h-5" />
          </button>
        </div>

        <nav className="p-3 space-y-1">
          {navItems.map(({ to, label, icon: Icon }) => (
            <NavLink
              key={to}
              to={to}
              end
              className={({ isActive }) =>
                `flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm font-medium transition-colors ${
                  isActive
                    ? "bg-primary/10 text-primary"
                    : "text-gray-600 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-800"
                }`
              }
            >
              <Icon className="w-4 h-4" />
              {label}
            </NavLink>
          ))}
        </nav>
      </aside>

      {/* Main column */}
      <div className="flex-1 flex flex-col min-w-0">
        <header className="h-16 bg-white dark:bg-darksurface border-b border-gray-200 dark:border-gray-800 flex items-center px-4 lg:px-6 gap-3">
          <button className="lg:hidden" onClick={() => setSidebarOpen(true)}>
            <Menu className="w-5 h-5" />
          </button>
          <div className="ml-auto flex items-center gap-3">
            <button
              onClick={() => setIsDark(toggleTheme() === "dark")}
              className="w-9 h-9 rounded-full flex items-center justify-center text-gray-500 hover:bg-gray-100 dark:hover:bg-gray-800"
              aria-label="Chuyển giao diện sáng/tối"
            >
              {isDark ? <Sun className="w-4 h-4" /> : <Moon className="w-4 h-4" />}
            </button>
            <div className="text-sm text-gray-600 dark:text-gray-300 hidden sm:block">
              {user?.email ?? user?.phone}
            </div>
            <button
              onClick={handleLogout}
              className="flex items-center gap-1.5 text-sm text-danger hover:underline"
            >
              <LogOut className="w-4 h-4" /> Đăng xuất
            </button>
          </div>
        </header>

        <main className="flex-1 p-4 lg:p-8">
          <Outlet />
        </main>
      </div>

      {user?.role === "patient" && <ChatWidget />}
    </div>
  );
}
