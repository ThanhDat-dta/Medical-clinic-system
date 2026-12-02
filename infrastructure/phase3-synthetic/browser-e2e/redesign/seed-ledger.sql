-- Provision only on a separately approved, newly created E2E database.
-- This file is not a migration or an instruction to run it against an existing database.
CREATE TABLE public.phase3_e2e_seed_fence (
    singleton BOOLEAN PRIMARY KEY DEFAULT TRUE CHECK (singleton),
    version BIGINT NOT NULL CHECK (version > 0),
    database_id TEXT NOT NULL CHECK (database_id ~ '^[0-9a-f]{64}$'),
    api_id TEXT NOT NULL CHECK (api_id ~ '^[0-9a-f]{64}$'),
    frontend_id TEXT NOT NULL CHECK (frontend_id ~ '^[0-9a-f]{64}$'),
    topology_id TEXT NOT NULL CHECK (topology_id ~ '^[0-9a-f]{64}$'),
    revoked BOOLEAN NOT NULL DEFAULT TRUE,
    expires_at TIMESTAMPTZ NOT NULL
);

CREATE TABLE public.phase3_e2e_seed_runs (
    run_id UUID PRIMARY KEY,
    marker TEXT NOT NULL UNIQUE CHECK (marker ~ '^uat-[0-9a-f]{32}$'),
    case_id TEXT NOT NULL CHECK (case_id ~ '^B-0[1-9]$'),
    database_id TEXT NOT NULL CHECK (database_id ~ '^[0-9a-f]{64}$'),
    deployment_id TEXT NOT NULL CHECK (deployment_id ~ '^[0-9a-f]{64}$'),
    created_at TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp()
);
