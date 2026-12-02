\set ON_ERROR_STOP on

\echo 'Creating the base schema...'
\ir migrations/schema.sql

\echo 'Loading base seed data...'
\ir seeds/seed.sql

\echo 'Applying database migrations...'
\ir migrations/schema_v2_additions.sql
\ir migrations/schema_v3_patient_profile.sql
\ir migrations/schema_v4_articles.sql
\ir migrations/schema_v5_doctor_portal.sql
\ir migrations/schema_v6_admin_portal.sql
\ir migrations/schema_v7_admin_portal_2.sql
\ir migrations/schema_v7_default_doctor_schedules.sql
\ir migrations/schema_v8_clinic_reviews.sql
\ir migrations/schema_v8_queue_jobs.sql
\ir migrations/schema_v9_article_images.sql
\ir migrations/schema_v10_admin_article_publishing.sql
\ir migrations/schema_v11_medication_inventory.sql
\ir migrations/schema_v12_email_verification_codes.sql
\ir migrations/schema_v13_schedule_status.sql
\ir migrations/schema_v14_appointment_cancellation_requests.sql
\ir migrations/schema_v15_appointment_waitlist.sql
\ir migrations/schema_v16_hybrid_queue.sql
\ir migrations/schema_v8_chat_knowledge.sql
\ir migrations/schema_v17_appointment_idempotency_and_overlap.sql
\ir migrations/schema_v18_auth_refresh_and_booking_outbox.sql
\ir migrations/schema_v19_doctor_schedule_exceptions.sql
\ir migrations/schema_v20_notification_queue_reliability.sql
\ir migrations/schema_v21_notification_delivery_reconciliation.sql
\ir migrations/schema_v22_patient_medical_history_provenance.sql
\ir migrations/schema_v23_reception_operations.sql
\ir migrations/schema_v24_phase3_supplementary_policies.sql
\ir migrations/schema_v25_patient_idempotency_snapshot.sql
\ir migrations/schema_v26_doctor_row_lock_function.sql
\ir migrations/schema_v27_late_arrival_defer_idempotency.sql
\ir migrations/schema_v28_chat_ai_idempotency_reservations.sql

\echo 'Database setup completed.'