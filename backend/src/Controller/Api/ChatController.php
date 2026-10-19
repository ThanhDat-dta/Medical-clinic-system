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
        if (!in_array($language, ['vi', 'en'], true)) {
            return $this->respondError('Ngôn ngữ hội thoại không hợp lệ.', 422);
        }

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

        if (!is_string($message) || trim($message) === '') {
            return $this->respondError('Nội dung tin nhắn không được để trống.', 422);
        }
        if (preg_match('//u', $message) !== 1) {
            return $this->respondError('Nội dung tin nhắn không đúng định dạng UTF-8.', 422);
        }
        $messageLength = function_exists('mb_strlen')
            ? mb_strlen($message, 'UTF-8')
            : (preg_match_all('/./us', $message, $matches) ?: strlen($message));
        if ($messageLength > 1000) {
            return $this->respondError('Tin nhắn quá dài. Vui lòng giới hạn trong 1000 ký tự.', 422);
        }

        try {
            $result = $this->chatService->sendMessage((int)$id, $this->currentUserId(), $message);
            return $this->respond(['reply' => $result['content']]);
        } catch (RuntimeException $e) {
            $errorMessage = $e->getMessage();
            if (str_contains($errorMessage, 'không vượt quá 1000 ký tự')) {
                return $this->respondError($errorMessage, 422);
            }
            $isQuotaError = str_contains($errorMessage, 'giới hạn sử dụng chatbot')
                || str_contains($errorMessage, 'chatbot usage limit');
            $isConfigurationError = str_contains($errorMessage, 'OPENAI_API_KEY');
            $isBillingError = str_contains($errorMessage, 'hết credits');
            $isProviderError = str_contains($errorMessage, 'Ollama')
                || str_contains($errorMessage, 'AI_PROVIDER');

            if ($isConfigurationError) {
                $responseMessage = 'Chatbot AI chưa được cấu hình. Quản trị viên cần thêm OPENAI_API_KEY vào backend/.env rồi khởi động lại backend.';
            } elseif ($isProviderError || $isBillingError || $isQuotaError) {
                $responseMessage = $errorMessage;
            } else {
                $responseMessage = 'Chatbot AI hiện chưa sẵn sàng. Vui lòng thử lại sau hoặc liên hệ quản trị viên để kiểm tra cấu hình AI.';
            }

            $statusCode = $isQuotaError ? 429 : ($isBillingError ? 402 : 503);

            return $this->respondError($responseMessage, $statusCode);
        }
    }

    public function history($id)
    {
        $this->requireRole(['patient']);
        try {
            $history = $this->chatService->getHistory((int)$id, $this->currentUserId());
        } catch (RuntimeException $e) {
            return $this->respondError($e->getMessage(), 404);
        }

        return $this->respond(['messages' => $history]);
    }
}
