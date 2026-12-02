# Production deployment and recovery

The default Compose file contains internal services only. Development is enabled by
`docker-compose.dev.yml`; production uses `docker-compose.prod.yml` and must never use
the development overlay.

## 1. Prepare the host

- Install Docker Engine and the Docker Compose plugin.
- Allow inbound TCP ports 80 and 443 only. PostgreSQL, Redis, Mailpit, Ollama, the
  backend, and the frontend containers do not publish host ports in production.
- Provision a private PostgreSQL data volume and a private, persistent S3-compatible
  bucket for medical files. Enable bucket encryption, access logging, and backups at
  the storage provider.
- Obtain a TLS certificate for the deployment hostname. The certificate directory
  must contain regular files named `fullchain.pem` and `privkey.pem`; set its absolute
  host path in `TLS_CERT_DIR`. No production hostname is embedded in the image.

## 2. Configure production environment

Copy `.env.production.example` to `.env.production` and fill every required value.
This file is ignored by Git. Do not copy the development `.env` or use development
secrets in production.

Generate separate values for `SECURITY_SALT`, `JWT_SECRET`, `DB_PASSWORD`, and
`REDIS_PASSWORD`, for example with `openssl rand -hex 32`. Set `APP_FULL_BASE_URL`
and `APP_FRONTEND_URL` to the actual HTTPS origin. Set `TLS_CERT_DIR`, `BACKEND_IMAGE`,
and `FRONTEND_IMAGE` to the certificate location and unique release tags.

`APP_ENV=production` and `APP_DEBUG=false` are mandatory. The application refuses to
start if required database, storage, URL, or secret configuration is missing or uses
an example/development value. `OPENAI_API_KEY` is required only when
`AI_PROVIDER=openai`; configure a private reachable Ollama endpoint separately if
using `AI_PROVIDER=ollama`. Never pass secrets as frontend build arguments or put them
in `VITE_*` variables.

## 3. Build and start

```sh
docker compose --env-file .env.production \
  -f docker-compose.yml -f docker-compose.prod.yml config

docker compose --env-file .env.production \
  -f docker-compose.yml -f docker-compose.prod.yml build

docker compose --env-file .env.production \
  -f docker-compose.yml -f docker-compose.prod.yml up -d
```

The frontend is built into static assets and served by an unprivileged Nginx
container. Apache/PHP runs as `www-data` on an internal unprivileged port. The
reverse proxy alone publishes ports 80/443, redirects HTTP to HTTPS, and applies
TLS and browser security headers. PostgreSQL and Redis are on an internal network;
queue workers use a separate outbound network for configured SMTP, AI, and
S3-compatible providers without joining the proxy-facing network. Mailpit and
development source mounts are not started.

## 4. Initialize or migrate the database

Production Compose does not mount PostgreSQL initialization scripts, does not seed
demo accounts, and does not run schema changes on container startup. Persistent
database volumes are retained when containers are recreated.

For a **new empty production database only**, take a storage snapshot first, then run
the schema and migrations without demo seed data:

```sh
docker compose --env-file .env.production \
  -f docker-compose.yml -f docker-compose.prod.yml \
  exec -T postgres sh -c \
  'psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB" -f /migrations/production_setup.sql'
```

For an **existing database**, do not run `production_setup.sql` or `database/setup.sql`.
Confirm which SQL migrations have already been applied, take and verify a backup, then
apply only the pending migration. For this release:

```sh
docker compose --env-file .env.production \
  -f docker-compose.yml -f docker-compose.prod.yml \
  exec -T postgres sh -c \
  'psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB" -f /migrations/schema_v17_appointment_idempotency_and_overlap.sql'
```

The repository's historical SQL migrations are applied manually and have no migration
ledger; operators must record applied versions in their deployment/change-management
system. Before applying v17, check for existing overlapping active appointments. The
migration does not rewrite or delete existing bookings:

