<?php
declare(strict_types=1);

namespace App\Controller;

use App\Service\Auth\JwtService;
use Cake\Controller\Controller;
use Cake\Event\EventInterface;
use Cake\Http\Exception\UnauthorizedException;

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
        $payload = (new JwtService())->decode($token);
        if (!$payload) {
            throw new UnauthorizedException("Token không hợp lệ hoặc đã hết hạn.");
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
            throw new UnauthorizedException("Bạn không có quyền thực hiện thao tác này.");
        }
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
}
