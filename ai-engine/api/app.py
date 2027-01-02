"""
FastAPI service exposing the AI scheduling engine over HTTP.
"""

import hmac
import json
import os
import re
import sys
from collections.abc import Mapping
from pathlib import Path

sys.path.append(str(Path(__file__).resolve().parent.parent / "solver"))

import psycopg2
import psycopg2.extras
from fastapi import Depends, FastAPI, Header, HTTPException
from fastapi.responses import JSONResponse
from pydantic import BaseModel
from dotenv import load_dotenv
from scheduler import generate_schedule
from time_slots import hhmm_to_minutes

try:
    from .batch_generation import run_batch_generation
except ImportError:
    from batch_generation import run_batch_generation

# Load .env from the ai-engine root without overriding explicit process env vars
load_dotenv(Path(__file__).resolve().parent.parent / ".env", override=False)

app = FastAPI(title="Faculty Scheduling AI Engine")

# Databases that Track A fail-closed resolution unconditionally refuses.
FORBIDDEN_DATABASES = frozenset({
    "scheduling_system",
    "scheduling_system_test_disposable_20261019",
    "scheduling_system_test_disposable_20261017",
    "scheduling_system_test_disposable_20261018",
    "it_faculty_sched_integ05_test",
    "its_migration_rehearsal_20261014",
    "itfss_demo_20261228",
    "laravel",
    "postgres",
    "template0",
    "template1",
})

# Administrative/superuser role names refused as runtime database accounts.
FORBIDDEN_ROLES = frozenset({
    "postgres",
    "root",
    "supabase_admin",
    "rdsadmin",
})

_TRUE_VALUES = frozenset({"1", "true", "yes", "on"})
_FALSE_VALUES = frozenset({"0", "false", "no", "off"})
_ALLOWED_SSLMODES = frozenset({"disable", "allow", "prefer", "require", "verify-ca", "verify-full"})
_PHP_TRIM_CHARS = "\x00\t\n\x0b\r "
_PHP_HOST_FORBIDDEN_CHAR_RE = re.compile(r"[\s\x00-\x1f\x7f]", re.ASCII)
_WINDOWS_DRIVE_HOST_RE = re.compile(r"^[A-Za-z]:(?!:)")
_LOOPBACK_IPV4_RE = re.compile(
    r"^127\.(0|[1-9][0-9]{0,2})\.(0|[1-9][0-9]{0,2})\.(0|[1-9][0-9]{0,2})\Z",
    re.ASCII,
)


def _assert_tcp_network_host(host: str) -> None:
    """Reject Unix-socket, empty-entry, and path-like DB_HOST values when full TLS applies (F6)."""
    trimmed = host.strip(_PHP_TRIM_CHARS)
    if not trimmed:
        raise DatabaseConfigError(
            "DB_HOST is set but empty; configure a valid TCP host."
        )
    for segment in trimmed.split(","):
        part = segment.strip(_PHP_TRIM_CHARS)
        if not part:
            raise DatabaseConfigError("PostgreSQL TLS policy rejects empty host entries in DB_HOST.")
        if (
            part.startswith(("/", "@", "\\"))
            or "/" in part
            or "\\" in part
            or _WINDOWS_DRIVE_HOST_RE.match(part)
            or _PHP_HOST_FORBIDDEN_CHAR_RE.search(part) is not None
        ):
            raise DatabaseConfigError(
                "PostgreSQL TLS policy rejects Unix-socket and path-like DB_HOST values; configure a TCP hostname or IP address."
            )

LIVE_IDENTITY_SQL = (
    "SELECT current_database() AS db, current_user AS usr, "
    "(SELECT rolsuper FROM pg_roles WHERE rolname = current_user) AS is_superuser"
)


class DatabaseConfigError(RuntimeError):
    """Raised when AI engine DB configuration or live identity verification fails closed."""


def _is_demo_mode(env: Mapping[str, str]) -> bool:
    raw = (env.get("ITFSS_DEMO_MODE") or "").strip().lower()
    if raw == "":
        return False
    if raw in _TRUE_VALUES:
        return True
    if raw in _FALSE_VALUES:
        return False
    raise DatabaseConfigError("ITFSS_DEMO_MODE must be a valid boolean value.")


_RELAXED_TLS_ENVIRONMENTS = frozenset({"local", "testing"})


