-- Operator-reviewed prerequisite only; the PHP harness never executes this file.
-- Run only against the newly created and independently verified synthetic test database.
-- Replace the manifest hash and schema revision with the confirmed values before manual use.

CREATE TABLE clinic_txn_test_schema_manifest (
    singleton BOOLEAN PRIMARY KEY DEFAULT TRUE CHECK (singleton),
    manifest_sha256 CHAR(64) NOT NULL CHECK (manifest_sha256 ~ '^[a-f0-9]{64}$'),
    schema_revision VARCHAR(16) NOT NULL,
    confirmed_by VARCHAR(128) NOT NULL,
    confirmed_at TIMESTAMPTZ NOT NULL
);

-- Insert exactly one operator-confirmed row after choosing and applying the reviewed
-- baseline manually. Do not copy a real database or patient data into this target.
-- INSERT INTO clinic_txn_test_schema_manifest
--     (singleton, manifest_sha256, schema_revision, confirmed_by, confirmed_at)
-- VALUES
--     (TRUE, '<confirmed-manifest-sha256>', 'v28', '<operator>', NOW());

CREATE OR REPLACE FUNCTION clinic_txn_test_fail_audit_insert()
RETURNS TRIGGER
LANGUAGE plpgsql
AS $$
BEGIN
    IF current_setting('clinic_txn_test.fail_audit', TRUE) = 'on'
       AND left(current_setting('application_name', TRUE), 14) = 'clinic_txn_it_' THEN
        RAISE EXCEPTION 'synthetic audit insert failure'
            USING ERRCODE = 'P0001';
    END IF;
    RETURN NEW;
END;
$$;

CREATE TRIGGER trg_clinic_txn_test_fail_audit
    BEFORE INSERT ON audit_logs
    FOR EACH ROW
    EXECUTE FUNCTION clinic_txn_test_fail_audit_insert();
