import { Routes, Route, Navigate } from "react-router-dom";
import { AuthProvider, useAuth } from "./hooks/useAuth";
import HomePage from "./pages/patient/Dashboard";
import LoginPage from "./pages/Login";
import RegisterPage from "./pages/Register";
import DoctorsDirectory from "./pages/DoctorsDirectory";
import ArticlesDirectory from "./pages/ArticlesDirectory";
import ArticleDetailPage from "./pages/ArticleDetail";
import BookAppointment from "./pages/patient/BookAppointment";
import ProfilePage from "./pages/patient/Profile";
import DoctorOverview from "./pages/doctor/Overview";
import DoctorSchedule from "./pages/doctor/Schedule";
import DoctorTodayAppointments from "./pages/doctor/TodayAppointments";
import DoctorPatients from "./pages/doctor/Patients";
import DoctorSettings from "./pages/doctor/Settings";
import AdminDashboard from "./pages/admin/Dashboard";
import ManageDoctors from "./pages/admin/ManageDoctors";
import ManageMedications from "./pages/admin/ManageMedications";
import AppLayout from "./layouts/AppLayout";
import DoctorLayout from "./layouts/DoctorLayout";
import { ReactNode } from "react";

function ProtectedRoute({ children, roles }: { children: ReactNode; roles?: string[] }) {
  const { user } = useAuth();
  if (!user) return <Navigate to="/login" replace />;
  if (roles && !roles.includes(user.role)) return <Navigate to="/" replace />;
  return <>{children}</>;
}

export default function App() {
  return (
    <AuthProvider>
      <Routes>
        <Route path="/" element={<HomePage />} />
        <Route path="/login" element={<LoginPage />} />
        <Route path="/register" element={<RegisterPage />} />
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
          <Route path="/doctor/patients" element={<DoctorPatients />} />
          <Route path="/doctor/settings" element={<DoctorSettings />} />
        </Route>

        <Route element={<AppLayout />}>
          <Route
            path="/admin"
            element={
              <ProtectedRoute roles={["admin", "receptionist"]}>
                <AdminDashboard />
              </ProtectedRoute>
            }
          />
          <Route
            path="/admin/doctors"
            element={
              <ProtectedRoute roles={["admin"]}>
                <ManageDoctors />
              </ProtectedRoute>
            }
          />
          <Route
            path="/admin/medications"
            element={
              <ProtectedRoute roles={["admin"]}>
                <ManageMedications />
              </ProtectedRoute>
            }
          />
        </Route>
      </Routes>
    </AuthProvider>
  );
}