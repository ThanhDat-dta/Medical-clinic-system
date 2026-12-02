\set ON_ERROR_STOP on

\if :{?synthetic_database}
\else
    \echo Required psql variable missing: synthetic_database
    SELECT 1 / 0 AS missing_synthetic_database;
\endif

WITH expected_table_privileges(relation_name, privilege) AS (
    VALUES
        ('users', 'SELECT'), ('users', 'INSERT'),
        ('patients', 'SELECT'), ('patients', 'INSERT'),
        ('specialties', 'SELECT'), ('specialties', 'INSERT'),
        ('doctors', 'SELECT'), ('doctors', 'INSERT'),
        ('doctor_profiles', 'SELECT'),
        ('doctor_schedules', 'SELECT'), ('doctor_schedules', 'INSERT'),
        ('doctor_schedule_exceptions', 'SELECT'),
        ('clinic_settings', 'SELECT'),
        ('appointments', 'SELECT'), ('appointments', 'INSERT'), ('appointments', 'UPDATE'),
        ('medical_records', 'SELECT'), ('medical_records', 'INSERT'), ('medical_records', 'UPDATE'),
        ('medical_record_addenda', 'SELECT'),
        ('check_ins', 'SELECT'), ('check_ins', 'INSERT'), ('check_ins', 'UPDATE'),
        ('queue_daily_sequences', 'SELECT'), ('queue_daily_sequences', 'INSERT'),
        ('queue_daily_sequences', 'UPDATE'),
        ('queue_entries', 'SELECT'), ('queue_entries', 'INSERT'), ('queue_entries', 'UPDATE'),
        ('queue_entry_events', 'INSERT'),
        ('clinic_operation_idempotency', 'SELECT'),
        ('clinic_operation_idempotency', 'INSERT'),
        ('clinic_operation_idempotency', 'UPDATE'),
        ('appointment_late_arrival_confirmations', 'SELECT'),
        ('appointment_late_arrival_confirmations', 'INSERT'),
        ('encounters', 'SELECT'), ('encounters', 'INSERT'), ('encounters', 'UPDATE'),
        ('audit_logs', 'SELECT'), ('audit_logs', 'INSERT'),
        ('clinic_txn_test_schema_manifest', 'SELECT'),
        -- Chat conversations
        ('chat_conversations', 'SELECT'),
        ('chat_conversations', 'INSERT'),
        ('chat_conversations', 'UPDATE'),

        -- Chat messages
        ('chat_messages', 'SELECT'),
        ('chat_messages', 'INSERT'),

        -- AI quota
        ('ai_usage_quota', 'SELECT'),
        ('ai_usage_quota', 'INSERT'),
        ('ai_usage_quota', 'UPDATE'),

        -- Chat request idempotency
        ('chat_request_idempotency', 'SELECT'),
        ('chat_request_idempotency', 'INSERT'),
        ('chat_request_idempotency', 'UPDATE'),

        -- AI usage reservations
        ('ai_usage_reservations', 'SELECT'),
        ('ai_usage_reservations', 'INSERT'),
        ('ai_usage_reservations', 'UPDATE'),

        -- Chat knowledge CRUD
        ('chat_knowledge', 'SELECT'),
        ('chat_knowledge', 'INSERT'),
        ('chat_knowledge', 'UPDATE'),
        ('chat_knowledge', 'DELETE')
),
table_relations AS (
    SELECT relation.oid, relation.relname
    FROM pg_class relation
    JOIN pg_namespace namespace ON namespace.oid = relation.relnamespace
    WHERE namespace.nspname = current_schema()
      AND relation.relkind IN ('r', 'p', 'v', 'm', 'f')
),
table_privileges(privilege) AS (
    VALUES ('SELECT'), ('INSERT'), ('UPDATE'), ('DELETE'), ('TRUNCATE'),
           ('REFERENCES'), ('TRIGGER')
),
actual_table_privileges AS (
    SELECT relation.relname AS relation_name,
           privilege.privilege,
           has_table_privilege('clinic_txn_runtime', relation.oid, privilege.privilege) AS granted
    FROM table_relations relation
    CROSS JOIN table_privileges privilege
),
table_acl_differences AS (
    SELECT count(*) AS difference_count
    FROM expected_table_privileges expected
    FULL JOIN actual_table_privileges actual
      ON actual.relation_name = expected.relation_name
     AND actual.privilege = expected.privilege
    WHERE (expected.relation_name IS NOT NULL)
              IS DISTINCT FROM COALESCE(actual.granted, false)
),
column_privileges(privilege) AS (
    VALUES ('SELECT'), ('INSERT'), ('UPDATE'), ('REFERENCES')
),
actual_column_privileges AS (
    SELECT relation.relname AS relation_name,
           attribute.attname AS column_name,
           privilege.privilege,
           has_column_privilege(
               'clinic_txn_runtime',
               relation.oid,
               attribute.attname,
               privilege.privilege
           ) AS granted
    FROM table_relations relation
    JOIN pg_attribute attribute
      ON attribute.attrelid = relation.oid
     AND attribute.attnum > 0
     AND NOT attribute.attisdropped
    CROSS JOIN column_privileges privilege
),
expected_column_privileges AS (
    SELECT actual.relation_name,
           actual.column_name,
           actual.privilege,
           EXISTS (
               SELECT 1
               FROM expected_table_privileges expected
               WHERE expected.relation_name = actual.relation_name
                 AND expected.privilege = actual.privilege
           ) AS expected_granted
    FROM actual_column_privileges actual
),
column_acl_differences AS (
    SELECT count(*) AS difference_count
    FROM expected_column_privileges expected
    FULL JOIN actual_column_privileges actual
      ON actual.relation_name = expected.relation_name
     AND actual.column_name = expected.column_name
     AND actual.privilege = expected.privilege
    WHERE COALESCE(expected.expected_granted, false)
              IS DISTINCT FROM COALESCE(actual.granted, false)
),
expected_sequence_names(relation_name) AS (
    VALUES
        ('users_id_seq'),
        ('patients_id_seq'),
        ('specialties_id_seq'),
        ('doctors_id_seq'),
        ('doctor_schedules_id_seq'),
        ('appointments_id_seq'),
        ('medical_records_id_seq'),
        ('check_ins_id_seq'),
        ('queue_entries_id_seq'),
        ('queue_entry_events_id_seq'),
        ('encounters_id_seq'),
        ('clinic_operation_idempotency_id_seq'),
        ('appointment_late_arrival_confirmations_id_seq'),
        ('audit_logs_id_seq'),
        ('chat_conversations_id_seq'),
        ('chat_messages_id_seq'),
        ('ai_usage_quota_id_seq'),
        ('chat_request_idempotency_id_seq'),
        ('ai_usage_reservations_id_seq'),
        ('chat_knowledge_id_seq')
),
sequence_privileges(privilege) AS (
    VALUES ('USAGE'), ('SELECT'), ('UPDATE')
),
actual_sequence_privileges AS (
    SELECT sequence.relname AS relation_name,
           privilege.privilege,
           has_sequence_privilege(
               'clinic_txn_runtime',
               sequence.oid,
               privilege.privilege
           ) AS granted
    FROM pg_class sequence
    JOIN pg_namespace namespace ON namespace.oid = sequence.relnamespace
    CROSS JOIN sequence_privileges privilege
    WHERE namespace.nspname = current_schema()
      AND sequence.relkind = 'S'
),
expected_sequence_privileges AS (
    SELECT expected.relation_name, 'USAGE'::text AS privilege
    FROM expected_sequence_names expected
),
sequence_acl_differences AS (
    SELECT count(*) AS difference_count
    FROM expected_sequence_privileges expected
    FULL JOIN actual_sequence_privileges actual
      ON actual.relation_name = expected.relation_name
     AND actual.privilege = expected.privilege
    WHERE (expected.relation_name IS NOT NULL)
              IS DISTINCT FROM COALESCE(actual.granted, false)
),
function_check AS (
    SELECT EXISTS (
        SELECT 1
        FROM pg_proc p
        JOIN pg_namespace n ON n.oid = p.pronamespace
        JOIN pg_roles owner ON owner.oid = p.proowner
        WHERE n.nspname = current_schema()
          AND p.proname = 'lock_doctor_for_clinic_operation'
          AND p.pronargs = 1
          AND p.proargtypes[0] = 'bigint'::regtype
          AND owner.rolname = 'schema_owner'
          AND p.prosecdef
          AND p.proconfig @> ARRAY['search_path=pg_catalog']
          AND has_function_privilege(
              'clinic_txn_runtime', p.oid, 'EXECUTE'
          )
          AND NOT EXISTS (
              SELECT 1
              FROM aclexplode(
                  COALESCE(p.proacl, acldefault('f', p.proowner))
              ) AS acl
              WHERE acl.grantee = 0
                AND acl.privilege_type = 'EXECUTE'
          )
    )
    AND NOT has_table_privilege(
        'clinic_txn_runtime',
        'public.doctors',
        'UPDATE'
    ) AS valid
),
role_check AS (
    SELECT
        (SELECT count(*) = 3
         FROM pg_roles
         WHERE rolname IN ('schema_owner', 'migration_operator', 'clinic_txn_runtime'))
        AND EXISTS (
            SELECT 1 FROM pg_roles
            WHERE rolname = 'schema_owner'
              AND NOT rolcanlogin AND NOT rolsuper
              AND NOT rolcreatedb AND NOT rolcreaterole
        )
        AND EXISTS (
            SELECT 1 FROM pg_roles
            WHERE rolname = 'migration_operator'
              AND rolcanlogin AND NOT rolinherit AND NOT rolsuper
              AND NOT rolcreatedb AND NOT rolcreaterole AND NOT rolreplication
        )
        AND EXISTS (
            SELECT 1 FROM pg_roles
            WHERE rolname = 'clinic_txn_runtime'
              AND rolcanlogin AND NOT rolinherit AND NOT rolsuper
              AND NOT rolcreatedb AND NOT rolcreaterole
              AND NOT rolreplication AND NOT rolbypassrls
        )
        AND (
            SELECT count(*) = 1
            FROM pg_auth_members membership
            JOIN pg_roles member_role ON member_role.oid = membership.member
            JOIN pg_roles granted_role ON granted_role.oid = membership.roleid
            WHERE member_role.rolname IN ('schema_owner', 'migration_operator', 'clinic_txn_runtime')
               OR granted_role.rolname IN ('schema_owner', 'migration_operator', 'clinic_txn_runtime')
        )
        AND EXISTS (
            SELECT 1
            FROM pg_auth_members membership
            JOIN pg_roles member_role ON member_role.oid = membership.member
            JOIN pg_roles granted_role ON granted_role.oid = membership.roleid
            WHERE member_role.rolname = 'migration_operator'
              AND granted_role.rolname = 'schema_owner'
        )
        AS valid
),
context_check AS (
    SELECT current_database() = :'synthetic_database'
       AND current_user = 'schema_owner'
       AND current_role = 'schema_owner'
       AND session_user = 'migration_operator'
       AND (SELECT datdba = (SELECT oid FROM pg_roles WHERE rolname = 'schema_owner')
            FROM pg_database WHERE datname = current_database())
       AND has_database_privilege('clinic_txn_runtime', current_database(), 'CONNECT')
       AND NOT has_database_privilege('clinic_txn_runtime', current_database(), 'CREATE')
       AND NOT has_database_privilege('clinic_txn_runtime', current_database(), 'TEMPORARY')
       AND has_schema_privilege('clinic_txn_runtime', current_schema(), 'USAGE')
       AND NOT has_schema_privilege('clinic_txn_runtime', current_schema(), 'CREATE')
       AND NOT EXISTS (
           SELECT 1
           FROM pg_class relation
           JOIN pg_namespace namespace ON namespace.oid = relation.relnamespace
           JOIN pg_roles runtime ON runtime.oid = relation.relowner
           WHERE namespace.nspname = current_schema()
             AND runtime.rolname = 'clinic_txn_runtime'
       )
       AND NOT EXISTS (
           SELECT 1
           FROM pg_namespace namespace
           JOIN pg_roles runtime ON runtime.oid = namespace.nspowner
           WHERE namespace.nspname = current_schema()
             AND runtime.rolname = 'clinic_txn_runtime'
       ) AS valid
),
privilege_differences AS (
    SELECT (SELECT difference_count FROM table_acl_differences)
         + (SELECT difference_count FROM column_acl_differences)
         + (SELECT difference_count FROM sequence_acl_differences) AS difference_count
)
, verification AS (
    SELECT
        CASE
            WHEN current_schema() = 'public'
             AND (SELECT valid FROM role_check)
             AND (SELECT valid FROM function_check)
             AND (SELECT valid FROM context_check)
             AND (SELECT difference_count FROM privilege_differences) = 0
            THEN 'PASS'
            ELSE 'BLOCKED'
        END AS status,
        (SELECT difference_count FROM table_acl_differences)
            AS table_acl_differences,
        (SELECT difference_count FROM column_acl_differences)
            AS column_acl_differences,
        (SELECT difference_count FROM sequence_acl_differences)
            AS sequence_acl_differences
)
SELECT *,
       (status = 'PASS') AS verifier_pass
FROM verification
\gset

\echo Runtime ACL status: :status
\echo Table ACL differences: :table_acl_differences
\echo Column ACL differences: :column_acl_differences
\echo Sequence ACL differences: :sequence_acl_differences

\if :verifier_pass
    \echo Runtime ACL verification passed.
\else
    \echo Runtime ACL verification blocked.
    SELECT 1 / 0 AS runtime_acl_verification_failed;
\endif