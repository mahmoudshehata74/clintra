\set ON_ERROR_STOP on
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
-- and their passwords are never changed.
--
-- clintra_jobs, clintra_forms and clintra_admin_features own SECURITY
-- DEFINER functions (docs/design-phase-2-4.md, "Database roles"); a
-- migration grants each the CREATE it needs for its own step and revokes it
-- again. clintra_worker is the login of the background worker
-- (php artisan clintra:work): it owns nothing and is granted EXECUTE on the
-- job functions only, by the migrations that create them.
BEGIN;
SELECT NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'clintra_worker') AS worker_new
\gset

SELECT format('CREATE ROLE %I %s', role_name, attributes)
FROM (VALUES
    ('clintra_jobs', 'NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION BYPASSRLS INHERIT'),
    ('clintra_forms', 'NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION BYPASSRLS INHERIT'),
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
FROM (VALUES ('clintra_jobs'), ('clintra_forms'), ('clintra_admin_features')) AS expected(role_name)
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
