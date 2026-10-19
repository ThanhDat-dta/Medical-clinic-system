<?php
declare(strict_types=1);

namespace App\Service;

use Cake\ORM\Locator\LocatorAwareTrait;

/**
 * Ghi log thao tác quan trọng của admin/bác sĩ vào bảng audit_logs, dùng cho
 * mục "Nhật ký hệ thống" trong Cài đặt. Gọi ở các Controller action quan
 * trọng (tạo/sửa/xóa bác sĩ, duyệt ca làm việc, hủy lịch, đăng bài...).
 */
class AuditLogger
{
    use LocatorAwareTrait;

    public function log(int $userId, string $action, ?string $entityType = null, ?int $entityId = null, array $metadata = []): void
    {
        $table = $this->getTableLocator()->get('AuditLogs');
        $table->save($table->newEntity([
            'user_id' => $userId,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'metadata' => $metadata,
        ]));
    }
}