-- Phase 3 Browser E2E seed ledger v2
-- STATUS: DESIGN ONLY — DO NOT EXECUTE.
--
-- Intended for a separately approved, newly provisioned E2E database only.
-- Never run against clinic_booking, existing Phase 3 databases, or existing volumes.
--
-- Security model:
--   1. A dedicated NOLOGIN role will own these tables and SECURITY DEFINER functions.
--   2. Runtime receives EXECUTE only on lock, reserve and reconcile functions.
--   3. Operator receives EXECUTE only on replace and revoke functions.
--   4. Runtime receives NO direct table privileges and is not a member of the owner role.
--   5. Exact role names, ownership and grants must be reviewed before provisioning.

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
    marker TEXT NOT NULL UNIQUE
        CHECK (marker ~ '^uat-[0-9a-f]{32}$'),
    case_id TEXT NOT NULL
        CHECK (case_id ~ '^B-0[1-9]$'),
    database_id TEXT NOT NULL
        CHECK (database_id ~ '^[0-9a-f]{64}$'),
    deployment_id TEXT NOT NULL
        CHECK (deployment_id ~ '^[0-9a-f]{64}$'),
    created_at TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp()
);

REVOKE ALL ON TABLE
    public.phase3_e2e_seed_fence,
    public.phase3_e2e_seed_runs
FROM PUBLIC;


-- Runtime: lock and validate the current fence.
-- The row lock remains held until the caller's transaction ends.

CREATE OR REPLACE FUNCTION public.lock_and_validate_phase3_seed_fence(
    p_version BIGINT,
    p_database_id TEXT,
    p_api_id TEXT,
    p_frontend_id TEXT,
    p_topology_id TEXT
)
RETURNS VOID
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, pg_temp
AS $function$
DECLARE
    v_fence public.phase3_e2e_seed_fence%ROWTYPE;
BEGIN
    IF p_version IS NULL OR p_version <= 0
       OR p_database_id IS NULL
       OR p_api_id IS NULL
       OR p_frontend_id IS NULL
       OR p_topology_id IS NULL
       OR p_database_id !~ '^[0-9a-f]{64}$'
       OR p_api_id !~ '^[0-9a-f]{64}$'
       OR p_frontend_id !~ '^[0-9a-f]{64}$'
       OR p_topology_id !~ '^[0-9a-f]{64}$'
    THEN
        RAISE EXCEPTION 'Invalid seed fence request'
            USING ERRCODE = '22023';
    END IF;

    SELECT *
      INTO v_fence
      FROM public.phase3_e2e_seed_fence
     WHERE singleton = TRUE
     FOR UPDATE;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'Seed fence is missing'
            USING ERRCODE = '55000';
    END IF;

    IF v_fence.revoked
       OR v_fence.expires_at <= clock_timestamp()
       OR v_fence.version <> p_version
       OR v_fence.database_id <> p_database_id
       OR v_fence.api_id <> p_api_id
       OR v_fence.frontend_id <> p_frontend_id
       OR v_fence.topology_id <> p_topology_id
    THEN
        RAISE EXCEPTION 'Seed fence validation failed'
            USING ERRCODE = '55000';
    END IF;
END;
$function$;


-- Runtime: reserve one unique run identity.
-- Duplicate run IDs or markers fail closed with a unique-violation error.

CREATE OR REPLACE FUNCTION public.reserve_phase3_seed_run(
    p_run_id UUID,
    p_marker TEXT,
    p_case_id TEXT,
    p_database_id TEXT,
    p_deployment_id TEXT
)
RETURNS UUID
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, pg_temp
AS $function$
DECLARE
    v_run_id UUID;
BEGIN
    IF p_run_id IS NULL
       OR p_marker IS NULL
       OR p_case_id IS NULL
       OR p_database_id IS NULL
       OR p_deployment_id IS NULL
       OR p_marker !~ '^uat-[0-9a-f]{32}$'
       OR p_case_id !~ '^B-0[1-9]$'
       OR p_database_id !~ '^[0-9a-f]{64}$'
       OR p_deployment_id !~ '^[0-9a-f]{64}$'
    THEN
        RAISE EXCEPTION 'Invalid seed run request'
            USING ERRCODE = '22023';
    END IF;

    INSERT INTO public.phase3_e2e_seed_runs (
        run_id,
        marker,
        case_id,
        database_id,
        deployment_id
    )
    VALUES (
        p_run_id,
        p_marker,
        p_case_id,
        p_database_id,
        p_deployment_id
    )
    ON CONFLICT DO NOTHING
    RETURNING run_id INTO v_run_id;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'Seed run identity already exists'
            USING ERRCODE = '23505';
    END IF;

    RETURN v_run_id;
END;
$function$;


-- Runtime/recovery: look up by both identifiers.
-- The caller must treat two returned rows as a conflict.

CREATE OR REPLACE FUNCTION public.reconcile_phase3_seed_run(
    p_run_id UUID,
    p_marker TEXT
)
RETURNS TABLE (
    run_id UUID,
    marker TEXT,
    case_id TEXT,
    database_id TEXT,
    deployment_id TEXT,
    created_at TIMESTAMPTZ
)
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, pg_temp
AS $function$
BEGIN
    IF p_run_id IS NULL
       OR p_marker IS NULL
       OR p_marker !~ '^uat-[0-9a-f]{32}$'
    THEN
        RAISE EXCEPTION 'Invalid reconciliation request'
            USING ERRCODE = '22023';
    END IF;

    RETURN QUERY
    SELECT r.run_id,
           r.marker,
           r.case_id,
           r.database_id,
           r.deployment_id,
           r.created_at
      FROM public.phase3_e2e_seed_runs AS r
     WHERE r.run_id = p_run_id
        OR r.marker = p_marker
     LIMIT 2;
