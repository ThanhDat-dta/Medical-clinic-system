-- =====================================================================
-- Medical Clinic Booking System - PostgreSQL 16 schema (Phase 1 MVP)
-- Convention: snake_case, timestamps created_at/updated_at, soft enums as
-- VARCHAR + CHECK constraints (kept as strings in DB, mapped to
-- app-level enums/constants in CakePHP as per project convention).
-- =====================================================================

CREATE EXTENSION IF NOT EXISTS "pgcrypto"; -- for gen_random_uuid() if needed later

-- ---------------------------------------------------------------------
-- USERS & AUTH
-- ---------------------------------------------------------------------
CREATE TABLE users (
    id                  BIGSERIAL PRIMARY KEY,
    email               VARCHAR(255) UNIQUE,
    phone               VARCHAR(20) UNIQUE,
    password_hash       VARCHAR(255) NOT NULL,
    role                VARCHAR(20) NOT NULL CHECK (role IN ('patient','doctor','admin','receptionist')),
    email_verified_at   TIMESTAMP NULL,
    phone_verified_at   TIMESTAMP NULL,
    is_active           BOOLEAN NOT NULL DEFAULT TRUE,
    last_login_at       TIMESTAMP NULL,
    created_at          TIMESTAMP NOT NULL DEFAULT NOW(),
    updated_at          TIMESTAMP NOT NULL DEFAULT NOW(),
    CONSTRAINT chk_email_or_phone CHECK (email IS NOT NULL OR phone IS NOT NULL)
);

CREATE TABLE email_verification_tokens (
    id          BIGSERIAL PRIMARY KEY,
    user_id     BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    token_hash  VARCHAR(255) NOT NULL,
    expires_at  TIMESTAMP NOT NULL, -- created_at + 10 minutes
    attempts    SMALLINT NOT NULL DEFAULT 0 CHECK (attempts >= 0),
    used_at     TIMESTAMP NULL,
    created_at  TIMESTAMP NOT NULL DEFAULT NOW()
);

CREATE TABLE phone_otp_codes (
    id          BIGSERIAL PRIMARY KEY,
    user_id     BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    code_hash   VARCHAR(255) NOT NULL, -- never store OTP in plain text
    attempts    SMALLINT NOT NULL DEFAULT 0,
    expires_at  TIMESTAMP NOT NULL, -- created_at + 5 minutes
    used_at     TIMESTAMP NULL,
    ip_address  VARCHAR(45),
    created_at  TIMESTAMP NOT NULL DEFAULT NOW()
);

-- ---------------------------------------------------------------------
-- SPECIALTIES (chuyên khoa)
-- ---------------------------------------------------------------------
CREATE TABLE specialties (
    id          BIGSERIAL PRIMARY KEY,
    name        VARCHAR(150) NOT NULL,
    slug        VARCHAR(150) UNIQUE NOT NULL,
    description TEXT,
    icon        VARCHAR(255),
    is_active   BOOLEAN NOT NULL DEFAULT TRUE,
    created_at  TIMESTAMP NOT NULL DEFAULT NOW(),
    updated_at  TIMESTAMP NOT NULL DEFAULT NOW()
);

-- ---------------------------------------------------------------------
-- PATIENTS
-- ---------------------------------------------------------------------
CREATE TABLE patients (
    id            BIGSERIAL PRIMARY KEY,
    user_id       BIGINT NOT NULL UNIQUE REFERENCES users(id) ON DELETE CASCADE,
    full_name     VARCHAR(150) NOT NULL,
    date_of_birth DATE,
    gender        VARCHAR(10) CHECK (gender IN ('male','female','other')),
    address       VARCHAR(255),
    avatar        VARCHAR(255),
    created_at    TIMESTAMP NOT NULL DEFAULT NOW(),
    updated_at    TIMESTAMP NOT NULL DEFAULT NOW()
);

CREATE TABLE patient_medical_history (
    id             BIGSERIAL PRIMARY KEY,
    patient_id     BIGINT NOT NULL REFERENCES patients(id) ON DELETE CASCADE,
    condition_name VARCHAR(255) NOT NULL,
    diagnosed_at   DATE,
    status         VARCHAR(20) CHECK (status IN ('active','resolved','chronic')),
    notes          TEXT,
    created_at     TIMESTAMP NOT NULL DEFAULT NOW()
);

