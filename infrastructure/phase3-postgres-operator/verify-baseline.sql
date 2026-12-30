-- Read-only operator evidence. Run only on the newly provisioned synthetic target.
\set ON_ERROR_STOP on

SELECT
    current_database() ~ '^mcs_txn_test_[a-z0-9_]{3,48}$'
    AND current_database() <> 'clinic_booking'
    AS synthetic_database_valid
\gset

\if :synthetic_database_valid
    \echo 'PASS: synthetic database name verified'
\else
    \echo 'BLOCKED: database is not an approved synthetic target'
    \quit 3
\endif

SELECT current_database() AS database_name,
       (SELECT oid::text FROM pg_database WHERE datname = current_database()) AS database_oid,
       host(inet_server_addr()) AS server_address,
       inet_server_port()::text AS server_port,
       session_user AS login_role,
       current_user AS effective_role,
       current_role AS current_role,
       current_schema() AS schema_name,
       (SELECT oid::text FROM pg_namespace WHERE nspname = current_schema()) AS schema_oid;

SELECT
    COUNT(*) = 19
    AND COALESCE(BOOL_AND(
        to_regclass(format('%I.%I', current_schema(), expected.relation_name))
        IS NOT NULL
    ), FALSE) AS required_relations_valid
FROM (VALUES
    ('users'),
    ('specialties'),
    ('patients'),
    ('doctors'),
    ('doctor_profiles'),
    ('doctor_schedules'),
    ('doctor_schedule_exceptions'),
    ('clinic_settings'),
    ('appointments'),
    ('medical_records'),
    ('medical_record_addenda'),
    ('check_ins'),
    ('queue_daily_sequences'),
    ('queue_entries'),
    ('queue_entry_events'),
    ('clinic_operation_idempotency'),
    ('appointment_late_arrival_confirmations'),
    ('encounters'),
    ('audit_logs')
) AS expected(relation_name)
\gset

\if :required_relations_valid
    \echo 'PASS: required relations verified'
\else
    \echo 'BLOCKED: required relations missing'
    \quit 3
\endif

SELECT EXISTS (
    SELECT 1
    FROM information_schema.columns
    WHERE table_schema = current_schema()
      AND table_name = 'clinic_operation_idempotency'
      AND column_name = 'result_snapshot'
) AS v25_idempotency_snapshot_present
\gset

\if :v25_idempotency_snapshot_present
    \echo 'PASS: v25 idempotency snapshot verified'
\else
    \echo 'BLOCKED: v25 idempotency snapshot missing'
    \quit 3
\endif

SELECT
    COUNT(*) = 1
    AND COALESCE(BOOL_AND(
        owner.rolname = 'schema_owner'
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
    ), FALSE) AS v26_function_contract_valid
FROM pg_proc p
JOIN pg_namespace n ON n.oid = p.pronamespace
JOIN pg_roles owner ON owner.oid = p.proowner
WHERE n.nspname = 'public'
  AND p.proname = 'lock_doctor_for_clinic_operation'
  AND p.pronargs = 1
  AND p.proargtypes[0] = 'bigint'::regtype
\gset

\if :v26_function_contract_valid
    \echo 'PASS: v26 function contract verified'
\else
    \echo 'BLOCKED: v26 function contract invalid'
    \quit 3
\endif
SELECT
    COUNT(*) = 1
    AND COALESCE(BOOL_AND(
        c.relowner = (
            SELECT oid
            FROM pg_roles
            WHERE rolname = 'schema_owner'
        )
        AND has_table_privilege(
            'schema_owner',
            c.oid,
            'SELECT'
        )
        AND has_table_privilege(
            'schema_owner',
            c.oid,
            'UPDATE'
        )
    ), FALSE) AS doctors_row_lock_contract_valid
FROM pg_class c
JOIN pg_namespace n ON n.oid = c.relnamespace
WHERE n.nspname = 'public'
  AND c.relname = 'doctors'
  AND c.relkind IN ('r', 'p')
\gset

\if :doctors_row_lock_contract_valid
    \echo 'PASS: doctors row-lock ownership and privileges verified'
\else
    \echo 'BLOCKED: doctors row-lock ownership or privileges invalid'
    \quit 3
\endif
SELECT (SELECT COUNT(*) FROM users) AS baseline_users,
       (SELECT COUNT(*) FROM patients) AS baseline_patients,
       (SELECT COUNT(*) FROM appointments) AS baseline_appointments;

SELECT (
    session_user = 'migration_operator'
    AND current_user = 'schema_owner'
    AND current_role = 'schema_owner'
) AS migration_role_verified
\gset

\if :migration_role_verified
    \echo 'PASS: migration role transition verified'
\else
    \echo 'BLOCKED: migration role transition invalid'
    \quit 3
\endif

SELECT COUNT(*) = 0 AS no_other_database_sessions
FROM pg_stat_activity
WHERE datname = current_database()
  AND pid <> pg_backend_pid()
\gset

\if :no_other_database_sessions
    \echo 'PASS: no other database sessions'
\else
    \echo 'BLOCKED: other database sessions detected'
    \quit 3
\endif