def _is_loopback_host(host: str) -> bool:
    """
    Return True iff a single host entry is a canonical loopback literal
    matching `PostgresTlsPolicy::isLoopbackHost()`:
    - `localhost` (case-insensitive, exact)
    - strict four-octet IPv4 literal in `127.0.0.0/8` (decimal octets 0-255, no leading zeros)
    - exact `::1` or `[::1]`

    Performs no DNS resolution or network calls.
    """
    if _PHP_HOST_FORBIDDEN_CHAR_RE.search(host) is not None:
        return False

    lower = host.lower()
    if lower in ("localhost", "::1", "[::1]"):
        return True

    match = _LOOPBACK_IPV4_RE.fullmatch(host)
    if match is not None:
        return all(int(octet) <= 255 for octet in match.groups())

    return False


def _is_loopback_host_list(host: str) -> bool:
    """
    Return True iff every comma-separated entry in `host` is a canonical
    loopback literal, mirroring `PostgresTlsPolicy::isLoopbackHostList()`.
    """
    trimmed = host.strip(_PHP_TRIM_CHARS)
    if not trimmed:
        return False

    for segment in trimmed.split(","):
        part = segment.strip(_PHP_TRIM_CHARS)
        if not part or not _is_loopback_host(part):
            return False

    return True


def _requires_full_tls(source: Mapping[str, str], host: str) -> bool:
    """
    Fail-closed policy for PostgreSQL TLS enforcement (F-1).

    Relaxed PostgreSQL TLS is permitted ONLY when ALL conditions hold:
    1. Effective environment is explicitly `local` or `testing` (trimmed,
       case-insensitive), with no conflict between `APP_ENV` and
       `AI_ENGINE_ENV` and no explicitly empty variable falling through to
       the other variable.
    2. No non-empty `DB_URL` or `DATABASE_URL` override is present.
    3. Every comma-separated entry in the effective `DB_HOST` is an
       unambiguous loopback literal (`_is_loopback_host_list(host)`).

    All other configurations enforce full PostgreSQL TLS (`verify-full`,
    readable `DB_SSLROOTCERT`, TCP host validation, and URL override rejection).
    """
    has_app_env = "APP_ENV" in source and source["APP_ENV"] is not None
    has_ai_env = "AI_ENGINE_ENV" in source and source["AI_ENGINE_ENV"] is not None
    app_env = (source.get("APP_ENV") or "").strip().lower()
    ai_env = (source.get("AI_ENGINE_ENV") or "").strip().lower()

    if app_env and ai_env and app_env != ai_env:
        raise DatabaseConfigError(
            "Conflicting APP_ENV and AI_ENGINE_ENV values; configure a single consistent environment."
        )

    if (has_app_env and not app_env) or (has_ai_env and not ai_env):
        return True

    effective_env = app_env or ai_env
    if effective_env not in _RELAXED_TLS_ENVIRONMENTS:
        return True

    db_url = (source.get("DB_URL") or "").strip()
    database_url = (source.get("DATABASE_URL") or "").strip()
    if db_url or database_url:
        return True

    return not _is_loopback_host_list(host)