CREATE TABLE patient_allergies (
    id            BIGSERIAL PRIMARY KEY,
    patient_id    BIGINT NOT NULL REFERENCES patients(id) ON DELETE CASCADE,
    allergen      VARCHAR(255) NOT NULL,
    reaction      VARCHAR(255),
    severity      VARCHAR(20) CHECK (severity IN ('mild','moderate','severe')),
    verified_at   TIMESTAMP NULL,
    created_at    TIMESTAMP NOT NULL DEFAULT NOW()
);

CREATE TABLE patient_medications (
    id               BIGSERIAL PRIMARY KEY,
    patient_id       BIGINT NOT NULL REFERENCES patients(id) ON DELETE CASCADE,
    medication_name  VARCHAR(255) NOT NULL,
    dosage           VARCHAR(100),
    frequency        VARCHAR(100),
    started_at       DATE,
    ended_at         DATE,
    created_at       TIMESTAMP NOT NULL DEFAULT NOW()
);

CREATE TABLE emergency_contacts (
    id           BIGSERIAL PRIMARY KEY,
    patient_id   BIGINT NOT NULL REFERENCES patients(id) ON DELETE CASCADE,
    name         VARCHAR(150) NOT NULL,
    relationship VARCHAR(50),
    phone        VARCHAR(20) NOT NULL
);

-- ---------------------------------------------------------------------
-- DOCTORS
-- ---------------------------------------------------------------------
CREATE TABLE doctors (
    id                   BIGSERIAL PRIMARY KEY,
    user_id              BIGINT NOT NULL UNIQUE REFERENCES users(id) ON DELETE CASCADE,
    license_number       VARCHAR(100) UNIQUE,
    primary_specialty_id BIGINT REFERENCES specialties(id),
    employment_status    VARCHAR(20) NOT NULL DEFAULT 'active' CHECK (employment_status IN ('active','on_leave','inactive')),
    created_at           TIMESTAMP NOT NULL DEFAULT NOW(),
    updated_at           TIMESTAMP NOT NULL DEFAULT NOW()
);

CREATE TABLE doctor_profiles (
    doctor_id                 BIGINT PRIMARY KEY REFERENCES doctors(id) ON DELETE CASCADE,
    display_name              VARCHAR(150) NOT NULL,
    biography                 TEXT,
    years_of_experience       SMALLINT DEFAULT 0,
    avatar                    VARCHAR(255),
    consultation_description  TEXT,
    consultation_fee          NUMERIC(12,2) DEFAULT 300000
);

CREATE TABLE doctor_qualifications (
    id                BIGSERIAL PRIMARY KEY,
    doctor_id         BIGINT NOT NULL REFERENCES doctors(id) ON DELETE CASCADE,
    qualification_type VARCHAR(100),
    institution       VARCHAR(255),
    title             VARCHAR(255),
    year              SMALLINT,
    certificate_file  VARCHAR(255), -- storage key, not public path
    verified_status   VARCHAR(20) DEFAULT 'pending' CHECK (verified_status IN ('pending','verified','rejected'))
);

CREATE TABLE doctor_experiences (
    id           BIGSERIAL PRIMARY KEY,
    doctor_id    BIGINT NOT NULL REFERENCES doctors(id) ON DELETE CASCADE,
    organization VARCHAR(255),
    position     VARCHAR(255),
    start_date   DATE,
    end_date     DATE
);

-- Ca làm việc: sáng/chiều/tối, mỗi ca cấu hình riêng theo bác sĩ
CREATE TABLE doctor_schedules (
    id                  BIGSERIAL PRIMARY KEY,
    doctor_id           BIGINT NOT NULL REFERENCES doctors(id) ON DELETE CASCADE,
    day_of_week         SMALLINT NOT NULL CHECK (day_of_week BETWEEN 0 AND 6), -- 0=CN
    shift               VARCHAR(10) NOT NULL CHECK (shift IN ('morning','afternoon','evening')),
    start_time          TIME NOT NULL,
    end_time            TIME NOT NULL,
    slot_duration_minutes SMALLINT NOT NULL DEFAULT 20,
    max_capacity_percent  SMALLINT NOT NULL DEFAULT 90, -- không cho đặt kín 100%
    is_active           BOOLEAN NOT NULL DEFAULT TRUE,
    status              VARCHAR(20) NOT NULL DEFAULT 'approved'
                        CHECK (status IN ('pending', 'approved', 'rejected')),
    UNIQUE (doctor_id, day_of_week, shift)
);

