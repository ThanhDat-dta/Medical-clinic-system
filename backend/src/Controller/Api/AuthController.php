<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\AppController;
use App\Integration\SMS\SmsServiceInterface;
use App\Service\QueueService;
use App\Service\Auth\JwtService;
use Cake\I18n\FrozenTime;
use Cake\Core\Configure;
use Cake\Log\Log;

/**
 * AuthController
 * - Đăng ký tự phục vụ cho bệnh nhân (không cho tự đăng ký role doctor/admin).
 * - Xác thực tài khoản mới bằng mã email 6 chữ số.
 * - Đăng nhập trả về JWT.
 */
class AuthController extends AppController
{
    protected array $publicActions = [
        'register', 'login', 'verifyEmail', 'resendEmailVerification', 'requestOtp', 'verifyOtp', 'refresh',
    ];

    public function register()
    {
        $this->request->allowMethod(['post']);
        $data = $this->request->getData();

        $usersTable = $this->fetchTable('Users');
        $patientsTable = $this->fetchTable('Patients');
        $email = strtolower(trim((string)($data['email'] ?? '')));
        $phone = trim((string)($data['phone'] ?? ''));

        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->respondError('Vui lòng nhập địa chỉ email hợp lệ để nhận mã xác thực.', 422);
        }
        if (empty($data['password']) || strlen($data['password']) < 8) {
            return $this->respondError('Mật khẩu phải có ít nhất 8 ký tự.', 422);
        }
        if (empty($data['full_name'])) {
            return $this->respondError('Vui lòng nhập họ tên.', 422);
        }

        $existingEmail = $usersTable->find()->where(['email' => $email])->first();
        if ($existingEmail) {
            return $this->respondError(
                'Email đã được sử dụng. Nếu tài khoản chưa xác thực, hãy gửi lại mã qua email.',
                409,
                ['can_resend_verification' => !$existingEmail->email_verified_at && $existingEmail->is_active]
            );
        }
        if ($phone !== '' && $usersTable->exists(['phone' => $phone])) {
            return $this->respondError('Số điện thoại đã được sử dụng.', 409);
        }

        $connection = $usersTable->getConnection();