def resolve_db_config(env: Mapping[str, str] | None = None) -> dict[str, str]:
    """
    Resolve and validate PostgreSQL connection parameters fail-closed.

    Never falls back to `scheduling_system` or `postgres`. Refuses forbidden,
    default, or inconsistent database/role configuration before opening any
    socket, enforces explicit `AI_ENGINE_EXPECTED_DB` /
    `AI_ENGINE_EXPECTED_USER` in demo mode, and requires full PostgreSQL TLS
    (`verify-full` + readable CA) unless the environment is explicitly
    `local`/`testing`, `DB_HOST` is strictly loopback, and no URL override is set.
    """
    source = os.environ if env is None else env
    demo_mode = _is_demo_mode(source)

    if "DB_HOST" in source and source["DB_HOST"] is not None:
        host = source["DB_HOST"].strip(_PHP_TRIM_CHARS)
    else:
        host = "127.0.0.1"
    port = (source.get("DB_PORT") or "5432").strip()
    dbname = (source.get("DB_DATABASE") or "").strip()
    user = (source.get("DB_USERNAME") or "").strip()
    password = source.get("DB_PASSWORD") or ""

    requires_full_tls = _requires_full_tls(source, host)

    db_url = (source.get("DB_URL") or "").strip()
    database_url = (source.get("DATABASE_URL") or "").strip()
    if (demo_mode or requires_full_tls) and (db_url or database_url):
        raise DatabaseConfigError(
            "PostgreSQL TLS policy rejects DB_URL and DATABASE_URL overrides; configure discrete DB_* variables."
        )

    if not host:
        raise DatabaseConfigError(
            "DB_HOST is set but empty; configure a valid TCP host."
        )
    try:
        port_num = int(port)
    except ValueError as exc:
        raise DatabaseConfigError("DB_PORT must be a valid TCP port integer.") from exc
    if not (1 <= port_num <= 65535):
        raise DatabaseConfigError("DB_PORT must be between 1 and 65535.")

    if not dbname:
        raise DatabaseConfigError(
            "DB_DATABASE must be explicitly configured; silent default fallback is disabled."
        )
    if dbname.lower() in FORBIDDEN_DATABASES:
        raise DatabaseConfigError(
            "Configured DB_DATABASE targets a forbidden or reserved database and is refused."
        )

    if not user:
        raise DatabaseConfigError(
            "DB_USERNAME must be explicitly configured; silent superuser fallback is disabled."
        )
    if user.lower() in FORBIDDEN_ROLES:
        raise DatabaseConfigError(
            "Configured DB_USERNAME uses a disallowed administrative/superuser role name."
        )

    expected_db = (source.get("AI_ENGINE_EXPECTED_DB") or "").strip()
    expected_user = (source.get("AI_ENGINE_EXPECTED_USER") or "").strip()

    if demo_mode:
        if not expected_db or not expected_user:
            raise DatabaseConfigError(
                "AI_ENGINE_EXPECTED_DB and AI_ENGINE_EXPECTED_USER are required in Track A demo mode."
            )

    if expected_db:
        if expected_db.lower() in FORBIDDEN_DATABASES:
            raise DatabaseConfigError(
                "AI_ENGINE_EXPECTED_DB targets a forbidden or reserved database."
            )
        if dbname != expected_db:
            raise DatabaseConfigError(
                "Configured DB_DATABASE does not match AI_ENGINE_EXPECTED_DB."
            )

    if expected_user:
        if expected_user.lower() in FORBIDDEN_ROLES:
            raise DatabaseConfigError(
                "AI_ENGINE_EXPECTED_USER uses a disallowed administrative/superuser role name."
            )
        if user != expected_user:
            raise DatabaseConfigError(
                "Configured DB_USERNAME does not match AI_ENGINE_EXPECTED_USER."
            )

    sslmode = (source.get("DB_SSLMODE") or "").strip().lower()
    sslrootcert = (source.get("DB_SSLROOTCERT") or "").strip()

    if requires_full_tls:
        _assert_tcp_network_host(host)
        if sslmode != "verify-full":
            raise DatabaseConfigError(
                "PostgreSQL TLS policy requires DB_SSLMODE=verify-full for this connection target; weaker or unset TLS modes are refused."
            )
        if not sslrootcert:
            raise DatabaseConfigError(
                "PostgreSQL TLS policy requires a non-empty DB_SSLROOTCERT path to a trusted CA certificate."
            )
        if not os.path.isfile(sslrootcert) or not os.access(sslrootcert, os.R_OK):
            raise DatabaseConfigError(
                "PostgreSQL TLS policy requires DB_SSLROOTCERT to point to an existing, readable CA certificate file."
            )
    elif sslmode and sslmode not in _ALLOWED_SSLMODES:
        raise DatabaseConfigError("DB_SSLMODE must be a valid libpq sslmode value.")

    cfg = {
        "host": host,
        "port": str(port_num),
        "dbname": dbname,
        "user": user,
        "password": password,
    }
    if sslmode:
        cfg["sslmode"] = sslmode
    if sslrootcert:
        cfg["sslrootcert"] = sslrootcert

    return cfg


def _normalize_pg_bool(value) -> bool | None:
    if isinstance(value, bool):
        return value
    if isinstance(value, int):
        return value != 0
    if isinstance(value, str):
        lowered = value.strip().lower()
        if lowered in ("t", "true", "1", "yes", "on"):
            return True
        if lowered in ("f", "false", "0", "no", "off"):
            return False
    return None


