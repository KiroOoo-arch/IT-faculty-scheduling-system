#!/bin/sh
# Post-migration least-privilege tightening for the ITFSS AI Engine role.
#
# Run explicitly as DB_MIGRATOR_USERNAME (owner of migrated tables) AFTER
# `php artisan migrate --force`. Restricts DB_ENGINE_USERNAME to read-only
# SELECT strictly on the 12 scheduling tables queried by `ai-engine/api/app.py`
# and `ai-engine/api/batch_generation.py`, revoking default SELECT on auth, MFA,
# session, token, cache, job, and terms tables.
#
# Usage (operator-controlled, PGPASSWORD supplied via environment only):
#   docker compose --env-file /path/to/deploy.env exec -T \
#     -e PGPASSWORD="$DB_MIGRATOR_PASSWORD" db \
#     sh /usr/local/bin/itfss-tighten-engine-grants.sh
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
    if printf '%s' "$val" | grep -Eqv '^[a-z_][a-z0-9_]{0,62}$'; then
        echo "FATAL: ${label} must match ^[a-z_][a-z0-9_]{0,62}$." >&2
        exit 2
    fi
}

for v in POSTGRES_DB DB_MIGRATOR_USERNAME DB_ENGINE_USERNAME PGPASSWORD; do
    require_var "$v"
done

validate_ident "POSTGRES_DB" "$POSTGRES_DB"
validate_ident "DB_MIGRATOR_USERNAME" "$DB_MIGRATOR_USERNAME"
validate_ident "DB_ENGINE_USERNAME" "$DB_ENGINE_USERNAME"

psql -v ON_ERROR_STOP=1 --quiet --no-psqlrc \
    --username "$DB_MIGRATOR_USERNAME" \
    --dbname "$POSTGRES_DB" <<'SQL'
\getenv mig_user DB_MIGRATOR_USERNAME
\getenv eng_user DB_ENGINE_USERNAME

-- Remove broad default SELECT grant so future tables (e.g. auth/MFA tables)
-- are NOT automatically exposed to the scheduling engine.
ALTER DEFAULT PRIVILEGES FOR ROLE :"mig_user" IN SCHEMA public
    REVOKE SELECT ON TABLES FROM :"eng_user";

REVOKE ALL ON ALL TABLES IN SCHEMA public FROM :"eng_user";
REVOKE ALL ON ALL SEQUENCES IN SCHEMA public FROM :"eng_user";

-- Grant SELECT strictly on the 12 tables queried by ai-engine.
GRANT SELECT ON TABLE
    public.settings,
    public.departments,
    public.subjects,
    public.sections,
    public.section_subjects,
    public.subject_department_access,
    public.faculties,
    public.faculty_subjects,
    public.faculty_availabilities,
    public.schedules,
    public.schedule_sessions,
    public.rooms
TO :"eng_user";
SQL

echo "Engine role restricted to SELECT on the 12 verified scheduling tables."