END;
$function$;


-- Operator only: install or replace the fence using a strictly newer version.
-- This function must never be executable by the runtime role.

CREATE OR REPLACE FUNCTION public.replace_phase3_seed_fence(
    p_version BIGINT,
    p_database_id TEXT,
    p_api_id TEXT,
    p_frontend_id TEXT,
    p_topology_id TEXT,
    p_expires_at TIMESTAMPTZ
)
RETURNS BIGINT
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, pg_temp
AS $function$
DECLARE
    v_version BIGINT;
BEGIN
    IF p_version IS NULL OR p_version <= 0
       OR p_database_id IS NULL
       OR p_api_id IS NULL
       OR p_frontend_id IS NULL
       OR p_topology_id IS NULL
       OR p_expires_at IS NULL
       OR p_database_id !~ '^[0-9a-f]{64}$'
       OR p_api_id !~ '^[0-9a-f]{64}$'
       OR p_frontend_id !~ '^[0-9a-f]{64}$'
       OR p_topology_id !~ '^[0-9a-f]{64}$'
       OR p_expires_at <= clock_timestamp()
    THEN
        RAISE EXCEPTION 'Invalid replacement fence'
            USING ERRCODE = '22023';
    END IF;

    INSERT INTO public.phase3_e2e_seed_fence (
        singleton,
        version,
        database_id,
        api_id,
        frontend_id,
        topology_id,
        revoked,
        expires_at
    )
    VALUES (
        TRUE,
        p_version,
        p_database_id,
        p_api_id,
        p_frontend_id,
        p_topology_id,
        FALSE,
        p_expires_at
    )
    ON CONFLICT (singleton) DO UPDATE
       SET version = EXCLUDED.version,
           database_id = EXCLUDED.database_id,
           api_id = EXCLUDED.api_id,
           frontend_id = EXCLUDED.frontend_id,
           topology_id = EXCLUDED.topology_id,
           revoked = FALSE,
           expires_at = EXCLUDED.expires_at
     WHERE public.phase3_e2e_seed_fence.version < EXCLUDED.version
    RETURNING version INTO v_version;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'Fence version must increase'
            USING ERRCODE = '55000';
    END IF;

    RETURN v_version;
END;
$function$;


-- Operator only: revoke the active fence and advance its version.

CREATE OR REPLACE FUNCTION public.revoke_phase3_seed_fence()
RETURNS BIGINT
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, pg_temp
AS $function$
DECLARE
    v_version BIGINT;
BEGIN
    UPDATE public.phase3_e2e_seed_fence
       SET version = version + 1,
           revoked = TRUE
     WHERE singleton = TRUE
    RETURNING version INTO v_version;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'Seed fence is missing'
            USING ERRCODE = '55000';
    END IF;

    RETURN v_version;
END;
$function$;


-- PostgreSQL grants EXECUTE on new functions to PUBLIC by default.
-- Explicitly revoke that default for every function in this design.

REVOKE ALL ON FUNCTION
    public.lock_and_validate_phase3_seed_fence(
        BIGINT, TEXT, TEXT, TEXT, TEXT
    )
FROM PUBLIC;

REVOKE ALL ON FUNCTION
    public.reserve_phase3_seed_run(
        UUID, TEXT, TEXT, TEXT, TEXT
    )
FROM PUBLIC;

REVOKE ALL ON FUNCTION
    public.reconcile_phase3_seed_run(UUID, TEXT)
FROM PUBLIC;

REVOKE ALL ON FUNCTION
    public.replace_phase3_seed_fence(
        BIGINT, TEXT, TEXT, TEXT, TEXT, TIMESTAMPTZ
    )
FROM PUBLIC;

REVOKE ALL ON FUNCTION
    public.revoke_phase3_seed_fence()
FROM PUBLIC;


-- PROVISIONING GATES — NOT IMPLEMENTED HERE:
--
-- A. Create a dedicated NOLOGIN, non-superuser ledger-owner role.
-- B. Assign table and SECURITY DEFINER function ownership to that role.
-- C. Ensure untrusted roles cannot CREATE objects in the function search path.
-- D. Ensure runtime is not owner, not a member of owner role, and has no direct
--    privileges on either ledger table.
-- E. Grant runtime EXECUTE only on:
--      lock_and_validate_phase3_seed_fence
--      reserve_phase3_seed_run
--      reconcile_phase3_seed_run
-- F. Grant the approved operator EXECUTE only on:
--      replace_phase3_seed_fence
--      revoke_phase3_seed_fence
-- G. Configure default privileges so future functions are not executable by PUBLIC.
-- H. Review pg_control_system() access and the actual database identity strategy.
-- I. Review role memberships, inherited privileges, schema CREATE privileges,
--    function ownership, and the exact production-like topology.
--
-- Do not fill in role names or issue GRANT statements until those identities
-- and permissions have been independently approved.
--
-- This file does NOT implement seedCase(), fixture writes, fixture cleanup,
-- a trusted approval/revocation service, or live supervisor integration.