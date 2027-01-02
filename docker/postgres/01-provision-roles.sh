#!/bin/sh
# ITFSS Production PostgreSQL 4-Identity Role Provisioning (Milestone 2)
#
# IMPORTANT:
#   - PostgreSQL executes /docker-entrypoint-initdb.d/* scripts ONLY when the
#     data directory (itfss_pgdata) is EMPTY (first initialization). It does
#     NOT re-run or retroactively provision roles on an already-initialized
#     volume. For existing volumes, operators must run role provisioning
#     explicitly against the existing cluster before retiring bootstrap login.
#   - This script creates NO application schema, runs NO migrations, and seeds
#     NO application data.
#
# Identities managed:
#   1. POSTGRES_USER (bootstrap): initdb superuser used solely for this script;
#      at the end of provisioning, its password is rotated to a discarded
#      256-bit random value and its role is altered to NOLOGIN with all mutable
#      privileged flags cleared. (NOSUPERUSER is intentionally omitted because
#      PostgreSQL 17 forbids removing SUPERUSER from the initdb bootstrap role,
#      BOOTSTRAP_SUPERUSERID OID 10.)
#   2. DB_MIGRATOR_USERNAME: non-superuser owner of database/public schema,
#      used exclusively by operator-controlled `php artisan migrate --force`
#      and post-migration `itfss-tighten-engine-grants.sh`.
#   3. DB_API_USERNAME: non-superuser, non-owning Laravel API runtime role
#      with DML and sequence privileges only (no DDL, no TRUNCATE).
#   4. DB_ENGINE_USERNAME: non-superuser, non-owning Python AI engine runtime
#      role provisioned fail-closed with CONNECT + schema USAGE only (no
#      table-wide or default SELECT grants). Operators MUST run
#      `/usr/local/bin/itfss-tighten-engine-grants.sh` as DB_MIGRATOR_USERNAME
#      after migrations to grant SELECT strictly on the 12 scheduling tables.
set -eu

require_var() {
    var_name="$1"
    eval "var_val=\${$var_name:-}"
    if [ -z "$var_val" ]; then
        echo "FATAL: Required environment variable ${var_name} is unset or empty." >&2
        exit 2
    fi
}

validate_ident() {
    label="$1"
    val="$2"
    case "$val" in
        [a-z_]* ) ;;
        * )
            echo "FATAL: ${label} must match ^[a-z_][a-z0-9_]{0,62}$." >&2
            exit 2
            ;;
    esac
    if printf '%s' "$val" | grep -Eqv '^[a-z_][a-z0-9_]{0,62}$'; then
        echo "FATAL: ${label} must match ^[a-z_][a-z0-9_]{0,62}$." >&2
        exit 2
    fi
}

reject_forbidden_runtime_role() {
    label="$1"
    val="$2"
    case "$val" in
        postgres|root|supabase_admin|rdsadmin)
            echo "FATAL: ${label} cannot use administrative role name '${val}'." >&2
            exit 2
            ;;
    esac
}

for v in \
    POSTGRES_DB \
    POSTGRES_USER \
    DB_MIGRATOR_USERNAME \
    DB_MIGRATOR_PASSWORD \
    DB_API_USERNAME \
    DB_API_PASSWORD \
    DB_ENGINE_USERNAME \
    DB_ENGINE_PASSWORD; do
    require_var "$v"
done

validate_ident "POSTGRES_DB" "$POSTGRES_DB"
validate_ident "POSTGRES_USER" "$POSTGRES_USER"
validate_ident "DB_MIGRATOR_USERNAME" "$DB_MIGRATOR_USERNAME"
validate_ident "DB_API_USERNAME" "$DB_API_USERNAME"
validate_ident "DB_ENGINE_USERNAME" "$DB_ENGINE_USERNAME"

reject_forbidden_runtime_role "DB_MIGRATOR_USERNAME" "$DB_MIGRATOR_USERNAME"
reject_forbidden_runtime_role "DB_API_USERNAME" "$DB_API_USERNAME"
reject_forbidden_runtime_role "DB_ENGINE_USERNAME" "$DB_ENGINE_USERNAME"

