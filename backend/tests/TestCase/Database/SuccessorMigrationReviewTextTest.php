<?php
declare(strict_types=1);

namespace App\Test\TestCase\Database;

use PHPUnit\Framework\TestCase;

final class SuccessorMigrationReviewTextTest extends TestCase
{
    public function testExampleTextHasInitialAbortBlockAndOrderedMarkers(): void
    {
        $sql = $this->exampleSqlText();
        self::assertMatchesRegularExpression(
            '/\A\s*BEGIN;\s*DO\s+\$\$\s*BEGIN\s+RAISE EXCEPTION '
            . "'Review-only draft: successor uniqueness migration is not authorized';"
            . '\s*END\s*\$\$;/',
            $sql
        );
        $abort = strpos($sql, "RAISE EXCEPTION 'Review-only draft:");
        $lock = strpos($sql, 'LOCK TABLE public.check_ins IN SHARE MODE');
        $visibility = strpos($sql, 'pg_catalog.row_security_active(target_oid)');
        $foreignKey = strpos($sql, "constraint_row.conname = 'fk_check_ins_previous_patient'");
        $duplicates = strpos($sql, 'HAVING COUNT(*) > 1');
        $index = strpos($sql, 'CREATE UNIQUE INDEX uq_check_ins_previous_check_in');
        $commit = strpos($sql, 'COMMIT;');

        foreach ([$abort, $lock, $visibility, $foreignKey, $duplicates, $index, $commit] as $position) {
            self::assertIsInt($position);
        }
        self::assertTrue($abort < $lock && $lock < $visibility && $visibility < $foreignKey);
        self::assertTrue($foreignKey < $duplicates && $duplicates < $index && $index < $commit);
        self::assertStringContainsString('constraint_row.convalidated', $sql);
        self::assertStringContainsString('NOT constraint_row.condeferrable', $sql);
        self::assertStringContainsString("constraint_row.confmatchtype = 's'", $sql);
        self::assertStringContainsString("constraint_row.confupdtype = 'a'", $sql);
        self::assertStringContainsString("constraint_row.confdeltype = 'r'", $sql);
        self::assertStringContainsString('constraint_row.confrelid = target_oid', $sql);
        self::assertStringContainsString('pg_catalog.has_table_privilege(target_oid, \'SELECT\')', $sql);
        self::assertStringContainsString('pg_catalog.pg_inherits', $sql);
    }

    public function testExampleTextContainsPartialIndexAndDuplicateGrouping(): void
    {
        $sql = $this->exampleSqlText();
        self::assertMatchesRegularExpression(
            '/CREATE\s+UNIQUE\s+INDEX\s+uq_check_ins_previous_check_in\s+'
            . 'ON\s+public\.check_ins\s*\(\s*previous_check_in_id\s*\)\s*'
            . 'WHERE\s+previous_check_in_id\s+IS\s+NOT\s+NULL\s*;/i',
            $sql
        );
        self::assertDoesNotMatchRegularExpression('/CREATE\s+UNIQUE\s+INDEX\s+IF\s+NOT\s+EXISTS/i', $sql);
        self::assertStringContainsString('GROUP BY previous_check_in_id', $sql);
    }

    public function testSetupTextDoesNotDirectlyReferenceDraftFilenames(): void
    {
        $root = dirname(__DIR__, 4);
        foreach (['database/setup.sql', 'database/migrations/production_setup.sql'] as $path) {
            $setup = file_get_contents($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path));
            self::assertIsString($setup);
            self::assertStringNotContainsString('review-only-successor-uniqueness.sql', $setup);
            self::assertStringNotContainsString('review-only-successor-uniqueness.md', $setup);
        }
    }

    public function testReviewDocumentAndOldSqlPathStructure(): void
    {
        $directory = dirname(__DIR__, 4) . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, [
            'infrastructure', 'phase3-synthetic', 'browser-e2e',
        ]);
        self::assertFileDoesNotExist($directory . DIRECTORY_SEPARATOR . 'review-only-successor-uniqueness.sql');
        $document = file_get_contents($directory . DIRECTORY_SEPARATOR . 'review-only-successor-uniqueness.md');
        self::assertIsString($document);
        self::assertStringContainsString('This document is **not a migration**', $document);
        self::assertStringContainsString('client savepoint and error handling can bypass it', $document);
        self::assertSame(1, preg_match_all('/^```sql\s*$/m', $document));
        self::assertSame(1, preg_match_all('/^```\s*$/m', $document));
    }

    private function exampleSqlText(): string
    {
        $path = dirname(__DIR__, 4) . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, [
            'infrastructure', 'phase3-synthetic', 'browser-e2e', 'review-only-successor-uniqueness.md',
        ]);
        $document = file_get_contents($path);
        self::assertIsString($document);
        $matched = preg_match('/^```sql\R(.*?)^```\s*$/ms', $document, $matches);
        self::assertSame(1, $matched);

        $withoutComments = preg_replace('/^[\t ]*--[^\r\n]*(?:\r?\n|$)/m', '', $matches[1]);
        self::assertIsString($withoutComments);

        return $withoutComments;
    }
}
