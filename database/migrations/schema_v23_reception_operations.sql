BEGIN;

ALTER TABLE patients
    ALTER COLUMN user_id DROP NOT NULL,
    ADD COLUMN IF NOT EXISTS contact_phone VARCHAR(20),
    ADD COLUMN IF NOT EXISTS contact_email VARCHAR(255);

CREATE INDEX IF NOT EXISTS idx_patients_full_name_normalized
    ON patients (lower(btrim(full_name)));
CREATE INDEX IF NOT EXISTS idx_patients_date_of_birth
    ON patients(date_of_birth)
    WHERE date_of_birth IS NOT NULL;
CREATE INDEX IF NOT EXISTS idx_patients_contact_phone_normalized
    ON patients (regexp_replace(contact_phone, '[^0-9]', '', 'g'))
    WHERE contact_phone IS NOT NULL;
CREATE INDEX IF NOT EXISTS idx_patients_contact_email_normalized
    ON patients (lower(btrim(contact_email)))
    WHERE contact_email IS NOT NULL;

CREATE UNIQUE INDEX IF NOT EXISTS uq_doctor_schedules_id_doctor
    ON doctor_schedules(id, doctor_id);

ALTER TABLE appointments
    ALTER COLUMN queue_number TYPE INTEGER USING queue_number::INTEGER,
    ADD COLUMN IF NOT EXISTS doctor_schedule_id BIGINT,
    ADD COLUMN IF NOT EXISTS room_snapshot VARCHAR(50);

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1
        FROM pg_constraint
        WHERE conname = 'fk_appointments_doctor_schedule'
          AND conrelid = 'appointments'::regclass
    ) THEN
        ALTER TABLE appointments
            ADD CONSTRAINT fk_appointments_doctor_schedule
            FOREIGN KEY (doctor_schedule_id)
            REFERENCES doctor_schedules(id)
            ON DELETE SET NULL;
    END IF;
END
$$;

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1
        FROM pg_constraint
        WHERE conname = 'fk_appointments_schedule_doctor'
          AND conrelid = 'appointments'::regclass
    ) THEN
        ALTER TABLE appointments
            ADD CONSTRAINT fk_appointments_schedule_doctor
            FOREIGN KEY (doctor_schedule_id, doctor_id)
            REFERENCES doctor_schedules(id, doctor_id);
    END IF;
END
$$;

ALTER TABLE clinic_settings
    ADD COLUMN IF NOT EXISTS late_arrival_first_threshold_minutes SMALLINT NOT NULL DEFAULT 15,
    ADD COLUMN IF NOT EXISTS late_arrival_second_threshold_minutes SMALLINT NOT NULL DEFAULT 20;

ALTER TABLE clinic_settings
    DROP CONSTRAINT IF EXISTS chk_clinic_settings_late_arrival_thresholds;
ALTER TABLE clinic_settings
    ADD CONSTRAINT chk_clinic_settings_late_arrival_thresholds
    CHECK (
        late_arrival_first_threshold_minutes > 0
        AND late_arrival_second_threshold_minutes > late_arrival_first_threshold_minutes
    );

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1
        FROM pg_constraint
        WHERE conname = 'uq_appointments_id_patient_doctor'
          AND conrelid = 'appointments'::regclass
    ) THEN
        ALTER TABLE appointments
            ADD CONSTRAINT uq_appointments_id_patient_doctor
            UNIQUE (id, patient_id, doctor_id);
    END IF;
END
$$;