-- ---------------------------------------------------------------------
-- APPOINTMENTS & QUEUE
-- ---------------------------------------------------------------------
CREATE TABLE appointments (
    id               BIGSERIAL PRIMARY KEY,
    patient_id       BIGINT NOT NULL REFERENCES patients(id),
    doctor_id        BIGINT NOT NULL REFERENCES doctors(id),
    specialty_id     BIGINT REFERENCES specialties(id),
    appointment_type VARCHAR(30) NOT NULL DEFAULT 'regular'
                     CHECK (appointment_type IN ('quick_followup','regular','first_visit','deep_consultation','emergency','internal')),
    booking_source   VARCHAR(20) NOT NULL DEFAULT 'online'
                     CHECK (booking_source IN ('online', 'walk_in')),
    scheduled_at     TIMESTAMP NOT NULL,
    duration_minutes SMALLINT NOT NULL DEFAULT 20,
    queue_number     SMALLINT,
    status           VARCHAR(20) NOT NULL DEFAULT 'pending'
                     CHECK (status IN ('pending','confirmed','checked_in','in_progress','completed','cancelled','no_show','late')),
    patient_note     TEXT,
    admin_note       TEXT,
    cancel_reason    TEXT,
    cancelled_by     VARCHAR(20) CHECK (cancelled_by IN ('patient','doctor','admin')),
    cancelled_at     TIMESTAMP,
    cancellation_requested_at TIMESTAMP,
    checked_in_at    TIMESTAMP,
    started_at       TIMESTAMP,
    completed_at     TIMESTAMP,
    created_at       TIMESTAMP NOT NULL DEFAULT NOW(),
    updated_at       TIMESTAMP NOT NULL DEFAULT NOW()
);
CREATE INDEX idx_appointments_doctor_time ON appointments(doctor_id, scheduled_at);
CREATE INDEX idx_appointments_patient ON appointments(patient_id);
CREATE INDEX idx_appointments_doctor_queue ON appointments(doctor_id, scheduled_at, status);

-- Slot đang được bệnh nhân online giữ trong tối đa 5 phút khi hoàn tất biểu mẫu.
CREATE TABLE appointment_slot_holds (
    id              BIGSERIAL PRIMARY KEY,
    patient_id      BIGINT NOT NULL REFERENCES patients(id) ON DELETE CASCADE,
    doctor_id       BIGINT NOT NULL REFERENCES doctors(id) ON DELETE CASCADE,
    appointment_type VARCHAR(30) NOT NULL
                     CHECK (appointment_type IN ('quick_followup','regular','first_visit','deep_consultation','emergency','internal')),
    scheduled_at    TIMESTAMP NOT NULL,
    duration_minutes SMALLINT NOT NULL,
    expires_at      TIMESTAMP NOT NULL,
    created_at      TIMESTAMP NOT NULL DEFAULT NOW()
);
CREATE INDEX idx_appointment_slot_holds_doctor_expiry
    ON appointment_slot_holds(doctor_id, expires_at);

-- Hàng chờ khi hết slot (timeout 5 phút)
CREATE TABLE appointment_waitlist (
    id              BIGSERIAL PRIMARY KEY,
    patient_id      BIGINT NOT NULL REFERENCES patients(id),
    doctor_id       BIGINT NOT NULL REFERENCES doctors(id),
    desired_date    DATE NOT NULL,
    desired_shift   VARCHAR(10) CHECK (desired_shift IN ('morning','afternoon','evening')),
    status          VARCHAR(20) NOT NULL DEFAULT 'waiting' CHECK (status IN ('waiting','offered','expired','converted','cancelled')),
    offered_slot_at TIMESTAMP,
    offer_expires_at TIMESTAMP, -- created/offered_at + 5 min
    created_at      TIMESTAMP NOT NULL DEFAULT NOW()
);

