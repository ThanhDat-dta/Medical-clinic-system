<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\AppController;
use Cake\I18n\FrozenTime;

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
}