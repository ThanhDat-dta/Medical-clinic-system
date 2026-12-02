# Authorization and appointment integrity

## Roles and access matrix

The application currently defines `patient`, `doctor`, `admin`, and `receptionist`.
Authorization is enforced by the API using the authenticated user's current database
role, not only the role recorded in the JWT.

| Resource | Patient | Doctor | Admin | Receptionist |
|---|---|---|---|---|
| Own profile and contacts | Own records | Own doctor profile | System settings only | Appointment operations only |
| Appointments | Own appointments | Assigned doctor appointments | Clinic scheduling operations | Clinic scheduling operations |
| Medical records | Own records after publication | Records assigned to that doctor | Denied by default | Denied |
| Medical images | Own patient's files | Assigned patient/appointment and visibility policy | Denied by default | Denied |
| AI conversations | Own conversations | Denied | Denied | Denied |
| Reports | Denied | Existing doctor report endpoints | Admin report endpoints | Denied |
| Payments | No payment workflow is implemented | No payment workflow is implemented | No payment workflow is implemented | No payment workflow is implemented |

Patient profile updates, allergy/contact changes, booking identity, and medical-record
creation use server-controlled ownership fields or explicit input allowlists. A
patient cannot set `patient_id`, `user_id`, or `role` through those write paths.
Medical files use server-generated storage keys, `finfo` content detection, an
allowlist of image/PDF types, configured size limits, and short-lived private signed
URLs. Files are not served from a public medical-upload directory.

## Audit trail

Successful and denied access to individual medical records, medical images, and AI
conversations is audited with the actor, action, resource, result, request ID, and
request IP where available. Clinical contents, passwords, bearer tokens, and chat
message bodies are not copied into audit metadata. The database migration makes audit
rows append-only for the application; access to the database owner account remains an
operational trust boundary.

## Booking rules and concurrency

- `clinic_settings.max_patients_per_day` is a clinic-wide daily cap. It is not a
  doctor-specific setting; doctor schedules and time-overlap checks are scoped to
  `doctor_id`.
- A non-cancelled/non-no-show appointment reserves its interval. The service uses
  the configured appointment duration and rejects overlaps for both the doctor and
  the patient. Cancellation and no-show release the interval.
- A slot hold is a PostgreSQL row with a five-minute expiry. Hold creation and
  confirmation take transaction-scoped PostgreSQL advisory locks and verify patient,
  doctor, appointment type, time, and expiry. A user's old hold is replaced only
  after a new hold is successfully created.
- Booking, cancellation, and rescheduling writes use database transactions.
  PostgreSQL triggers provide a second overlap guard for writes outside the HTTP
  booking service. Hold state and appointment truth do not depend on Redis.
- The frontend sends an `Idempotency-Key` for appointment creation. PostgreSQL scopes
  keys by user and operation, stores a request hash and appointment reference, rejects
  reuse with a different payload, and replays the original booking for 24 hours.
  A replay does not repeat booking notifications.
- Online bookings and walk-ins share the same doctor overlap guard and daily-cap
  serialization. Separate doctors may use the same time unless the clinic-wide cap
  has been reached.

The application uses Redis for internal service availability/configuration but
currently stores appointment holds and queued jobs in PostgreSQL. There is no Redis
slot-hold implementation in this repository.
