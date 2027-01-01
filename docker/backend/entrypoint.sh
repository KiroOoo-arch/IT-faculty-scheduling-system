#!/bin/sh
# Fail-closed runtime entrypoint for ITFSS Laravel API (SEC-DEPLOY-VAL-01).
# Does NOT run migrations, seeders, or any destructive database command.
set -eu

for var in APP_KEY DB_HOST DB_DATABASE DB_USERNAME DB_PASSWORD AI_ENGINE_URL AI_ENGINE_AUTH_TOKEN; do
    eval "val=\${$var:-}"
    if [ -z "$val" ]; then
        echo "FATAL: Required environment variable $var is unset or empty." >&2
        exit 2
    fi
done

if [ "${APP_ENV:-production}" = "production" ] && [ "${APP_DEBUG:-false}" = "true" ]; then
    echo "FATAL: APP_DEBUG must be false when APP_ENV=production." >&2
    exit 2
fi

if [ "${APP_ENV:-production}" = "production" ] && [ "${DB_CONNECTION:-pgsql}" = "pgsql" ]; then
    old_ifs="$IFS"
    IFS=','
    for db_host_part in $DB_HOST; do
        case "$db_host_part" in
            ""|/*|@*|*/*|*\\*|*[[:space:]]*|[A-Za-z]:|[A-Za-z]:[!:]*)
                echo "FATAL: Production PostgreSQL DB_HOST must be a TCP hostname or IP address; Unix-socket and path-like hosts are refused." >&2
                IFS="$old_ifs"
                exit 2
                ;;
        esac
    done
    IFS="$old_ifs"
    if [ -n "${DB_URL:-}" ] || [ -n "${DATABASE_URL:-}" ]; then
        echo "FATAL: DB_URL and DATABASE_URL overrides are refused in production." >&2
        exit 2
    fi
    if [ "${DB_SSLMODE:-}" != "verify-full" ]; then
        echo "FATAL: Production PostgreSQL requires DB_SSLMODE=verify-full." >&2
        exit 2
    fi
    if [ -z "${DB_SSLROOTCERT:-}" ] || [ ! -f "${DB_SSLROOTCERT}" ] || [ ! -r "${DB_SSLROOTCERT}" ]; then
        echo "FATAL: Production PostgreSQL requires DB_SSLROOTCERT to point to a readable CA certificate file." >&2
        exit 2
    fi
fi

if [ -n "${AI_ENGINE_CA_BUNDLE:-}" ] && [ ! -r "${AI_ENGINE_CA_BUNDLE}" ]; then
    echo "FATAL: AI_ENGINE_CA_BUNDLE does not exist or is not readable." >&2
    exit 2
fi

if [ -n "${TRUSTED_PROXIES:-}" ]; then
    old_ifs="$IFS"
    IFS=','
    for proxy_entry in $TRUSTED_PROXIES; do
        trimmed="$(printf '%s' "$proxy_entry" | tr -d '[:space:]')"
        case "$trimmed" in
            '*'|'**'|'0.0.0.0/0'|'::/0'|'REMOTE_ADDR')
                echo "FATAL: TRUSTED_PROXIES must not use wildcard or catch-all values." >&2
                IFS="$old_ifs"
                exit 2
                ;;
        esac
    done
    IFS="$old_ifs"
fi

exec "$@"
