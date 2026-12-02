BEGIN;

CREATE FUNCTION public.lock_doctor_for_clinic_operation(
    p_doctor_id BIGINT
)
RETURNS VARCHAR(20)
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog
AS $function$
DECLARE
    v_employment_status VARCHAR(20);
BEGIN
    SELECT d.employment_status
      INTO v_employment_status
      FROM public.doctors AS d
     WHERE d.id = p_doctor_id
     FOR UPDATE;

    RETURN v_employment_status;
END;
$function$;

ALTER FUNCTION public.lock_doctor_for_clinic_operation(BIGINT)
    OWNER TO schema_owner;

REVOKE ALL ON FUNCTION public.lock_doctor_for_clinic_operation(BIGINT)
    FROM PUBLIC;

GRANT EXECUTE ON FUNCTION public.lock_doctor_for_clinic_operation(BIGINT)
    TO clinic_txn_runtime;

COMMIT;