<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\AppController;
use App\Integration\Email\EmailServiceInterface;
use App\Integration\SMS\SmsServiceInterface;
use App\Service\Auth\JwtService;
use Cake\I18n\FrozenTime;
use Cake\Utility\Security;
use Cake\Core\Configure;
use Cake\Log\Log;

/**
 * AuthController
 * - Đăng ký tự phục vụ cho bệnh nhân (không cho tự đăng ký role doctor/admin).
 * - Xác thực email (link hết hạn 24h) hoặc OTP SMS (6 số, hết hạn 5 phút).
 * - Đăng nhập trả về JWT.
 */
class AuthController extends AppController
{
    protected array $publicActions = [
        'register', 'login', 'verifyEmail', 'requestOtp', 'verifyOtp', 'refresh',
    ];

    public function register()
    {
        $this->request->allowMethod(['post']);
        $data = $this->request->getData();

        $usersTable = $this->fetchTable('Users');
        $patientsTable = $this->fetchTable('Patients');

        if (empty($data['email']) && empty($data['phone'])) {
            return $this->respondError('Vui lòng cung cấp email hoặc số điện thoại.', 422);
        }
        if (empty($data['password']) || strlen($data['password']) < 8) {
            return $this->respondError('Mật khẩu phải có ít nhất 8 ký tự.', 422);
        }
        if (empty($data['full_name'])) {
            return $this->respondError('Vui lòng nhập họ tên.', 422);
        }

        $existing = $usersTable->find()
            ->where(['OR' => ['email' => $data['email'] ?? null, 'phone' => $data['phone'] ?? null]])
            ->first();
        if ($existing) {
            return $this->respondError('Email hoặc số điện thoại đã được sử dụng.', 409);
        }

        $connection = $usersTable->getConnection();

        try {
            $connection->transactional(function () use ($data, $usersTable, $patientsTable) {
                $user = $usersTable->newEntity([
                    'email' => $data['email'] ?? null,
                    'phone' => $data['phone'] ?? null,
                    'password_hash' => password_hash($data['password'], PASSWORD_BCRYPT),
                    'role' => 'patient',
                    'is_active' => true,
                ]);
                $usersTable->saveOrFail($user);

                $patient = $patientsTable->newEntity([
                    'user_id' => $user->id,
                    'full_name' => $data['full_name'],
                    'date_of_birth' => $data['date_of_birth'] ?? null,
                    'gender' => $data['gender'] ?? null,
                ]);
                $patientsTable->saveOrFail($patient);

                // Gửi xác thực: ưu tiên email nếu có, ngược lại gửi OTP SMS.
                if (!empty($user->email)) {
                    $this->issueEmailVerification($user->id, $user->email);
                } elseif (!empty($user->phone)) {
                    $this->issueOtp($user->id, $user->phone);
                }

                $this->respond([
                    'message' => 'Đăng ký thành công. Vui lòng xác thực tài khoản để tiếp tục.',
                    'user_id' => $user->id,
                ], 201);
            });

            return;
        } catch (\Throwable $e) {
            // Log lỗi để dễ debug, trả message thân thiện cho client.
            Log::error(sprintf('Đăng ký thất bại: %s in %s on line %d', $e->getMessage(), $e->getFile(), $e->getLine()));
            if (Configure::read('debug')) {
                return $this->respondError('Đăng ký thất bại: ' . $e->getMessage(), 500);
            }
            return $this->respondError('Đăng ký thất bại do lỗi máy chủ. Vui lòng thử lại sau.', 500);
        }
    }

    public function login()
    {
        $this->request->allowMethod(['post']);
        $data = $this->request->getData();
        $usersTable = $this->fetchTable('Users');

        $identifier = $data['email'] ?? $data['phone'] ?? null;
        if (!$identifier || empty($data['password'])) {
            return $this->respondError('Vui lòng nhập email/số điện thoại và mật khẩu.', 422);
        }

        $user = $usersTable->find()
            ->where(['OR' => ['email' => $identifier, 'phone' => $identifier]])
            ->first();

        if (!$user || !password_verify($data['password'], $user->password_hash)) {
            return $this->respondError('Thông tin đăng nhập không chính xác.', 401);
        }

        if (!$user->is_active) {
            return $this->respondError('Tài khoản đã bị khóa. Vui lòng liên hệ quản trị viên.', 403);
        }

        if (!$user->email_verified_at && !$user->phone_verified_at) {
            return $this->respondError('Tài khoản chưa được xác thực. Vui lòng kiểm tra email/SMS.', 403, [
                'requires_verification' => true,
            ]);
        }

        $user->last_login_at = FrozenTime::now();
        $usersTable->save($user);

        $token = (new JwtService())->issue((int)$user->id, $user->role);

        return $this->respond([
            'token' => $token,
            'user' => [
                'id' => $user->id,
                'role' => $user->role,
                'email' => $user->email,
                'phone' => $user->phone,
            ],
        ]);
    }