CREATE TABLE IF NOT EXISTS check_ins (
    id                      BIGSERIAL PRIMARY KEY,
    patient_id              BIGINT NOT NULL REFERENCES patients(id) ON DELETE RESTRICT,
    doctor_id               BIGINT NOT NULL REFERENCES doctors(id) ON DELETE RESTRICT,
    appointment_id          BIGINT NULL,
    source                  VARCHAR(16) NOT NULL
                            CHECK (source IN ('appointment', 'walk_in')),
    status                  VARCHAR(16) NOT NULL DEFAULT 'active'
                            CHECK (status IN ('active', 'closed', 'voided')),
    arrived_at              TIMESTAMP NULL,
    recorded_by             BIGINT NULL REFERENCES users(id) ON DELETE SET NULL,
    closed_at               TIMESTAMP NULL,
    closed_by               BIGINT NULL REFERENCES users(id) ON DELETE SET NULL,
    close_reason            TEXT NULL,
    voided_at               TIMESTAMP NULL,
    voided_by               BIGINT NULL REFERENCES users(id) ON DELETE SET NULL,
    void_reason             TEXT NULL,
    previous_check_in_id    BIGINT NULL,
    reentry_reason          TEXT NULL,
    legacy_imported         BOOLEAN NOT NULL DEFAULT FALSE,
    created_at              TIMESTAMP NOT NULL DEFAULT NOW(),
    CONSTRAINT chk_check_ins_source_appointment
        CHECK (
            (source = 'appointment' AND appointment_id IS NOT NULL)
            OR (source = 'walk_in' AND appointment_id IS NULL)
        ),
    CONSTRAINT chk_check_ins_reentry_reason
        CHECK (
            (previous_check_in_id IS NULL AND reentry_reason IS NULL)
            OR (previous_check_in_id IS NOT NULL AND previous_check_in_id <> id
                AND NULLIF(BTRIM(reentry_reason), '') IS NOT NULL)
        ),
    CONSTRAINT chk_check_ins_new_actor_and_arrival
        CHECK (legacy_imported OR (recorded_by IS NOT NULL AND arrived_at IS NOT NULL)),
    CONSTRAINT chk_check_ins_closed_timestamp
        CHECK (legacy_imported OR status <> 'closed' OR closed_at IS NOT NULL),
    CONSTRAINT chk_check_ins_void_reason
        CHECK (
            legacy_imported OR status <> 'voided'
            OR (voided_at IS NOT NULL AND NULLIF(BTRIM(void_reason), '') IS NOT NULL)
        ),
    CONSTRAINT uq_check_ins_id_doctor UNIQUE (id, doctor_id),
    CONSTRAINT uq_check_ins_id_patient UNIQUE (id, patient_id),
    CONSTRAINT fk_check_ins_appointment_patient_doctor
        FOREIGN KEY (appointment_id, patient_id, doctor_id)
        REFERENCES appointments(id, patient_id, doctor_id)
        ON DELETE RESTRICT,
    CONSTRAINT fk_check_ins_previous_patient
        FOREIGN KEY (previous_check_in_id, patient_id)
        REFERENCES check_ins(id, patient_id)
        ON DELETE RESTRICT
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_check_ins_active_appointment
    ON check_ins(appointment_id)
    WHERE appointment_id IS NOT NULL AND status = 'active';
CREATE UNIQUE INDEX IF NOT EXISTS uq_check_ins_new_patient_active
    ON check_ins(patient_id)
    WHERE status = 'active' AND NOT legacy_imported;
CREATE UNIQUE INDEX IF NOT EXISTS uq_check_ins_legacy_appointment
    ON check_ins(appointment_id)
    WHERE appointment_id IS NOT NULL AND legacy_imported;
CREATE INDEX IF NOT EXISTS idx_check_ins_patient_created
    ON check_ins(patient_id, created_at DESC, id DESC);
CREATE INDEX IF NOT EXISTS idx_check_ins_doctor_status
    ON check_ins(doctor_id, status, arrived_at);

CREATE TABLE IF NOT EXISTS queue_daily_sequences (
    service_date DATE PRIMARY KEY,
    last_number  INTEGER NOT NULL DEFAULT 0 CHECK (last_number >= 0),
    updated_at   TIMESTAMP NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS queue_entries (
    id                  BIGSERIAL PRIMARY KEY,
    check_in_id         BIGINT NOT NULL UNIQUE,
    doctor_id           BIGINT NOT NULL REFERENCES doctors(id) ON DELETE RESTRICT,
    doctor_schedule_id  BIGINT NULL REFERENCES doctor_schedules(id) ON DELETE SET NULL,
    service_date        DATE NOT NULL,
    queue_number        INTEGER NOT NULL CHECK (queue_number > 0),
    room_snapshot       VARCHAR(50) NULL,
    status              VARCHAR(16) NOT NULL DEFAULT 'waiting'
                        CHECK (status IN ('waiting', 'called', 'skipped', 'withdrawn', 'accepted', 'no_show')),
    called_at           TIMESTAMP NULL,
    accepted_at         TIMESTAMP NULL,
    withdrawn_at        TIMESTAMP NULL,
    no_show_at          TIMESTAMP NULL,
    version             INTEGER NOT NULL DEFAULT 1 CHECK (version > 0),
    legacy_imported     BOOLEAN NOT NULL DEFAULT FALSE,
    created_at          TIMESTAMP NOT NULL DEFAULT NOW(),
    updated_at          TIMESTAMP NOT NULL DEFAULT NOW(),
    CONSTRAINT chk_queue_entries_new_room_assignment
        CHECK (
            legacy_imported
            OR (doctor_schedule_id IS NOT NULL AND NULLIF(BTRIM(room_snapshot), '') IS NOT NULL)
        ),
    CONSTRAINT chk_queue_entries_accepted_timestamp
        CHECK (legacy_imported OR status <> 'accepted' OR accepted_at IS NOT NULL),
    CONSTRAINT fk_queue_entries_checkin_doctor
        FOREIGN KEY (check_in_id, doctor_id)
        REFERENCES check_ins(id, doctor_id)
        ON DELETE RESTRICT,
    CONSTRAINT uq_queue_entries_id_checkin_doctor UNIQUE (id, check_in_id, doctor_id)
);

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1
        FROM pg_constraint
        WHERE conname = 'fk_queue_entries_schedule_doctor'
          AND conrelid = 'queue_entries'::regclass
    ) THEN
        ALTER TABLE queue_entries
            ADD CONSTRAINT fk_queue_entries_schedule_doctor
            FOREIGN KEY (doctor_schedule_id, doctor_id)
            REFERENCES doctor_schedules(id, doctor_id);
    END IF;
END
$$;

CREATE UNIQUE INDEX IF NOT EXISTS uq_queue_entries_daily_number
    ON queue_entries(service_date, queue_number);
CREATE INDEX IF NOT EXISTS idx_queue_entries_doctor_date_status
    ON queue_entries(doctor_id, service_date, status, queue_number);

CREATE TABLE IF NOT EXISTS queue_entry_events (
    id                      BIGSERIAL PRIMARY KEY,
    queue_entry_id          BIGINT NOT NULL REFERENCES queue_entries(id) ON DELETE RESTRICT,
    event_type              VARCHAR(24) NOT NULL
                            CHECK (event_type IN (
                                'enqueued', 'called', 'skipped', 'requeued', 'withdrawn',
                                'accepted', 'no_show_confirmed', 'readmitted', 'legacy_import'
                            )),
    from_status             VARCHAR(16) NULL,
    to_status               VARCHAR(16) NOT NULL
                            CHECK (to_status IN ('waiting', 'called', 'skipped', 'withdrawn', 'accepted', 'no_show')),
    queue_number_before     INTEGER NULL,
    queue_number_after      INTEGER NULL,
    actor_user_id           BIGINT NULL REFERENCES users(id) ON DELETE SET NULL,
    reason                  TEXT NULL,
    event_key               VARCHAR(160) NULL UNIQUE,
    details                 JSONB NOT NULL DEFAULT '{}'::JSONB,
    created_at              TIMESTAMP NOT NULL DEFAULT NOW(),
    CONSTRAINT chk_queue_entry_event_actor
        CHECK (event_type = 'legacy_import' OR actor_user_id IS NOT NULL),
    CONSTRAINT chk_queue_entry_event_reason
        CHECK (
            event_type NOT IN ('skipped', 'requeued', 'withdrawn', 'no_show_confirmed', 'readmitted')
            OR NULLIF(BTRIM(reason), '') IS NOT NULL
        )
);

CREATE INDEX IF NOT EXISTS idx_queue_entry_events_entry_created
    ON queue_entry_events(queue_entry_id, created_at, id);

CREATE TABLE IF NOT EXISTS encounters (
    id                  BIGSERIAL PRIMARY KEY,
    queue_entry_id      BIGINT NOT NULL UNIQUE,
    check_in_id         BIGINT NOT NULL UNIQUE,
    doctor_id           BIGINT NOT NULL REFERENCES doctors(id) ON DELETE RESTRICT,
    patient_id          BIGINT NOT NULL REFERENCES patients(id) ON DELETE RESTRICT,
    status              VARCHAR(16) NOT NULL DEFAULT 'in_progress'
                        CHECK (status IN ('in_progress', 'completed', 'abandoned')),
    started_at          TIMESTAMP NULL,
    completed_at        TIMESTAMP NULL,
    completed_by        BIGINT NULL REFERENCES users(id) ON DELETE SET NULL,
    abandoned_at        TIMESTAMP NULL,
    abandoned_by        BIGINT NULL REFERENCES users(id) ON DELETE SET NULL,
    abandonment_reason  TEXT NULL,
    legacy_imported     BOOLEAN NOT NULL DEFAULT FALSE,
    created_at          TIMESTAMP NOT NULL DEFAULT NOW(),
    updated_at          TIMESTAMP NOT NULL DEFAULT NOW(),
    CONSTRAINT chk_encounters_new_lifecycle_timestamps
        CHECK (
            legacy_imported
            OR (
                started_at IS NOT NULL
                AND (
                    (status = 'in_progress' AND completed_at IS NULL AND abandoned_at IS NULL)
                    OR (status = 'completed' AND completed_at IS NOT NULL AND completed_by IS NOT NULL)
                    OR (status = 'abandoned' AND abandoned_at IS NOT NULL
                        AND abandoned_by IS NOT NULL
                        AND NULLIF(BTRIM(abandonment_reason), '') IS NOT NULL)
                )
            )
        ),
    CONSTRAINT fk_encounters_queue_checkin_doctor
        FOREIGN KEY (queue_entry_id, check_in_id, doctor_id)
        REFERENCES queue_entries(id, check_in_id, doctor_id)
        ON DELETE RESTRICT,
    CONSTRAINT fk_encounters_checkin_patient
        FOREIGN KEY (check_in_id, patient_id)
        REFERENCES check_ins(id, patient_id)
        ON DELETE RESTRICT
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_encounters_doctor_in_progress
    ON encounters(doctor_id)
    WHERE status = 'in_progress';
CREATE UNIQUE INDEX IF NOT EXISTS uq_encounters_id_patient
    ON encounters(id, patient_id);
CREATE INDEX IF NOT EXISTS idx_encounters_patient_created
    ON encounters(patient_id, created_at DESC, id DESC);
CREATE INDEX IF NOT EXISTS idx_encounters_doctor_status
    ON encounters(doctor_id, status, started_at);

ALTER TABLE medical_images
    ADD COLUMN IF NOT EXISTS encounter_id BIGINT NULL;

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1
        FROM pg_constraint
        WHERE conname = 'fk_medical_images_encounter_patient'
          AND conrelid = 'medical_images'::regclass
    ) THEN
        ALTER TABLE medical_images
            ADD CONSTRAINT fk_medical_images_encounter_patient
            FOREIGN KEY (encounter_id, patient_id)
            REFERENCES encounters(id, patient_id)
            ON DELETE RESTRICT;
    END IF;
END
$$;

CREATE INDEX IF NOT EXISTS idx_medical_images_encounter
    ON medical_images(encounter_id)
    WHERE encounter_id IS NOT NULL;

CREATE TABLE IF NOT EXISTS clinic_operation_idempotency (
    id                  BIGSERIAL PRIMARY KEY,
    actor_user_id       BIGINT NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
    operation           VARCHAR(32) NOT NULL
                        CHECK (operation IN (
                            'create_patient', 'check_in', 'create_walk_in', 'requeue',
                            'readmission', 'accept_encounter', 'confirm_no_show',
                            'withdraw_queue', 'skip_queue'
                        )),
    idempotency_key     VARCHAR(128) NOT NULL,
    request_hash        CHAR(64) NOT NULL CHECK (request_hash ~ '^[a-f0-9]{64}$'),
    resource_type       VARCHAR(32) NULL,
    resource_id         BIGINT NULL,
    created_at          TIMESTAMP NOT NULL DEFAULT NOW(),
    CONSTRAINT uq_clinic_operation_idempotency
        UNIQUE (actor_user_id, operation, idempotency_key)
);

ALTER TABLE medical_records
    ALTER COLUMN appointment_id DROP NOT NULL,
    ADD COLUMN IF NOT EXISTS encounter_id BIGINT NULL,
    ADD COLUMN IF NOT EXISTS record_status VARCHAR(16) NOT NULL DEFAULT 'draft',
    ADD COLUMN IF NOT EXISTS confirmed_at TIMESTAMP NULL,
    ADD COLUMN IF NOT EXISTS legacy_imported BOOLEAN NOT NULL DEFAULT TRUE;

ALTER TABLE medical_records
    ALTER COLUMN legacy_imported SET DEFAULT FALSE;

DO $$
DECLARE
    confirmed_by_attnum SMALLINT;
    users_id_attnum SMALLINT;
    column_added BOOLEAN := FALSE;
    fk_count INTEGER := 0;
    old_fk_found BOOLEAN := FALSE;
    existing_fk RECORD;
BEGIN
    SELECT attnum
    INTO confirmed_by_attnum
    FROM pg_attribute
    WHERE attrelid = 'medical_records'::regclass
      AND attname = 'confirmed_by'
      AND NOT attisdropped;

    IF confirmed_by_attnum IS NULL THEN
        ALTER TABLE medical_records ADD COLUMN confirmed_by BIGINT NULL;
        column_added := TRUE;
        SELECT attnum INTO confirmed_by_attnum
        FROM pg_attribute
        WHERE attrelid = 'medical_records'::regclass
          AND attname = 'confirmed_by' AND NOT attisdropped;
    END IF;

    SELECT attnum INTO users_id_attnum
    FROM pg_attribute
    WHERE attrelid = 'users'::regclass
      AND attname = 'id' AND NOT attisdropped;
    IF users_id_attnum IS NULL THEN
        RAISE EXCEPTION 'users.id column is missing.';
    END IF;

    FOR existing_fk IN
        SELECT conname, contype, conkey, confrelid, confkey, confdeltype,
               confupdtype, confmatchtype, condeferrable, condeferred, convalidated
        FROM pg_constraint
        WHERE conrelid = 'medical_records'::regclass
          AND (
              (contype = 'f' AND confirmed_by_attnum = ANY(conkey))
              OR conname IN ('medical_records_confirmed_by_fkey', 'fk_medical_records_confirmed_by')
          )
    LOOP
        fk_count := fk_count + 1;
        IF fk_count > 1
           OR existing_fk.contype <> 'f'
           OR existing_fk.conkey IS DISTINCT FROM ARRAY[confirmed_by_attnum]
           OR existing_fk.confrelid <> 'users'::regclass
           OR existing_fk.confkey IS DISTINCT FROM ARRAY[users_id_attnum]
           OR existing_fk.confupdtype <> 'a'
           OR existing_fk.confmatchtype <> 's'
           OR existing_fk.condeferrable
           OR existing_fk.condeferred
           OR NOT existing_fk.convalidated
           OR NOT (
               (existing_fk.conname = 'medical_records_confirmed_by_fkey' AND existing_fk.confdeltype = 'n')
               OR (existing_fk.conname = 'fk_medical_records_confirmed_by' AND existing_fk.confdeltype = 'r')
           )
        THEN
            RAISE EXCEPTION 'Unexpected foreign key on medical_records.confirmed_by: %', existing_fk.conname;
        END IF;
        old_fk_found := existing_fk.conname = 'medical_records_confirmed_by_fkey';
    END LOOP;

    IF fk_count = 0 AND NOT column_added THEN
        RAISE EXCEPTION 'Existing medical_records.confirmed_by has no expected foreign key.';
    END IF;

    IF old_fk_found THEN
        ALTER TABLE medical_records DROP CONSTRAINT medical_records_confirmed_by_fkey;
    END IF;

    IF column_added OR old_fk_found THEN
        ALTER TABLE medical_records
            ADD CONSTRAINT fk_medical_records_confirmed_by
            FOREIGN KEY (confirmed_by)
            REFERENCES users(id)
            ON DELETE RESTRICT;
    END IF;
END
$$;

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1
        FROM pg_constraint
        WHERE conname = 'fk_medical_records_encounter'
          AND conrelid = 'medical_records'::regclass
    ) THEN
        ALTER TABLE medical_records
            ADD CONSTRAINT fk_medical_records_encounter
            FOREIGN KEY (encounter_id)
            REFERENCES encounters(id)
            ON DELETE RESTRICT;
    END IF;

    IF NOT EXISTS (
        SELECT 1
        FROM pg_constraint
        WHERE conname = 'chk_medical_records_visit_link'
          AND conrelid = 'medical_records'::regclass
    ) THEN
        ALTER TABLE medical_records
            ADD CONSTRAINT chk_medical_records_visit_link
            CHECK (appointment_id IS NOT NULL OR encounter_id IS NOT NULL)
            NOT VALID;
    END IF;

    IF NOT EXISTS (
        SELECT 1
        FROM pg_constraint
        WHERE conname = 'chk_medical_records_status'
          AND conrelid = 'medical_records'::regclass
    ) THEN
        ALTER TABLE medical_records
            ADD CONSTRAINT chk_medical_records_status
            CHECK (record_status IN ('draft', 'confirmed'))
            NOT VALID;
    END IF;

    IF NOT EXISTS (
        SELECT 1
        FROM pg_constraint
        WHERE conname = 'chk_medical_records_new_confirmation'
          AND conrelid = 'medical_records'::regclass
    ) THEN
        ALTER TABLE medical_records
            ADD CONSTRAINT chk_medical_records_new_confirmation
            CHECK (
                legacy_imported OR record_status <> 'confirmed'
                OR (confirmed_at IS NOT NULL AND confirmed_by IS NOT NULL)
            )
            NOT VALID;
    END IF;