        try {
            $user = $connection->transactional(function () use ($data, $email, $phone, $usersTable, $patientsTable) {
                $user = $usersTable->newEntity([
                    'email' => $email,
                    'phone' => $phone !== '' ? $phone : null,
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

                return $user;
            });
        } catch (\Throwable $e) {
            Log::error(sprintf('Đăng ký thất bại: %s in %s on line %d', $e->getMessage(), $e->getFile(), $e->getLine()));
            if (Configure::read('debug')) {
                return $this->respondError('Đăng ký thất bại: ' . $e->getMessage(), 500);
            }
            return $this->respondError('Đăng ký thất bại do lỗi máy chủ. Vui lòng thử lại sau.', 500);
        }

        try {
            $this->issueEmailVerification((int)$user->id, $email);
        } catch (\Throwable $e) {
            Log::error('Không thể gửi mã xác thực khi đăng ký: ' . $e->getMessage());
            return $this->respondError(
                'Tài khoản đã được tạo nhưng chưa gửi được mã xác thực. Vui lòng thử gửi lại mã qua email.',
                503,
                ['verification_required' => true]
            );
        }

        return $this->respond([
            'message' => 'Đăng ký thành công. Vui lòng kiểm tra email để nhận mã xác thực.',
            'user_id' => $user->id,
            'verification' => 'email',
        ], 201);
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
            return $this->respondError('Tài khoản chưa được xác thực. Vui lòng kiểm tra email.', 403, [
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
        $email = strtolower(trim((string)$this->request->getData('email')));
        $code = trim((string)$this->request->getData('code'));
        $tokensTable = $this->fetchTable('EmailVerificationTokens');
        $usersTable = $this->fetchTable('Users');
        $user = $usersTable->find()->where(['email' => $email])->first();

        if (!$user || $code === '' || !preg_match('/^\d{6}$/', $code)) {
            return $this->respondError('Email hoặc mã xác thực không hợp lệ.', 400);
        }

        $record = $tokensTable->find()
            ->where([
                'user_id' => $user->id,
                'used_at IS' => null,
                'expires_at >' => FrozenTime::now(),
            ])
            ->order(['id' => 'DESC'])
            ->first();

        if (!$record || $record->attempts >= 5) {
            return $this->respondError('Mã xác thực không chính xác hoặc đã hết hạn. Hãy gửi lại mã mới.', 400);
        }

        $expectedHash = hash_hmac('sha256', $code, (string)Configure::read('Security.salt'));
        if (!hash_equals($record->token_hash, $expectedHash)) {
            $record->attempts += 1;
            $tokensTable->saveOrFail($record);
            return $this->respondError('Mã xác thực không chính xác hoặc đã hết hạn.', 400);
        }

        $record->used_at = FrozenTime::now();
        $tokensTable->saveOrFail($record);
        $user->email_verified_at = FrozenTime::now();
        $usersTable->saveOrFail($user);

        return $this->respond(['message' => 'Xác thực email thành công.']);
    }

    public function resendEmailVerification()
    {
        $this->request->allowMethod(['post']);
        $email = strtolower(trim((string)$this->request->getData('email')));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->respondError('Vui lòng nhập địa chỉ email hợp lệ.', 422);
        }

        $user = $this->fetchTable('Users')->find()->where(['email' => $email])->first();
        if ($user && !$user->email_verified_at && $user->is_active) {
            $tokensTable = $this->fetchTable('EmailVerificationTokens');
            $recentToken = $tokensTable->find()
                ->where([
                    'user_id' => $user->id,
                    'created_at >=' => FrozenTime::now()->subMinute(),
                ])
                ->first();
            if (!$recentToken) {
                try {
                    $this->issueEmailVerification((int)$user->id, $email);
                } catch (\Throwable $e) {
                    Log::error('Không thể gửi lại mã xác thực email: ' . $e->getMessage());
                    return $this->respondError('Chưa gửi được email xác thực. Vui lòng thử lại sau.', 503);
                }
            }
        }

        return $this->respond([
            'message' => 'Nếu email thuộc tài khoản chưa xác thực, mã xác nhận sẽ được gửi đến hộp thư của bạn.',
        ]);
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

        $otpResult = $this->issueOtp((int)$user->id, (string)$phone);
        if (!$otpResult['sent']) {
            return $this->respondError('Dịch vụ SMS chưa được cấu hình hoặc không gửi được mã. Vui lòng thử lại sau.', 503);
        }

        if ($otpResult['demo_code'] !== null) {
            return $this->respond([
                'message' => 'Mã OTP demo được tạo cục bộ; không có SMS thật nào được gửi.',
                'demo_code' => $otpResult['demo_code'],
            ]);
        }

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
        $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        $tokensTable->getConnection()->transactional(function () use ($tokensTable, $userId, $email, $code): void {
            $tokensTable->saveOrFail($tokensTable->newEntity([
                'user_id' => $userId,
                'token_hash' => hash_hmac('sha256', $code, (string)Configure::read('Security.salt')),
                'expires_at' => FrozenTime::now()->addMinutes(10),
            ]));

            if (!(new QueueService())->enqueueVerificationEmail($email, $code)) {
                throw new \RuntimeException('Không thể thêm email xác thực vào hàng đợi.');
            }
        });
    }

    private function issueOtp(int $userId, string $phone): array
    {
        $otpTable = $this->fetchTable('PhoneOtpCodes');
        $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        $otp = $otpTable->newEntity([
            'user_id' => $userId,
            'code_hash' => hash('sha256', $code),
            'expires_at' => FrozenTime::now()->addMinutes(5),
            'ip_address' => $this->request->clientIp(),
        ]);
        $otpTable->saveOrFail($otp);

        $smsService = $this->getSmsService();
        if (!$smsService || !$smsService->sendOtp($phone, $code)) {
            $otp->used_at = FrozenTime::now();
            $otpTable->saveOrFail($otp);
            return ['sent' => false, 'demo_code' => null];
        }

        return [
            'sent' => true,
            'demo_code' => Configure::read('Sms.provider') === 'demo' ? $code : null,
        ];
    }

    private function getSmsService(): ?SmsServiceInterface
    {
        $provider = Configure::read('Sms.provider', 'null');
        if ($provider === 'demo' && Configure::read('debug')) {
            return new \App\Integration\SMS\DemoSmsProvider();
        }
        if ($provider === 'null' || $provider === 'demo') {
            return new \App\Integration\SMS\NullSmsProvider();
        }

        return null;
    }
}
