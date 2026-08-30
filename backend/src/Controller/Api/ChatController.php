<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\AppController;
use App\Service\ChatAiService;
use RuntimeException;

/**
 * ChatController - chatbot AI tư vấn/hỏi đáp cho bệnh nhân.
 * Chỉ patient mới được dùng chatbot (chatbot tư vấn cho bệnh nhân, không phải
 * kênh nội bộ cho bác sĩ/admin).
 */
class ChatController extends AppController
{
    private ChatAiService $chatService;

    public function initialize(): void
    {
        parent::initialize();
        $this->chatService = new ChatAiService();
    }

    public function startConversation()
    {
        $this->requireRole(['patient']);
        $language = $this->request->getData('language', 'vi');

        $patient = $this->fetchTable('Patients')->find()
            ->where(['user_id' => $this->currentUserId()])
            ->firstOrFail();

        $conversation = $this->chatService->startConversation((int)$patient->id, $language);

        return $this->respond(['conversation' => $conversation], 201);
    }

    public function sendMessage($id)
    {
        $this->requireRole(['patient']);
        $message = $this->request->getData('message');

        if (empty(trim((string)$message))) {
            return $this->respondError('Nội dung tin nhắn không được để trống.', 422);
        }

        try {
            $result = $this->chatService->sendMessage((int)$id, $this->currentUserId(), $message);
            return $this->respond(['reply' => $result['content']]);
        } catch (RuntimeException $e) {
            return $this->respondError($e->getMessage(), 429);
        }
    }

    public function history($id)
    {
        $this->requireRole(['patient']);
        $history = $this->chatService->getHistory((int)$id);

        return $this->respond(['messages' => $history]);
    }
}
