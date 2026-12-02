<?php
declare(strict_types=1);

namespace App\Test\TestCase\Integration;

use App\Service\ClinicTransactionOutcomeException;
use Cake\Database\Connection;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Response;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;

final class Phase3HarnessSourceGuardTest extends TestCase
{
    public function testHttpEntryPointsFailClosedBeforeConnections(): void
    {
        $backend = dirname(__DIR__, 3);
        $runner = file_get_contents($backend . '/tests/Support/run-phase3-isolated.php');
        $bootstrap = file_get_contents($backend . '/tests/Support/phase3-isolated-bootstrap.php');
        $suite = file_get_contents($backend . '/tests/TestCase/Integration/Phase3OperationsIntegrationTest.php');
        self::assertIsString($runner);
        self::assertIsString($bootstrap);
        self::assertIsString($suite);

        $runnerGate = strpos($runner, "refuse('API-DB binding is NOT READY");
        $runnerConnection = strpos($runner, 'verifyDatabaseIdentity($configuration)');
        $bootstrapGate = strpos($bootstrap, 'API-DB binding is NOT READY');
        $bootstrapConnection = strpos($bootstrap, 'connectVerifiedPhase3TestDatabase(');
        $suiteGate = strpos($suite, 'API-DB binding is NOT READY');
        $suiteClient = strpos($suite, '$this->baseUrl =');
        foreach ([$runnerGate, $runnerConnection, $bootstrapGate, $bootstrapConnection, $suiteGate, $suiteClient] as $position) {
            self::assertIsInt($position);
        }
        foreach ([$bootstrap, $suite] as $source) {
            self::assertMatchesRegularExpression("/throw\\s+new\\s+RuntimeException\\s*\\(\\s*'API-DB binding is NOT READY/", $source);
        }
        self::assertLessThan($runnerConnection, $runnerGate);
        self::assertLessThan($bootstrapConnection, $bootstrapGate);
        self::assertLessThan($suiteClient, $suiteGate);
    }

    public function testValidateOnlyExitsBeforeAnyDatabaseConnection(): void
    {
        $runner = file_get_contents(dirname(__DIR__, 3) . '/tests/Support/run-phase3-isolated.php');
        self::assertIsString($runner);
        $validationStart = strpos($runner, 'function validateConfiguration(');
        $validationEnd = strpos($runner, 'function verifyDatabaseIdentity(');
        self::assertIsInt($validationStart);
        self::assertIsInt($validationEnd);
        $validation = substr($runner, $validationStart, $validationEnd - $validationStart);
        self::assertStringNotContainsString('new PDO', $validation);
        self::assertStringNotContainsString('connectVerifiedPhase3TestDatabase(', $validation);
        self::assertStringNotContainsString('proc_open(', $validation);
        self::assertMatchesRegularExpression(
            '/if\s*\(in_array\(\'--validate-only\',\s*\$argv,\s*true\)\)\s*\{'
            . '[^}]*database identity was not checked[^}]*exit\(0\);\s*\}'
            . '\s*refuse\(\'API-DB binding is NOT READY/s',
            $runner
        );
        self::assertLessThan(
            strpos($runner, 'verifyDatabaseIdentity($configuration)'),
            strpos($runner, "if (in_array('--validate-only', \$argv, true))")
        );
    }

    public function testB06AndBrowserEntryPointsRemainBlocked(): void
    {
        $root = dirname(__DIR__, 4);
        $b06 = file_get_contents($root . '/backend/tests/Support/run-b06-postgres.php');
        $browser = file_get_contents($root . '/infrastructure/phase3-synthetic/browser-e2e/preflight.js');
        self::assertIsString($b06);
        self::assertIsString($browser);
        self::assertStringContainsString('B-06 PostgreSQL harness BLOCKED', $b06);
        self::assertMatchesRegularExpression('/exit\s*\(\s*2\s*\)/', $b06);
        self::assertStringNotContainsString('new PDO', $b06);
        self::assertMatchesRegularExpression('/throw\s+new\s+Error\s*\(/', $browser);
    }