END
$$;

DO $$
BEGIN
    IF EXISTS (
        SELECT 1
        FROM appointments a
        LEFT JOIN medical_records mr ON mr.appointment_id = a.id
        WHERE a.status = 'in_progress'
           OR (a.status = 'checked_in' AND mr.id IS NOT NULL)
        GROUP BY a.doctor_id
        HAVING COUNT(*) > 1
    ) THEN
        RAISE EXCEPTION
            'Multiple legacy active encounters exist for one doctor; reconcile them before applying migration v23.';
    END IF;
END
$$;

WITH legacy_visits AS (
    SELECT
        a.id AS appointment_id,
        a.patient_id,
        a.doctor_id,
        a.doctor_schedule_id,
        a.room_snapshot,
        a.status AS appointment_status,
        a.checked_in_at,
        a.started_at,
        a.completed_at,
        a.queue_number AS legacy_queue_number,
        mr.id AS medical_record_id,
        COALESCE(a.checked_in_at, a.started_at, a.completed_at, a.scheduled_at)::DATE AS service_date,
        ROW_NUMBER() OVER (
            PARTITION BY COALESCE(a.checked_in_at, a.started_at, a.completed_at, a.scheduled_at)::DATE
            ORDER BY COALESCE(a.checked_in_at, a.started_at, a.completed_at, a.scheduled_at), a.id
        )::INTEGER AS assigned_queue_number
    FROM appointments a
    LEFT JOIN medical_records mr ON mr.appointment_id = a.id
    WHERE a.status IN ('checked_in', 'in_progress', 'completed')
        AND (
            a.checked_in_at IS NOT NULL
            OR a.started_at IS NOT NULL
            OR a.completed_at IS NOT NULL
            OR mr.id IS NOT NULL
        )
),
legacy_check_ins AS (
    INSERT INTO check_ins (
        patient_id,
        doctor_id,
        appointment_id,
        source,
        status,
        arrived_at,
        legacy_imported
    )
    SELECT
        patient_id,
        doctor_id,
        appointment_id,
        'appointment',
        CASE WHEN appointment_status = 'completed' THEN 'closed' ELSE 'active' END,
        checked_in_at,
        TRUE
    FROM legacy_visits
    ON CONFLICT (appointment_id)
        WHERE appointment_id IS NOT NULL AND legacy_imported
        DO NOTHING
    RETURNING id, appointment_id
)
INSERT INTO queue_entries (
    check_in_id,
    doctor_id,
    doctor_schedule_id,
    service_date,
    queue_number,
    room_snapshot,
    status,
    called_at,
    accepted_at,
    legacy_imported
)
SELECT
    ci.id,
    lv.doctor_id,
    lv.doctor_schedule_id,
    lv.service_date,
    lv.assigned_queue_number,
    lv.room_snapshot,
    CASE
        WHEN lv.appointment_status = 'checked_in' AND lv.medical_record_id IS NULL THEN 'waiting'
        ELSE 'accepted'
    END,
    CASE
        WHEN lv.appointment_status = 'checked_in' AND lv.medical_record_id IS NULL THEN NULL
        ELSE COALESCE(lv.started_at, lv.checked_in_at)
    END,
    CASE
        WHEN lv.appointment_status = 'checked_in' AND lv.medical_record_id IS NULL THEN NULL
        ELSE lv.started_at
    END,
    TRUE
