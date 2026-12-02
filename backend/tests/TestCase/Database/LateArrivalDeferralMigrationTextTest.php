<?php
declare(strict_types=1);

namespace App\Test\TestCase\Database;

use PHPUnit\Framework\TestCase;
use RuntimeException;

final class LateArrivalDeferralMigrationTextTest extends TestCase
{
    private const MIGRATION = 'database/migrations/schema_v27_late_arrival_defer_idempotency.sql';

    public function testSuccessorPreservesTheExistingAllowlistAndAddsDeferral(): void
    {
        $previous = $this->operationAllowlist(
            $this->readSource('database/migrations/schema_v24_phase3_supplementary_policies.sql')
        );
        $migration = $this->readSource(self::MIGRATION);
        $updated = $this->operationAllowlist($migration);

        self::assertMatchesRegularExpression('/\A\s*BEGIN\s*;/i', $migration);
        self::assertMatchesRegularExpression('/COMMIT\s*;\s*\z/i', $migration);
        self::assertMatchesRegularExpression(
            '/ALTER\s+TABLE\s+clinic_operation_idempotency\s+'
            . 'DROP\s+CONSTRAINT\s+IF\s+EXISTS\s+clinic_operation_idempotency_operation_check\s*;\s*'
            . 'ALTER\s+TABLE\s+clinic_operation_idempotency\s+'
            . 'ADD\s+CONSTRAINT\s+clinic_operation_idempotency_operation_check\s+/i',
            $migration
        );
        self::assertNotContains('late_arrival_defer', $previous);
        self::assertContains('late_arrival_defer', $updated);
        self::assertCount(count(array_unique($updated)), $updated);
        $expected = [...$previous, 'late_arrival_defer'];
        sort($expected);
        sort($updated);
        self::assertSame($expected, $updated);
    }

    public function testDirectQueueTransitionOperationsAreAllowedByV27(): void
    {
        $operations = $this->queueTransitionOperations(
            $this->readSource('backend/src/Service/ClinicOperationsService.php')
        );
        $allowlist = $this->operationAllowlist($this->readSource(self::MIGRATION));

        self::assertContains('skip_queue', $operations);
        self::assertContains('withdraw_queue', $operations);
        foreach ($operations as $operation) {
            self::assertContains($operation, $allowlist, "Queue transition operation $operation is not in v27.");
        }
    }

    public function testAllRunIdempotentOperationsAreAllowedByV27(): void
    {
        $operations = $this->runIdempotentOperations(
            $this->readSource('backend/src/Service/ClinicOperationsService.php')
        );
        $allowlist = $this->operationAllowlist($this->readSource(self::MIGRATION));

        foreach ([
            'create_patient', 'check_in', 'create_walk_in', 'readmission', 'confirm_no_show',
            'accept_encounter', 'late_arrival_reschedule', 'late_arrival_defer', 'skip_queue', 'withdraw_queue',
        ] as $expected) {
            self::assertContains($expected, $operations);
        }
        self::assertSame(2, count(array_filter(
            $operations,
            static fn (string $operation): bool => $operation === 'create_patient'
        )));
        foreach ($operations as $operation) {
            self::assertContains($operation, $allowlist, "Idempotent operation $operation is not in v27.");
        }
    }

    public function testRunIdempotentScannerFindsLiteralsAndVerifiedQueueOperations(): void
    {
        $source = <<<'PHP'
<?php
class Sample {
    private function runIdempotent(...$args) {}
    private function idempotentQueueTransition(string $operation, int $id) {
        return $this->runIdempotent($operation, $id);
    }
    public function run() {
        $this->runIdempotent('first_operation', 1);
        $this->runIdempotent("another_operation", 2);
        $this->idempotentQueueTransition('skip_queue', 3);
        $this->idempotentQueueTransition('withdraw_queue', 4);
        $this->idempotentQueueTransition('another_queue_operation', 5);
    }
}
PHP;
        self::assertSame(
            ['skip_queue', 'withdraw_queue', 'another_queue_operation', 'first_operation', 'another_operation'],
            $this->runIdempotentOperations($source)
        );
        self::assertSame(
            [],
            $this->runIdempotentOperations('<?php class Sample { private function runIdempotent(string $operation) {} }')
        );
    }

