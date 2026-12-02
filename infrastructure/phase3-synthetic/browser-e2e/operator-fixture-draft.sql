-- REVIEW-ONLY DRAFT: NOT AUTHORIZED FOR EXECUTION.
-- The first statement deliberately aborts. Identity/approval, input transport, duplicate
-- detection, per-case count verification and transaction orchestration are NOT implemented.
-- Source contract and unresolved mapping/constraint issues: see
-- docs/project-reports/PHASE_3_FIXTURE_SOURCE_DIAGNOSIS.md. Do not remove the abort guard.
-- $1: 32 lowercase hex run ID; $2: case ID B-01..B-09; $3: operator-provided bcrypt hash.
-- One case per transaction; IDs returned here must be independently reviewed before use.
BEGIN;
DO $$ BEGIN
  RAISE EXCEPTION 'Fixture draft blocked: operator safety gates are not implemented';
END $$;

WITH input AS (
    SELECT $1::text AS run_id, $2::text AS case_id, $3::text AS password_hash,
           'uat-' || $1::text || '-' || lower(replace($2::text, '-', '')) AS marker
),
role_specs AS (
    SELECT 'receptionist'::text AS suffix, 'receptionist'::text AS role FROM input
    UNION ALL SELECT 'admin', 'admin' FROM input WHERE case_id = 'B-09'
    UNION ALL SELECT 'doctor', 'doctor' FROM input WHERE case_id >= 'B-03'
    UNION ALL SELECT 'other-doctor', 'doctor' FROM input WHERE case_id IN ('B-08', 'B-09')
    UNION ALL SELECT 'patient-one', 'patient' FROM input WHERE case_id = 'B-09'
    UNION ALL SELECT 'patient-two', 'patient' FROM input WHERE case_id = 'B-09'
),
new_users AS (
    INSERT INTO users (email, password_hash, role, email_verified_at, is_active)
    SELECT input.marker || '-' || role_specs.suffix || '@example.test',
           input.password_hash, role_specs.role, CURRENT_TIMESTAMP, TRUE
    FROM input CROSS JOIN role_specs
    RETURNING id, email, role
),
new_specialty AS (
    INSERT INTO specialties (name, slug, is_active)
    SELECT 'Synthetic ' || marker, marker, TRUE FROM input WHERE case_id >= 'B-03'
    RETURNING id
),
new_doctors AS (
    INSERT INTO doctors (user_id, license_number, primary_specialty_id)
    SELECT u.id, split_part(u.email, '@', 1) || '-license', s.id
    FROM new_users u CROSS JOIN new_specialty s
    WHERE u.role = 'doctor'
    RETURNING id, user_id
),
new_schedules AS (
    INSERT INTO doctor_schedules
        (doctor_id, day_of_week, shift, start_time, end_time,
         slot_duration_minutes, max_capacity_percent, is_active, status, room)
    SELECT d.id, EXTRACT(DOW FROM (CURRENT_TIMESTAMP AT TIME ZONE 'Asia/Ho_Chi_Minh')),
           'morning', '00:00:00', '23:59:59', 20, 90, TRUE, 'approved', 'Synthetic UAT Room'
    FROM new_doctors d
    RETURNING id, doctor_id
),
patient_specs AS (
    SELECT CASE case_id
        WHEN 'B-01' THEN 'search' WHEN 'B-02' THEN 'duplicate'
        WHEN 'B-03' THEN 'appointment' WHEN 'B-04' THEN 'appointment'
        WHEN 'B-05' THEN 'walkin' WHEN 'B-06' THEN 'queue'
        WHEN 'B-07' THEN 'stale' WHEN 'B-08' THEN 'doctor-queue'
        WHEN 'B-09' THEN 'patient-one' END AS suffix
    FROM input
    UNION ALL SELECT 'patient-two' FROM input WHERE case_id = 'B-09'
),
new_patients AS (
    INSERT INTO patients (user_id, full_name, date_of_birth, gender, contact_email)
    SELECT u.id, 'Synthetic ' || input.marker || ' ' || p.suffix, DATE '1992-06-03',
           'other', input.marker || '-patient-' || p.suffix || '@example.invalid'
    FROM input CROSS JOIN patient_specs p
    LEFT JOIN new_users u ON u.email = input.marker || '-' || p.suffix || '@example.test'
                           AND u.role = 'patient'
    RETURNING id, user_id, full_name, patient_code
),
new_appointments AS (
    INSERT INTO appointments
        (patient_id, doctor_id, specialty_id, booking_source, scheduled_at,
         duration_minutes, status, doctor_schedule_id, room_snapshot, completed_at)
    SELECT p.id, d.id, sp.id, 'online',
           (CURRENT_TIMESTAMP AT TIME ZONE 'Asia/Ho_Chi_Minh') +
             CASE i.case_id WHEN 'B-03' THEN INTERVAL '5 minutes'
                            WHEN 'B-04' THEN INTERVAL '-25 minutes'
                            ELSE INTERVAL '-180 minutes' END,
           20, CASE WHEN i.case_id = 'B-09' THEN 'completed' ELSE 'confirmed' END,
           s.id, 'Synthetic UAT Room',
           CASE WHEN i.case_id = 'B-09' THEN CURRENT_TIMESTAMP ELSE NULL END
    FROM input i
    JOIN new_users u ON u.email = i.marker || '-doctor@example.test'
    JOIN new_doctors d ON d.user_id = u.id
    JOIN new_schedules s ON s.doctor_id = d.id
    CROSS JOIN new_specialty sp
    JOIN new_patients p ON p.full_name = 'Synthetic ' || i.marker || ' ' ||
        CASE WHEN i.case_id = 'B-09' THEN 'patient-one' ELSE 'appointment' END
    WHERE i.case_id IN ('B-03', 'B-04', 'B-09')
    RETURNING id, patient_id, doctor_id
),
new_records AS (
    INSERT INTO medical_records
        (appointment_id, doctor_id, diagnosis, is_published, published_at,
         record_status, confirmed_at, confirmed_by, legacy_imported)
    SELECT a.id, a.doctor_id, 'Synthetic fixture', TRUE, CURRENT_TIMESTAMP,
           'confirmed', CURRENT_TIMESTAMP, d.user_id, FALSE
    FROM new_appointments a JOIN new_doctors d ON d.id = a.doctor_id
    CROSS JOIN input i WHERE i.case_id = 'B-09'
    RETURNING id, appointment_id
)
SELECT 'user' AS fixture_type, id, email AS label FROM new_users
UNION ALL SELECT 'specialty', id, NULL FROM new_specialty
UNION ALL SELECT 'doctor', id, user_id::text FROM new_doctors
UNION ALL SELECT 'schedule', id, doctor_id::text FROM new_schedules
UNION ALL SELECT 'patient', id, full_name FROM new_patients
UNION ALL SELECT 'appointment', id, patient_id::text FROM new_appointments
UNION ALL SELECT 'record', id, appointment_id::text FROM new_records;
COMMIT;