FROM legacy_check_ins ci
JOIN legacy_visits lv ON lv.appointment_id = ci.appointment_id
ON CONFLICT (check_in_id) DO NOTHING;

INSERT INTO queue_entry_events (
    queue_entry_id,
    event_type,
    to_status,
    queue_number_before,
    queue_number_after,
    event_key,
    details
)
SELECT
    qe.id,
    'legacy_import',
    qe.status,
    a.queue_number,
    qe.queue_number,
    'legacy-import:' || ci.id::TEXT,
    jsonb_build_object(
        'appointment_id', a.id,
        'appointment_status', a.status,
        'legacy_queue_number', a.queue_number,
        'arrival_time_known', ci.arrived_at IS NOT NULL
    )
FROM check_ins ci
JOIN queue_entries qe ON qe.check_in_id = ci.id
JOIN appointments a ON a.id = ci.appointment_id
WHERE ci.legacy_imported AND qe.legacy_imported
ON CONFLICT (event_key) DO NOTHING;

INSERT INTO encounters (
    queue_entry_id,
    check_in_id,
    doctor_id,
    patient_id,
    status,
    started_at,
    completed_at,
    legacy_imported
)
SELECT
    qe.id,
    ci.id,
    a.doctor_id,
    a.patient_id,
    CASE WHEN a.status = 'completed' THEN 'completed' ELSE 'in_progress' END,
    a.started_at,
    a.completed_at,
    TRUE