def verify_live_connection_identity(conn, expected_db: str, expected_user: str) -> None:
    """
    Verify live PostgreSQL `current_database()`, `current_user`, and
    non-superuser status immediately after connecting.
    """
    cur = conn.cursor()
    try:
        cur.execute(LIVE_IDENTITY_SQL)
        row = cur.fetchone()
    finally:
        cur.close()

    if not row:
        raise DatabaseConfigError("Live PostgreSQL identity verification returned no result.")

    live_db = (row.get("db") if isinstance(row, Mapping) else row[0]) or ""
    live_user = (row.get("usr") if isinstance(row, Mapping) else row[1]) or ""
    raw_super = row.get("is_superuser") if isinstance(row, Mapping) else row[2]
    is_superuser = _normalize_pg_bool(raw_super)

    if str(live_db).strip() != expected_db or str(live_db).strip().lower() in FORBIDDEN_DATABASES:
        raise DatabaseConfigError(
            "Live PostgreSQL current_database() failed target verification."
        )

    if str(live_user).strip() != expected_user or str(live_user).strip().lower() in FORBIDDEN_ROLES:
        raise DatabaseConfigError(
            "Live PostgreSQL current_user failed runtime-role verification."
        )

    if is_superuser is not False:
        raise DatabaseConfigError(
            "Live PostgreSQL runtime role must be a verified non-superuser role."
        )


def get_connection():
    cfg = resolve_db_config()
    conn = psycopg2.connect(**cfg, cursor_factory=psycopg2.extras.RealDictCursor)
    try:
        verify_live_connection_identity(conn, cfg["dbname"], cfg["user"])
    except Exception:
        try:
            conn.close()
        finally:
            pass
        raise
    return conn


def parse_minutes(time_value):
    """
    Minutes since midnight from a TIME column or a string.

    This replaced `parse_hour()`, which returned `int(value.split(":")[0])` and so
    silently dropped the minutes: a section window of 07:30-20:30 became
    07:00-20:00 before the solver saw it. Keeping the minutes is what makes a
    7:30 AM start and an 8:30 PM end possible at all.
    """
    return hhmm_to_minutes(time_value)


def parse_preferred_days(days_value):
    """Safely parse preferred_days from JSON string or list."""
    if days_value is None:
        return [1, 2, 3, 4, 5]
    if isinstance(days_value, list):
        return days_value
    if isinstance(days_value, str):
        try:
            return json.loads(days_value)
        except json.JSONDecodeError:
            return [1, 2, 3, 4, 5]
    return [1, 2, 3, 4, 5]


def read_lunch_settings(cur):
    """
    The midday break from the `settings` table, as a dict the solver understands.

    Missing rows fall back to the documented 12:00-1:00 PM break. A break that
    fails to parse is reported as disabled rather than raising, so a bad settings
    row can never make every section unschedulable.
    """
    defaults = {"enabled": True, "start": "12:00", "end": "13:00"}
    try:
        cur.execute("SELECT key, value FROM settings WHERE key IN ('lunch_start', 'lunch_end', 'lunch_enabled')")
        stored = {row["key"]: row["value"] for row in cur.fetchall()}
    except psycopg2.Error:
        # The settings table may not exist yet (pre-migration database); the
        # default break is still the intended behaviour.
        return defaults

    start = stored.get("lunch_start", defaults["start"])
    end = stored.get("lunch_end", defaults["end"])
    enabled = str(stored.get("lunch_enabled", "true")).strip().lower() not in ("false", "0", "no", "off", "")

    if hhmm_to_minutes(end) <= hhmm_to_minutes(start):
        return {"enabled": False, "start": start, "end": end}

    return {"enabled": enabled, "start": start, "end": end}


@app.get("/health")
def health():
    """
    Liveness: is this process up, and can it open a database connection at all.

    Deliberately independent of schema compatibility. A liveness probe must not
    fail because a migration has not run yet, or the orchestrator would restart a
    perfectly healthy process forever — use /ready to gate traffic instead.
    """
    try:
        conn = get_connection()
        conn.close()
        return {"status": "ok", "database": "connected"}
    except Exception:
        # The exception is deliberately not repeated. A psycopg2 connection error
        # can carry the host, port, user and database from the connection string,
        # and this endpoint is unauthenticated.
        return {"status": "error", "database": "unavailable"}


# --- Readiness ----------------------------------------------------------------
# The table and columns the department ownership rule reads. Readiness means all
# of them exist, not merely that a connection could be opened: the generation
# query LEFT JOINs `departments` and selects `department_id` from both tables, so
# a database without them cannot serve a single request.

REQUIRED_DEPARTMENT_SCHEMA = (
    ("subjects", "department_id"),
    ("subjects", "classification"),
    ("sections", "department_id"),
)

# Tables the ownership rule reads, alongside the columns above.
REQUIRED_DEPARTMENT_TABLES = (
    "departments",
    "subject_department_access",
)

