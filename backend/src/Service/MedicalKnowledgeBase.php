<?php
declare(strict_types=1);

namespace App\Service;

/**
 * Curated, general medical information used as retrieval context for the AI.
 *
 * This is not a diagnostic database. Content must stay general, cite uncertainty,
 * and direct patients to a clinician for diagnosis or treatment decisions.
 */
final class MedicalKnowledgeBase
{
    private const ENTRIES = [
        [
            'keywords' => ['sốt', 'fever', 'nhiệt độ', 'temperature'],
            'content' => 'Sốt là dấu hiệu, không phải một chẩn đoán. Cần ghi nhận nhiệt độ, thời điểm đo, thời gian kéo dài và triệu chứng kèm theo. Trẻ nhỏ, người cao tuổi, người mang thai và người suy giảm miễn dịch cần được tư vấn y tế sớm hơn.',
        ],
        [
            'keywords' => ['ho', 'cảm cúm', 'cúm', 'cough', 'flu', 'cold', 'đau họng'],
            'content' => 'Ho và đau họng có nhiều nguyên nhân. Có thể theo dõi diễn tiến, uống đủ nước và tránh khói thuốc; không tự dùng kháng sinh vì kháng sinh không điều trị virus. Khó thở, tím môi, đau ngực hoặc lơ mơ cần cấp cứu.',
        ],
        [
            'keywords' => ['đau ngực', 'ngực', 'chest pain', 'khó thở', 'shortness of breath'],
            'content' => 'Đau ngực hoặc khó thở cần đánh giá trực tiếp, đặc biệt khi khởi phát đột ngột, lan ra tay/hàm/lưng, kèm vã mồ hôi, ngất hoặc tím tái. Không thể loại trừ nguyên nhân nguy hiểm qua chatbot.',
        ],
        [
            'keywords' => ['đau đầu', 'headache', 'migraine', 'đau nửa đầu'],
            'content' => 'Khi đau đầu, nên ghi nhận thời điểm khởi phát, vị trí, mức độ, số lần và triệu chứng đi kèm. Đau đầu dữ dội đột ngột, yếu liệt, méo miệng, nói khó, lú lẫn, sốt kèm cứng gáy hoặc sau chấn thương cần cấp cứu.',
        ],
        [
            'keywords' => ['đau bụng', 'bụng', 'abdominal pain', 'nôn', 'vomit', 'tiêu chảy', 'diarrhea'],
            'content' => 'Đau bụng, nôn hoặc tiêu chảy cần đánh giá mức độ mất nước và diễn tiến. Uống từng ngụm nhỏ dung dịch bù nước phù hợp nếu có thể; đi khám khi không uống được, tiểu rất ít, phân đen/có máu, đau tăng hoặc đau khu trú rõ.',
        ],
        [
            'keywords' => ['tiểu đường', 'đái tháo đường', 'diabetes', 'đường huyết', 'glucose'],
            'content' => 'Đái tháo đường cần được chẩn đoán bằng xét nghiệm và theo dõi bởi nhân viên y tế. Không tự ý bắt đầu, ngừng hoặc thay đổi thuốc. Lú lẫn, co giật, khó thở, nôn nhiều hoặc đường huyết bất thường kèm triệu chứng cần cấp cứu.',
        ],
        [
            'keywords' => ['huyết áp', 'tăng huyết áp', 'blood pressure', 'hypertension'],
            'content' => 'Đo huyết áp đúng tư thế và lặp lại sau khi nghỉ yên. Một lần đo cao chưa đủ để chẩn đoán. Huyết áp rất cao kèm đau ngực, khó thở, yếu liệt, nhìn mờ hoặc đau đầu dữ dội cần cấp cứu; không tự tăng liều thuốc.',
        ],
        [
            'keywords' => ['thuốc', 'medication', 'medicine', 'liều', 'dose', 'kháng sinh', 'antibiotic'],
            'content' => 'AI không kê đơn và không thể xác nhận liều thuốc an toàn nếu thiếu bệnh sử, tuổi, cân nặng, dị ứng, thai kỳ, bệnh nền và thuốc đang dùng. Hãy hỏi bác sĩ hoặc dược sĩ; không dùng lại đơn cũ cho triệu chứng mới.',
        ],
    ];

    /**
     * @return array{context: string, emergency: bool}
     */
    public static function retrieve(string $query, string $language = 'vi'): array
    {
        $normalized = function_exists('mb_strtolower')
            ? mb_strtolower($query, 'UTF-8')
            : strtolower($query);

        $matches = [];
        foreach (self::ENTRIES as $entry) {
            foreach ($entry['keywords'] as $keyword) {
                if (str_contains($normalized, $keyword)) {
                    $matches[] = $entry['content'];
                    break;
                }
            }
            if (count($matches) >= 3) {
                break;
            }
        }

        $emergencyKeywords = $language === 'en'
            ? ['chest pain', 'shortness of breath', 'unconscious', 'seizure', 'severe bleeding', 'stroke', 'blue lips']
            : ['đau ngực', 'khó thở', 'bất tỉnh', 'co giật', 'chảy máu nhiều', 'đột quỵ', 'tím tái', 'yếu liệt', 'nói khó'];

        $emergency = false;
        foreach ($emergencyKeywords as $keyword) {
            if (str_contains($normalized, $keyword)) {
                $emergency = true;
                break;
            }
        }

        if (!$matches) {
            $matches[] = $language === 'en'
                ? 'For symptoms not covered here, describe onset, duration, severity, associated symptoms, age group, pregnancy status, medical conditions, allergies, and current medicines. This information cannot establish a diagnosis.'
                : 'Với triệu chứng chưa được đề cập, hãy mô tả thời điểm khởi phát, thời gian kéo dài, mức độ, triệu chứng kèm theo, nhóm tuổi, thai kỳ, bệnh nền, dị ứng và thuốc đang dùng. Những thông tin này không đủ để xác lập chẩn đoán.';
        }

        return [
            'context' => implode("\n", array_map(static fn(string $item): string => '- ' . $item, $matches)),
            'emergency' => $emergency,
        ];
    }
}