FROM appointments a
JOIN check_ins ci
    ON ci.appointment_id = a.id
   AND ci.legacy_imported
JOIN queue_entries qe
    ON qe.check_in_id = ci.id
LEFT JOIN medical_records mr
    ON mr.appointment_id = a.id
WHERE (
    a.status IN ('in_progress', 'completed')
    OR (a.status = 'checked_in' AND mr.id IS NOT NULL)
)
AND (
    a.checked_in_at IS NOT NULL
    OR a.started_at IS NOT NULL
    OR a.completed_at IS NOT NULL
    OR mr.id IS NOT NULL
)
ON CONFLICT (queue_entry_id) DO NOTHING;

INSERT INTO queue_daily_sequences (service_date, last_number)
SELECT service_date, MAX(queue_number)
FROM queue_entries
GROUP BY service_date
ON CONFLICT (service_date)
DO UPDATE SET
    last_number = GREATEST(queue_daily_sequences.last_number, EXCLUDED.last_number),
    updated_at = NOW();

UPDATE medical_records mr
SET
    encounter_id = e.id,
    record_status = CASE
        WHEN a.status = 'completed' OR mr.is_published THEN 'confirmed'
        ELSE 'draft'
    END,
    confirmed_at = CASE
        WHEN a.status = 'completed' THEN a.completed_at
        WHEN mr.is_published THEN mr.published_at
        ELSE NULL
    END,
    legacy_imported = TRUE
