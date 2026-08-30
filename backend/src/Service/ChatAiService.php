<?php
declare(strict_types=1);

namespace App\Service;

use App\Integration\AI\AiProviderInterface;
use App\Integration\AI\OpenAiProvider;
use Cake\Core\Configure;
use Cake\I18n\FrozenTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use RuntimeException;

/**
 * ChatAiService
 *
 * - Hỗ trợ song ngữ Việt/Anh (tự phát hiện theo cờ language của conversation).
 * - Lưu lịch sử chat (xóa sau 12 tháng qua job dọn dẹp định kỳ - xem
 *   Command/PurgeExpiredChatHistoryCommand.php).
 * - "Context awareness": lưu context JSONB ở chat_conversations để chatbot
 *   nhớ trạng thái/triệu chứng giữa các lần chat.
 * - Giới hạn token/tháng theo user (ai_usage_quota).
 * - LUÔN kèm disclaimer y tế theo yêu cầu nghiệp vụ.
 */
class ChatAiService
{
    use LocatorAwareTrait;

    private const DISCLAIMER_VI = 'Thông tin do AI cung cấp chỉ mang tính tham khảo và không thay thế việc thăm khám, chẩn đoán hoặc điều trị bởi nhân viên y tế.';
    private const DISCLAIMER_EN = 'This AI-generated information is for reference only and does not replace examination, diagnosis, or treatment by a licensed medical professional.';

    private const SYSTEM_PROMPT_VI = 'Bạn là trợ lý thông tin y tế của một phòng khám tại Việt Nam. Nhiệm vụ của bạn: '
        . 'giải thích thông tin sức khỏe dễ hiểu; hướng dẫn đặt lịch khám trên hệ thống; '
        . 'hướng dẫn chuẩn bị trước khi khám; giải thích kết quả khám ở mức thông tin chung; '
        . 'gợi ý chuyên khoa phù hợp dựa trên triệu chứng. Bạn KHÔNG được chẩn đoán bệnh, '
        . 'KHÔNG kê đơn thuốc, và luôn khuyến khích bệnh nhân đặt lịch khám trực tiếp với bác sĩ '
        . 'khi triệu chứng nghiêm trọng hoặc kéo dài.';

    private const SYSTEM_PROMPT_EN = 'You are a medical information assistant for a clinic in Vietnam. Your role: '
        . 'explain health information in plain language; guide patients on booking appointments in this system; '
        . 'explain how to prepare before a visit; explain exam results at a general informational level only; '
        . 'suggest which specialty may be relevant based on symptoms. You must NOT diagnose conditions, '
        . 'NOT prescribe medication, and always encourage patients to see a doctor directly for serious '
        . 'or persistent symptoms.';

    public function __construct(private ?AiProviderInterface $provider = null)
    {
        $this->provider ??= new OpenAiProvider();
    }

    public function startConversation(int $patientId, string $language = 'vi'): array
    {
        $table = $this->getTableLocator()->get('ChatConversations');
        $conversation = $table->newEntity([
            'patient_id' => $patientId,
            'language' => $language,
            'context' => json_encode(['symptoms' => [], 'suggested_specialties' => []]),
            'expires_at' => FrozenTime::now()->addMonths(12),
        ]);
        $table->saveOrFail($conversation);

        return $conversation->toArray();
    }

    public function sendMessage(int $conversationId, int $patientUserId, string $userMessage): array
    {
        $this->assertQuotaAvailable($patientUserId);

        $conversationsTable = $this->getTableLocator()->get('ChatConversations');
        $messagesTable = $this->getTableLocator()->get('ChatMessages');
        $conversation = $conversationsTable->get($conversationId);

        $messagesTable->saveOrFail($messagesTable->newEntity([
            'conversation_id' => $conversationId,
            'role' => 'user',
            'content' => $userMessage,
        ]));

        $history = $messagesTable->find()
            ->where(['conversation_id' => $conversationId])
            ->order(['created_at' => 'ASC'])
            ->limit(20) // giới hạn context window gửi lên OpenAI để tiết kiệm token
            ->all();

        $systemPrompt = $conversation->language === 'en' ? self::SYSTEM_PROMPT_EN : self::SYSTEM_PROMPT_VI;
        $messages = [['role' => 'system', 'content' => $systemPrompt]];
        foreach ($history as $msg) {
            $messages[] = ['role' => $msg->role, 'content' => $msg->content];
        }

        $result = $this->provider->chat($messages);
        $disclaimer = $conversation->language === 'en' ? self::DISCLAIMER_EN : self::DISCLAIMER_VI;
        $finalContent = trim($result['content']) . "\n\n" . $disclaimer;

        $messagesTable->saveOrFail($messagesTable->newEntity([
            'conversation_id' => $conversationId,
            'role' => 'assistant',
            'content' => $finalContent,
            'tokens_used' => $result['tokensUsed'],
        ]));

        $this->recordTokenUsage($patientUserId, $result['tokensUsed']);
        $conversationsTable->save($conversation); // touch updated_at

        return ['content' => $finalContent, 'tokensUsed' => $result['tokensUsed']];
    }

    public function getHistory(int $conversationId): array
    {
        $messagesTable = $this->getTableLocator()->get('ChatMessages');

        return $messagesTable->find()
            ->where(['conversation_id' => $conversationId])
            ->order(['created_at' => 'ASC'])
            ->all()
            ->toArray();
    }

    private function assertQuotaAvailable(int $userId): void
    {
        $quotaTable = $this->getTableLocator()->get('AiUsageQuota');
        $yearMonth = FrozenTime::now()->format('Y-m');
        $quota = $quotaTable->find()->where(['user_id' => $userId, 'year_month' => $yearMonth])->first();

        $limit = Configure::read('OpenAI.monthlyTokenLimitPerUser', 50000);
        if ($quota && $quota->tokens_used >= $limit) {
            throw new RuntimeException('Bạn đã đạt giới hạn sử dụng chatbot AI trong tháng này. Vui lòng thử lại vào tháng sau hoặc liên hệ phòng khám.');
        }
    }

    private function recordTokenUsage(int $userId, int $tokens): void
    {
        $quotaTable = $this->getTableLocator()->get('AiUsageQuota');
        $yearMonth = FrozenTime::now()->format('Y-m');
        $quota = $quotaTable->find()->where(['user_id' => $userId, 'year_month' => $yearMonth])->first();

        if (!$quota) {
            $quota = $quotaTable->newEntity([
                'user_id' => $userId,
                'year_month' => $yearMonth,
                'tokens_used' => 0,
                'token_limit' => Configure::read('OpenAI.monthlyTokenLimitPerUser', 50000),
            ]);
        }

        $quota->tokens_used += $tokens;
        $quotaTable->save($quota);
    }
}
