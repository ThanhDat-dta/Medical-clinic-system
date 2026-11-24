<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service;

use App\Service\Phase3IdentityConfig;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class Phase3IdentityConfigTest extends TestCase
{
    private const SECRET = '0123456789abcdef0123456789abcdef'
        . '0123456789abcdef0123456789abcdef';

    private function validConfig(): array
    {
        return [
            'enabled' => true,
            'secret' => self::SECRET,
            'key_id' => 'phase3-test-key',
            'environment_id' => 'phase3-synthetic',
            'instance_id' => 'api-instance-01',
            'database_name' => 'mcs_phase3_test_example',
        ];
    }

    public function testValidSyntheticConfigurationIsAccepted(): void
    {
        $result = Phase3IdentityConfig::validate($this->validConfig());

        self::assertSame(true, $result['enabled']);
        self::assertSame('phase3-test-key', $result['key_id']);
        self::assertSame('phase3-synthetic', $result['environment_id']);
        self::assertSame('api-instance-01', $result['instance_id']);
        self::assertSame(
            'mcs_phase3_test_example',
            $result['database_name']
        );
    }

    public function testMissingEnableFlagFailsClosed(): void
    {
        $config = $this->validConfig();
        unset($config['enabled']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('PHASE3_IDENTITY_DISABLED');

        Phase3IdentityConfig::validate($config);
    }

    public function testFalseEnableFlagFailsClosed(): void
    {
        $config = $this->validConfig();
        $config['enabled'] = false;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('PHASE3_IDENTITY_DISABLED');

        Phase3IdentityConfig::validate($config);
    }

    public function testInvalidSecretIsRejected(): void
    {
        $config = $this->validConfig();
        $config['secret'] = 'invalid';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('INVALID_HMAC_SECRET');

        Phase3IdentityConfig::validate($config);
    }

    public function testMissingIdentityFieldIsRejected(): void
    {
        $config = $this->validConfig();
        unset($config['instance_id']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('INVALID_CONFIG_INSTANCE_ID');

        Phase3IdentityConfig::validate($config);
    }

    public function testClinicBookingDatabaseIsRejected(): void
    {
        $config = $this->validConfig();
        $config['database_name'] = 'clinic_booking';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('FORBIDDEN_DATABASE');

        Phase3IdentityConfig::validate($config);
    }

    public function testNonSyntheticDatabaseIsRejected(): void
    {
        $config = $this->validConfig();
        $config['database_name'] = 'production_database';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('INVALID_SYNTHETIC_DATABASE');

        Phase3IdentityConfig::validate($config);
    }

    public function testDatabaseNameWithInvalidCharactersIsRejected(): void
    {
        $config = $this->validConfig();
        $config['database_name'] = 'mcs_phase3_test_bad-name';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('INVALID_SYNTHETIC_DATABASE');

        Phase3IdentityConfig::validate($config);
    }

    public function testWhitespaceInIdentityIsRejected(): void
    {
        $config = $this->validConfig();
        $config['environment_id'] = ' phase3-synthetic';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('INVALID_CONFIG_ENVIRONMENT_ID');

        Phase3IdentityConfig::validate($config);
    }

    public function testMaximumPostgresDatabaseNameLengthIsAccepted(): void
    {
        $config = $this->validConfig();
        $config['database_name'] = 'mcs_phase3_test_' . str_repeat('a', 47);

        $result = Phase3IdentityConfig::validate($config);

        self::assertSame(63, strlen($result['database_name']));
    }

    public function testDatabaseNameExceedingPostgresIdentifierLimitIsRejected(): void
    {
        $config = $this->validConfig();
        $config['database_name'] = 'mcs_phase3_test_' . str_repeat('a', 48);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('INVALID_SYNTHETIC_DATABASE');

        Phase3IdentityConfig::validate($config);
    }
}
