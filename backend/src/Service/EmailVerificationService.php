<?php
declare(strict_types=1);

namespace App\Service;

use App\Model\Table\EmailVerificationTokensTable;
use App\Service\QueueService;
use Cake\Core\Configure;
use Cake\Datasource\ConnectionManager;
use Cake\I18n\DateTime;
use RuntimeException;

class EmailVerificationService
{
    private QueueService $queueService;

    public function __construct(
        private EmailVerificationTokensTable $tokensTable,
        ?QueueService $queueService = null
    ) {
        $this->queueService = $queueService ?? new QueueService();

        $connection = $this->tokensTable->getConnection();

        if (
            $connection !== ConnectionManager::get('default')
            || !$this->queueService->usesConnection($connection)
        ) {
            throw new RuntimeException('VERIFICATION_QUEUE_CONNECTION_MISMATCH');
        }
    }

    public function issue(int $userId, string $email): void
    {
        $email = strtolower(trim($email));

        if (
            $userId < 1
            || $email === ''
            || !filter_var($email, FILTER_VALIDATE_EMAIL)
        ) {
            throw new RuntimeException('INVALID_EMAIL_VERIFICATION_REQUEST');
        }

        $secret = (string)Configure::read('Security.salt');

        if ($secret === '') {
            throw new RuntimeException('VERIFICATION_SECRET_NOT_CONFIGURED');
        }

        $connection = $this->tokensTable->getConnection();

        $code = str_pad(
            (string)random_int(0, 999999),
            6,
            '0',
            STR_PAD_LEFT
        );

        $connection->transactional(function () use (
            $connection,
            $userId,
            $email,
            $code,
            $secret
        ): void {
            // Serialize concurrent verification issuance for this user.
            $user = $connection->execute(
                'SELECT id, email, email_verified_at, is_active
                 FROM users
                 WHERE id = :user_id
                 FOR UPDATE',
                ['user_id' => $userId]
            )->fetch('assoc');

            if (
                !$user
                || strtolower(trim((string)$user['email'])) !== $email
                || !(bool)$user['is_active']
                || $user['email_verified_at'] !== null
            ) {
                throw new RuntimeException(
                    'EMAIL_VERIFICATION_USER_NOT_ELIGIBLE'
                );
            }

            // Invalidate previous outstanding tokens before issuing a new one.
            $connection->execute(
                'UPDATE email_verification_tokens
                 SET expires_at = NOW() AT TIME ZONE \'Asia/Ho_Chi_Minh\'
                 WHERE user_id = :user_id
                   AND used_at IS NULL
                   AND expires_at > NOW() AT TIME ZONE \'Asia/Ho_Chi_Minh\'',
                ['user_id' => $userId]
            );

            $this->tokensTable->saveOrFail(
                $this->tokensTable->newEntity([
                    'user_id' => $userId,
                    'token_hash' => hash_hmac(
                        'sha256',
                        $code,
                        $secret
                    ),
                    'expires_at' => DateTime::now()->addMinutes(10),
                ])
            );

            if (!$this->queueService->enqueueVerificationEmail($email, $code)) {
                throw new RuntimeException(
                    'EMAIL_VERIFICATION_QUEUE_ENQUEUE_FAILED'
                );
            }
        });
    }
}