    public function testRunIdempotentScannerRejectsUnsupportedDynamicCalls(): void
    {
        foreach ([
            '$this->runIdempotent($operation, 1);',
            '$this->runIdempotent("skip_" . "queue", 1);',
            '$this->idempotentQueueTransition($operation, 1);',
            '$this->runIdempotent(...);',
            '$callable = [$this, "runIdempotent"];',
            '$callable = [$this, "run" . "Idempotent"];',
            '$callable("skip_queue", 1);',
            '$callback = [[$this][0], "run" . "Idempotent"]; $callback("skip_queue", 1);',
            '$callback("skip_queue", 1);',
            '$this->{$method}("skip_queue", 1);',
            '$this->$method("skip_queue", 1);',
            'call_user_func([$this, "runIdempotent"], "skip_queue", 1);',
            'new \ReflectionMethod($this, "runIdempotent");',
            'eval($code);',
        ] as $statement) {
            $source = '<?php class Sample { private function runIdempotent(...$args) {}'
                . ' public function run() { ' . $statement . ' } }';
            try {
                $this->runIdempotentOperations($source);
                self::fail('Unsupported dynamic idempotency calls must not pass source verification.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('Cannot verify', $exception->getMessage());
            }
        }
    }

    public function testRunIdempotentScannerRejectsUnprovenQueueOperationFlow(): void
    {
        foreach ([
            'private function idempotentQueueTransition(string $operation, int $id) { $operation = "other"; return $this->runIdempotent($operation, $id); }',
            'private function idempotentQueueTransition(string $operation, int $id) { extract($data); return $this->runIdempotent($operation, $id); }',
            'private function idempotentQueueTransition(string $operation, int $id) { \extract($data); return $this->runIdempotent($operation, $id); }',
            'private function idempotentQueueTransition(string $other, int $id) { return $this->runIdempotent($operation, $id); }',
            'private function idempotentQueueTransition(string $operation, int $id) { return $this->runIdempotent($operation . "_suffix", $id); }',
            'private function idempotentQueueTransition(string $operation, int $id) { return function () { return $this->runIdempotent($operation, 1); }; }',
            'public function idempotentQueueTransition(string $operation, int $id) { return $this->runIdempotent($operation, $id); }',
        ] as $method) {
            $source = '<?php class Sample { private function runIdempotent(...$args) {} ' . $method
                . ' public function run() { $this->idempotentQueueTransition("skip_queue", 1); } }';
            try {
                $this->runIdempotentOperations($source);
                self::fail('Unproven queue-operation flow must not pass source verification.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('Cannot verify', $exception->getMessage());
            }

        }

        $source = '<?php class Sample { private function runIdempotent(...$args) {}'
            . ' private function idempotentQueueTransition(string $operation, int $id)'
            . ' { return $this->runIdempotent($operation, $id); } public function run($other)'
            . ' { $other->idempotentQueueTransition("skip_queue", 1); } }';
        try {
            $this->runIdempotentOperations($source);
            self::fail('A queue transition on another object must not pass source verification.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('Cannot verify', $exception->getMessage());
        }

        $source = '<?php class Sample { private function runIdempotent(...$args) {}'
            . ' private function idempotentQueueTransition(string $operation, int $id)'
            . ' { return $this->runIdempotent($operation, $id); } }';
        try {
            $this->runIdempotentOperations($source);
            self::fail('A queue operation without verified callers must not pass source verification.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('Cannot verify', $exception->getMessage());
        }
    }

    public function testQueueTransitionScannerFindsAdditionalLiteralCalls(): void
    {
        $source = <<<'PHP'
<?php
class Sample {
    private function idempotentQueueTransition(...$args) {}
    public function run() {
        $this->idempotentQueueTransition('skip_queue', 1);
        $this->idempotentQueueTransition("another_queue_operation", 2);
    }
}
PHP;
        self::assertSame(
            ['skip_queue', 'another_queue_operation'],
            $this->queueTransitionOperations($source)
        );
    }

    public function testQueueTransitionScannerRejectsUnsupportedDynamicCalls(): void
    {
        foreach ([
            '$this->idempotentQueueTransition($operation, 1);',
            '$this->idempotentQueueTransition("skip_" . "queue", 1);',
            '$this->{$method}("skip_queue", 1);',
            '$callable = [$this, "idempotentQueueTransition"];',
            '$callable = [$this, "idempotent" . "QueueTransition"];',
            '$callable = array($this, $method);',
            'call_user_func($callable, "skip_queue", 1);',
            'new \ReflectionMethod($this, $method);',
            'eval($code);',
        ] as $statement) {
            $source = '<?php class Sample { public function run() { ' . $statement . ' } }';
            try {
                $this->queueTransitionOperations($source);
                self::fail('Unsupported dynamic queue-transition calls must not pass source verification.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('Cannot verify', $exception->getMessage());
            }
        }
    }

    public function testSetupScriptsAndManifestHaveTheSameSchemaOrder(): void
    {
        $manifest = $this->manifest();
        $development = $this->setupIncludes('database/setup.sql', 'database/');
        $production = $this->setupIncludes('database/migrations/production_setup.sql', 'database/migrations/');
        $development = array_values(array_filter(
            $development,
            static fn (string $path): bool => str_starts_with($path, 'database/migrations/')
        ));

        self::assertSame($production, $development);
        self::assertSame($manifest['execution_order'], $production);
        self::assertSame([
            'database/migrations/schema_v26_doctor_row_lock_function.sql',
            self::MIGRATION,
            'database/migrations/schema_v28_chat_ai_idempotency_reservations.sql',
        ], array_slice($production, -3));
        self::assertCount(count(array_unique($production)), $production);
        self::assertSame(
            $manifest['execution_order'],
            array_column($manifest['files'], 'path')
        );
        $count = count($production);
        self::assertStringContainsString(
            "same $count schema files",
            $manifest['baseline_comparison']['common_schema_inputs']
        );
        self::assertStringContainsString(
            "all $count schema files",
            $manifest['ordering_evidence']['agreement']
        );
    }

    public function testManifestFileMetadataMatchesSchemaAndSetupSources(): void
    {
        $manifest = $this->manifest();
        foreach ($manifest['files'] as $entry) {
            self::assertMatchesRegularExpression('/\A[A-F0-9]{64}\z/', $entry['sha256']);
            self::assertSame(strtoupper(hash_file('sha256', $this->sourcePath($entry['path']))), $entry['sha256']);
        }

        $entries = array_column($manifest['files'], null, 'path');
        self::assertSame('supplement', $entries[self::MIGRATION]['kind']);
        self::assertFalse($entries[self::MIGRATION]['superseded']);
        $scripts = array_column($manifest['setup_scripts'], null, 'path');
        foreach (['database/setup.sql', 'database/migrations/production_setup.sql'] as $path) {
            self::assertSame(strtoupper(hash_file('sha256', $this->sourcePath($path))), $scripts[$path]['sha256']);
        }
    }

    private function operationAllowlist(string $sql): array
    {
        $withoutComments = preg_replace('/--[^\r\n]*/', '', $sql);
        self::assertIsString($withoutComments);
        $matched = preg_match_all(
            '/ALTER\s+TABLE\s+clinic_operation_idempotency\s+'
            . 'ADD\s+CONSTRAINT\s+clinic_operation_idempotency_operation_check\s+'
            . 'CHECK\s*\(\s*operation\s+IN\s*\(([^()]*)\)\s*\)\s*;/i',
            $withoutComments,
            $constraints
        );
        self::assertSame(1, $matched);
        self::assertMatchesRegularExpression(
            "/\\A\\s*'[a-z_]+'(?:\\s*,\\s*'[a-z_]+')*\\s*\\z/",
            $constraints[1][0]
        );
        preg_match_all("/'([a-z_]+)'/", $constraints[1][0], $operations);

        return $operations[1];
    }

    private function queueTransitionOperations(string $source): array
    {
        $tokens = array_values(array_filter(
            token_get_all($source, TOKEN_PARSE),
            static fn (mixed $token): bool => !is_array($token)
                || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));
        $operations = [];
        foreach ($tokens as $index => $token) {
            $firstArrayValue = $tokens[$index + 1] ?? null;
            if ($token === '[' && is_array($firstArrayValue) && $firstArrayValue[0] === T_VARIABLE
                && ($tokens[$index + 2] ?? null) === ',') {
                throw new RuntimeException('Cannot verify a possible indirect method reference.');
            }
            if (!is_array($token)) {
                continue;
            }
            if ($token[0] === T_ARRAY && ($tokens[$index + 1] ?? null) === '('
                && is_array($tokens[$index + 2] ?? null) && $tokens[$index + 2][0] === T_VARIABLE
                && ($tokens[$index + 3] ?? null) === ',') {
                throw new RuntimeException('Cannot verify a possible indirect method reference.');
            }
            if (in_array($token[0], [T_EVAL, T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE], true)) {
                throw new RuntimeException('Cannot verify dynamically loaded service source.');
            }
            if (in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)
                && in_array(strtolower(ltrim($token[1], '\\')), [
                'call_user_func', 'call_user_func_array', 'forward_static_call', 'forward_static_call_array',
                'reflectionclass', 'reflectionmethod', 'reflectionfunction', 'fromcallable',
            ], true)) {
                throw new RuntimeException('Cannot verify an indirect method invocation.');
            }
            if (in_array($token[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true)) {
                $member = $tokens[$index + 1] ?? null;
                if (!is_array($member) || !in_array($member[0], [T_STRING, T_CLASS], true)) {
                    throw new RuntimeException('Cannot verify dynamic member access in the service source.');
                }
            }
            if (in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)
                && stripos($token[1], 'idempotentQueueTransition') !== false) {
                throw new RuntimeException('Cannot verify an indirect queue-transition reference.');
            }
            if ($token[0] !== T_STRING || strcasecmp($token[1], 'idempotentQueueTransition') !== 0) {
                continue;
            }
            $previous = $tokens[$index - 1] ?? null;
            if (is_array($previous) && $previous[0] === T_FUNCTION) {
                continue;
            }
            if (!is_array($previous)
                || !in_array($previous[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true)
                || ($tokens[$index + 1] ?? null) !== '('
            ) {
                throw new RuntimeException('Cannot verify this queue-transition reference.');
            }
            $argument = $tokens[$index + 2] ?? null;
            if (!is_array($argument)
                || $argument[0] !== T_CONSTANT_ENCAPSED_STRING
                || !preg_match('/\A([\'"])([a-z][a-z0-9_]*)\1\z/', $argument[1], $literal)
                || ($tokens[$index + 3] ?? null) !== ','
            ) {
                throw new RuntimeException('Cannot verify a dynamic queue-transition operation.');
            }
            $operations[] = $literal[2];
        }

        return $operations;
    }

    private function runIdempotentOperations(string $source): array
    {
        $queueOperations = $this->queueTransitionOperations($source);
        $tokens = array_values(array_filter(
            token_get_all($source, TOKEN_PARSE),
            static fn (mixed $token): bool => !is_array($token)
                || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));
        $queueStart = null;
        $queueEnd = null;
        $queueParameter = null;
        $classes = 0;
        $idempotencyDeclarations = 0;
        foreach ($tokens as $index => $token) {
            if (is_array($token) && in_array($token[0], [T_TRAIT, T_INTERFACE, T_ENUM], true)) {
                throw new RuntimeException('Cannot verify multiple class-like declarations.');
            }
            if (is_array($token) && $token[0] === T_CLASS
                && (!is_array($tokens[$index - 1] ?? null) || $tokens[$index - 1][0] !== T_DOUBLE_COLON)) {
                $classes++;
                if (!is_array($tokens[$index + 1] ?? null) || $tokens[$index + 1][0] !== T_STRING) {
                    throw new RuntimeException('Cannot verify an anonymous class.');
                }
            }
            if (is_array($token) && $token[0] === T_STRING
                && strcasecmp($token[1], 'runIdempotent') === 0
                && is_array($tokens[$index - 1] ?? null) && $tokens[$index - 1][0] === T_FUNCTION) {
                if (!is_array($tokens[$index - 2] ?? null) || $tokens[$index - 2][0] !== T_PRIVATE) {
                    throw new RuntimeException('Cannot verify a non-private idempotency method.');
                }
                $idempotencyDeclarations++;
            }
            if (!is_array($token) || $token[0] !== T_STRING
                || strcasecmp($token[1], 'idempotentQueueTransition') !== 0
                || !is_array($tokens[$index - 1] ?? null)
                || $tokens[$index - 1][0] !== T_FUNCTION
            ) {
                continue;
            }
            if ($queueStart !== null || !is_array($tokens[$index - 2] ?? null)
                || $tokens[$index - 2][0] !== T_PRIVATE
                || ($tokens[$index + 1] ?? null) !== '('
                || !is_array($tokens[$index + 2] ?? null)
                || $tokens[$index + 2][0] !== T_STRING
                || strtolower($tokens[$index + 2][1]) !== 'string'
                || !is_array($tokens[$index + 3] ?? null)
                || $tokens[$index + 3][0] !== T_VARIABLE || $tokens[$index + 3][1] !== '$operation'
                || ($tokens[$index + 4] ?? null) !== ','
            ) {
                throw new RuntimeException('Cannot verify the queue-transition operation parameter.');
            }
            $queueParameter = $index + 3;
            $depth = 1;
            $cursor = $index + 2;
            while (isset($tokens[$cursor]) && $depth > 0) {
                if ($tokens[$cursor] === '(') {
                    $depth++;
                } elseif ($tokens[$cursor] === ')') {
                    $depth--;
                }
                $cursor++;
            }
            while (isset($tokens[$cursor]) && $tokens[$cursor] !== '{' && $tokens[$cursor] !== ';') {
                $cursor++;
            }
            if ($depth !== 0 || ($tokens[$cursor] ?? null) !== '{') {
                throw new RuntimeException('Cannot verify the queue-transition method body.');
            }
            $queueStart = $cursor;
            $depth = 1;
            while (isset($tokens[++$cursor]) && $depth > 0) {
                if (is_array($tokens[$cursor])
                    && in_array($tokens[$cursor][0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
                    throw new RuntimeException('Cannot verify dynamic variables in the queue-transition method.');
                }
                if ($tokens[$cursor] === '{') {
                    $depth++;
                } elseif ($tokens[$cursor] === '}') {
                    $depth--;
                }
            }
            if ($depth !== 0) {
                throw new RuntimeException('Cannot verify the end of the queue-transition method.');
            }
            $queueEnd = $cursor;
        }
        if ($classes !== 1 || $idempotencyDeclarations !== 1) {
            throw new RuntimeException('Cannot verify the idempotency method and class declarations.');
        }

        $operations = [];
        $queueArgument = null;
        foreach ($tokens as $index => $token) {
            if (!is_array($token)) {
                if ($queueStart !== null && $index > $queueStart && $index < $queueEnd && $token === '$') {
                    throw new RuntimeException('Cannot verify dynamic variables in the queue-transition method.');
                }
                continue;
            }
            if (in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)
                && strtolower(substr(strrchr('\\' . $token[1], '\\'), 1)) === 'extract') {
                throw new RuntimeException('Cannot verify variables modified by extract.');
            }
            if ($token[0] === T_VARIABLE && in_array($token[1], ['$callback', '$beforeReplay'], true)) {
                if (($tokens[$index + 1] ?? null) === '='
                    && (!is_array($tokens[$index - 1] ?? null) || $tokens[$index - 1][0] !== T_CALLABLE)) {
                    throw new RuntimeException('Cannot verify a reassigned callback.');
                }
                if (($tokens[$index + 1] ?? null) === '('
                    && !$this->isWithinPrivateMethod($tokens, $index, 'runIdempotent')
                    && !($token[1] === '$callback'
                        && $this->isWithinPrivateMethod($tokens, $index, 'transactionalWithAudit'))) {
                    throw new RuntimeException('Cannot verify an indirect callable invocation.');
                }
            } elseif ($token[0] === T_VARIABLE && ($tokens[$index + 1] ?? null) === '(') {
                throw new RuntimeException('Cannot verify an indirect callable invocation.');
            }
            if (in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)
                && stripos($token[1], 'runIdempotent') !== false) {
                throw new RuntimeException('Cannot verify an indirect idempotency reference.');
            }
            if ($token[0] !== T_STRING
                || !in_array(strtolower($token[1]), ['runidempotent', 'idempotentqueuetransition'], true)) {
                continue;
            }
            $previous = $tokens[$index - 1] ?? null;
            if (is_array($previous) && $previous[0] === T_FUNCTION) {
                continue;
            }
            if (!is_array($previous) || $previous[0] !== T_OBJECT_OPERATOR
                || !is_array($tokens[$index - 2] ?? null)
                || $tokens[$index - 2][0] !== T_VARIABLE || $tokens[$index - 2][1] !== '$this'
                || ($tokens[$index + 1] ?? null) !== '(') {
                throw new RuntimeException('Cannot verify this idempotency method reference.');
            }
            if (strcasecmp($token[1], 'idempotentQueueTransition') === 0) {
                continue;
            }
            $argument = $tokens[$index + 2] ?? null;
            if (($tokens[$index + 3] ?? null) !== ',' || !is_array($argument)) {
                throw new RuntimeException('Cannot verify a dynamic idempotency operation.');
            }
            if ($argument[0] === T_CONSTANT_ENCAPSED_STRING
                && preg_match('/\A([\'"])([a-z][a-z0-9_]*)\1\z/', $argument[1], $literal)) {
                $operations[] = $literal[2];
                continue;
            }
            if ($argument[0] !== T_VARIABLE || $argument[1] !== '$operation'
                || $queueStart === null || $index <= $queueStart || $index >= $queueEnd
                || $queueArgument !== null || $queueOperations === []) {
                throw new RuntimeException('Cannot verify a dynamic idempotency operation.');
            }
            $queueArgument = $index + 2;
            array_push($operations, ...$queueOperations);
        }
        if ($queueArgument !== null) {
            $depth = 0;
            for ($index = $queueParameter; $index < $queueEnd; $index++) {
                $token = $tokens[$index];
                if ($token === '{') {
                    $depth++;
                } elseif ($token === '}') {
                    $depth--;
                }
                if (is_array($token) && $token[0] === T_VARIABLE && $token[1] === '$operation'
                    && $index !== $queueParameter && $index !== $queueArgument) {
                    throw new RuntimeException('Cannot verify an altered queue-transition operation.');
                }
                if ($index === $queueArgument && $depth !== 1) {
                    throw new RuntimeException('Cannot verify the queue-transition operation scope.');
                }
            }
        } elseif ($queueOperations !== []) {
            throw new RuntimeException('Cannot verify how queue-transition operations reach idempotency.');
        }

        return $operations;
    }

    private function isWithinPrivateMethod(array $tokens, int $position, string $method): bool
    {
        foreach ($tokens as $index => $token) {
            if (!is_array($token) || $token[0] !== T_STRING || strcasecmp($token[1], $method) !== 0
                || !is_array($tokens[$index - 1] ?? null) || $tokens[$index - 1][0] !== T_FUNCTION
                || !is_array($tokens[$index - 2] ?? null) || $tokens[$index - 2][0] !== T_PRIVATE
                || ($tokens[$index + 1] ?? null) !== '(') {
                continue;
            }
            $depth = 1;
            $cursor = $index + 2;
            while (isset($tokens[$cursor]) && $depth > 0) {
                if ($tokens[$cursor] === '(') {
                    $depth++;
                } elseif ($tokens[$cursor] === ')') {
                    $depth--;
                }
                $cursor++;
            }
            while (isset($tokens[$cursor]) && $tokens[$cursor] !== '{' && $tokens[$cursor] !== ';') {
                $cursor++;
            }
            if ($depth !== 0 || ($tokens[$cursor] ?? null) !== '{' || $position <= $cursor) {
                return false;
            }
            $depth = 1;
            while (isset($tokens[++$cursor]) && $depth > 0) {
                if ($tokens[$cursor] === '{'
                    || (is_array($tokens[$cursor])
                        && in_array($tokens[$cursor][0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                    $depth++;
                } elseif ($tokens[$cursor] === '}') {
                    $depth--;
                }
            }

            return $depth === 0 && $position < $cursor;
        }

        return false;
    }

    private function setupIncludes(string $path, string $prefix): array
    {
        preg_match_all('/^\\\\ir[ \t]+(\S+)[ \t]*\r?$/m', $this->readSource($path), $matches);

        return array_map(static fn (string $include): string => $prefix . $include, $matches[1]);
    }

    private function manifest(): array
    {
        return json_decode($this->readSource('database/schema-manifest.json'), true, 64, JSON_THROW_ON_ERROR);
    }

    private function readSource(string $path): string
    {
        $contents = file_get_contents($this->sourcePath($path));
        self::assertIsString($contents);

        return $contents;
    }

    private function sourcePath(string $path): string
    {
        return dirname(__DIR__, 4) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);
    }
}