DEPARTMENT_SCHEMA_QUERY = (
    "SELECT table_name, column_name "
    "FROM information_schema.columns "
    "WHERE table_schema = 'public' "
    "AND ("
    "(table_name = 'subjects' "
    "AND column_name IN ('department_id', 'classification')) "
    "OR (table_name = 'sections' AND column_name = 'department_id')"
    ")"
)


def missing_department_schema(cur):
    """
    Which parts of the department schema are absent, as readable items.

    Read-only: one existence probe per table plus one metadata query, no table
    data. `to_regclass` answers whether a table exists without raising when it
    does not, so a pre-migration database reports cleanly instead of erroring.
    """
    missing = []

    for table in REQUIRED_DEPARTMENT_TABLES:
        cur.execute(f"SELECT to_regclass('public.{table}') AS relation")
        row = cur.fetchone()
        if not row or row.get("relation") is None:
            missing.append(f"{table} table")

    cur.execute(DEPARTMENT_SCHEMA_QUERY)
    present = {(r["table_name"], r["column_name"]) for r in cur.fetchall()}

    for table, column in REQUIRED_DEPARTMENT_SCHEMA:
        if (table, column) not in present:
            missing.append(f"{table}.{column} column")

    return missing


def ownership_is_seeded(cur):
    """
    Whether the reviewed ownership data is actually present: at least one
    department, and at least one subject carrying a review outcome.

    Departments alone are not enough any more. A database with departments but no
    classified subject has nothing to schedule — every subject is `unclassified`,
    which the guard refuses — so advertising readiness would promise a service the
    engine cannot provide. This is the state a half-finished activation leaves
    behind, and it is the one the seeder exists to clear.
    """
    cur.execute("SELECT count(*) AS total FROM departments")
    row = cur.fetchone()
    if not row or not row["total"]:
        return False

    cur.execute(
        "SELECT count(*) AS total FROM subjects "
        "WHERE classification IN ('major', 'minor')"
    )
    row = cur.fetchone()
    return bool(row and row["total"])


@app.get("/ready")
def ready():
    """
    Readiness: can this engine serve generation against this database?

    200 only when a connection opens, the department schema is applied, and
    ownership has been seeded. Otherwise 503, so an orchestrator holds traffic
    back rather than handing the engine a database it cannot honour.

    Nothing here reveals credentials, connection strings or SQL: no exception text
    is ever returned, and this endpoint is unauthenticated. The items reported as
    missing are table and column names, which are what makes the response
    actionable.
    """
    try:
        conn = get_connection()
    except Exception:
        return JSONResponse(
            status_code=503,
            content={
                "status": "not_ready",
                "reason": "database_unavailable",
                "detail": "Could not open a database connection.",
            },
        )

    try:
        cur = conn.cursor()

        missing = missing_department_schema(cur)
        if missing:
            return JSONResponse(
                status_code=503,
                content={
                    "status": "not_ready",
                    "reason": "schema_incompatible",
                    "detail": "The department schema is not applied to this database.",
                    "missing": missing,
                },
            )

        if not ownership_is_seeded(cur):
            return JSONResponse(
                status_code=503,
                content={
                    "status": "not_ready",
                    "reason": "ownership_not_seeded",
                    "detail": (
                        "No subject has a review outcome yet, so every subject is "
                        "unclassified and generation would be refused for all of "
                        "them."
                    ),
                },
            )

        return {
            "status": "ready",
            "schema": "department_ownership",
        }
    except psycopg2.Error:
        # A database failure is a readiness failure. Its text can name tables,
        # columns, parameters or the connection, so report the fact, not the
        # message.
        return JSONResponse(
            status_code=503,
            content={
                "status": "not_ready",
                "reason": "database_error",
                "detail": "The database could not be inspected for readiness.",
            },
        )
    finally:
        conn.close()


def require_engine_auth(authorization: str | None = Header(default=None)) -> None:
    """
    Enforce shared-secret Bearer authentication on generation endpoints.

    Fails closed with 503 if AI_ENGINE_AUTH_TOKEN is unset, empty, or
    whitespace-only, without disclosing whether any supplied credential was
    valid. Rejects missing, non-Bearer, or mismatched tokens with 401 and a
    Bearer challenge using constant-time comparison.
    """
    expected = (os.getenv("AI_ENGINE_AUTH_TOKEN") or "").strip()
    if not expected:
        raise HTTPException(
            status_code=503,
            detail="AI engine authentication is not configured.",
        )

    if not authorization:
        raise HTTPException(
            status_code=401,
            detail="Missing authentication credentials.",
            headers={"WWW-Authenticate": "Bearer"},
        )

    scheme, _, token = authorization.partition(" ")
    if scheme.lower() != "bearer" or not token or not hmac.compare_digest(token, expected):
        raise HTTPException(
            status_code=401,
            detail="Invalid authentication credentials.",
            headers={"WWW-Authenticate": "Bearer"},
        )


