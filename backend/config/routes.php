<?php
use Cake\Routing\RouteBuilder;

/*
 * Toàn bộ hệ thống là REST API cho React SPA tiêu thụ.
 * JWT xác thực qua AppController::beforeFilter (xem Application.php).
 *
 * File này trả về 1 closure, được gọi từ Application::routes() với $routes
 * đã ở scope gốc "/" - KHÔNG dùng Router::scope() tĩnh (tránh lỗi
 * "Router::$_collection must not be accessed before initialization").
 */
return function (RouteBuilder $routes): void {
    $routes->setExtensions(['json']);
    $routes->get('/health', ['controller' => 'Health', 'action' => 'index']);
    $routes->post(
        '/internal/phase3-identity',
        ['controller' => 'Phase3Identity', 'action' => 'index']
    );

    $routes->prefix('Api', function (RouteBuilder $routes): void {
        $routes->setExtensions(['json']);

        // ---- Public (không cần đăng nhập) ----
        $routes->get('/clinic-info', ['controller' => 'ClinicInfo', 'action' => 'index']);
        $routes->post('/auth/register', ['controller' => 'Auth', 'action' => 'register']);
        $routes->post('/auth/login', ['controller' => 'Auth', 'action' => 'login']);
        $routes->post('/auth/verify-email', ['controller' => 'Auth', 'action' => 'verifyEmail']);
        $routes->post('/auth/resend-email-verification', ['controller' => 'Auth', 'action' => 'resendEmailVerification']);
        $routes->post('/auth/request-otp', ['controller' => 'Auth', 'action' => 'requestOtp']);
        $routes->post('/auth/verify-otp', ['controller' => 'Auth', 'action' => 'verifyOtp']);
        $routes->post('/auth/refresh', ['controller' => 'Auth', 'action' => 'refresh']);
        $routes->post('/auth/logout', ['controller' => 'Auth', 'action' => 'logout']);

        $routes->get('/specialties', ['controller' => 'Specialties', 'action' => 'index']);
        $routes->get('/articles', ['controller' => 'Articles', 'action' => 'index']);
        $routes->get('/articles/{id}', ['controller' => 'Articles', 'action' => 'view'])->setPass(['id']);
        $routes->get('/doctors', ['controller' => 'Doctors', 'action' => 'index']);
        $routes->get('/doctors/{id}', ['controller' => 'Doctors', 'action' => 'view'])
            ->setPass(['id']);
        $routes->get('/doctors/{id}/available-slots', ['controller' => 'Doctors', 'action' => 'availableSlots'])
            ->setPass(['id']);

        // ---- Authenticated: Patient ----
        $routes->get('/appointments', ['controller' => 'Appointments', 'action' => 'index']);
        $routes->post('/appointments', ['controller' => 'Appointments', 'action' => 'add']);
        $routes->post('/appointments/holds', ['controller' => 'Appointments', 'action' => 'createHold']);
        $routes->connect('/appointments/holds/{id}', ['controller' => 'Appointments', 'action' => 'releaseHold'], ['_method' => 'DELETE'])->setPass(['id']);
        $routes->get('/appointments/{id}/doctor-transfer-slots', ['controller' => 'Appointments', 'action' => 'doctorTransferSlots'])->setPass(['id']);
        $routes->connect('/appointments/{id}/transfer-doctor', ['controller' => 'Appointments', 'action' => 'transferDoctor'], ['_method' => 'PATCH'])->setPass(['id']);
        $routes->connect('/appointments/{id}', ['controller' => 'Appointments', 'action' => 'view'], ['_method' => 'GET'])->setPass(['id']);
        $routes->connect('/appointments/{id}/reschedule', ['controller' => 'Appointments', 'action' => 'reschedule'], ['_method' => 'PATCH'])->setPass(['id']);
        $routes->connect('/appointments/{id}/cancel', ['controller' => 'Appointments', 'action' => 'cancel'], ['_method' => 'PATCH'])->setPass(['id']);
        $routes->connect('/appointments/{id}/check-in', ['controller' => 'Appointments', 'action' => 'checkIn'], ['_method' => 'PATCH'])->setPass(['id']);
        $routes->connect('/appointments/{id}/complete', ['controller' => 'Appointments', 'action' => 'complete'], ['_method' => 'PATCH'])->setPass(['id']);

        $routes->connect('/medical-records', ['controller' => 'MedicalRecords', 'action' => 'index'], ['_method' => 'GET']);
        $routes->connect('/medical-records/{id}', ['controller' => 'MedicalRecords', 'action' => 'view'], ['_method' => 'GET'])->setPass(['id']);
        $routes->get('/medical-images', ['controller' => 'MedicalImages', 'action' => 'index']);
        $routes->get('/medical-images/{id}/url', ['controller' => 'MedicalImages', 'action' => 'url'])->setPass(['id']);
        $routes->get('/medical-images/{id}/content', ['controller' => 'MedicalImages', 'action' => 'content'])->setPass(['id']);
        $routes->connect('/medical-images', ['controller' => 'MedicalImages', 'action' => 'add'], ['_method' => 'POST']);
        $routes->get('/reviews', ['controller' => 'Reviews', 'action' => 'index']);
        $routes->get('/reviews/eligible', ['controller' => 'Reviews', 'action' => 'eligible']);
        $routes->get('/reviews/mine', ['controller' => 'Reviews', 'action' => 'mine']);
        $routes->post('/reviews', ['controller' => 'Reviews', 'action' => 'add']);

        // ---- Hồ sơ cá nhân bệnh nhân ----
        $routes->get('/patients/me', ['controller' => 'Patients', 'action' => 'me']);
        $routes->patch('/patients/me', ['controller' => 'Patients', 'action' => 'updateMe']);
        $routes->get('/patients/me/medical-history', ['controller' => 'Patients', 'action' => 'medicalHistory']);
        $routes->post('/patients/me/medical-history', ['controller' => 'Patients', 'action' => 'addMedicalHistory']);
        $routes->patch('/patients/me/medical-history/{id}', ['controller' => 'Patients', 'action' => 'updateMedicalHistory'])->setPass(['id']);
        $routes->get('/patients/me/encounters', ['controller' => 'Patients', 'action' => 'encounters']);
        $routes->post('/patients/me/avatar', ['controller' => 'Patients', 'action' => 'uploadAvatar']);
        $routes->post('/patients/me/allergies', ['controller' => 'Patients', 'action' => 'addAllergy']);
        $routes->patch('/patients/me/allergies/{id}', ['controller' => 'Patients', 'action' => 'updateAllergy'])->setPass(['id']);
        $routes->delete('/patients/me/allergies/{id}', ['controller' => 'Patients', 'action' => 'deleteAllergy'])->setPass(['id']);
        $routes->post('/patients/me/emergency-contacts', ['controller' => 'Patients', 'action' => 'addEmergencyContact']);
        $routes->patch('/patients/me/emergency-contacts/{id}', ['controller' => 'Patients', 'action' => 'updateEmergencyContact'])->setPass(['id']);
        $routes->delete('/patients/me/emergency-contacts/{id}', ['controller' => 'Patients', 'action' => 'deleteEmergencyContact'])->setPass(['id']);
        $routes->get('/patients/me/prescriptions', ['controller' => 'Patients', 'action' => 'myPrescriptions']);
        $routes->patch('/patients/me/password', ['controller' => 'Patients', 'action' => 'changePassword']);

        // ---- Thông báo ----
        $routes->get('/notifications', ['controller' => 'Notifications', 'action' => 'index']);
        $routes->patch('/notifications/mark-all-read', ['controller' => 'Notifications', 'action' => 'markAllRead']);
        $routes->patch('/notifications/{id}/read', ['controller' => 'Notifications', 'action' => 'markRead'])->setPass(['id']);

        // ---- Hàng chờ lịch khám ----
        $routes->get('/waitlist', ['controller' => 'Waitlist', 'action' => 'index']);
        $routes->post('/waitlist', ['controller' => 'Waitlist', 'action' => 'add']);
        $routes->delete('/waitlist/{id}', ['controller' => 'Waitlist', 'action' => 'cancel'])->setPass(['id']);
        $routes->post('/waitlist/{id}/accept', ['controller' => 'Waitlist', 'action' => 'accept'])->setPass(['id']);

        // ---- Chatbot AI ----
        $routes->post('/chat/conversations', ['controller' => 'Chat', 'action' => 'startConversation']);
        $routes->post('/chat/conversations/{id}/messages', ['controller' => 'Chat', 'action' => 'sendMessage'])->setPass(['id']);
        $routes->get('/chat/conversations/latest', ['controller' => 'Chat', 'action' => 'latestConversation']);
        $routes->get('/chat/conversations/{id}', ['controller' => 'Chat', 'action' => 'history'])->setPass(['id']);

        // ---- Doctor ----
        $routes->prefix('Doctor', function (RouteBuilder $routes): void {
            $routes->get('/articles', ['controller' => 'Articles', 'action' => 'index']);
            $routes->post('/articles', ['controller' => 'Articles', 'action' => 'add']);
            $routes->patch('/articles/{id}', ['controller' => 'Articles', 'action' => 'edit'])->setPass(['id']);
            $routes->delete('/articles/{id}', ['controller' => 'Articles', 'action' => 'delete'])->setPass(['id']);
            $routes->post('/articles/images', ['controller' => 'Articles', 'action' => 'uploadImage']);
            $routes->get('/overview', ['controller' => 'Overview', 'action' => 'index']);
            $routes->get('/medications', ['controller' => 'Medications', 'action' => 'index']);

            $routes->get('/schedule', ['controller' => 'Schedule', 'action' => 'index']);
            $routes->post('/schedule', ['controller' => 'Schedule', 'action' => 'add']);
            $routes->delete('/schedule/{id}', ['controller' => 'Schedule', 'action' => 'delete'])->setPass(['id']);
            $routes->get('/schedule-exceptions', ['controller' => 'Schedule', 'action' => 'exceptions']);
            $routes->post('/schedule-exceptions', ['controller' => 'Schedule', 'action' => 'addException']);
            $routes->delete('/schedule-exceptions/{id}', ['controller' => 'Schedule', 'action' => 'removeException'])->setPass(['id']);

            // Route nằm dưới /doctor nhưng dùng controller chung trong namespace Api.
            $routes->get('/appointments', ['prefix' => 'Api', 'controller' => 'Appointments', 'action' => 'myAppointments']);
            $routes->post('/appointments/{id}/late-arrival-confirmation', ['controller' => 'ClinicOperations', 'action' => 'confirmLateArrival'])->setPass(['id']);
            $routes->get('/queue', ['controller' => 'ClinicOperations', 'action' => 'queue']);
            $routes->post('/queue/dispatch', ['controller' => 'ClinicOperations', 'action' => 'dispatchNext']);
            $routes->post('/queue-entries/{id}/accept', ['controller' => 'ClinicOperations', 'action' => 'accept'])->setPass(['id']);
            $routes->get('/encounters/{id}', ['controller' => 'ClinicOperations', 'action' => 'view'])->setPass(['id']);
            $routes->patch('/encounters/{id}/complete', ['controller' => 'ClinicOperations', 'action' => 'complete'])->setPass(['id']);
            $routes->patch('/encounters/{id}/abandon', ['controller' => 'ClinicOperations', 'action' => 'abandon'])->setPass(['id']);
            $routes->patch('/appointments/{id}/note', ['prefix' => 'Api', 'controller' => 'Appointments', 'action' => 'saveNote'])->setPass(['id']);

            $routes->get('/patients', ['controller' => 'Patients', 'action' => 'index']);
            $routes->get('/patients/{id}', ['controller' => 'Patients', 'action' => 'view'])->setPass(['id']);
            $routes->post('/patients/{id}/medical-history', ['controller' => 'Patients', 'action' => 'addMedicalHistory'])->setPass(['id']);
            $routes->patch('/patients/{id}/medical-history/{historyId}/verify', ['controller' => 'Patients', 'action' => 'verifyMedicalHistory'])->setPass(['id', 'historyId']);
            $routes->patch('/patients/{id}/allergies/{allergyId}/verify', ['controller' => 'Patients', 'action' => 'verifyAllergy'])->setPass(['id', 'allergyId']);

            $routes->get('/profile', ['controller' => 'Profile', 'action' => 'me']);
            $routes->patch('/profile', ['controller' => 'Profile', 'action' => 'updateMe']);
            $routes->get('/qualifications', ['controller' => 'Qualifications', 'action' => 'index']);
            $routes->post('/qualifications', ['controller' => 'Qualifications', 'action' => 'add']);
            $routes->post('/qualifications/{id}/document', ['controller' => 'Qualifications', 'action' => 'uploadDocument'])->setPass(['id']);

            $routes->post('/medical-records', ['prefix' => 'Api', 'controller' => 'MedicalRecords', 'action' => 'add']);
            $routes->patch('/medical-records/{id}', ['prefix' => 'Api', 'controller' => 'MedicalRecords', 'action' => 'edit',])->setPass(['id']);
            $routes->patch('/medical-records/{id}/publish', ['prefix' => 'Api', 'controller' => 'MedicalRecords', 'action' => 'publish'])->setPass(['id']);
        });

        // ---- Admin ----
        $routes->prefix('Admin', function (RouteBuilder $routes): void {
            $routes->get('/schedules', ['controller' => 'Schedules', 'action' => 'index']);
            $routes->post('/schedules', ['controller' => 'Schedules', 'action' => 'add']);
            $routes->patch('/schedules/{id}', ['controller' => 'Schedules', 'action' => 'edit'])->setPass(['id']);
            $routes->delete('/schedules/{id}', ['controller' => 'Schedules', 'action' => 'delete'])->setPass(['id']);
            $routes->get('/schedule-exceptions', ['controller' => 'Schedules', 'action' => 'exceptions']);
            $routes->post('/schedule-exceptions', ['controller' => 'Schedules', 'action' => 'addException']);
            $routes->patch('/schedule-exceptions/{id}/approve', ['controller' => 'Schedules', 'action' => 'approveException'])->setPass(['id']);
            $routes->patch('/schedule-exceptions/{id}/reject', ['controller' => 'Schedules', 'action' => 'rejectException'])->setPass(['id']);
            $routes->delete('/schedule-exceptions/{id}', ['controller' => 'Schedules', 'action' => 'removeException'])->setPass(['id']);
            $routes->get('/medications/prescriptions', ['controller' => 'Medications', 'action' => 'pendingPrescriptions']);
            $routes->get('/medications/prescriptions/history', ['controller' => 'Medications', 'action' => 'prescriptionHistory']);
            $routes->patch('/medications/prescriptions/{id}/dispense', ['controller' => 'Medications', 'action' => 'dispense'])->setPass(['id']);
            $routes->patch('/medications/prescriptions/{id}/cancel', ['controller' => 'Medications', 'action' => 'cancelPrescription'])->setPass(['id']);
            $routes->post('/medications/{id}/receive-stock', ['controller' => 'Medications', 'action' => 'receiveStock'])->setPass(['id']);
            $routes->get('/medications/{id}/stock-movements', ['controller' => 'Medications', 'action' => 'stockMovements'])->setPass(['id']);
            $routes->get('/reviews', ['controller' => 'Reviews', 'action' => 'index']);
            $routes->patch('/reviews/{id}/approve', ['controller' => 'Reviews', 'action' => 'approve'])->setPass(['id']);
            $routes->patch('/reviews/{id}/reject', ['controller' => 'Reviews', 'action' => 'reject'])->setPass(['id']);
            $routes->post('/articles/images', ['controller' => 'Articles', 'action' => 'uploadImage']);
            $routes->patch('/articles/{id}/approve', ['controller' => 'Articles', 'action' => 'approve'])->setPass(['id']);
            $routes->patch('/articles/{id}/return-to-draft', ['controller' => 'Articles', 'action' => 'returnToDraft'])->setPass(['id']);
            $routes->resources('Doctors');
            $routes->resources('Specialties');
            $routes->resources('Medications');
            $routes->resources('Diseases');
            $routes->resources('Articles');
            $routes->resources('ChatKnowledge');

            $routes->get('/appointments', ['controller' => 'Appointments', 'action' => 'index']);
            $routes->get('/appointments/patients', ['controller' => 'Appointments', 'action' => 'patients']);
            $routes->get('/patients', ['controller' => 'Patients', 'action' => 'index']);
            $routes->post('/patients/search', ['controller' => 'Patients', 'action' => 'search']);
            $routes->post('/patients', ['controller' => 'Patients', 'action' => 'add']);
            $routes->get('/patients/{id}', ['controller' => 'Patients', 'action' => 'view'])->setPass(['id']);
            $routes->patch('/patients/{id}', ['controller' => 'Patients', 'action' => 'edit'])->setPass(['id']);
            $routes->post('/operations/check-ins', ['controller' => 'ClinicOperations', 'action' => 'checkIn']);
            $routes->get('/operations/appointments/{id}/late-arrival', ['controller' => 'ClinicOperations', 'action' => 'lateArrival'])->setPass(['id']);
            $routes->post('/operations/walk-ins', ['controller' => 'ClinicOperations', 'action' => 'walkIn']);
            $routes->post('/operations/check-ins/{id}/readmission', ['controller' => 'ClinicOperations', 'action' => 'readmit'])->setPass(['id']);
            $routes->get('/operations/queue', ['controller' => 'ClinicOperations', 'action' => 'queue']);
            $routes->patch('/operations/queue-entries/{id}/call', ['controller' => 'ClinicOperations', 'action' => 'call'])->setPass(['id']);
            $routes->patch('/operations/queue-entries/{id}/skip', ['controller' => 'ClinicOperations', 'action' => 'skip'])->setPass(['id']);
            $routes->patch('/operations/queue-entries/{id}/requeue', ['controller' => 'ClinicOperations', 'action' => 'requeue'])->setPass(['id']);
            $routes->patch('/operations/queue-entries/{id}/withdraw', ['controller' => 'ClinicOperations', 'action' => 'withdraw'])->setPass(['id']);
            $routes->patch('/operations/queue-entries/{id}/no-show', ['controller' => 'ClinicOperations', 'action' => 'confirmNoShow'])->setPass(['id']);
            $routes->get('/appointments/queue', ['controller' => 'Appointments', 'action' => 'queue']);
            $routes->post('/appointments/walk-in', ['controller' => 'Appointments', 'action' => 'walkIn']);
            $routes->get('/appointments/{id}/doctor-transfer-slots', ['controller' => 'Appointments', 'action' => 'doctorTransferSlots'])->setPass(['id']);
            $routes->patch('/appointments/{id}/transfer-doctor', ['controller' => 'Appointments', 'action' => 'transferDoctor'])->setPass(['id']);
            $routes->patch('/appointments/{id}/approve', ['controller' => 'Appointments', 'action' => 'approve'])->setPass(['id']);
            $routes->patch('/appointments/{id}/reject-cancellation', ['controller' => 'Appointments', 'action' => 'rejectCancellation'])->setPass(['id']);
            $routes->patch('/appointments/{id}/cancel', ['controller' => 'Appointments', 'action' => 'cancel'])->setPass(['id']);

            // Xác nhận ca làm việc
            $routes->get('/schedule-requests', ['controller' => 'ScheduleRequests', 'action' => 'index']);
            $routes->patch('/schedule-requests/approve-all', ['controller' => 'ScheduleRequests', 'action' => 'approveAll']);
            $routes->patch('/schedule-requests/reject-all', ['controller' => 'ScheduleRequests', 'action' => 'rejectAll']);
            $routes->patch('/schedules/{id}/approve', ['controller' => 'ScheduleRequests', 'action' => 'approve'])->setPass(['id']);
            $routes->patch('/schedules/{id}/reject', ['controller' => 'ScheduleRequests', 'action' => 'reject'])->setPass(['id']);

            // Xác nhận thông tin (bằng cấp bác sĩ)
            $routes->get('/doctor-verifications', ['controller' => 'DoctorVerifications', 'action' => 'index']);
            $routes->patch('/doctor-verifications/{id}/approve', ['controller' => 'DoctorVerifications', 'action' => 'approve'])->setPass(['id']);
            $routes->patch('/doctor-verifications/{id}/reject', ['controller' => 'DoctorVerifications', 'action' => 'reject'])->setPass(['id']);
            $routes->get('/doctor-verifications/{id}/document', ['controller' => 'DoctorVerifications', 'action' => 'document'])->setPass(['id']);
            $routes->get('/doctor-verifications/{id}/document/content', ['controller' => 'DoctorVerifications', 'action' => 'documentContent'])->setPass(['id']);

            // Cài đặt hệ thống
            $routes->get('/settings', ['controller' => 'Settings', 'action' => 'index']);
            $routes->patch('/settings', ['controller' => 'Settings', 'action' => 'update']);
            $routes->get('/settings/permissions', ['controller' => 'Settings', 'action' => 'permissions']);
            $routes->get('/settings/audit-logs', ['controller' => 'Settings', 'action' => 'auditLogs']);

            $routes->get('/reports/appointments', ['controller' => 'Reports', 'action' => 'appointments']);
            $routes->get('/reports/no-show', ['controller' => 'Reports', 'action' => 'noShow']);
            $routes->get('/reports/export', ['controller' => 'Reports', 'action' => 'export']);
            $routes->get('/dashboard', ['controller' => 'Dashboard', 'action' => 'index']);
        });
    });
};