-- ---------------------------------------------------------------------
-- MEDICAL RECORDS & PRESCRIPTIONS
-- ---------------------------------------------------------------------
CREATE TABLE medical_records (
    id              BIGSERIAL PRIMARY KEY,
    appointment_id  BIGINT NOT NULL UNIQUE REFERENCES appointments(id),
    doctor_id       BIGINT NOT NULL REFERENCES doctors(id),
    clinical_notes  TEXT,
    diagnosis       TEXT,
    treatment_plan  TEXT,
    is_published    BOOLEAN NOT NULL DEFAULT FALSE, -- chỉ hiện cho bệnh nhân khi công bố
    published_at    TIMESTAMP,
    created_at      TIMESTAMP NOT NULL DEFAULT NOW(),
    updated_at      TIMESTAMP NOT NULL DEFAULT NOW()
);

-- Danh mục bệnh (admin quản lý)
CREATE TABLE diseases (
    id            BIGSERIAL PRIMARY KEY,
    name          VARCHAR(255) NOT NULL,
    specialty_id  BIGINT REFERENCES specialties(id),
    description   TEXT,
    treatment_guide TEXT,
    image         VARCHAR(255), -- storage key
    is_active     BOOLEAN NOT NULL DEFAULT TRUE,
    created_at    TIMESTAMP NOT NULL DEFAULT NOW(),
    updated_at    TIMESTAMP NOT NULL DEFAULT NOW()
);

-- Danh mục thuốc (admin quản lý)
CREATE TABLE medications (
    id           BIGSERIAL PRIMARY KEY,
    name         VARCHAR(255) NOT NULL,
    generic_name VARCHAR(255),
    description  TEXT,
    image        VARCHAR(255),
    is_active    BOOLEAN NOT NULL DEFAULT TRUE,
    created_at   TIMESTAMP NOT NULL DEFAULT NOW(),
    updated_at   TIMESTAMP NOT NULL DEFAULT NOW()
);

CREATE TABLE prescriptions (
    id                 BIGSERIAL PRIMARY KEY,
    medical_record_id  BIGINT NOT NULL REFERENCES medical_records(id) ON DELETE CASCADE,
    is_official         BOOLEAN NOT NULL DEFAULT TRUE, -- đơn thuốc chính thức vs thông tin thuốc trong hồ sơ
    created_at         TIMESTAMP NOT NULL DEFAULT NOW()
);

CREATE TABLE prescription_items (
    id                BIGSERIAL PRIMARY KEY,
    prescription_id   BIGINT NOT NULL REFERENCES prescriptions(id) ON DELETE CASCADE,
    medication_id     BIGINT REFERENCES medications(id),
    medication_name   VARCHAR(255) NOT NULL, -- fallback nếu thuốc không có trong danh mục
    dosage            VARCHAR(100),
    frequency_per_day SMALLINT,
    duration_days     SMALLINT,
    instructions      TEXT
);

-- ---------------------------------------------------------------------
-- MEDICAL IMAGES (metadata only; file thực nằm trên private storage)
-- ---------------------------------------------------------------------
CREATE TABLE medical_images (
    id             BIGSERIAL PRIMARY KEY,
    patient_id     BIGINT NOT NULL REFERENCES patients(id),
    appointment_id BIGINT REFERENCES appointments(id),
    uploaded_by    VARCHAR(20) NOT NULL CHECK (uploaded_by IN ('patient','doctor')),
    uploader_id    BIGINT NOT NULL, -- users.id
    image_type     VARCHAR(30) CHECK (image_type IN ('wound_photo','lab_result','prescription_scan','other')),
    storage_key    VARCHAR(500) NOT NULL, -- key trong private bucket, KHÔNG public path
    file_size_kb   INTEGER,
    visibility     VARCHAR(30) NOT NULL DEFAULT 'treating_doctor_only'
                   CHECK (visibility IN ('treating_doctor_only','clinic_doctors','designated_doctors','private')),
    created_at     TIMESTAMP NOT NULL DEFAULT NOW()
);

