<?php
declare(strict_types=1);

namespace App\Controller;

use App\Service\Auth\JwtService;
use App\Service\ClinicTransactionOutcomeException;
use Cake\Controller\Controller;
use Cake\Database\Connection;
use Cake\Event\EventInterface;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Exception\UnauthorizedException;
use App\Service\AuditLogger;

/**
 * AppController - base cho toàn bộ API controller.
 * Xử lý xác thực JWT chung, trả JSON, và cung cấp currentUser() cho các
 * controller con dùng để check quyền (patient/doctor/admin).
 */
class AppController extends Controller
{
    protected ?array $currentUser = null;

    /** Các action không yêu cầu đăng nhập, override ở controller con nếu cần */
    protected array $publicActions = [];

    public function initialize(): void
    {
        parent::initialize();
        $this->viewBuilder()->setClassName('Json');
        $this->response = $this->response->withType("application/json");
    }

    public function beforeFilter(EventInterface $event)
    {
        parent::beforeFilter($event);

        $action = $this->request->getParam("action");
        if (in_array($action, $this->publicActions, true)) {
            return null;
        }

        $header = $this->request->getHeaderLine("Authorization");
        if (!$header || !str_starts_with($header, "Bearer ")) {
            throw new UnauthorizedException("Thiếu token xác thực.");
        }

        $token = substr($header, 7);
        $payload = (new JwtService())->decode(
            $token,
            (string)$this->request->getAttribute('request_id')
        );
        if (!$payload) {
            throw new UnauthorizedException("Token không hợp lệ hoặc đã hết hạn.");
        }

        $userId = filter_var($payload['sub'] ?? null, FILTER_VALIDATE_INT);
        $role = $payload['role'] ?? null;
        if (!$userId || !is_string($role)) {
            throw new UnauthorizedException("Token không hợp lệ hoặc đã hết hạn.");
        }

        $user = $this->fetchTable('Users')->find()
            ->select(['id', 'role', 'is_active'])
            ->where(['id' => $userId])
            ->first();
        if (!$user || !$user->is_active || $user->role !== $role) {
            throw new UnauthorizedException("Tài khoản không còn quyền sử dụng phiên đăng nhập này.");
        }

        if (array_key_exists('sid', $payload)) {
            $sessionId = filter_var($payload['sid'], FILTER_VALIDATE_INT);
            if (!$sessionId || !$this->fetchTable('Users')->getConnection()->execute(
                'SELECT id FROM auth_refresh_sessions
                 WHERE id = :id AND user_id = :user_id AND revoked_at IS NULL AND expires_at > NOW()',
                ['id' => $sessionId, 'user_id' => $userId]
            )->fetch('assoc')) {
                throw new UnauthorizedException("Phiên đăng nhập đã bị thu hồi hoặc hết hạn.");
            }
        }

        $this->currentUser = $payload;
        return null;
    }

    protected function currentUserId(): int
    {
        return (int)($this->currentUser["sub"] ?? 0);
    }

    protected function currentUserRole(): string
    {
        return (string)($this->currentUser["role"] ?? "");
    }

    protected function requireRole(array $roles): void
    {
        if (!in_array($this->currentUserRole(), $roles, true)) {
            throw new ForbiddenException("Bạn không có quyền thực hiện thao tác này.");
        }
    }

    protected function requireActiveDoctor(): void
    {
        if ($this->currentUserRole() === 'doctor'
            && !$this->fetchTable('Doctors')->exists([
                'user_id' => $this->currentUserId(),
                'employment_status' => 'active',
            ])
        ) {
            throw new ForbiddenException("Bác sĩ không còn quyền truy cập dữ liệu lâm sàng.");
        }
    }

    protected function logSensitiveAccess(
        string $action,
        string $resourceType,
        ?int $resourceId,
        bool $allowed,
        ?Connection $connection = null
    ): void {
        $metadata = [
            'result' => $allowed ? 'allowed' : 'denied',
            'request_id' => (string)$this->request->getAttribute('request_id'),
        ];
        $logger = new AuditLogger();
        if ($connection !== null) {
            if ($resourceId === null) {
                throw new \InvalidArgumentException('A transaction audit requires a resource ID.');
            }
            $logger->setTableLocator($this->getTableLocator());
            $logger->forTransaction($connection)->log(
                $connection,
                $this->currentUserId(),
                $action,
                $resourceType,
                $resourceId,
                $metadata,
                $this->request->clientIp()
            );
            return;
        }

        $logger->log($this->currentUserId(), $action, $resourceType, $resourceId, $metadata, $this->request->clientIp());
    }

    protected function respond(array $data, int $status = 200): void
    {
        $this->response = $this->response->withStatus($status);
        $this->set($data);
        $this->viewBuilder()->setOption("serialize", array_keys($data));
    }

    protected function respondError(string $message, int $status = 400, array $extra = []): void
    {
        $this->respond(array_merge(["error" => $message], $extra), $status);
    }

    protected function respondTransactionOutcome(ClinicTransactionOutcomeException $exception): void
    {
        $message = match ($exception->outcome) {
            ClinicTransactionOutcomeException::BEGIN_FAILED =>
                'Không thể xác nhận giao dịch đã bắt đầu. Hãy xác minh trạng thái yêu cầu trước khi thử lại.',

            ClinicTransactionOutcomeException::ROLLED_BACK =>
                'Giao dịch đã được hủy.',

            ClinicTransactionOutcomeException::COMMITTED =>
                'Giao dịch đã được ghi nhận nhưng bước tiếp theo thất bại. Không gửi lại; hãy đối soát trạng thái.',

            ClinicTransactionOutcomeException::COMMIT_UNKNOWN =>
                'Chưa thể xác định giao dịch đã được ghi nhận hay chưa. Hãy xác minh trạng thái yêu cầu; không gửi lại bằng khóa mới.',

            ClinicTransactionOutcomeException::ROLLBACK_UNKNOWN =>
                'Chưa thể xác định giao dịch đã được hủy hay chưa. Hãy xác minh trạng thái yêu cầu trước khi tiếp tục.',

            ClinicTransactionOutcomeException::CONNECTION_UNUSABLE =>
                'Không thể xác nhận trạng thái kết nối hoặc giao dịch. Hãy đối soát trạng thái trước khi tiếp tục.',

            ClinicTransactionOutcomeException::EXECUTION_UNKNOWN =>
                'Không thể xác định kết quả thực thi giao dịch. Hãy đối soát trạng thái trước khi tiếp tục.',

            default =>
                'Không thể xác định kết quả giao dịch.',
        };

        $this->respondError($message, 503, [
            'transaction_outcome' => $exception->outcome,
            'automatic_retry' => false,
        ]);
    }
}
