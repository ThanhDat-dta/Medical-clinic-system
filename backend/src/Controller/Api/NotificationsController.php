<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\AppController;

class NotificationsController extends AppController
{
    public function index()
    {
        $notifications = $this->fetchTable('Notifications')->find()
            ->where(['user_id' => $this->currentUserId()])
            ->order(['created_at' => 'DESC'])
            ->limit(50)
            ->all()
            ->toArray();

        return $this->respond(['notifications' => $notifications]);
    }

    public function markAllRead()
    {
        $this->fetchTable('Notifications')->updateAll(
            ['is_read' => true],
            ['user_id' => $this->currentUserId(), 'is_read' => false]
        );

        return $this->respond(['message' => 'Đã đánh dấu tất cả là đã đọc.']);
    }

    public function markRead($id)
    {
        $table = $this->fetchTable('Notifications');
        $notification = $table->find()
            ->where([
                'id' => $id,
                'user_id' => $this->currentUserId(),
            ])
            ->first();

        if (!$notification) {
            return $this->respondError('Không tìm thấy thông báo.', 404);
        }

        if (!$notification->is_read) {
            $notification->is_read = true;
            $table->saveOrFail($notification);
        }

        return $this->respond(['notification' => $notification, 'message' => 'Đã đánh dấu thông báo là đã đọc.']);
    }
}