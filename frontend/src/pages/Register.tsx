import { useState, FormEvent } from "react";
import { Link, useNavigate } from "react-router-dom";
import { UserPlus, Loader2 } from "lucide-react";
import { api } from "../services/api";
import { getApiErrorMessage, getApiErrorPayload } from "../utils/apiError";

export default function RegisterPage() {
  const navigate = useNavigate();
  const [form, setForm] = useState({ full_name: "", email: "", phone: "", password: "" });
  const [isLoading, setIsLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [showVerifyLink, setShowVerifyLink] = useState(false);

  function update(key: string, value: string) {
    setForm((f) => ({ ...f, [key]: value }));
  }

  async function handleSubmit(e: FormEvent) {
    e.preventDefault();
    setError(null);
    setShowVerifyLink(false);
    setIsLoading(true);
    try {
      await api.post("/auth/register", form);
      navigate(`/verify-email?email=${encodeURIComponent(form.email.trim())}`);
    } catch (err: unknown) {
      const errorPayload = getApiErrorPayload(err);
      setError(getApiErrorMessage(err, "Đăng ký thất bại. Vui lòng thử lại."));
      setShowVerifyLink(Boolean(errorPayload?.can_resend_verification && form.email.trim()));
    } finally {
      setIsLoading(false);
    }
  }

  return (
    <div className="min-h-screen flex items-center justify-center bg-gray-50 dark:bg-darkbg px-4 py-10">
      <div className="w-full max-w-md">
        <div className="flex flex-col items-center mb-8">
          <div className="w-14 h-14 rounded-2xl bg-secondary flex items-center justify-center text-white mb-3">
            <UserPlus className="w-7 h-7" />
          </div>
          <h1 className="text-2xl font-bold text-gray-900 dark:text-white">Tạo tài khoản bệnh nhân</h1>
        </div>

        <form
          onSubmit={handleSubmit}
          className="bg-white dark:bg-darksurface rounded-2xl shadow-sm border border-gray-100 dark:border-gray-800 p-6 space-y-4"
        >
          {error && (
            <div className="text-sm text-danger bg-danger/10 rounded-lg px-3 py-2">
              {error}
              {showVerifyLink && (
                <div className="mt-2">
                  <Link
                    to={`/verify-email?email=${encodeURIComponent(form.email.trim())}`}
                    className="font-medium underline"
                  >
                    Đến trang gửi lại mã xác thực
                  </Link>
                </div>
              )}
            </div>
          )}

          <div>
            <label className="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Họ và tên</label>
            <input
              required
              value={form.full_name}
              onChange={(e) => update("full_name", e.target.value)}
              className="w-full rounded-lg border border-gray-300 dark:border-gray-700 bg-transparent px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-primary"
            />
          </div>

          <div>
            <label className="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Email nhận mã xác thực</label>
            <input
              type="email"
              required
              value={form.email}
              onChange={(e) => update("email", e.target.value)}
              className="w-full rounded-lg border border-gray-300 dark:border-gray-700 bg-transparent px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-primary"
              placeholder="ban@example.com"
            />
          </div>

          <div>
            <label className="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Số điện thoại</label>
            <input
              value={form.phone}
              onChange={(e) => update("phone", e.target.value)}
              className="w-full rounded-lg border border-gray-300 dark:border-gray-700 bg-transparent px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-primary"
              placeholder="Không bắt buộc"
            />
          </div>

          <div>
            <label className="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Mật khẩu</label>
            <input
              type="password"
              required
              minLength={8}
              value={form.password}
              onChange={(e) => update("password", e.target.value)}
              className="w-full rounded-lg border border-gray-300 dark:border-gray-700 bg-transparent px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-primary"
              placeholder="Tối thiểu 8 ký tự"
            />
          </div>

          <button
            type="submit"
            disabled={isLoading}
            className="w-full flex items-center justify-center gap-2 bg-secondary hover:bg-secondary/90 text-white font-medium rounded-lg py-2.5 text-sm transition-colors disabled:opacity-60"
          >
            {isLoading && <Loader2 className="w-4 h-4 animate-spin" />}
            Đăng ký
          </button>

          <p className="text-center text-sm text-gray-500 dark:text-gray-400">
            Đã có tài khoản?{" "}
            <Link to="/login" className="text-primary font-medium hover:underline">
              Đăng nhập
            </Link>
          </p>
        </form>
      </div>
    </div>
  );
}
