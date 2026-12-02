<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service;

use App\Service\MedicalKnowledgeBase;
use PHPUnit\Framework\TestCase;

class MedicalKnowledgeBaseTest extends TestCase
{
    public function testRetrievesRelevantGeneralHealthContext(): void
    {
        $result = MedicalKnowledgeBase::retrieve('Tôi bị ho và đau họng', 'vi');

        $this->assertStringContainsString('kháng sinh', $result['context']);
        $this->assertFalse($result['emergency']);
    }

    public function testFlagsVietnameseEmergencySymptoms(): void
    {
        $result = MedicalKnowledgeBase::retrieve('Tôi bị đau ngực và khó thở', 'vi');

        $this->assertTrue($result['emergency']);
        $this->assertStringContainsString('Đau ngực', $result['context']);
    }

    public function testFlagsEnglishEmergencySymptoms(): void
    {
        $result = MedicalKnowledgeBase::retrieve('I have chest pain', 'en');

        $this->assertTrue($result['emergency']);
    }
}
