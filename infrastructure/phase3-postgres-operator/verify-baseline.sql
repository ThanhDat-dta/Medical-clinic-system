-- Read-only operator evidence. Run only on the newly provisioned synthetic target.
\set ON_ERROR_STOP on

SELECT current_database() AS database_name,
       (SELECT oid::text FROM pg_database WHERE datname = current_database()) AS database_oid,
       host(inet_server_addr()) AS server_address,
       inet_server_port()::text AS server_port,
       session_user AS login_role,
       current_user AS effective_role,
       current_role AS current_role,
       current_schema() AS schema_name,
       (SELECT oid::text FROM pg_namespace WHERE nspname = current_schema()) AS schema_oid;

SELECT expected.relation_name,
       to_regclass(format('%I.%I', current_schema(), expected.relation_name)) IS NOT NULL AS present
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
ORDER BY expected.relation_name;

SELECT EXISTS (
    SELECT 1
    FROM information_schema.columns
    WHERE table_schema = current_schema()
      AND table_name = 'clinic_operation_idempotency'
      AND column_name = 'result_snapshot'
) AS v25_idempotency_snapshot_present;


SELECT
    COUNT(*) = 1 AS v26_function_present,
    COALESCE(BOOL_AND(
        owner.rolname = 'schema_owner'
        AND p.prosecdef
        AND p.proconfig @> ARRAY['search_path=pg_catalog']
        AND has_function_privilege(
            'clinic_txn_runtime', p.oid, 'EXECUTE'
        )
    ), FALSE) AS v26_function_contract_valid,
    COALESCE(BOOL_AND(
        NOT EXISTS (
            SELECT 1
            FROM aclexplode(
                COALESCE(p.proacl, acldefault('f', p.proowner))
            ) AS acl
            WHERE acl.grantee = 0
              AND acl.privilege_type = 'EXECUTE'
        )
    ), FALSE) AS v26_public_execute_revoked
FROM pg_proc p
JOIN pg_namespace n ON n.oid = p.pronamespace
JOIN pg_roles owner ON owner.oid = p.proowner
WHERE n.nspname = current_schema()
  AND p.proname = 'lock_doctor_for_clinic_operation'
  AND p.pronargs = 1
  AND p.proargtypes[0] = 'bigint'::regtype;
SELECT (SELECT COUNT(*) FROM users) AS baseline_users,
       (SELECT COUNT(*) FROM patients) AS baseline_patients,
       (SELECT COUNT(*) FROM appointments) AS baseline_appointments;

SELECT current_user = 'schema_owner'
   AND current_role = 'schema_owner' AS migration_role_verified;

SELECT COUNT(*)::text AS other_database_sessions
FROM pg_stat_activity
WHERE datname = current_database()
  AND pid <> pg_backend_pid();
