<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service;

use App\Service\Phase3IdentityReadiness;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class Phase3IdentityReadinessTest extends TestCase
{
    private function config(): array
    {
        return ['database_name' => 'mcs_phase3_test_synthetic01'];
    }

    private function identity(): array
    {
        return [
            'system_identifier' => '7654321098765432100',
            'database_name' => 'mcs_phase3_test_synthetic01',
            'database_oid' => '12345',
            'server_address' => '127.0.0.1',
            'server_port' => '5432',
            'schema_name' => 'public',
            'schema_oid' => '2200',
        ];
    }

    private function stamp(): array
    {
        return [
            'manifest_sha256' => Phase3IdentityReadiness::SCHEMA_MANIFEST_SHA256,
            'schema_revision' => 'v28',
        ];
    }

    private function fakeFetcher(
        array $identityRows = [],
        array $stampRows = []
    ): callable {
        return static function (string $query, array $parameters = []) use (
            $identityRows,
            $stampRows
        ): array {
            if ($parameters !== []) {
                throw new RuntimeException('Unexpected query parameters.');
            }

            if (str_contains($query, 'current_database()')) {
                return $identityRows;
            }

            if (str_contains($query, 'phase3_api_schema_manifest')) {
                return $stampRows;
            }

            throw new RuntimeException('Unexpected query.');
        };
    }

    public function testValidSyntheticIdentityAndStampReturnReady(): void
    {
        $result = Phase3IdentityReadiness::verify(
            $this->config(),
            $this->fakeFetcher([$this->identity()], [$this->stamp()])
        );

        self::assertSame('READY', $result['status']);
        self::assertNull($result['reason']);
        self::assertSame($this->identity(), $result['identity']);
        self::assertSame('v28', $result['schema_revision']);
        self::assertSame(
            Phase3IdentityReadiness::SCHEMA_MANIFEST_SHA256,
            $result['schema_manifest_sha256']
        );
    }

    public function testMaximumUnsignedSystemIdentifierIsAccepted(): void
    {
        $identity = $this->identity();
        $identity['system_identifier'] = '18446744073709551615';

        $result = Phase3IdentityReadiness::verify(
            $this->config(),
            $this->fakeFetcher([$identity], [$this->stamp()])
        );

        self::assertSame('READY', $result['status']);
        self::assertSame(
            '18446744073709551615',
            $result['identity']['system_identifier']
        );
    }

    public function testInvalidSystemIdentifierIsRejected(): void
    {
        foreach ([
            '0',
            '07654321098765432100',
            '18446744073709551616',
            'not-a-number',
            '-1',
        ] as $systemIdentifier) {
            $identity = $this->identity();
            $identity['system_identifier'] = $systemIdentifier;

            $result = Phase3IdentityReadiness::verify(
                $this->config(),
                $this->fakeFetcher([$identity], [$this->stamp()])
            );

            self::assertSame('NOT_READY', $result['status']);
            self::assertSame(
                'DATABASE_IDENTITY_MISMATCH',
                $result['reason'],
                'Invalid system_identifier was accepted: ' . $systemIdentifier
            );
        }
    }

    public function testMissingSystemIdentifierIsRejected(): void
    {
        $identity = $this->identity();
        unset($identity['system_identifier']);

        $result = Phase3IdentityReadiness::verify(
            $this->config(),
            $this->fakeFetcher([$identity], [$this->stamp()])
        );

        self::assertSame('NOT_READY', $result['status']);
        self::assertSame('DATABASE_IDENTITY_MISMATCH', $result['reason']);
    }

    public function testClinicBookingIsRejectedBeforeQuery(): void
    {
        $called = false;

        $result = Phase3IdentityReadiness::verify(
            ['database_name' => 'clinic_booking'],
            static function () use (&$called): array {
                $called = true;
                return [];
            }
        );

        self::assertSame('NOT_READY', $result['status']);
        self::assertSame('INVALID_EXPECTED_DATABASE', $result['reason']);
        self::assertFalse($called);
    }

    public function testNonSyntheticDatabaseNameIsRejected(): void
    {
        $result = Phase3IdentityReadiness::verify(
            ['database_name' => 'mcs_txn_test_synthetic01'],
            $this->fakeFetcher([$this->identity()], [$this->stamp()])
        );

        self::assertSame('NOT_READY', $result['status']);
        self::assertSame('INVALID_EXPECTED_DATABASE', $result['reason']);
    }

    public function testConnectedDatabaseMustMatchExpectedName(): void
    {
        $identity = $this->identity();
        $identity['database_name'] = 'mcs_phase3_test_other01';

        $result = Phase3IdentityReadiness::verify(
            $this->config(),
            $this->fakeFetcher([$identity], [$this->stamp()])
        );

        self::assertSame('NOT_READY', $result['status']);
        self::assertSame('DATABASE_IDENTITY_MISMATCH', $result['reason']);
    }

    public function testMissingOrAmbiguousIdentityIsRejected(): void
    {
        foreach ([[], [$this->identity(), $this->identity()]] as $rows) {
            $result = Phase3IdentityReadiness::verify(
                $this->config(),
                $this->fakeFetcher($rows, [$this->stamp()])
            );

            self::assertSame('NOT_READY', $result['status']);
            self::assertSame('DATABASE_IDENTITY_UNAVAILABLE', $result['reason']);
        }
    }

    public function testInvalidDatabaseOidIsRejected(): void
    {
        $identity = $this->identity();
        $identity['database_oid'] = '0';

        $result = Phase3IdentityReadiness::verify(
            $this->config(),
            $this->fakeFetcher([$identity], [$this->stamp()])
        );

        self::assertSame('NOT_READY', $result['status']);
    }

    public function testInvalidServerAddressOrPortIsRejected(): void
    {
        foreach ([
            ['server_address' => 'not-an-ip'],
            ['server_port' => '70000'],
        ] as $changes) {
            $identity = array_merge($this->identity(), $changes);

            $result = Phase3IdentityReadiness::verify(
                $this->config(),
                $this->fakeFetcher([$identity], [$this->stamp()])
            );

            self::assertSame('NOT_READY', $result['status']);
        }
    }

    public function testMissingSchemaMetadataIsRejected(): void
    {
        foreach ([
            ['schema_name' => ''],
            ['schema_oid' => '0'],
        ] as $changes) {
            $identity = array_merge($this->identity(), $changes);

            $result = Phase3IdentityReadiness::verify(
                $this->config(),
                $this->fakeFetcher([$identity], [$this->stamp()])
            );

            self::assertSame('NOT_READY', $result['status']);
        }
    }

    public function testNonPublicSchemaIsRejectedBeforeStampQuery(): void
    {
        $identity = $this->identity();
        $identity['schema_name'] = 'app_schema';
        $identity['schema_oid'] = '2201';

        $queries = [];

        $result = Phase3IdentityReadiness::verify(
            $this->config(),
            function (string $query, array $parameters = []) use (
                &$queries,
                $identity
            ): array {
                $queries[] = $query;

                return [$identity];
            }
        );

        self::assertSame('NOT_READY', $result['status']);
        self::assertSame('DATABASE_SCHEMA_MISMATCH', $result['reason']);
        self::assertCount(1, $queries);
    }

    public function testStampQueryUsesQualifiedPublicSchema(): void
    {
        $queries = [];

        $result = Phase3IdentityReadiness::verify(
            $this->config(),
            function (string $query, array $parameters = []) use (&$queries): array {
                $queries[] = $query;

                if (str_contains($query, 'current_database()')) {
                    return [$this->identity()];
                }

                return [$this->stamp()];
            }
        );

        self::assertSame('READY', $result['status']);
        self::assertCount(2, $queries);
        self::assertStringContainsString(
            'FROM public.phase3_api_schema_manifest',
            $queries[1]
        );
    }

    public function testMissingOrAmbiguousApiStampIsRejected(): void
    {
        foreach ([[], [$this->stamp(), $this->stamp()]] as $rows) {
            $result = Phase3IdentityReadiness::verify(
                $this->config(),
                $this->fakeFetcher([$this->identity()], $rows)
            );

            self::assertSame('NOT_READY', $result['status']);
            self::assertSame(
                'API_SCHEMA_STAMP_MISSING_OR_AMBIGUOUS',
                $result['reason']
            );
        }
    }

    public function testWrongDigestIsRejected(): void
    {
        $stamp = $this->stamp();
        $stamp['manifest_sha256'] = str_repeat('b', 64);

        $result = Phase3IdentityReadiness::verify(
            $this->config(),
            $this->fakeFetcher([$this->identity()], [$stamp])
        );

        self::assertSame('NOT_READY', $result['status']);
        self::assertSame('API_SCHEMA_STAMP_MISMATCH', $result['reason']);
    }

    public function testWrongRevisionIsRejected(): void
    {
        $stamp = $this->stamp();
        $stamp['schema_revision'] = 'v27';

        $result = Phase3IdentityReadiness::verify(
            $this->config(),
            $this->fakeFetcher([$this->identity()], [$stamp])
        );

        self::assertSame('NOT_READY', $result['status']);
        self::assertSame('API_SCHEMA_STAMP_MISMATCH', $result['reason']);
    }

    public function testQueryFailureIsRedactedAndFailsClosed(): void
    {
        $result = Phase3IdentityReadiness::verify(
            $this->config(),
            static function (): array {
                throw new RuntimeException('private connection details');
            }
        );

        self::assertSame('NOT_READY', $result['status']);
        self::assertSame('DATABASE_METADATA_UNAVAILABLE', $result['reason']);
        self::assertStringNotContainsString(
            'private connection details',
            json_encode($result, JSON_THROW_ON_ERROR)
        );
    }

    public function testOnlyTwoSelectQueriesAreIssued(): void
    {
        $queries = [];

        $fetcher = function (string $query, array $parameters = []) use (&$queries): array {
            $queries[] = $query;

            if (str_contains($query, 'current_database()')) {
                return [$this->identity()];
            }

            return [$this->stamp()];
        };

        $result = Phase3IdentityReadiness::verify($this->config(), $fetcher);

        self::assertSame('READY', $result['status']);
        self::assertCount(2, $queries);

        foreach ($queries as $query) {
            self::assertMatchesRegularExpression('/^\s*SELECT\b/i', $query);
            self::assertStringNotContainsString(';', $query);
        }
    }
}
