#!/bin/sh
# Fail-closed runtime entrypoint for ITFSS Laravel API (SEC-DEPLOY-VAL-01).
# Does NOT run migrations, seeders, or any destructive database command.
set -eu
# Disable pathname expansion (globbing) so unquoted comma-separated
# validation loops ($DB_HOST, $TRUSTED_PROXIES) never expand literal
# wildcards such as '*' or '**' into working-directory filenames.
# No command in this entrypoint relies on shell globbing.
set -f

for var in APP_KEY DB_HOST DB_DATABASE DB_USERNAME DB_PASSWORD AI_ENGINE_URL AI_ENGINE_AUTH_TOKEN; do
    eval "val=\${$var:-}"
    if [ -z "$val" ]; then
        echo "FATAL: Required environment variable $var is unset or empty." >&2
        exit 2
    fi
done

normalized_app_env="$(printf '%s' "${APP_ENV-production}" | sed -e 's/^[[:space:]]*//' -e 's/[[:space:]]*$//' | tr '[:upper:]' '[:lower:]')"
requires_production_env=1
case "$normalized_app_env" in
    local|testing)
        requires_production_env=0
        ;;
esac

# Shared APP_DEBUG contract mirroring Laravel's Illuminate\Support\Env::getOption()
# + (bool) cast in backend/config/app.php ('debug' => (bool) env('APP_DEBUG', false)):
# - Env::getOption() does NOT trim whitespace; switch(strtolower($val)) matches
#   false/(false)/empty/(empty)/null/(null) BEFORE balanced quote stripping.
# - Balanced quote stripping returns the inner string verbatim without re-running
#   the switch, so "" / '' / "0" / '0' cast to false, whereas "false" / 'false'
#   cast to TRUE in PHP.
# - Unset, empty, and exact "0" cast to false. Everything else fails closed.
is_laravel_debug_false() {
    raw="$1"
    case "$raw" in
        ""|"0"|'""'|"''"|'"0"'|"'0'")
            return 0
            ;;
    esac
    lower_raw="$(printf '%sx' "$raw" | tr '[:upper:]' '[:lower:]')"
    case "$lower_raw" in
        "falsex"|"(false)x"|"emptyx"|"(empty)x"|"nullx"|"(null)x")
            return 0
            ;;
    esac
    return 1
}

if [ "$requires_production_env" -eq 1 ]; then
    if ! is_laravel_debug_false "${APP_DEBUG-}"; then
        echo "FATAL: APP_DEBUG must evaluate to false outside explicit local/testing environments." >&2
        exit 2
    fi
fi

# Shared loopback contract aligned with App\Support\PostgresTlsPolicy::isLoopbackHostList():
# Every comma-separated DB_HOST entry (trimmed) must be one of:
# - exact 'localhost' (case-insensitive)
# - strict IPv4 literal in 127.0.0.0/8 (4 decimal octets 0-255, no leading zeros)
# - exact '::1' or '[::1]'
# Empty entries, paths/Unix sockets, DNS hostnames, ::ffff:127.0.0.1, hex/short IPv4,
# and mixed loopback+remote lists are rejected (no DNS resolution).
is_valid_ipv4_octet() {
    oct="$1"
    case "$oct" in
        0|[1-9]|[1-9][0-9]|1[0-9][0-9]|2[0-4][0-9]|25[0-5])
            return 0
            ;;
        *)
            return 1
            ;;
    esac
}

is_loopback_host() {
    h="$1"
    case "$h" in
        ""|*[[:space:]]*)
            return 1
            ;;
    esac
    lh="$(printf '%sx' "$h" | tr '[:upper:]' '[:lower:]')"
    case "$lh" in
        "localhostx"|"::1x"|"[::1]x")
            return 0
            ;;
    esac
    case "$h" in
        127.*.*.*)
            rest="${h#127.}"
            o2="${rest%%.*}"
            rest="${rest#*.}"
            o3="${rest%%.*}"
            o4="${rest#*.}"
            case "$o4" in
                *.*)
                    return 1
                    ;;
            esac
            if is_valid_ipv4_octet "$o2" && is_valid_ipv4_octet "$o3" && is_valid_ipv4_octet "$o4"; then
                return 0
            fi
            ;;
    esac
    return 1
}

is_loopback_host_list() {
    raw_list="$1"
    trimmed_list="$(printf '%s' "$raw_list" | sed -e 's/^[[:space:]]*//' -e 's/[[:space:]]*$//')"
    if [ -z "$trimmed_list" ]; then
        return 1
    fi
    case "$trimmed_list" in
        ,*|*,)
            return 1
            ;;
    esac
    rem="$trimmed_list"
    while :; do
        case "$rem" in
            *,*)
                seg="${rem%%,*}"
                rem="${rem#*,}"
                ;;
            *)
                seg="$rem"
                rem=""
                ;;
        esac
        seg_trimmed="$(printf '%s' "$seg" | sed -e 's/^[[:space:]]*//' -e 's/[[:space:]]*$//')"
        if ! is_loopback_host "$seg_trimmed"; then
            return 1
        fi
        if [ -z "$rem" ]; then
            break
        fi
    done
    return 0
}

if [ "${DB_CONNECTION:-pgsql}" = "pgsql" ]; then
    relaxed_tls_permitted=0
    if [ "$requires_production_env" -eq 0 ] \
        && [ -z "${DB_URL:-}" ] \
        && [ -z "${DATABASE_URL:-}" ] \
        && is_loopback_host_list "$DB_HOST"; then
        relaxed_tls_permitted=1
    fi

    if [ "$relaxed_tls_permitted" -eq 0 ]; then
        if [ -n "${DB_URL:-}" ] || [ -n "${DATABASE_URL:-}" ]; then
            echo "FATAL: DB_URL and DATABASE_URL overrides are refused when production PostgreSQL TLS policy applies." >&2
            exit 2
        fi
        case "$DB_HOST" in
            ,*|*,)
                echo "FATAL: Production PostgreSQL DB_HOST must not contain empty host entries." >&2
                exit 2
                ;;
        esac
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
        if [ "${DB_SSLMODE:-}" != "verify-full" ]; then
            echo "FATAL: Production PostgreSQL requires DB_SSLMODE=verify-full." >&2
            exit 2
        fi
        if [ -z "${DB_SSLROOTCERT:-}" ] || [ ! -f "${DB_SSLROOTCERT}" ] || [ ! -r "${DB_SSLROOTCERT}" ]; then
            echo "FATAL: Production PostgreSQL requires DB_SSLROOTCERT to point to a readable CA certificate file." >&2
            exit 2
        fi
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