FROM appointments a
LEFT JOIN encounters e ON e.queue_entry_id IN (
    SELECT qe.id
    FROM check_ins ci
    JOIN queue_entries qe ON qe.check_in_id = ci.id
    WHERE ci.appointment_id = a.id AND ci.legacy_imported
)
WHERE mr.appointment_id = a.id
  AND mr.encounter_id IS NULL
  AND mr.legacy_imported;

ALTER TABLE medical_records
    VALIDATE CONSTRAINT chk_medical_records_visit_link;
ALTER TABLE medical_records
    VALIDATE CONSTRAINT chk_medical_records_status;
ALTER TABLE medical_records
    VALIDATE CONSTRAINT chk_medical_records_new_confirmation;

CREATE UNIQUE INDEX IF NOT EXISTS uq_medical_records_encounter
    ON medical_records(encounter_id)
    WHERE encounter_id IS NOT NULL;
CREATE INDEX IF NOT EXISTS idx_medical_records_status
    ON medical_records(record_status, confirmed_at);

CREATE TABLE IF NOT EXISTS medical_record_addenda (
    id                  BIGSERIAL PRIMARY KEY,
    medical_record_id   BIGINT NOT NULL REFERENCES medical_records(id) ON DELETE RESTRICT,
    recorded_by         BIGINT NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
    reason              TEXT NOT NULL CHECK (NULLIF(BTRIM(reason), '') IS NOT NULL),
    content             JSONB NOT NULL CHECK (jsonb_typeof(content) = 'object'),
    created_at          TIMESTAMP NOT NULL DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_medical_record_addenda_record_created
    ON medical_record_addenda(medical_record_id, created_at, id);

CREATE OR REPLACE FUNCTION prevent_clinic_history_mutation()
RETURNS TRIGGER
LANGUAGE plpgsql
AS $$
BEGIN
    RAISE EXCEPTION 'Clinic history rows are append-only.'
        USING ERRCODE = '42501';
END;
$$;

DROP TRIGGER IF EXISTS trg_queue_entry_events_append_only ON queue_entry_events;
CREATE TRIGGER trg_queue_entry_events_append_only
    BEFORE UPDATE OR DELETE ON queue_entry_events
    FOR EACH ROW
    EXECUTE FUNCTION prevent_clinic_history_mutation();

DROP TRIGGER IF EXISTS trg_medical_record_addenda_append_only ON medical_record_addenda;
CREATE TRIGGER trg_medical_record_addenda_append_only
    BEFORE UPDATE OR DELETE ON medical_record_addenda
    FOR EACH ROW
    EXECUTE FUNCTION prevent_clinic_history_mutation();

CREATE OR REPLACE FUNCTION prevent_confirmed_medical_record_overwrite()
RETURNS TRIGGER
LANGUAGE plpgsql
AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF OLD.record_status = 'confirmed' OR OLD.is_published THEN
            RAISE EXCEPTION 'Confirmed medical records cannot be deleted.'
                USING ERRCODE = '42501';
        END IF;
        RETURN OLD;
    END IF;

    IF TG_OP = 'INSERT' THEN
        IF NEW.is_published AND (
            NEW.record_status <> 'confirmed'
            OR NEW.published_at IS NULL
        ) THEN
            RAISE EXCEPTION 'Only confirmed medical records with a publication timestamp can be published.'
                USING ERRCODE = '42501';
        ELSIF NOT NEW.is_published AND NEW.published_at IS NOT NULL THEN
            RAISE EXCEPTION 'A publication timestamp can only be set during first publication.'
                USING ERRCODE = '42501';
        END IF;

        RETURN NEW;
    END IF;

    IF (OLD.record_status = 'confirmed' OR OLD.is_published) AND (
        NEW.id IS DISTINCT FROM OLD.id
        OR NEW.record_status IS DISTINCT FROM OLD.record_status
        OR NEW.appointment_id IS DISTINCT FROM OLD.appointment_id
        OR NEW.encounter_id IS DISTINCT FROM OLD.encounter_id
        OR NEW.doctor_id IS DISTINCT FROM OLD.doctor_id
        OR NEW.clinical_notes IS DISTINCT FROM OLD.clinical_notes
        OR NEW.diagnosis IS DISTINCT FROM OLD.diagnosis
        OR NEW.treatment_plan IS DISTINCT FROM OLD.treatment_plan
        OR NEW.blood_pressure IS DISTINCT FROM OLD.blood_pressure
        OR NEW.heart_rate IS DISTINCT FROM OLD.heart_rate
        OR NEW.spo2 IS DISTINCT FROM OLD.spo2
        OR NEW.weight_at_visit IS DISTINCT FROM OLD.weight_at_visit
        OR NEW.advice_note IS DISTINCT FROM OLD.advice_note
        OR NEW.follow_up_note IS DISTINCT FROM OLD.follow_up_note
        OR NEW.confirmed_at IS DISTINCT FROM OLD.confirmed_at
        OR NEW.confirmed_by IS DISTINCT FROM OLD.confirmed_by
        OR NEW.legacy_imported IS DISTINCT FROM OLD.legacy_imported
        OR NEW.created_at IS DISTINCT FROM OLD.created_at
        OR (
            NEW.updated_at IS DISTINCT FROM OLD.updated_at
            AND NOT (NOT OLD.is_published AND NEW.is_published)
        )
    ) THEN
        RAISE EXCEPTION 'Confirmed medical records cannot be overwritten; append an addendum.'
            USING ERRCODE = '42501';
    END IF;

    IF NOT OLD.is_published AND NEW.is_published THEN
        IF OLD.record_status <> 'confirmed' OR NEW.published_at IS NULL OR OLD.published_at IS NOT NULL THEN
            RAISE EXCEPTION 'Only confirmed medical records with a publication timestamp can be published.'
                USING ERRCODE = '42501';
        END IF;
    ELSIF OLD.is_published AND (
        NOT NEW.is_published
        OR NEW.published_at IS DISTINCT FROM OLD.published_at
    ) THEN
        RAISE EXCEPTION 'Medical record publication cannot be reverted or changed.'
            USING ERRCODE = '42501';
    ELSIF NOT OLD.is_published
        AND NOT NEW.is_published
        AND NEW.published_at IS DISTINCT FROM OLD.published_at
    THEN
        RAISE EXCEPTION 'A publication timestamp can only be set during first publication.'
            USING ERRCODE = '42501';
    END IF;

    RETURN NEW;
END;
$$;

DROP TRIGGER IF EXISTS trg_medical_records_confirmed_immutable ON medical_records;
CREATE TRIGGER trg_medical_records_confirmed_immutable
    BEFORE INSERT OR UPDATE OR DELETE ON medical_records
    FOR EACH ROW
    EXECUTE FUNCTION prevent_confirmed_medical_record_overwrite();

COMMIT;
