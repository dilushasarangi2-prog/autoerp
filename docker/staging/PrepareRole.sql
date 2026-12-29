-- Offline preparation. Requires separate hosted authorization. No login or password.
BEGIN;
SET LOCAL search_path = pg_catalog;
DO $guard$
BEGIN
 IF current_database()<>'postgres' OR current_user<>'postgres'
 OR NOT EXISTS(SELECT FROM pg_namespace WHERE nspname='autoerp' AND nspowner='autoerp_migrator'::regrole)
 OR EXISTS(SELECT FROM pg_roles WHERE rolname='autoerp_stage_probe')
 THEN RAISE EXCEPTION 'Unexpected target or existing identity'; END IF;
END
$guard$;
CREATE ROLE autoerp_stage_probe NOLOGIN NOINHERIT NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS CONNECTION LIMIT 2;
ALTER ROLE autoerp_stage_probe SET default_transaction_read_only=on;
ALTER ROLE autoerp_stage_probe SET search_path=autoerp;
ALTER ROLE autoerp_stage_probe SET statement_timeout='10s';
GRANT CONNECT ON DATABASE postgres TO autoerp_stage_probe;
GRANT autoerp_migrator TO CURRENT_USER WITH SET TRUE, INHERIT FALSE;
SET LOCAL ROLE autoerp_migrator;
GRANT USAGE ON SCHEMA autoerp TO autoerp_stage_probe;
RESET ROLE;
REVOKE autoerp_migrator FROM CURRENT_USER;
DO $guard$
BEGIN
 IF has_schema_privilege('autoerp_stage_probe','autoerp','CREATE')
 OR has_schema_privilege('autoerp_stage_probe','public','CREATE')
 OR has_database_privilege('autoerp_stage_probe',current_database(),'CREATE')
 OR pg_has_role('autoerp_stage_probe','autoerp_migrator','MEMBER')
 OR pg_has_role('postgres','autoerp_migrator','SET')
 OR EXISTS(SELECT FROM pg_class WHERE relnamespace='autoerp'::regnamespace AND CASE
 WHEN relkind='S' THEN has_sequence_privilege('autoerp_stage_probe',oid,'SELECT,USAGE,UPDATE')
 WHEN relkind IN ('r','v','m','f','p') THEN has_any_column_privilege('autoerp_stage_probe',oid,'SELECT,INSERT,UPDATE,REFERENCES')
 OR has_table_privilege('autoerp_stage_probe',oid,'DELETE,TRUNCATE,TRIGGER,MAINTAIN')
 ELSE false END)
 THEN RAISE EXCEPTION 'Excess permissions'; END IF;
END
$guard$;
COMMIT;
