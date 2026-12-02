# Successor uniqueness: review-only SQL proposal

This document is **not a migration**. Do not execute it or its SQL example with
psql, CakePHP migrations, or any other runner. The example is retained solely
for source review. Any executable migration must be a separate artifact created
only after separate approval. The example's abort statement is not an
independent safety barrier: client savepoint and error handling can bypass it.

## Mandatory operator precondition: existing indexes

Before any future index creation, an operator must inspect the catalog on the
verified PostgreSQL primary and the exact schema and table. Inspect all indexes
on the table, including an index targeting `previous_check_in_id` under a
different name, equivalent indexes, and indexes with nonmatching definitions;
also inspect same-name collisions and invalid or incomplete indexes. Compare
the target relation, key columns or expressions, uniqueness, predicate and
validity. If the identity, catalog result or definition is unclear, stop and
obtain independent review. Do not automatically DROP, REINDEX or modify an
existing index. The SQL example does not itself enforce this precondition.

## Historical SQL example — not executable

```sql
-- REVIEW-ONLY MIGRATION DRAFT. NOT AUTHORIZED FOR EXECUTION.
-- Not included by setup scripts. The first block intentionally aborts before DDL.
-- Independent review must resolve target schema, role/RLS visibility, lock impact,
-- deployment ordering, and historical duplicates before any executable migration.
-- Preconditions: independently verify primary/database identity and the exact
-- public.check_ins relation, column types, validated same-patient composite FK,
-- complete historical-row visibility (including RLS/FORCE RLS and privileges),
-- migration history and all existing indexes, including invalid or name collisions.
-- Duplicate predecessors block deployment; do not choose, change or remove rows.
-- Approve maintenance window and operator-selected lock_timeout/statement_timeout
-- before execution; do not use fixture/runner roles for DDL.
-- Run duplicate check and non-concurrent index build under the same SHARE lock
-- and transaction. A confirmed pre-COMMIT failure requires rollback verification.
-- On COMMIT UNKNOWN, stop; reconcile the primary/session and exact index validity
-- and definition. Never auto-retry, DROP, or REINDEX; post-COMMIT removal requires
-- separate approval because it removes the uniqueness guarantee.
BEGIN;

DO $$
BEGIN
    RAISE EXCEPTION 'Review-only draft: successor uniqueness migration is not authorized';
END
$$;

-- Proposed body below assumes public.check_ins and a verified migration role.
-- SHARE blocks concurrent table writers through COMMIT; this is not an online build.
SET TRANSACTION ISOLATION LEVEL READ COMMITTED;
SET LOCAL row_security = off;
LOCK TABLE public.check_ins IN SHARE MODE;

DO $$
DECLARE
    target_oid oid := 'public.check_ins'::regclass;
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_catalog.pg_class
        WHERE oid = target_oid AND relkind = 'r'
    ) OR EXISTS (
        SELECT 1 FROM pg_catalog.pg_inherits
        WHERE inhparent = target_oid OR inhrelid = target_oid
    ) THEN
        RAISE EXCEPTION 'Expected a non-partitioned, non-inherited check_ins table';
    END IF;

    IF NOT pg_catalog.has_table_privilege(target_oid, 'SELECT')
        OR pg_catalog.row_security_active(target_oid) THEN
        RAISE EXCEPTION 'Full check_ins visibility is required';
    END IF;

    IF (
        SELECT COUNT(*)
        FROM pg_catalog.pg_attribute
        WHERE attrelid = target_oid AND NOT attisdropped AND attnum > 0
          AND atttypid = 'pg_catalog.int8'::regtype
          AND (
              (attname IN ('id', 'patient_id') AND attnotnull)
              OR (attname = 'previous_check_in_id' AND NOT attnotnull)
          )
    ) <> 3 THEN
        RAISE EXCEPTION 'Unexpected check_ins key columns';
    END IF;

    IF NOT EXISTS (
        SELECT 1
        FROM pg_catalog.pg_constraint AS constraint_row
        WHERE constraint_row.conname = 'fk_check_ins_previous_patient'
          AND constraint_row.contype = 'f'
          AND constraint_row.convalidated
          AND NOT constraint_row.condeferrable
          AND constraint_row.confmatchtype = 's'
          AND constraint_row.confupdtype = 'a'
          AND constraint_row.confdeltype = 'r'
          AND constraint_row.conrelid = target_oid
          AND constraint_row.confrelid = target_oid
          AND constraint_row.conkey = ARRAY[
              (SELECT attnum FROM pg_catalog.pg_attribute
               WHERE attrelid = target_oid AND attname = 'previous_check_in_id' AND NOT attisdropped),
              (SELECT attnum FROM pg_catalog.pg_attribute
               WHERE attrelid = target_oid AND attname = 'patient_id' AND NOT attisdropped)
          ]::smallint[]
          AND constraint_row.confkey = ARRAY[
              (SELECT attnum FROM pg_catalog.pg_attribute
               WHERE attrelid = target_oid AND attname = 'id' AND NOT attisdropped),
              (SELECT attnum FROM pg_catalog.pg_attribute
               WHERE attrelid = target_oid AND attname = 'patient_id' AND NOT attisdropped)
          ]::smallint[]
    ) THEN
        RAISE EXCEPTION 'Validated same-patient predecessor foreign key is required';
    END IF;
END
$$;

DO $$
BEGIN
    IF EXISTS (
        SELECT 1
        FROM public.check_ins
        WHERE previous_check_in_id IS NOT NULL
        GROUP BY previous_check_in_id
        HAVING COUNT(*) > 1
    ) THEN
        RAISE EXCEPTION 'Duplicate check-in successors require independent review';
    END IF;
END
$$;

CREATE UNIQUE INDEX uq_check_ins_previous_check_in
    ON public.check_ins (previous_check_in_id)
    WHERE previous_check_in_id IS NOT NULL;

COMMIT;
```
