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

\echo 'Database setup completed.'
