\set ON_ERROR_STOP on
-- The worker's password is sent to the server as a literal below: keep every
-- statement of this session out of the server log, whatever the cluster's
-- logging settings are.
SET log_statement = 'none';
SET log_min_duration_statement = -1;
SET log_min_error_statement = 'panic';

\if :{?worker_password}
\else
  \echo 'Missing psql variable worker_password'
  \quit 3
\endif

SELECT :'worker_password' <> '' AS password_valid
\gset
\if :password_valid
\else
  \echo 'worker_password must be nonempty'
  \quit 3
\endif

-- Run after provision-roles.sql and provision-admin-roles.sql as the
-- cluster administrator, connected to the target database. Existing roles
-- and their passwords are never changed; an existing role whose attributes
-- differ from these stops the script (checked at the end).
--
-- clintra_jobs, clintra_forms, clintra_links and clintra_admin_features own
-- SECURITY DEFINER functions (docs/design-phase-2-4.md, "Database roles"); a
-- migration grants each the CREATE it needs for its own step and revokes it
-- again, so none is granted CREATE here. clintra_worker is the login of the
-- background worker (php artisan clintra:work): it owns nothing and is
-- granted EXECUTE on the job functions only, by the migrations that create
-- them.
BEGIN;
SELECT NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'clintra_worker') AS worker_new
\gset

SELECT format('CREATE ROLE %I %s', role_name, attributes)
FROM (VALUES
    ('clintra_jobs', 'NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION BYPASSRLS INHERIT'),
    ('clintra_forms', 'NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION BYPASSRLS INHERIT'),
    ('clintra_links', 'NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION BYPASSRLS INHERIT'),
    ('clintra_admin_features', 'NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION BYPASSRLS INHERIT'),
    ('clintra_worker', 'LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS NOINHERIT')
) AS expected(role_name, attributes)
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = role_name)
\gexec

\if :worker_new
SELECT format('ALTER ROLE clintra_worker PASSWORD %L', :'worker_password')
\gexec
ALTER ROLE clintra_worker SET log_parameter_max_length = 0;
ALTER ROLE clintra_worker SET log_parameter_max_length_on_error = 0;
\endif

SELECT format('GRANT %I TO clintra_owner', role_name)
FROM (VALUES ('clintra_jobs'), ('clintra_forms'), ('clintra_links'), ('clintra_admin_features')) AS expected(role_name)
WHERE NOT pg_has_role('clintra_owner', role_name, 'MEMBER')
\gexec

SELECT format('GRANT CONNECT ON DATABASE %I TO clintra_worker', current_database())
WHERE NOT EXISTS (
    SELECT 1 FROM pg_database d,
        LATERAL aclexplode(coalesce(d.datacl, acldefault('d', d.datdba))) a
    WHERE d.datname = current_database()
      AND a.grantee = (SELECT oid FROM pg_roles WHERE rolname = 'clintra_worker')
      AND a.privilege_type = 'CONNECT'
)
\gexec
COMMIT;

-- A role that already existed keeps its attributes; refuse one that does not
-- match the role model rather than leave it in place silently.
SELECT count(*) = 5 AS attributes_valid FROM pg_roles
WHERE NOT rolsuper AND NOT rolcreatedb AND NOT rolcreaterole AND NOT rolreplication AND (
    (rolname IN ('clintra_jobs', 'clintra_forms', 'clintra_links', 'clintra_admin_features')
        AND NOT rolcanlogin AND rolbypassrls AND rolinherit)
    OR (rolname = 'clintra_worker' AND rolcanlogin AND NOT rolbypassrls AND NOT rolinherit
        AND rolconfig @> ARRAY['log_parameter_max_length=0', 'log_parameter_max_length_on_error=0']))
\gset
\if :attributes_valid
\else
  \echo 'An existing phase 2 and 4 role differs from the role model; fix its attributes, then run this script again'
  \quit 3
\endif
