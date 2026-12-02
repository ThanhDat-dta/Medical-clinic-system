<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\AppController;
use App\Service\ChatAiService;
use RuntimeException;
use App\Service\ClinicTransactionOutcomeException;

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
        $idempotencyKey = trim(
            $this->request->getHeaderLine('Idempotency-Key')
        );

        if (
            $idempotencyKey === ''
            || strlen($idempotencyKey) > 128
            || preg_match('/\A[\x21-\x7E]{1,128}\z/', $idempotencyKey) !== 1
        ) {
            return $this->respondError(
                'IDEMPOTENCY_KEY_INVALID',
                422
            );
        }

        if (!is_string($message) || trim($message) === '') {
            return $this->respondError(
                'CHAT_MESSAGE_INVALID',
                422
            );
        }

        if (preg_match('//u', $message) !== 1) {
            return $this->respondError(
                'CHAT_MESSAGE_INVALID_UTF8',
                422
            );
        }

        $messageLength = function_exists('mb_strlen')
            ? mb_strlen($message, 'UTF-8')
            : (preg_match_all('/./us', $message, $matches) ?: strlen($message));

        if ($messageLength > 1000) {
            return $this->respondError(
                'CHAT_MESSAGE_TOO_LONG',
                422
            );
        }

        try {
            $result = $this->chatService->sendMessage(
                (int)$id,
                $this->currentUserId(),
                $message,
                $idempotencyKey
            );

            $this->logSensitiveAccess(
                'send_ai_conversation_message',
                'AiConversation',
                (int)$id,
                true
            );

            return $this->respond([
                'reply' => $result['content'],
                'request_status' => 'completed',
            ]);
        } catch (ClinicTransactionOutcomeException $e) {
            return $this->respondTransactionOutcome($e);
        } catch (RuntimeException $e) {
            $errorCode = preg_match('/^[A-Z][A-Z0-9_]{0,79}$/', $e->getMessage())
                ? $e->getMessage()
                : 'UNCLASSIFIED';

            if ($errorCode === 'CHAT_IDEMPOTENCY_CONFLICT') {
                return $this->respondError($errorCode, 409);
            }

            if ($errorCode === 'CHAT_REQUEST_PENDING') {
                return $this->respondError($errorCode, 202, [
                    'automatic_retry' => false,
                ]);
            }

            if ($errorCode === 'CHAT_REQUEST_UNKNOWN') {
                return $this->respondError($errorCode, 503, [
                    'automatic_retry' => false,
                ]);
            }

            if ($errorCode === 'CHAT_RESULT_EXPIRED') {
                return $this->respondError($errorCode, 410);
            }

            if ($errorCode === 'CHAT_QUOTA_EXCEEDED') {
                return $this->respondError($errorCode, 429);
            }

            if ($errorCode === 'OPENAI_INSUFFICIENT_CREDITS') {
                return $this->respondError($errorCode, 402);
            }

            if (in_array($errorCode, [
                'CHAT_MESSAGE_INVALID',
                'CHAT_MESSAGE_INVALID_UTF8',
                'CHAT_MESSAGE_TOO_LONG',
                'AI_PROMPT_TOO_LARGE',
            ], true)) {
                return $this->respondError($errorCode, 422);
            }

            if (str_contains($errorCode, 'không có quyền truy cập')) {
                $this->logSensitiveAccess(
                    'send_ai_conversation_message',
                    'AiConversation',
                    (int)$id,
                    false
                );

                return $this->respondError(
                    'CHAT_CONVERSATION_NOT_FOUND',
                    404
                );
            }

            $this->log(
                sprintf(
                    'ChatAI request failed: exception=%s code=%s conversation_id=%d',
                    get_class($e),
                    $errorCode,
                    (int)$id
                ),
                'error'
            );

            return $this->respondError(
                'CHAT_AI_UNAVAILABLE',
                503
            );
        }
    }

    public function latestConversation()
    {
        $this->requireRole(['patient']);

        $conversation = $this->chatService->getLatestConversation(
            $this->currentUserId()
        );

        if ($conversation !== null) {
            $this->logSensitiveAccess(
                'view_ai_conversation',
                'AiConversation',
                $conversation['id'],
                true
            );
        }

        return $this->respond([
            'conversation' => $conversation,
        ]);
    }

    public function history($id)
    {
        $this->requireRole(['patient']);
        try {
            $history = $this->chatService->getHistory((int)$id, $this->currentUserId());
        } catch (RuntimeException $e) {
            $this->logSensitiveAccess('view_ai_conversation', 'AiConversation', (int)$id, false);
            return $this->respondError($e->getMessage(), 404);
        }

        $this->logSensitiveAccess('view_ai_conversation', 'AiConversation', (int)$id, true);
        return $this->respond(['messages' => $history]);
    }
}