    public function testTransactionSuiteRequiresReadOnlyPreflightBeforeRuntimeConnections(): void
    {
        $backend = dirname(__DIR__, 3);
        $suite = file_get_contents(
            $backend . '/tests/TestCase/Integration/ClinicOperationsTransactionBoundaryIntegrationTest.php'
        );
        $target = file_get_contents($backend . '/tests/Support/ClinicOperationsIntegrationTarget.php');
        self::assertIsString($suite);
        self::assertIsString($target);
        self::assertStringContainsString('runMandatoryDatabasePreflight()', $suite);
        $preflight = strpos($suite, '->runMandatoryDatabasePreflight()');
        $runtimeConnection = strpos($suite, "->connect('suite-lock'");
        self::assertIsInt($preflight);
        self::assertIsInt($runtimeConnection);
        self::assertLessThan($runtimeConnection, $preflight);
        self::assertStringContainsString('ClinicOperationsDatabasePreflight::run(', $target);
        self::assertStringContainsString("connectReadOnlyPreflight('migration_operator', \$password)", $target);
        self::assertStringContainsString('stopOnFailure()', $suite);
        self::assertStringContainsString('stopOnError()', $suite);
    }

    public static function workerBypassAttempts(): array
    {
        return [
            'no request' => [''],
            'direct go' => ["GO\n"],
            'request and go' => ["{\"action\":\"create_walk_in\",\"arguments\":{}}\nGO\n"],
        ];
    }

    #[DataProvider('workerBypassAttempts')]
    public function testStandaloneWorkerRefusesBeforeReadingInputOrConnecting(string $input): void
    {
        $worker = dirname(__DIR__, 3) . '/tests/Support/ClinicOperationsConcurrentWorker.php';
        $process = proc_open(
            [PHP_BINARY, $worker],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['CLINIC_TXN_TEST_ENABLE' => '1']
        );
        self::assertIsResource($process);
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        self::assertSame(2, $exitCode);
        self::assertSame('', $stdout);
        self::assertStringContainsString('Transaction worker NOT READY', $stderr);
    }

    public function testTransactionSuiteRefusesBeforeTargetOrPreflight(): void
    {
        $suite = file_get_contents(
            dirname(__DIR__, 3) . '/tests/TestCase/Integration/ClinicOperationsTransactionBoundaryIntegrationTest.php'
        );
        self::assertIsString($suite);
        $guard = strpos($suite, 'Transaction integration NOT READY');
        $target = strpos($suite, 'ClinicOperationsIntegrationTarget::fromEnvironment(');
        $preflight = strpos($suite, '->runMandatoryDatabasePreflight()');
        self::assertIsInt($guard);
        self::assertIsInt($target);
        self::assertIsInt($preflight);
        self::assertLessThan($target, $guard);
        self::assertLessThan($preflight, $guard);
    }