CREATE TABLE medical_image_shares (
    id              BIGSERIAL PRIMARY KEY,
    medical_image_id BIGINT NOT NULL REFERENCES medical_images(id) ON DELETE CASCADE,
    doctor_id       BIGINT NOT NULL REFERENCES doctors(id),
    granted_at      TIMESTAMP NOT NULL DEFAULT NOW()
);

-- ---------------------------------------------------------------------
-- CHATBOT AI
-- ---------------------------------------------------------------------
CREATE TABLE chat_conversations (
    id          BIGSERIAL PRIMARY KEY,
    patient_id  BIGINT NOT NULL REFERENCES patients(id) ON DELETE CASCADE,
    language    VARCHAR(5) NOT NULL DEFAULT 'vi' CHECK (language IN ('vi','en')),
    context     JSONB DEFAULT '{}'::jsonb, -- lưu trạng thái/triệu chứng để "nhớ" giữa các lần chat
    created_at  TIMESTAMP NOT NULL DEFAULT NOW(),
    updated_at  TIMESTAMP NOT NULL DEFAULT NOW(),
    expires_at  TIMESTAMP NOT NULL DEFAULT (NOW() + INTERVAL '12 months')
);

CREATE TABLE chat_messages (
    id              BIGSERIAL PRIMARY KEY,
    conversation_id BIGINT NOT NULL REFERENCES chat_conversations(id) ON DELETE CASCADE,
    role            VARCHAR(10) NOT NULL CHECK (role IN ('user','assistant','system')),
    content         TEXT NOT NULL,
    tokens_used     INTEGER DEFAULT 0,
    created_at      TIMESTAMP NOT NULL DEFAULT NOW()
);

-- Giới hạn token OpenAI theo tháng cho từng user
CREATE TABLE ai_usage_quota (
    id          BIGSERIAL PRIMARY KEY,
    user_id     BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    year_month  VARCHAR(7) NOT NULL, -- '2026-07'
    tokens_used INTEGER NOT NULL DEFAULT 0,
    token_limit INTEGER NOT NULL DEFAULT 50000,
    UNIQUE (user_id, year_month)
);

-- ---------------------------------------------------------------------
-- NOTIFICATIONS
-- ---------------------------------------------------------------------
CREATE TABLE notifications (
    id          BIGSERIAL PRIMARY KEY,
    user_id     BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    type        VARCHAR(50) NOT NULL, -- appointment_confirmed, appointment_cancelled, result_ready, ...
    title       VARCHAR(255) NOT NULL,
    content     TEXT,
    is_read     BOOLEAN NOT NULL DEFAULT FALSE,
    created_at  TIMESTAMP NOT NULL DEFAULT NOW()
);

-- ---------------------------------------------------------------------
-- PAYMENTS (khung sẵn, tối ưu sau)
-- ---------------------------------------------------------------------
CREATE TABLE payments (
    id              BIGSERIAL PRIMARY KEY,
    appointment_id  BIGINT REFERENCES appointments(id),
    total_amount    NUMERIC(12,2) NOT NULL DEFAULT 0,
    deposit_amount  NUMERIC(12,2) NOT NULL DEFAULT 0,
    paid_amount     NUMERIC(12,2) NOT NULL DEFAULT 0,
    status          VARCHAR(20) NOT NULL DEFAULT 'unpaid' CHECK (status IN ('unpaid','deposit_paid','paid','refunded')),
    payment_method  VARCHAR(30),
    created_at      TIMESTAMP NOT NULL DEFAULT NOW(),
    updated_at      TIMESTAMP NOT NULL DEFAULT NOW()
);

-- ---------------------------------------------------------------------
-- AUDIT (GDPR-style: theo dõi truy cập dữ liệu nhạy cảm)
-- ---------------------------------------------------------------------
CREATE TABLE audit_logs (
    id          BIGSERIAL PRIMARY KEY,
    user_id     BIGINT REFERENCES users(id),
    action      VARCHAR(100) NOT NULL,
    entity_type VARCHAR(100),
    entity_id   BIGINT,
    metadata    JSONB,
    ip_address  VARCHAR(45),
    created_at  TIMESTAMP NOT NULL DEFAULT NOW()
);
