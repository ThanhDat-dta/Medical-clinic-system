import { useState, FormEvent } from "react";
import { Link, useNavigate } from "react-router-dom";
import { Loader2 } from "lucide-react";
import { useAuth } from "../hooks/authContext";
import { getApiErrorMessage, getApiErrorPayload } from "../utils/apiError";

export default function LoginPage() {
  const { login, isLoading } = useAuth();
  const navigate = useNavigate();
  const [identifier, setIdentifier] = useState("");
  const [password, setPassword] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [requiresVerification, setRequiresVerification] = useState(false);

  async function handleSubmit(e: FormEvent) {
    e.preventDefault();
    setError(null);
    setRequiresVerification(false);
    try {
      const user = await login(identifier, password);
      const destination = user.role === "doctor"
        ? "/doctor"
        : user.role === "admin"
          ? "/admin"
          : user.role === "receptionist"
            ? "/reception"
            : "/profile";
      navigate(destination, { replace: true });
    } catch (err: unknown) {
      const errorPayload = getApiErrorPayload(err);
      setError(getApiErrorMessage(err, "Đăng nhập thất bại. Vui lòng thử lại."));
      setRequiresVerification(Boolean(errorPayload?.requires_verification && identifier.includes("@")));
    }
  }

  return (
    <div className="min-h-screen flex items-center justify-center bg-gray-50 dark:bg-darkbg px-4">
      <div className="w-full max-w-md">
        <div className="flex flex-col items-center mb-8">
          <img src="/clinic-logo.svg" alt="" className="mb-3 h-14 w-14 rounded-2xl" />
          <h1 className="text-2xl font-bold text-gray-900 dark:text-white">Phòng Khám Master</h1>
          <p className="text-gray-500 dark:text-gray-400 text-sm mt-1">Đặt lịch khám bệnh trực tuyến</p>
        </div>

        <form
          onSubmit={handleSubmit}
          className="bg-white dark:bg-darksurface rounded-2xl shadow-sm border border-gray-100 dark:border-gray-800 p-6 space-y-4"
        >
          <h2 className="text-lg font-semibold text-gray-900 dark:text-white">Đăng nhập</h2>

          {error && (
            <div className="text-sm text-danger bg-danger/10 rounded-lg px-3 py-2">
              {error}
              {requiresVerification && (
                <div className="mt-2">
                  <Link
                    to={`/verify-email?email=${encodeURIComponent(identifier.trim())}`}
                    className="font-medium underline"
                  >
                    Xác thực hoặc gửi lại mã qua email
                  </Link>
                </div>
              )}
            </div>
          )}

          <div>
            <label className="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">
              Email hoặc số điện thoại
            </label>
            <input
              type="text"
              required
              value={identifier}
              onChange={(e) => setIdentifier(e.target.value)}
              className="w-full rounded-lg border border-gray-300 dark:border-gray-700 bg-transparent px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-primary"
              placeholder="ban@example.com"
            />
          </div>

          <div>
            <label className="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">
              Mật khẩu
            </label>
            <input
              type="password"
              required
              value={password}
              onChange={(e) => setPassword(e.target.value)}
              className="w-full rounded-lg border border-gray-300 dark:border-gray-700 bg-transparent px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-primary"
              placeholder="••••••••"
            />
          </div>

          <button
            type="submit"
            disabled={isLoading}
            className="w-full flex items-center justify-center gap-2 bg-primary hover:bg-primary/90 text-white font-medium rounded-lg py-2.5 text-sm transition-colors disabled:opacity-60"
          >
            {isLoading && <Loader2 className="w-4 h-4 animate-spin" />}
            Đăng nhập
          </button>

          <p className="text-center text-sm text-gray-500 dark:text-gray-400">
            Chưa có tài khoản?{" "}
            <Link to="/register" className="text-primary font-medium hover:underline">
              Đăng ký ngay
            </Link>
          </p>
        </form>

        <p className="text-center text-xs text-gray-400 mt-6">
          Tài khoản demo: <code>patient1@example.com</code> / <code>Password@123</code>
        </p>
      </div>
    </div>
  );
}