    public function testEnabledTransactionSuiteRefusesWithoutConnecting(): void
    {
        $previous = getenv('CLINIC_TXN_TEST_ENABLE');
        putenv('CLINIC_TXN_TEST_ENABLE=1');
        try {
            $suite = (new ReflectionClass(ClinicOperationsTransactionBoundaryIntegrationTest::class))
                ->newInstanceWithoutConstructor();
            try {
                (new ReflectionMethod(ClinicOperationsTransactionBoundaryIntegrationTest::class, 'setUp'))
                    ->invoke($suite);
                self::fail('An enabled transaction suite must remain blocked.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('Transaction integration NOT READY', $exception->getMessage());
            }
        } finally {
            if ($previous === false) {
                putenv('CLINIC_TXN_TEST_ENABLE');
            } else {
                putenv('CLINIC_TXN_TEST_ENABLE=' . $previous);
            }
        }
    }

    public static function workerOutcomes(): array
    {
        return [
            'committed' => ['ok', ClinicTransactionOutcomeException::COMMITTED, true],
            'rolled back' => ['error', ClinicTransactionOutcomeException::ROLLED_BACK, true],
            'begin failed' => ['error', ClinicTransactionOutcomeException::BEGIN_FAILED, true],
            'commit unknown' => ['error', ClinicTransactionOutcomeException::COMMIT_UNKNOWN, false],
            'rollback unknown' => ['error', ClinicTransactionOutcomeException::ROLLBACK_UNKNOWN, false],
            'missing outcome' => ['error', null, false],
            'inconsistent response' => ['ok', ClinicTransactionOutcomeException::ROLLED_BACK, false],
        ];
    }

    #[DataProvider('workerOutcomes')]
    public function testWorkerOutcomeFailsClosed(string $status, ?string $outcome, bool $known): void
    {
        $check = new ReflectionMethod(ClinicOperationsTransactionBoundaryIntegrationTest::class, 'assertKnownWorkerOutcome');
        if (!$known) {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('outcome is unknown');
        }
        $check->invoke(null, ['status' => $status, 'outcome' => $outcome]);
        self::assertTrue($known);
    }

    public static function httpFailureCases(): array
    {
        return [
            'network timeout' => [true],
            'server error' => [false],
        ];
    }

    #[DataProvider('httpFailureCases')]
    public function testHttpFailureContaminatesEnvironmentAndPreventsFixtureWrites(bool $timeout): void
    {
        $class = Phase3OperationsIntegrationTest::class;
        $contaminated = new ReflectionProperty($class, 'environmentContaminated');
        $contaminated->setValue(null, false);
        $suite = (new ReflectionClass($class))->newInstanceWithoutConstructor();
        $client = $this->createMock(Client::class);
        $request = $client->expects(self::once())->method('request');
        if ($timeout) {
            $request->willThrowException(new RuntimeException('Simulated network timeout'));
        } else {
            $request->willReturn(new Response(503));
        }
        (new ReflectionProperty($class, 'client'))->setValue($suite, $client);
        $database = $this->createMock(PDO::class);
        $database->method('inTransaction')->willReturn(false);
        $database->expects(self::never())->method('prepare');
        (new ReflectionProperty($class, 'database'))->setValue($suite, $database);
        (new ReflectionProperty($class, 'doctorStatusRestorations'))->setValue($suite, [1 => 'active']);

        try {
            try {
                (new ReflectionMethod($class, 'request'))->invoke($suite, 'POST', '/synthetic', []);
                self::fail('An uncertain HTTP result must not be accepted.');
            } catch (RuntimeException $exception) {
                self::assertTrue($contaminated->getValue());
            }
            try {
                (new ReflectionMethod($class, 'request'))->invoke($suite, 'POST', '/synthetic', []);
                self::fail('A contaminated environment must reject further requests.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('contaminated', $exception->getMessage());
            }
            try {
                (new ReflectionMethod($class, 'tearDown'))->invoke($suite);
                self::fail('Contaminated cleanup must require operator reconciliation.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('contaminated', $exception->getMessage());
            }
        } finally {
            $contaminated->setValue(null, false);
        }
    }

    public function testContaminatedTransactionEnvironmentCannotBeReusedInProcess(): void
    {
        $class = ClinicOperationsTransactionBoundaryIntegrationTest::class;
        $contaminated = new ReflectionProperty($class, 'environmentContaminated');
        $contaminated->setValue(null, true);
        try {
            try {
                (new ReflectionMethod($class, 'assertEnvironmentUsable'))->invoke(null);
                self::fail('A contaminated transaction target must not be reused.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('operator reconciliation', $exception->getMessage());
            }
        } finally {
            $contaminated->setValue(null, false);
        }
    }

    public function testConcurrentTimeoutSettlesOtherWorkersAndContaminatesEnvironment(): void
    {
        $class = Phase3OperationsIntegrationTest::class;
        $contaminated = new ReflectionProperty($class, 'environmentContaminated');
        $contaminated->setValue(null, false);
        $suite = (new ReflectionClass($class))->newInstanceWithoutConstructor();
        $otherSettled = false;
        $other = new Promise(static function () use (&$other, &$otherSettled): void {
            $otherSettled = true;
            $other->resolve(new Response(200));
        });
        $client = $this->createMock(Client::class);
        $client->expects(self::exactly(2))->method('requestAsync')->willReturnOnConsecutiveCalls(
            new RejectedPromise(new RuntimeException('Simulated timeout')),
            $other
        );
        (new ReflectionProperty($class, 'client'))->setValue($suite, $client);
        $request = ['method' => 'POST', 'uri' => '/synthetic', 'headers' => [], 'json' => []];
        try {
            try {
                (new ReflectionMethod($class, 'concurrent'))->invoke($suite, [$request, $request]);
                self::fail('A timed-out concurrent request must not be accepted.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('contaminated', $exception->getMessage());
                self::assertTrue($otherSettled);
                self::assertTrue($contaminated->getValue());
            }
        } finally {
            $contaminated->setValue(null, false);
        }
    }

    public function testAuditFlagResetFailureContaminatesTransactionEnvironment(): void
    {
        $class = ClinicOperationsTransactionBoundaryIntegrationTest::class;
        $contaminated = new ReflectionProperty($class, 'environmentContaminated');
        $contaminated->setValue(null, false);
        $suite = (new ReflectionClass($class))->newInstanceWithoutConstructor();
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('execute')->willThrowException(new RuntimeException('reset failed'));
        (new ReflectionProperty($class, 'connection'))->setValue($suite, $connection);
        try {
            try {
                (new ReflectionMethod($class, 'resetAuditFailureFlag'))->invoke($suite);
                self::fail('An unconfirmed fault-flag reset must fail.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('contaminated', $exception->getMessage());
                self::assertTrue($contaminated->getValue());
            }
        } finally {
            $contaminated->setValue(null, false);
        }
    }

    #[DataProvider('encounterOwnershipCases')]
    public function testRaceCleanupAbandonsOnlyOwnedEncounter(bool $owned): void
    {
        $class = Phase3OperationsIntegrationTest::class;
        $contaminated = new ReflectionProperty($class, 'environmentContaminated');
        $contaminated->setValue(null, false);
        $suite = (new ReflectionClass($class))->newInstanceWithoutConstructor();
        (new ReflectionProperty($class, 'marker'))->setValue($suite, 'synthetic-marker');
        $doctor = $this->createStub(PDOStatement::class);
        $doctor->method('fetchColumn')->willReturn(22);
        $encounters = $this->createStub(PDOStatement::class);
        $encounters->method('fetchAll')->willReturn([7]);
        $owner = $this->createStub(PDOStatement::class);
        $owner->method('fetchColumn')->willReturn($owned ? 7 : false);
        $database = $this->createMock(PDO::class);
        $database->expects(self::exactly(3))->method('prepare')->willReturnOnConsecutiveCalls($doctor, $encounters, $owner);
        (new ReflectionProperty($class, 'database'))->setValue($suite, $database);
        $client = $this->createMock(Client::class);
        $request = $client->expects($owned ? self::once() : self::never())->method('request');
        if ($owned) {
            $request->willReturn(new Response(200));
        }
        (new ReflectionProperty($class, 'client'))->setValue($suite, $client);
        try {
            if (!$owned) {
                $this->expectException(RuntimeException::class);
                $this->expectExceptionMessage('not a synthetic fixture');
            }
            (new ReflectionMethod($class, 'cleanupRaceEncounter'))->invoke($suite, 4, 22, 'synthetic-token');
            self::assertTrue($owned);
        } finally {
            $contaminated->setValue(null, false);
        }
    }

    public static function encounterOwnershipCases(): array
    {
        return ['owned' => [true], 'not owned' => [false]];
    }
}