```sql
SELECT a.id AS first_id, b.id AS second_id, a.doctor_id, a.patient_id
FROM appointments a
JOIN appointments b
  ON a.id < b.id
 AND a.status NOT IN ('cancelled', 'no_show')
 AND b.status NOT IN ('cancelled', 'no_show')
 AND a.scheduled_at < b.scheduled_at + (b.duration_minutes * INTERVAL '1 minute')
 AND a.scheduled_at + (a.duration_minutes * INTERVAL '1 minute') > b.scheduled_at
 AND (a.doctor_id = b.doctor_id OR a.patient_id = b.patient_id);
```

Investigate any returned rows with the clinic before changing the affected bookings.
After migration, the database rejects overlapping active appointments on insert/update.

## 5. Verify services

- `docker compose ... ps` should show PostgreSQL, Redis, and backend as healthy.
- `https://<deployment-host>/health` checks backend and database readiness without
  returning connection details.
- `https://<deployment-host>/api` is the API base path; `/` serves the production
  React build.
- Use `docker compose ... logs --tail=100 backend queue_worker reverse_proxy` to
  inspect service logs. Container log rotation is limited to 10 MB per file and
  five files; CakePHP application logs in the persistent `app_logs` volume are
  restricted to 0640 permissions and rotated at 10 MB, retaining up to 10 files
  per log level.
- Check failed queue rows (`status='failed'`) in `queued_jobs`; the worker retries
  jobs up to `max_attempts` and marks exhausted jobs failed.

The API uses bearer JWTs in the `Authorization` header rather than cookie sessions,
so no authentication cookie is issued. Browser origins are restricted to
`APP_FRONTEND_URL` plus any explicitly configured `APP_CORS_ALLOWED_ORIGINS`.

## 6. Backup and restore

Take a PostgreSQL backup before each migration and on a scheduled basis. Store it
outside the application host and repository, encrypt it, and verify restore drills:

```sh
docker compose --env-file .env.production \
  -f docker-compose.yml -f docker-compose.prod.yml \
  exec -T postgres sh -c \
  'pg_dump -Fc -U "$POSTGRES_USER" -d "$POSTGRES_DB"' > clinic-backup.dump
```

Restore into a separate empty database or recovery instance first; do not overwrite
the live database as a routine rollback:

```sh
docker compose --env-file .env.production \
  -f docker-compose.yml -f docker-compose.prod.yml \
  exec postgres sh -c 'createdb -U "$POSTGRES_USER" clinic_restore'

docker compose --env-file .env.production \
  -f docker-compose.yml -f docker-compose.prod.yml \
  exec -T postgres sh -c 'pg_restore -U "$POSTGRES_USER" -d clinic_restore --no-owner' \
  < clinic-backup.dump
```

Medical files live in the private object-storage bucket; enable provider-side
versioning/backup and test recovery separately from PostgreSQL.

## 7. Rollback

1. Stop promotion of the new release and retain its logs and database backup.
2. Set `BACKEND_IMAGE` and `FRONTEND_IMAGE` in `.env.production` to the previous
   immutable release tags, then run the production `up -d` command again.
3. If a schema change is incompatible, restore the pre-migration backup into a
   separate database, validate it, and switch the application only after approval.
4. Do not run `docker compose down -v`, delete the PostgreSQL volume, or replay
   setup/seed scripts against an existing database.

Migrations are forward-only; an application image rollback does not reverse a
database migration. The appointment migration adds idempotency metadata and database
guards and does not remove existing business data.

## Operational limitations

- SMTP delivery is at-least-once. A worker crash after an SMTP server accepts a
  message but before the job is marked complete can result in duplicate delivery;
  ordinary SMTP cannot guarantee exactly-once delivery.
- This configuration does not provision TLS certificates, object storage, external
  SMTP, monitoring, or alerting; these must be supplied and tested by the operator.
- Redis is private and health-checked, but current appointment slot holds are stored
  in PostgreSQL and remain available if Redis is down.