@app.post("/generate-schedule/{section_id}", dependencies=[Depends(require_engine_auth)])
def generate_schedule_for_section(section_id: int):
    try:
        conn = get_connection()
        cur = conn.cursor()

        # --- Section ---
        cur.execute(
            "SELECT s.id, s.name, s.preferred_days, s.preferred_start_time, s.preferred_end_time, "
            "s.student_count, s.department_id, d.name AS department_name, "
            "s.academic_year, s.semester_name "
            "FROM sections s "
            "LEFT JOIN departments d ON d.id = s.department_id "
            "WHERE s.id = %s",
            (section_id,),
        )
        section_row = cur.fetchone()
        if not section_row:
            raise HTTPException(status_code=404, detail=f"Section {section_id} not found.")

        # The term scopes every cross-section constraint below: a schedule for a
        # different academic year or semester belongs to a different timetable
        # and must not constrain this one.
        academic_year = section_row["academic_year"]
        semester_name = section_row["semester_name"]

        section = {
            "id": section_row["id"],
            "name": section_row["name"],
            "preferred_days": parse_preferred_days(section_row["preferred_days"]),
            "preferred_start_minutes": parse_minutes(section_row["preferred_start_time"]),
            "preferred_end_minutes": parse_minutes(section_row["preferred_end_time"]),
            "student_count": section_row.get("student_count", 30),
            # Which department owns this section: a major subject may only be
            # placed here when it belongs to the same one (see the ownership
            # guard below). Null means the section may take shared subjects only.
            "department_id": section_row.get("department_id"),
            # The section's own department by name, so an ownership rejection can
            # name both sides rather than only the subject's owner.
            "department_name": section_row.get("department_name"),
            # A fixed midday break keeps 12:00-1:00 PM clear. Read per request so
            # changing it in Settings takes effect on the next generation.
            "lunch": read_lunch_settings(cur),
        }

        # --- Subjects assigned to this section ---
        cur.execute(
            """
            SELECT s.id, s.code, s.lecture_hours, s.lab_hours, s.lab_room_type,
                   s.classification, s.department_id, d.name AS department_name
            FROM subjects s
            JOIN section_subjects ss ON ss.subject_id = s.id
            LEFT JOIN departments d ON d.id = s.department_id
            WHERE ss.section_id = %s
            """,
            (section_id,),
        )
        subjects = [dict(row) for row in cur.fetchall()]
        if not subjects:
            raise HTTPException(
                status_code=400, detail=f"Section {section_id} has no subjects assigned."
            )

        subject_ids = [s["id"] for s in subjects]

        # --- Department authorization ---
        # Which departments may schedule which subject is held in
        # subject_department_access: for a major, its owner plus any department the
        # curriculum grants it to (ELEC201, owned by Electronics, is granted to
        # BIT). A minor needs no rows — being open to everyone is its
        # classification.
        cur.execute(
            "SELECT subject_id, department_id FROM subject_department_access "
            "WHERE subject_id = ANY(%s)",
            (subject_ids,),
        )
        authorized_departments = {}
        for row in cur.fetchall():
            authorized_departments.setdefault(row["subject_id"], set()).add(
                int(row["department_id"])
            )

        # --- Department ownership ---
        # A minor is schedulable anywhere. A major is schedulable only where a
        # department is authorized for it, so it must have an owner and an access
        # row for the section's department. Anything unclassified — including a
        # row from a database that predates the classification column — is
        # schedulable nowhere.
        #
        # The backend refuses such a run before it ever reaches us, so this is the
        # second line of defence, for a direct engine call: it fails loudly rather
        # than quietly dropping a subject, which would hand back a schedule that
        # is missing its classes.
        for candidate in subjects:
            classification = candidate.get("classification") or "unclassified"

            if classification == "minor":
                continue

            section_department_id = section.get("department_id")

            if classification != "major":
                raise HTTPException(
                    status_code=422,
                    detail=(
                        f"{candidate['code']} has not been classified yet, so it cannot "
                        "be scheduled. Classify it as a major (with its owning "
                        "department) or as a minor / shared subject first."
                    ),
                )

            owner = candidate.get("department_id")

            if owner is not None and section_department_id is not None:
                authorized = authorized_departments.get(candidate["id"], set())
                if int(section_department_id) in authorized:
                    continue

            # The names come from the LEFT JOIN, so they are absent whenever the
            # department row cannot be resolved — an unseeded table, or an
            # ownership id whose row has gone. The id is then the honest label;
            # `owner` is read from subjects.department_id, not from the join, so a
            # missing name never turns a major into a shared subject.
            if owner is None:
                owner_label = "no department (the major has no owner)"
            else:
                owner_label = candidate.get("department_name") or f"department #{owner}"

            if section_department_id is None:
                # A section with no department of its own cannot claim anyone's
                # major: only minor subjects are open to it.
                target = f"section {section['name']}, which has no department"
            else:
                section_label = (
                    section.get("department_name")
                    or f"department #{section_department_id}"
                )
                target = f"section {section['name']} ({section_label})"

            raise HTTPException(
                status_code=422,
                detail=(
                    f"{candidate['code']} is a major subject of {owner_label} "
                    f"and cannot be scheduled for {target}."
                ),
            )

        # --- Faculty who can teach any of these subjects ---
        cur.execute(
            """
            SELECT DISTINCT f.id, f.name
            FROM faculties f
            JOIN faculty_subjects fs ON fs.faculty_id = f.id
            WHERE fs.subject_id = ANY(%s)
              AND f.is_active = true
              AND f.name IS NOT NULL
            """,
            (subject_ids,),
        )
        faculty_rows = [dict(row) for row in cur.fetchall()]

        faculty = []
        for f in faculty_rows:
            cur.execute(
                "SELECT subject_id FROM faculty_subjects WHERE faculty_id = %s",
                (f["id"],),
            )
            can_teach = [r["subject_id"] for r in cur.fetchall()]

            # Declared availability: the days AND the hour windows behind them.
            # The API's session validator (ScheduleSessionController) requires a
            # session to fit inside one declared window on its day, so the solver
            # has to work from the same windows, not just the day list.
            cur.execute(
                "SELECT day_of_week, start_time, end_time "
                "FROM faculty_availabilities WHERE faculty_id = %s",
                (f["id"],),
            )
            availability_rows = cur.fetchall()

            available_windows = []
            for row in availability_rows:
                if row["start_time"] is None or row["end_time"] is None:
                    continue
                window_start = parse_minutes(row["start_time"])
                window_end = parse_minutes(row["end_time"])
                if window_end <= window_start:
                    continue
                available_windows.append({
                    "day_of_week": row["day_of_week"],
                    "start_minutes": window_start,
                    "end_minutes": window_end,
                })

            # Only a faculty with no declared availability at all falls back to
            # the section's days — the same condition the validator uses.
            if availability_rows:
                available_days = sorted(
                    {w["day_of_week"] for w in available_windows}
                )
            else:
                available_windows = []
                available_days = section["preferred_days"]

            cur.execute(
                "SELECT max_teaching_load FROM faculties WHERE id = %s", (f["id"],)
            )
            max_load_row = cur.fetchone()
            raw_max_load = max_load_row["max_teaching_load"] if max_load_row else None
            max_teaching_load = float(raw_max_load) if raw_max_load is not None else None

            # Hours already committed by OTHER sections in the same term. Drafts
            # are included: a sibling's draft is a live booking while it is being
            # planned, so this section must not be handed the same faculty hours
            # that another draft (or an approved/published schedule) already
            # holds. The target section is always excluded, so its own previous
            # draft never constrains its regeneration.
            cur.execute(
                """
                SELECT COALESCE(SUM(
                    EXTRACT(EPOCH FROM (ss.end_time - ss.start_time)) / 3600
                ), 0) AS total_hours
                FROM schedule_sessions ss
                JOIN schedules sch ON sch.id = ss.schedule_id
                JOIN sections sec ON sec.id = sch.section_id
                WHERE ss.faculty_id = %s
                  AND sch.section_id != %s
                  AND sch.status IN ('draft', 'approved', 'published')
                  AND sec.academic_year = %s
                  AND sec.semester_name = %s
                """,
                (f["id"], section_id, academic_year, semester_name),
            )
            total_hours_result = cur.fetchone()
            existing_load_hours = float(total_hours_result["total_hours"] or 0)

            faculty.append(
                {
                    "id": f["id"],
                    "name": f["name"],
                    "can_teach_subject_ids": can_teach,
                    "available_days": available_days,
                    "available_windows": available_windows,
                    "max_teaching_load": max_teaching_load,
                    "existing_load_hours": existing_load_hours,
                }
            )

        if not faculty:
            raise HTTPException(
                status_code=400,
                detail="No faculty found who can teach any subject in this section.",
            )

        # --- Rooms ---
        cur.execute(
            "SELECT id, name, type, capacity FROM rooms WHERE status = 'available'"
        )
        rooms = [dict(row) for row in cur.fetchall()]
        if not rooms:
            raise HTTPException(status_code=400, detail="No available rooms found.")

        # --- Existing sessions from OTHER sections in the SAME term ---
        # Drafts count: two sections planned in one sitting are both still
        # drafts, so excluding them let the engine hand the same faculty member
        # or room to both, and the clash only surfaced at publish time. Approved
        # and published schedules stay included, and the target section is
        # excluded so regenerating it is not blocked by its own old draft.
        cur.execute(
            """
            SELECT ss.day_of_week,
                   to_char(ss.start_time, 'HH24:MI') AS start_time,
                   to_char(ss.end_time, 'HH24:MI') AS end_time,
                   ss.faculty_id, ss.room_id
            FROM schedule_sessions ss
            JOIN schedules sch ON sch.id = ss.schedule_id
            JOIN sections sec ON sec.id = sch.section_id
            WHERE sch.section_id != %s
              AND sch.status IN ('draft', 'approved', 'published')
              AND sec.academic_year = %s
              AND sec.semester_name = %s
            """,
            (section_id, academic_year, semester_name),
        )
        # Map the columns onto the solver's contract here rather than passing the
        # raw rows through: the query returns wall-clock strings, while the solver
        # needs `start_minutes`/`end_minutes`. Passing the rows verbatim silently
        # produced `None` times, which CP-SAT rejects with a TypeError.
        existing_sessions = []
        for row in cur.fetchall():
            existing_sessions.append({
                "day_of_week": row["day_of_week"],
                "start_minutes": parse_minutes(row["start_time"]),
                "end_minutes": parse_minutes(row["end_time"]),
                "faculty_id": row["faculty_id"],
                "room_id": row["room_id"],
            })

        cur.close()
        conn.close()

        # --- Run the solver ---
        result = generate_schedule(
            section, subjects, faculty, rooms, existing_sessions
        )
        return result

    except DatabaseConfigError:
        raise HTTPException(
            status_code=503,
            detail="AI engine database configuration failed safety verification.",
        )
    except psycopg2.Error as e:
        sys.stderr.write(
            f"DATABASE ERROR in generate_schedule_for_section(section_id={section_id}): {type(e).__name__}\n"
        )
        raise HTTPException(status_code=500, detail="Database error during schedule generation.")
    except HTTPException:
        raise
    except Exception as e:
        import traceback
        frames = ", ".join(
            f"{Path(frame.filename).name}:{frame.lineno} in {frame.name}"
            for frame in traceback.extract_tb(e.__traceback__)
        )
        sys.stderr.write(
            f"UNEXPECTED ERROR in generate_schedule_for_section(section_id={section_id}): "
            f"{type(e).__name__} ({frames})\n"
        )
        raise HTTPException(
            status_code=500,
            detail=f"Unexpected error during schedule generation: {type(e).__name__}",
        )