distinct_count="$(printf '%s\n' \
    "$POSTGRES_USER" \
    "$DB_MIGRATOR_USERNAME" \
    "$DB_API_USERNAME" \
    "$DB_ENGINE_USERNAME" \
    | sort -u | wc -l | tr -d ' ')"

if [ "$distinct_count" != "4" ]; then
    echo "FATAL: Bootstrap, migrator, API, and engine PostgreSQL role names must all be distinct." >&2
    exit 2
fi

BOOTSTRAP_ROTATED_PASSWORD="$(head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n')"
export BOOTSTRAP_ROTATED_PASSWORD

# Read every identifier and secret from process environment via psql \getenv
# and emit safe identifier (:"var") and literal (:'var') quoting. No secrets
# are passed on command-line arguments or printed to logs.
psql -v ON_ERROR_STOP=1 --quiet --no-psqlrc \
    --username "$POSTGRES_USER" \
    --dbname "$POSTGRES_DB" <<'SQL'
\getenv db_name POSTGRES_DB
\getenv boot_user POSTGRES_USER
\getenv boot_rot_pass BOOTSTRAP_ROTATED_PASSWORD
\getenv mig_user DB_MIGRATOR_USERNAME
\getenv mig_pass DB_MIGRATOR_PASSWORD
\getenv api_user DB_API_USERNAME
\getenv api_pass DB_API_PASSWORD
\getenv eng_user DB_ENGINE_USERNAME
\getenv eng_pass DB_ENGINE_PASSWORD

REVOKE ALL ON DATABASE :"db_name" FROM PUBLIC;
REVOKE ALL ON SCHEMA public FROM PUBLIC;

CREATE ROLE :"mig_user"
    WITH LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS
    -- secret-scan:allow-next — psql getenv variable reference populated from runtime environment for migration role
    PASSWORD :'mig_pass';

CREATE ROLE :"api_user"
    WITH LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS
    -- secret-scan:allow-next — psql getenv variable reference populated from runtime environment for API role
    PASSWORD :'api_pass';

CREATE ROLE :"eng_user"
    WITH LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS
    -- secret-scan:allow-next — psql getenv variable reference populated from runtime environment for AI engine role
    PASSWORD :'eng_pass';

ALTER DATABASE :"db_name" OWNER TO :"mig_user";
ALTER SCHEMA public OWNER TO :"mig_user";

GRANT CONNECT, TEMP ON DATABASE :"db_name" TO :"mig_user";
GRANT USAGE, CREATE ON SCHEMA public TO :"mig_user";

GRANT CONNECT ON DATABASE :"db_name" TO :"api_user";
GRANT USAGE ON SCHEMA public TO :"api_user";
GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO :"api_user";
GRANT USAGE, SELECT, UPDATE ON ALL SEQUENCES IN SCHEMA public TO :"api_user";
ALTER DEFAULT PRIVILEGES FOR ROLE :"mig_user" IN SCHEMA public
    GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO :"api_user";
ALTER DEFAULT PRIVILEGES FOR ROLE :"mig_user" IN SCHEMA public
    GRANT USAGE, SELECT, UPDATE ON SEQUENCES TO :"api_user";

-- Provision DB_ENGINE_USERNAME fail-closed: CONNECT + schema USAGE only.
-- Never grant broad table-wide or default SELECT privileges; run
-- /usr/local/bin/itfss-tighten-engine-grants.sh after migrations to grant
-- SELECT strictly on the 12 scheduling tables.
GRANT CONNECT ON DATABASE :"db_name" TO :"eng_user";
GRANT USAGE ON SCHEMA public TO :"eng_user";

-- secret-scan:allow-next — psql getenv variable reference for rotated random bootstrap password
ALTER ROLE :"boot_user" WITH PASSWORD :'boot_rot_pass';
ALTER ROLE :"boot_user" WITH NOLOGIN NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS;
SQL

unset BOOTSTRAP_ROTATED_PASSWORD
echo "PostgreSQL roles provisioned; bootstrap login disabled and password rotated."
