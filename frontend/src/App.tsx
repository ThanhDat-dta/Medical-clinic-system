import { lazy, Suspense, type ReactNode } from "react";
import { Routes, Route, Navigate } from "react-router-dom";
import { AuthProvider } from "./hooks/useAuth";
import { useAuth } from "./hooks/authContext";

const HomePage = lazy(() => import("./pages/patient/Dashboard"));
const LoginPage = lazy(() => import("./pages/Login"));
const RegisterPage = lazy(() => import("./pages/Register"));
const VerifyEmailPage = lazy(() => import("./pages/VerifyEmail"));
const DoctorsDirectory = lazy(() => import("./pages/DoctorsDirectory"));
const ArticlesDirectory = lazy(() => import("./pages/ArticlesDirectory"));
const ArticleDetailPage = lazy(() => import("./pages/ArticleDetail"));
const BookAppointment = lazy(() => import("./pages/patient/BookAppointment"));
const ProfilePage = lazy(() => import("./pages/patient/Profile"));
const DoctorLayout = lazy(() => import("./layouts/DoctorLayout"));
const DoctorOverview = lazy(() => import("./pages/doctor/Overview"));
const DoctorSchedule = lazy(() => import("./pages/doctor/Schedule"));
const DoctorTodayAppointments = lazy(() => import("./pages/doctor/TodayAppointments"));
const DoctorPatients = lazy(() => import("./pages/doctor/Patients"));
const DoctorSettings = lazy(() => import("./pages/doctor/Settings"));
const DoctorArticles = lazy(() => import("./pages/doctor/Articles"));
const DoctorUpcomingAppointments = lazy(() => import("./pages/doctor/UpcomingAppointments"));
const AdminLayout = lazy(() => import("./layouts/AdminLayout"));
const ReceptionLayout = lazy(() => import("./layouts/ReceptionLayout"));
const AdminOverview = lazy(() => import("./pages/admin/Overview"));
const ReceptionDashboard = lazy(() => import("./pages/reception/Dashboard"));
const ReceptionPatients = lazy(() => import("./pages/reception/Patients"));
const AdminManageDoctors = lazy(() => import("./pages/admin/ManageDoctors"));
const AdminAppointments = lazy(() => import("./pages/admin/Appointments"));
const AdminPatients = lazy(() => import("./pages/admin/Patients"));
const AdminReports = lazy(() => import("./pages/admin/Reports"));
const AdminChatKnowledge = lazy(() => import("./pages/admin/ChatKnowledge"));
const AdminManageMedications = lazy(() => import("./pages/admin/Medications"));
const AdminScheduleRequests = lazy(() => import("./pages/admin/ScheduleRequests"));
const AdminSchedules = lazy(() => import("./pages/admin/Schedules"));
const AdminDoctorVerifications = lazy(() => import("./pages/admin/DoctorVerifications"));
const AdminManageArticles = lazy(() => import("./pages/admin/ManageArticles"));
const AdminReviews = lazy(() => import("./pages/admin/Reviews"));
const AdminSettings = lazy(() => import("./pages/admin/Settings"));

function ProtectedRoute({ children, roles }: { children: ReactNode; roles?: string[] }) {
  const { user, isLoading } = useAuth();
  if (isLoading) {
    return <div className="flex min-h-screen items-center justify-center text-sm text-gray-500" role="status">Đang xác thực phiên đăng nhập...</div>;
  }
  if (!user) return <Navigate to="/login" replace />;
  if (roles && !roles.includes(user.role)) return <Navigate to="/" replace />;
  return <>{children}</>;
}

export default function App() {
  return (
    <AuthProvider>
      <Suspense
        fallback={
          <div className="flex min-h-screen items-center justify-center text-sm text-gray-500" role="status">
            Đang tải trang...
          </div>
        }
      >
        <Routes>
          <Route path="/" element={<HomePage />} />
          <Route path="/login" element={<LoginPage />} />
          <Route path="/register" element={<RegisterPage />} />
          <Route path="/verify-email" element={<VerifyEmailPage />} />
          <Route path="/doctors" element={<DoctorsDirectory />} />
          <Route path="/articles" element={<ArticlesDirectory />} />
          <Route path="/articles/:slug" element={<ArticleDetailPage />} />
          <Route
            path="/profile"
            element={
              <ProtectedRoute roles={["patient"]}>
                <ProfilePage />
              </ProtectedRoute>
            }
          />
          <Route
            path="/patient/book"
            element={
              <ProtectedRoute roles={["patient"]}>
                <BookAppointment />
              </ProtectedRoute>
            }
          />

          <Route
            element={
              <ProtectedRoute roles={["doctor"]}>
                <DoctorLayout />
              </ProtectedRoute>
            }
          >
            <Route path="/doctor" element={<DoctorOverview />} />
            <Route path="/doctor/schedule" element={<DoctorSchedule />} />
            <Route path="/doctor/today" element={<DoctorTodayAppointments />} />
            <Route path="/doctor/upcoming" element={<DoctorUpcomingAppointments />} />
            <Route path="/doctor/patients" element={<DoctorPatients />} />
            <Route path="/doctor/settings" element={<DoctorSettings />} />
            <Route path="/doctor/articles" element={<DoctorArticles />} />
          </Route>

          <Route
            element={
              <ProtectedRoute roles={["admin"]}>
                <AdminLayout />
              </ProtectedRoute>
            }
          >
            <Route path="/admin" element={<AdminOverview />} />
            <Route path="/admin/doctors" element={<AdminManageDoctors />} />
            <Route path="/admin/appointments" element={<AdminAppointments />} />
            <Route path="/admin/patients" element={<AdminPatients />} />
            <Route path="/admin/reports" element={<ProtectedRoute roles={["admin"]}><AdminReports /></ProtectedRoute>} />
            <Route path="/admin/chat-knowledge" element={<ProtectedRoute roles={["admin"]}><AdminChatKnowledge /></ProtectedRoute>} />
            <Route path="/admin/medications" element={<AdminManageMedications />} />
            <Route path="/admin/articles" element={<AdminManageArticles />} />
            <Route path="/admin/reviews" element={<ProtectedRoute roles={["admin"]}><AdminReviews /></ProtectedRoute>} />
            <Route path="/admin/schedule-requests" element={<AdminScheduleRequests />} />
            <Route path="/admin/schedules" element={<ProtectedRoute roles={["admin"]}><AdminSchedules /></ProtectedRoute>} />
            <Route path="/admin/verifications" element={<AdminDoctorVerifications />} />
            <Route path="/admin/settings" element={<AdminSettings />} />
          </Route>

          <Route
            element={
              <ProtectedRoute roles={["receptionist"]}>
                <ReceptionLayout />
              </ProtectedRoute>
            }
          >
            <Route path="/reception" element={<ReceptionDashboard />} />
            <Route path="/reception/patients" element={<ReceptionPatients />} />
            <Route path="/reception/schedules" element={<AdminSchedules />} />
          </Route>
        </Routes>
      </Suspense>
    </AuthProvider>
  );
}