class BatchScheduleRequest(BaseModel):
    academic_year: str
    semester_name: str


@app.post("/generate-schedule-batch", dependencies=[Depends(require_engine_auth)])
def generate_schedule_batch(payload: BatchScheduleRequest):
    academic_year = payload.academic_year.strip()
    semester_name = payload.semester_name.strip()

    if not academic_year or not semester_name:
        raise HTTPException(
            status_code=422,
            detail="Both academic_year and semester_name are required.",
        )

    conn = None
    cur = None
    try:
        conn = get_connection()
        cur = conn.cursor()
        return run_batch_generation(
            cur,
            academic_year,
            semester_name,
            parse_minutes_fn=parse_minutes,
            parse_preferred_days_fn=parse_preferred_days,
            read_lunch_settings_fn=read_lunch_settings,
            solver_fn=generate_schedule,
        )
    except DatabaseConfigError:
        raise HTTPException(
            status_code=503,
            detail="AI engine database configuration failed safety verification.",
        )
    except psycopg2.Error:
        raise HTTPException(status_code=500, detail="Database error during batch generation.")
    except HTTPException:
        raise
    except Exception as exc:
        raise HTTPException(
            status_code=500,
            detail=f"Unexpected batch error: {type(exc).__name__}",
        )
    finally:
        if cur is not None:
            cur.close()
        if conn is not None:
            conn.close()
