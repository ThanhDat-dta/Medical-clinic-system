import { FormEvent, useState } from "react";
import { Link, useSearchParams } from "react-router-dom";
import { Loader2, MailCheck } from "lucide-react";
import { api } from "../services/api";
import { getApiErrorMessage } from "../utils/apiError";

export default function VerifyEmailPage() {
  const [searchParams] = useSearchParams();
  const [email, setEmail] = useState(searchParams.get("email") ?? "");
  const [code, setCode] = useState("");
  const [isLoading, setIsLoading] = useState(false);
  const [message, setMessage] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [verified, setVerified] = useState(false);

  async function handleVerify(e: FormEvent) {
    e.preventDefault();
    setError(null);
    setMessage(null);
    setIsLoading(true);
    try {
      const response = await api.post("/auth/verify-email", { email: email.trim(), code });
      setMessage(response.data.message ?? "Xác thực email thành công.");
      setVerified(true);
    } catch (err: unknown) {
      setError(getApiErrorMessage(err, "Không xác thực được email. Vui lòng thử lại."));
    } finally {
      setIsLoading(false);
    }
  }

  async function handleResend() {
    setError(null);
    setMessage(null);
    setIsLoading(true);
    try {
      const response = await api.post("/auth/resend-email-verification", { email: email.trim() });
      setMessage(response.data.message ?? "Nếu email hợp lệ, mã xác nhận sẽ được gửi.");
    } catch (err: unknown) {
      setError(getApiErrorMessage(err, "Chưa gửi được mã xác thực. Vui lòng thử lại."));
    } finally {
      setIsLoading(false);
    }
  }

  return (
    <div className="min-h-screen flex items-center justify-center bg-gray-50 dark:bg-darkbg px-4">
      <div className="w-full max-w-md rounded-2xl border border-gray-100 bg-white p-6 shadow-sm dark:border-gray-800 dark:bg-darksurface">
        <div className="mb-6 flex flex-col items-center text-center">
          <div className="mb-3 flex h-14 w-14 items-center justify-center rounded-2xl bg-secondary text-white">
            <MailCheck className="h-7 w-7" />
          </div>
          <h1 className="text-2xl font-bold text-gray-900 dark:text-white">Xác thực email</h1>
          <p className="mt-2 text-sm text-gray-500 dark:text-gray-400">
            Nhập mã 6 chữ số đã gửi đến email của bạn. Mã có hiệu lực trong 10 phút.
          </p>
        </div>

        <form onSubmit={handleVerify} className="space-y-4">
          {error && <div className="rounded-lg bg-danger/10 px-3 py-2 text-sm text-danger">{error}</div>}
          {message && <div className="rounded-lg bg-success/10 px-3 py-2 text-sm text-success">{message}</div>}
          {verified && (
            <Link to="/login" className="block rounded-lg bg-primary px-3 py-2.5 text-center text-sm font-medium text-white hover:bg-primary/90">
              Tiếp tục đăng nhập
            </Link>
          )}

          <div>
            <label htmlFor="verification-email" className="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300">
              Email
            </label>
            <input
              id="verification-email"
              type="email"
              required
              autoComplete="email"
              value={email}
              onChange={(e) => setEmail(e.target.value)}
              className="w-full rounded-lg border border-gray-300 bg-transparent px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-primary dark:border-gray-700"
              placeholder="ban@example.com"
            />
          </div>

          <div>
            <label htmlFor="verification-code" className="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300">
              Mã xác thực
            </label>
            <input
              id="verification-code"
              type="text"
              inputMode="numeric"
              autoComplete="one-time-code"
              pattern="[0-9]{6}"
              maxLength={6}
              required
              value={code}
              onChange={(e) => setCode(e.target.value.replace(/\D/g, "").slice(0, 6))}
              className="w-full rounded-lg border border-gray-300 bg-transparent px-3 py-2 text-center text-lg tracking-[0.5em] focus:outline-none focus:ring-2 focus:ring-primary dark:border-gray-700"
              placeholder="000000"
            />
          </div>

          <button
            type="submit"
            disabled={isLoading}
            className="flex w-full items-center justify-center gap-2 rounded-lg bg-primary py-2.5 text-sm font-medium text-white transition-colors hover:bg-primary/90 disabled:opacity-60"
          >
            {isLoading && <Loader2 className="h-4 w-4 animate-spin" />}
            Xác nhận email
          </button>
        </form>

        <button
          type="button"
          disabled={isLoading || !email.trim()}
          onClick={handleResend}
          className="mt-3 w-full rounded-lg border border-gray-300 py-2.5 text-sm font-medium text-gray-700 transition-colors hover:bg-gray-50 disabled:opacity-60 dark:border-gray-700 dark:text-gray-300 dark:hover:bg-gray-800"
        >
          Gửi lại mã qua email
        </button>

        <p className="mt-5 text-center text-sm text-gray-500 dark:text-gray-400">
          <Link to="/login" className="font-medium text-primary hover:underline">Quay lại đăng nhập</Link>
        </p>
      </div>
    </div>
  );
}
