<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service;

use App\Service\Phase3IdentityHmac;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class Phase3IdentityHmacTest extends TestCase
{
    private const SECRET = '0123456789abcdef0123456789abcdef'
        . '0123456789abcdef0123456789abcdef';

    private function requestFields(): array
    {
        return [
            'key_id' => 'phase3-test-key',
            'timestamp' => '1795500000',
            'environment_id' => 'phase3-synthetic',
            'instance_id' => 'api-instance-01',
            'challenge' => str_repeat('a', 64),
        ];
    }

    private function responseFields(): array
    {
        return [
            'key_id' => 'phase3-test-key',
            'timestamp' => '1795500000',
            'environment_id' => 'phase3-synthetic',
            'instance_id' => 'api-instance-01',
            'challenge' => str_repeat('a', 64),
            'status' => 'READY',
            'system_identifier' => '7654321098765432100',
            'database_name' => 'mcs_phase3_test_example',
            'database_oid' => '16384',
            'server_address' => '10.77.29.10',
            'server_port' => '5432',
            'schema_name' => 'public',
            'schema_oid' => '2200',
            'schema_revision' => 'v28',
            'schema_manifest_sha256' => str_repeat('b', 64),
        ];
    }

    public function testRequestSignatureCanBeVerified(): void
    {
        $fields = $this->requestFields();
        $signature = Phase3IdentityHmac::signRequest($fields, self::SECRET);

        self::assertTrue(
            Phase3IdentityHmac::verifyRequest($fields, $signature, self::SECRET)
        );
    }

    public function testModifiedRequestCannotBeVerified(): void
    {
        $fields = $this->requestFields();
        $signature = Phase3IdentityHmac::signRequest($fields, self::SECRET);

        $fields['instance_id'] = 'different-instance';

        self::assertFalse(
            Phase3IdentityHmac::verifyRequest($fields, $signature, self::SECRET)
        );
    }

    public function testResponseSignatureCanBeVerified(): void
    {
        $fields = $this->responseFields();
        $signature = Phase3IdentityHmac::signResponse($fields, self::SECRET);

        self::assertTrue(
            Phase3IdentityHmac::verifyResponse($fields, $signature, self::SECRET)
        );
    }

    public function testResponseCanonicalFormatUsesFifteenFieldsInFixedOrder(): void
    {
        $fields = $this->responseFields();

        self::assertSame(
            implode("\n", [
                'PHASE3-IDENTITY-RESPONSE-V1',
                'phase3-test-key',
                '1795500000',
                'phase3-synthetic',
                'api-instance-01',
                str_repeat('a', 64),
                'READY',
                '7654321098765432100',
                'mcs_phase3_test_example',
                '16384',
                '10.77.29.10',
                '5432',
                'public',
                '2200',
                'v28',
                str_repeat('b', 64),
            ]),
            Phase3IdentityHmac::canonicalResponse($fields)
        );
    }

    public function testModifiedResponseCannotBeVerified(): void
    {
        $fields = $this->responseFields();
        $signature = Phase3IdentityHmac::signResponse($fields, self::SECRET);

        $fields['database_oid'] = '99999';

        self::assertFalse(
            Phase3IdentityHmac::verifyResponse($fields, $signature, self::SECRET)
        );
    }

    public function testInvalidSecretIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('INVALID_HMAC_SECRET');

        Phase3IdentityHmac::signRequest($this->requestFields(), 'invalid');
    }

    public function testMalformedChallengeIsRejected(): void
    {
        $fields = $this->requestFields();
        $fields['challenge'] = 'invalid';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('INVALID_CHALLENGE');

        Phase3IdentityHmac::canonicalRequest($fields);
    }

    public function testResponseRejectsUnknownStatus(): void
    {
        $fields = $this->responseFields();
        $fields['status'] = 'SUCCESS';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('INVALID_RESPONSE_STATUS');

        Phase3IdentityHmac::canonicalResponse($fields);
    }

    public function testTimestampToleranceIsSixtySeconds(): void
    {
        $now = 1795500000;

        self::assertTrue(
            Phase3IdentityHmac::isTimestampCurrent((string)($now - 60), $now)
        );
        self::assertTrue(
            Phase3IdentityHmac::isTimestampCurrent((string)($now + 60), $now)
        );
        self::assertFalse(
            Phase3IdentityHmac::isTimestampCurrent((string)($now - 61), $now)
        );
        self::assertFalse(
            Phase3IdentityHmac::isTimestampCurrent((string)($now + 61), $now)
        );
    }

    public function testRequestCanonicalFormatIncludesMethodAndPath(): void
    {
        $fields = $this->requestFields();

        self::assertSame(
            implode("\n", [
                'PHASE3-IDENTITY-REQUEST-V1',
                'POST',
                '/internal/phase3-identity',
                'phase3-test-key',
                '1795500000',
                'phase3-synthetic',
                'api-instance-01',
                str_repeat('a', 64),
            ]),
            Phase3IdentityHmac::canonicalRequest($fields)
        );
    }

    public function testReadyResponseRejectsMissingSystemIdentifier(): void
    {
        $fields = $this->responseFields();
        unset($fields['system_identifier']);

        $this->expectException(InvalidArgumentException::class);

        Phase3IdentityHmac::canonicalResponse($fields);
    }

    public function testReadyResponseRejectsInvalidSystemIdentifier(): void
    {
        $fields = $this->responseFields();
        $fields['system_identifier'] = '18446744073709551616';

        $this->expectException(InvalidArgumentException::class);

        Phase3IdentityHmac::canonicalResponse($fields);
    }

    public function testNotReadyResponseAllowsEmptyIdentityFields(): void
    {
        $fields = $this->responseFields();
        $fields['status'] = 'NOT_READY';

        foreach ([
            'system_identifier',
            'database_name',
            'database_oid',
            'server_address',
            'server_port',
            'schema_name',
            'schema_oid',
            'schema_revision',
            'schema_manifest_sha256',
        ] as $field) {
            $fields[$field] = '';
        }

        self::assertIsString(
            Phase3IdentityHmac::canonicalResponse($fields)
        );
    }

    public function testNotReadyResponseStillRejectsNullSystemIdentifier(): void
    {
        $fields = $this->responseFields();
        $fields['status'] = 'NOT_READY';
        $fields['system_identifier'] = null;

        $this->expectException(InvalidArgumentException::class);

        Phase3IdentityHmac::canonicalResponse($fields);
    }
}
