import { useState } from "react";
import { Link, useNavigate } from "react-router-dom";
import { Menu, X, Phone, ChevronDown, LogOut, User as UserIcon } from "lucide-react";
import { useAuth } from "../hooks/authContext";
import NotificationBell from "./NotificationBell";

const NAV_LINKS = [
  { label: "Trang chủ", to: "/" },
  { label: "Chuyên khoa", to: "/#specialties" },
  { label: "Bác sĩ", to: "/doctors" },
  { label: "Tin tức sức khỏe", to: "/articles" },
  { label: "Liên hệ", to: "/#contact" },
];

export default function PublicNavbar() {
  const { user, logout } = useAuth();
  const navigate = useNavigate();
  const [open, setOpen] = useState(false);
  const [userMenuOpen, setUserMenuOpen] = useState(false);

  function goToBooking() {
    if (user?.role === "patient") navigate("/patient/book");
    else navigate("/login");
  }

  function handleLogout() {
    logout();
    setUserMenuOpen(false);
    navigate("/");
  }

  const dashboardPath = user?.role === "patient" ? "/profile" : user?.role === "doctor" ? "/doctor" : "/admin";
  const displayName = user?.email ?? user?.phone ?? "Tài khoản";
  const initial = displayName.charAt(0).toUpperCase();

  return (
    <header className="sticky top-0 z-40 bg-white/95 backdrop-blur border-b border-gray-100">
      <div className="max-w-7xl mx-auto px-4 lg:px-8 h-16 flex items-center gap-6">
        <Link to="/" className="flex items-center gap-2 shrink-0">
          <img src="/clinic-logo.svg" alt="" className="h-9 w-9 rounded-xl" />
          <div className="leading-tight">
            <p className="font-semibold text-gray-900">Phòng Khám Master</p>
            <p className="text-[10px] tracking-widest text-gray-400 uppercase">Đặt lịch khám</p>
          </div>
        </Link>

        <nav className="hidden md:flex items-center gap-6 text-sm font-medium text-gray-600">
          {NAV_LINKS.map((l) =>
            l.to.startsWith("/#") ? (
              <a key={l.to} href={l.to} className="hover:text-primary transition-colors">
                {l.label}
              </a>
            ) : (
              <Link key={l.to} to={l.to} className="hover:text-primary transition-colors">
                {l.label}
              </Link>
            )
          )}
        </nav>

        <div className="ml-auto hidden md:flex items-center gap-4">
          <a href="tel:1900123456" className="flex items-center gap-1.5 text-sm text-gray-600">
            <Phone className="w-4 h-4 text-primary" /> 1900 123 456
          </a>
          {user?.role === "patient" && <NotificationBell />}
          {user ? (
            <div className="relative">
              <button
                onClick={() => setUserMenuOpen(!userMenuOpen)}
                className="flex items-center gap-2 text-sm font-medium text-gray-700 hover:text-primary"
              >
                <span className="w-8 h-8 rounded-full bg-primary/10 text-primary flex items-center justify-center text-xs font-semibold">
                  {initial}
                </span>
                <span className="max-w-[140px] truncate">{displayName}</span>
                <ChevronDown className="w-3.5 h-3.5" />
              </button>

              {userMenuOpen && (
                <div className="absolute right-0 mt-2 w-52 bg-white rounded-xl shadow-lg border border-gray-100 py-1.5 text-sm">
                  <Link
                    to={dashboardPath}
                    onClick={() => setUserMenuOpen(false)}
                    className="flex items-center gap-2 px-4 py-2 text-gray-700 hover:bg-gray-50"
                  >
                    <UserIcon className="w-4 h-4" /> Trang của tôi
                  </Link>
                  <button
                    onClick={handleLogout}
                    className="w-full flex items-center gap-2 px-4 py-2 text-danger hover:bg-red-50"
                  >
                    <LogOut className="w-4 h-4" /> Đăng xuất
                  </button>
                </div>
              )}
            </div>
          ) : (
            <Link to="/login" className="text-sm font-medium text-gray-600 hover:text-primary">
              Đăng nhập
            </Link>
          )}
          <button
            onClick={goToBooking}
            className="bg-primary hover:bg-primary/90 text-white text-sm font-medium px-4 py-2 rounded-lg transition-colors"
          >
            Đặt lịch ngay
          </button>
        </div>

        <div className="ml-auto flex items-center gap-3 md:hidden">
          {user?.role === "patient" && <NotificationBell />}
          <button onClick={() => setOpen(!open)} aria-label={open ? "Đóng menu" : "Mở menu"}>
            {open ? <X className="w-6 h-6" /> : <Menu className="w-6 h-6" />}
          </button>
        </div>
      </div>

      {open && (
        <div className="md:hidden border-t border-gray-100 px-4 py-3 space-y-3">
          {NAV_LINKS.map((l) =>
            l.to.startsWith("/#") ? (
              <a key={l.to} href={l.to} className="block text-sm font-medium text-gray-600">
                {l.label}
              </a>
            ) : (
              <Link key={l.to} to={l.to} className="block text-sm font-medium text-gray-600">
                {l.label}
              </Link>
            )
          )}
          {user ? (
            <>
              <Link to={dashboardPath} className="block text-sm font-medium text-gray-600">
                Trang của tôi ({displayName})
              </Link>
              <button onClick={handleLogout} className="block text-sm font-medium text-danger">
                Đăng xuất
              </button>
            </>
          ) : (
            <Link to="/login" className="block text-sm font-medium text-gray-600">
              Đăng nhập
            </Link>
          )}
          <button
            onClick={goToBooking}
            className="w-full bg-primary text-white text-sm font-medium px-4 py-2.5 rounded-lg"
          >
            Đặt lịch ngay
          </button>
        </div>
      )}
    </header>
  );
}