    public function verifyEmail()
    {
        $this->request->allowMethod(['post']);
        $token = $this->request->getData('token');
        $tokensTable = $this->fetchTable('EmailVerificationTokens');
        $usersTable = $this->fetchTable('Users');

        $record = $tokensTable->find()
            ->where(['used_at IS' => null, 'expires_at >' => FrozenTime::now()])
            ->all()
            ->filter(fn($t) => hash_equals($t->token_hash, hash('sha256', (string)$token)))
            ->first();

        if (!$record) {
            return $this->respondError('Liên kết xác thực không hợp lệ hoặc đã hết hạn.', 400);
        }

        $record->used_at = FrozenTime::now();
        $tokensTable->save($record);

        $user = $usersTable->get($record->user_id);
        $user->email_verified_at = FrozenTime::now();
        $usersTable->save($user);

        return $this->respond(['message' => 'Xác thực email thành công.']);
    }

    public function requestOtp()
    {
        $this->request->allowMethod(['post']);
        $phone = $this->request->getData('phone');
        $usersTable = $this->fetchTable('Users');
        $user = $usersTable->find()->where(['phone' => $phone])->first();

        if (!$user) {
            return $this->respondError('Không tìm thấy tài khoản với số điện thoại này.', 404);
        }

        $this->issueOtp((int)$user->id, $phone);

        return $this->respond(['message' => 'Mã OTP đã được gửi.']);
    }

    public function verifyOtp()
    {
        $this->request->allowMethod(['post']);
        $data = $this->request->getData();
        $otpTable = $this->fetchTable('PhoneOtpCodes');
        $usersTable = $this->fetchTable('Users');

        $user = $usersTable->find()->where(['phone' => $data['phone'] ?? null])->first();
        if (!$user) {
            return $this->respondError('Không tìm thấy tài khoản.', 404);
        }

        $otp = $otpTable->find()
            ->where(['user_id' => $user->id, 'used_at IS' => null, 'expires_at >' => FrozenTime::now()])
            ->order(['id' => 'DESC'])
            ->first();

        if (!$otp || $otp->attempts >= 5 || !hash_equals($otp->code_hash, hash('sha256', (string)($data['code'] ?? '')))) {
            if ($otp) {
                $otp->attempts += 1;
                $otpTable->save($otp);
            }
            return $this->respondError('Mã OTP không chính xác hoặc đã hết hạn.', 400);
        }

        $otp->used_at = FrozenTime::now();
        $otpTable->save($otp);

        $user->phone_verified_at = FrozenTime::now();
        $usersTable->save($user);

        return $this->respond(['message' => 'Xác thực số điện thoại thành công.']);
    }

    public function refresh()
    {
        // Placeholder: refresh token flow có thể mở rộng sau (refresh token bảng riêng).
        return $this->respondError('Chưa hỗ trợ refresh token, vui lòng đăng nhập lại khi token hết hạn.', 501);
    }

    private function issueEmailVerification(int $userId, string $email): void
    {
        $tokensTable = $this->fetchTable('EmailVerificationTokens');
        $rawToken = Security::randomString(32);

        $tokensTable->save($tokensTable->newEntity([
            'user_id' => $userId,
            'token_hash' => hash('sha256', $rawToken),
            'expires_at' => FrozenTime::now()->addHours(24),
        ]));

        /** @var EmailServiceInterface $emailService */
        $emailService = $this->getEmailService();
        $emailService->sendVerificationEmail($email, $rawToken);
    }

    private function issueOtp(int $userId, string $phone): void
    {
        $otpTable = $this->fetchTable('PhoneOtpCodes');
        $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        $otpTable->save($otpTable->newEntity([
            'user_id' => $userId,
            'code_hash' => hash('sha256', $code),
            'expires_at' => FrozenTime::now()->addMinutes(5),
            'ip_address' => $this->request->clientIp(),
        ]));

        /** @var SmsServiceInterface $smsService */
        $smsService = $this->getSmsService();
        $smsService->sendOtp($phone, $code);
    }

    private function getEmailService(): EmailServiceInterface
    {
        return new \App\Integration\Email\SmtpEmailProvider();
    }

    private function getSmsService(): SmsServiceInterface
    {
        return new \App\Integration\SMS\NullSmsProvider();
    }
}
