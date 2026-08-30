<?php
use Cake\Routing\RouteBuilder;

/*
 * Toàn bộ hệ thống là REST API cho React SPA tiêu thụ.
 * Prefix /api/v1, JWT xác thực qua AuthenticationMiddleware (xem Application.php).
 *
 * File này trả về 1 closure, được gọi từ Application::routes() với $routes
 * đã ở scope gốc "/" - KHÔNG dùng Router::scope() tĩnh nữa để tránh lỗi
 * "Router::$_collection must not be accessed before initialization".
 */
return function (RouteBuilder $routes): void {
    $routes->setExtensions(['json']);

    $routes->prefix('Api', function (RouteBuilder $routes): void {
        $routes->setExtensions(['json']);

        // ---- Public (không cần đăng nhập) ----
        $routes->post('/auth/register', ['controller' => 'Auth', 'action' => 'register']);
        $routes->post('/auth/login', ['controller' => 'Auth', 'action' => 'login']);
        $routes->post('/auth/verify-email', ['controller' => 'Auth', 'action' => 'verifyEmail']);
        $routes->post('/auth/request-otp', ['controller' => 'Auth', 'action' => 'requestOtp']);
        $routes->post('/auth/verify-otp', ['controller' => 'Auth', 'action' => 'verifyOtp']);
        $routes->post('/auth/refresh', ['controller' => 'Auth', 'action' => 'refresh']);

        $routes->get('/specialties', ['controller' => 'Specialties', 'action' => 'index']);
        $routes->get('/articles', ['controller' => 'Articles', 'action' => 'index']);
        $routes->get('/articles/{id}', ['controller' => 'Articles', 'action' => 'view'])->setPass(['id']);
        $routes->get('/doctors', ['controller' => 'Doctors', 'action' => 'index']);
        $routes->get('/doctors/{id}', ['controller' => 'Doctors', 'action' => 'view'])
            ->setPass(['id']);
        $routes->get('/doctors/{id}/available-slots', ['controller' => 'Doctors', 'action' => 'availableSlots'])
            ->setPass(['id']);

        // ---- Authenticated: Patient ----
        $routes->connect('/appointments', ['controller' => 'Appointments', 'action' => 'index'], ['_method' => 'GET']);
        $routes->connect('/appointments', ['controller' => 'Appointments', 'action' => 'add'], ['_method' => 'POST']);
        $routes->connect('/appointments/{id}', ['controller' => 'Appointments', 'action' => 'view'], ['_method' => 'GET'])->setPass(['id']);
        $routes->connect('/appointments/{id}/reschedule', ['controller' => 'Appointments', 'action' => 'reschedule'], ['_method' => 'PATCH'])->setPass(['id']);
        $routes->connect('/appointments/{id}/cancel', ['controller' => 'Appointments', 'action' => 'cancel'], ['_method' => 'PATCH'])->setPass(['id']);
        $routes->connect('/appointments/{id}/check-in', ['controller' => 'Appointments', 'action' => 'checkIn'], ['_method' => 'PATCH'])->setPass(['id']);
        $routes->connect('/appointments/{id}/complete', ['controller' => 'Appointments', 'action' => 'complete'], ['_method' => 'PATCH'])->setPass(['id']);

        $routes->connect('/medical-records', ['controller' => 'MedicalRecords', 'action' => 'index'], ['_method' => 'GET']);
        $routes->connect('/medical-records/{id}', ['controller' => 'MedicalRecords', 'action' => 'view'], ['_method' => 'GET'])->setPass(['id']);
        $routes->connect('/medical-images', ['controller' => 'MedicalImages', 'action' => 'add'], ['_method' => 'POST']);

        // ---- Hồ sơ cá nhân bệnh nhân ----
        $routes->connect('/patients/me', ['controller' => 'Patients', 'action' => 'me'], ['_method' => 'GET']);
        $routes->connect('/patients/me', ['controller' => 'Patients', 'action' => 'updateMe'], ['_method' => 'PATCH']);
        $routes->get('/patients/me/prescriptions', ['controller' => 'Patients', 'action' => 'myPrescriptions']);
        $routes->patch('/patients/me/password', ['controller' => 'Patients', 'action' => 'changePassword']);

        // ---- Thông báo ----
        $routes->get('/notifications', ['controller' => 'Notifications', 'action' => 'index']);
        $routes->patch('/notifications/mark-all-read', ['controller' => 'Notifications', 'action' => 'markAllRead']);

        // ---- Chatbot AI ----
        $routes->post('/chat/conversations', ['controller' => 'Chat', 'action' => 'startConversation']);
        $routes->post('/chat/conversations/{id}/messages', ['controller' => 'Chat', 'action' => 'sendMessage'])->setPass(['id']);
        $routes->get('/chat/conversations/{id}', ['controller' => 'Chat', 'action' => 'history'])->setPass(['id']);

        // ---- Doctor ----
        $routes->prefix('Doctor', function (RouteBuilder $routes): void {
            $routes->get('/overview', ['controller' => 'Overview', 'action' => 'index']);

            $routes->get('/schedule', ['controller' => 'Schedule', 'action' => 'index']);
            $routes->post('/schedule', ['controller' => 'Schedule', 'action' => 'add']);
            $routes->delete('/schedule/{id}', ['controller' => 'Schedule', 'action' => 'delete'])->setPass(['id']);

            // Controller thật của 2 route dưới nằm ở Api\AppointmentsController (không phải
            // Api\Doctor\AppointmentsController) nên phải khai báo prefix=false để CakePHP
            // không tự tìm namespace Doctor cho controller này.
            $routes->connect('/appointments', ['prefix' => null, 'controller' => 'Appointments', 'action' => 'myAppointments'], ['_method' => 'GET']);
            $routes->connect('/appointments/{id}/note', ['prefix' => null, 'controller' => 'Appointments', 'action' => 'saveNote'], ['_method' => 'PATCH'])->setPass(['id']);

            $routes->get('/patients', ['controller' => 'Patients', 'action' => 'index']);
            $routes->get('/patients/{id}', ['controller' => 'Patients', 'action' => 'view'])->setPass(['id']);

            $routes->get('/profile', ['controller' => 'Profile', 'action' => 'me']);
            $routes->patch('/profile', ['controller' => 'Profile', 'action' => 'updateMe']);

            $routes->post('/medical-records', ['controller' => 'MedicalRecords', 'action' => 'add']);
            $routes->patch('/medical-records/{id}/publish', ['controller' => 'MedicalRecords', 'action' => 'publish'])->setPass(['id']);
        });

        // ---- Admin ----
        $routes->prefix('Admin', function (RouteBuilder $routes): void {
            $routes->resources('Doctors');
            $routes->resources('Specialties');
            $routes->resources('Medications');
            $routes->resources('Diseases');
            $routes->get('/reports/appointments', ['controller' => 'Reports', 'action' => 'appointments']);
            $routes->get('/reports/no-show', ['controller' => 'Reports', 'action' => 'noShow']);
            $routes->get('/reports/export', ['controller' => 'Reports', 'action' => 'export']);
            $routes->get('/dashboard', ['controller' => 'Dashboard', 'action' => 'index']);
        });
    });
};