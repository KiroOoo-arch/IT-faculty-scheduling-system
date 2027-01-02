# Deployment Guide & Remaining Work

## AI-Assisted Student-Centered Constraint-Based Faculty, Classroom, and Laboratory Scheduling System

*Status: **Milestones 2–3 stabilization and Milestone 4.1 remediation changes (demo DB guard live host/port verification, H-2 production PostgreSQL `verify-full` TLS enforcement across Laravel/AI Engine/Compose, PHPUnit config cleanup, CI/Docker PHP 8.4 alignment, H-1 fail-closed role provisioning, and H-3 `/up` readiness) are prepared in the local working tree on `release/itfss-production-hardening-20261231` (base `79f7ba5dec79e244989e3cffdff6585df24fe949`). Historical pre-remediation local suites passed on PHP 8.5.8; post-remediation focused tests, GitHub Actions CI (`ci.yml`), fresh Playwright E2E (`e2e-playwright.yml`), and Milestones 4–7 remain pending separate owner authorization.*** All live runtime validation, staging drills, secret provisioning, TLS certificates, migrations, and go-live require separate owner authorization.

Companion docs: `Implementation_Status.md`, `System-Architecture.md`, `Data-Privacy-and-Security.md`.

---

## 0. Verified Baseline & Status

| Check | Status | Evidence |
|---|---|---|
| Track A BIT/ELEC demo & scheduling acceptance | Accepted | Baseline `846501135678d88ad04636c7bef8a6aa537dced3` |
| MFA integration & QR SVG XML-declaration fix (ancestor commit only) | E2E Verified (ancestor only) | `635997aaee727fcabf60fe7392030844ceb4e45c` — Run `52915341107` (4/4 Playwright jobs passed: `auth-mfa`, `session-csrf`, `workspace-ui`, `recovery`). **Does not** verify release-candidate head `143d95205ab0055e815c1c956b265736c9b75c16`. |
| Main CI packaging validation (pre-hardening) | Passed on `main` | `847e26a074d19c4e8e2b94c2e18a74ba89a260ed` — Run `52898511915` (4/4 jobs passed: `Secret scan`, `Lint & build`, `Guard & gate self-tests`, `Container & Caddy validation`) |
| Release-candidate CI (incl. Milestone 2 hardening checks) | **Passed** | `143d95205ab0055e815c1c956b265736c9b75c16` — Run `52976153445` (completed, success; 4/4 jobs passed: `Secret scan`, `Guard & gate self-tests`, `Container & Caddy validation`, `Lint & build`). `Container & Caddy validation` covered Compose validation, image builds, engine key-permission checks, and Caddy syntax validation; it did **not** start live services or prove staging runtime behavior. |
| Full PostgreSQL 17 backend PHPUnit suite (`phpunit.xml`, incl. `HealthReadinessTest`, `TrustedProxyConfigTest`, `CorsOriginConfigTest`) | **Passed locally** (disposable PG 17) | `833` tests, `5,325` assertions, `0` failures, `0` errors, `0` skipped (`97.36s`, exit `0`; `sqlite-only` group cleanly excluded and covered by `phpunit.sqlite.xml`). Post-push GitHub Actions `backend-pgsql` job pending push. |
| Isolated PostgreSQL 17 E2E PHPUnit suite (`phpunit.isolated.xml`) | **Passed locally** (disposable PG 17) | `11` tests, `109` assertions, `0` failures, `0` errors, `0` skipped (`2.99s`, exit `0`); verifies `scheduling_system_testing_isolated` guard allowlist, unenrolled restricted-token `403`, and MFA challenge + TOTP verification flow. |
| Full isolated SQLite PHPUnit suite (`phpunit.sqlite.xml`) | **Passed locally** | `838` tests, `5,367` assertions, `0` failures, `0` errors, `0` skipped (`44.16s`, exit `0`), including all `10` `sqlite-only` tests (`7` in `SectionSubjectMigrationLifecycleTest`, `2` in `SectionSubjectUniquenessTest`, `1` in `StatefulCsrfFlowTest`). Post-push GitHub Actions `backend-sqlite` job pending push. |
| Full Python OR-Tools AI Engine test suite (`ai-engine/tests`, 14 modules) | **Passed locally** | `308` tests, `0` failures, `0` errors, `0` skipped (`442.05s`, exit `0`). Post-push GitHub Actions `ai-engine` job pending push. |
| H-1 AI Engine PostgreSQL 17 least-privilege runtime verification | **Passed locally** (disposable PG 17) | Verified `01-provision-roles.sh` (fail-closed pre-tightening) + `tighten-engine-grants.sh`: `0` role memberships, `USAGE=t / CREATE=f`, `0` default ACLs, denied `SELECT` on `users`, `mfa_recovery_codes`, `sessions`, `personal_access_tokens`, denied `INSERT` on `departments`, allowed `SELECT` on all `12/12` scheduling tables. |
| H-3 Backend database readiness (`GET /up`) focused tests (`HealthReadinessTest`) | **Passed locally** | `4` tests, `22` assertions, `0` failures (`1.57s`, exit `0`): `200` on reachable DB, minimal `SELECT 1` probe, sanitized `503` on outage (incl. `SESSION_DRIVER=database`), zero credential/exception leakage. |
| Local frontend Node tests & Playwright test discovery | Passed locally | `50/50` frontend Node tests (`frontend/tests/*.test.mjs`, `0.51s`, exit `0`); `npx playwright test --list` discovered `16` tests across `6` files (`3.05s`, exit `0`). |
| Fresh Playwright E2E run (`e2e-playwright.yml`) on final release-candidate SHA | **Pending push** | `E2ePlaywrightSeeder` enforces CI-only guards (`CI=true`, `GITHUB_ACTIONS=true`); requires owner-authorized push and workflow dispatch. |
| 4-container Docker Compose runtime, TLS handshake & backup/restore drill | **Not executed** | Pending Milestone 5 (Staging rehearsal) |
| Production VPS provisioning, secrets, TLS, go-live smoke checks | **Not started** | Pending Milestone 6 (Production deployment) |

### 0.1 Test Suite Matrix & Driver-Specific Grouping Rationale

| PHPUnit Config | Target Database | Excluded Groups / Files | Rationale & Coverage |
|---|---|---|---|
| `backend/phpunit.xml` | PostgreSQL 17 (`scheduling_system_testing`, guarded by `DatabaseTargetGuard`; requires explicit runtime `ITFSS_DEMO_EXPECTED_HOST`/`ITFSS_DEMO_EXPECTED_PORT` for `BitElecDemoPlaceholderSeeder`) | `sqlite-only`, `IsolatedE2ETest.php` | Full PostgreSQL suite including PostgreSQL-specific `pgsql-only` tests (`DepartmentPreflightTest` `DROP TABLE ... CASCADE`, `ScheduleTimestampTimezoneTest` UTC session check) and `db-check-constraints` tests (`SubjectClassificationTest`). |
| `backend/phpunit.sqlite.xml` | SQLite `:memory:` (fail-closed `bootstrap.demo-sqlite.php`) | `pgsql-only`, `db-check-constraints`, `IsolatedE2ETest.php` | Full SQLite-compatible suite; executes all `10` `sqlite-only` tests: `7` manual schema/index lifecycle cases in `SectionSubjectMigrationLifecycleTest` (uses `sqlite_master` / `PRAGMA table_info`), `2` SQLite `BEFORE INSERT` trigger fault-injection 409/rollback cases in `SectionSubjectUniquenessTest`, and `1` SQLite isolation guard in `StatefulCsrfFlowTest`. |
| `backend/phpunit.isolated.xml` | PostgreSQL 17 (`scheduling_system_testing_isolated`, guarded by `DatabaseTargetGuard`) | Runs `IsolatedE2ETest.php` only | Isolated Laravel scheduling workflow + MFA challenge / restricted-token E2E integration tests inside rolled-back transactions. |
| `backend/phpunit.laravel-integration.xml` | PostgreSQL 17 (`scheduling_system_testing_isolated`, guarded by `DatabaseTargetGuard`) | `sqlite-only`, `IsolatedE2ETest.php`, `ScheduleTimestampTimezoneTest.php`, `SubjectClassificationTest.php` | Explicit auditable Feature test manifest for guarded PostgreSQL integration runs. |

### 0.2 PHP Runtime & Dependency Compatibility Matrix

- `backend/composer.json` declares `"php": "^8.3"` (`laravel/framework: ^13.8`, `phpunit/phpunit: ^12.5.12`).
- `backend/composer.lock` pins 16 Symfony 8 packages requiring **`php >= 8.4.1`** and upper-bounded packages (`nette/schema`, `nette/utils`, `dragonmantank/cron-expression`) supporting up through **PHP 8.5**. PHP 8.3 cannot install the locked dependency set; no locked package requires PHP 8.5 exclusively.
- **Supported locked range**: PHP `8.4.1+` and PHP `8.5.x`.
- **Aligned CI & Docker production runtime**: **PHP `8.4`** (`php:8.4-fpm-alpine` in `docker/backend/Dockerfile`, `php-version: '8.4'` in `.github/workflows/ci.yml` and `.github/workflows/e2e-playwright.yml`). Satisfies all `composer.lock` constraints (`>=8.4.1`, zero packages require PHP 8.5 exclusively) without dependency upgrades.
- **Local development note**: Prior local Stage 2 runs executed on host PHP `8.5.8`; PHP `8.4` runtime verification will be confirmed when GitHub Actions CI executes on the pushed SHA.

---

## 1. Architecture & Network Topology

Four-service Docker Compose stack (`docker-compose.yml`) across **three** networks:

| Service | Image / Build | Networks | Published Ports | Health Check |
|---|---|---|---|---|
| `db` | `postgres:17-alpine` | `itfss_backend` (`internal: true`) | None | `pg_isready -U "$$DB_API_USERNAME" -d "$$POSTGRES_DB"` |
| `engine` | `docker/ai-engine/Dockerfile` (`python:3.14-slim`, non-root `appuser`, `mem_limit: 2g`) | `itfss_backend` (`internal: true`) | None | CA-verified HTTPS `GET https://engine:8001/health` asserting JSON `status == "ok"` and `database == "connected"` |
| `api` | `docker/backend/Dockerfile` (`php:8.4-fpm-alpine`, non-root `www-data`) | `itfss_backend` + `itfss_ingress` | None | `cgi-fcgi` request to `api:9000` `GET /up` (`HealthController::show()`, executes `SELECT 1`) asserting non-4xx/5xx status and JSON `status == "ok"` + `database == "connected"` |
| `web` | `docker/frontend/Dockerfile` (`node:24-alpine` build + `caddy:2-alpine`) | `itfss_public` + `itfss_ingress` (static IP `${CADDY_INGRESS_IP:-172.30.10.2}`) | `80:80`, `443:443` | Loopback `wget --spider http://127.0.0.1:8080/healthz` |

### Scoped Trusted-Proxy Configuration
- `itfss_ingress` (`internal: true`, default subnet `172.30.10.0/29`) connects **only** `web` (static IP `172.30.10.2`) and `api`. Neither `db` nor `engine` joins `itfss_ingress`.
- `backend/config/trustedproxy.php` parses `TRUSTED_PROXIES` through `App\Support\TrustedProxyConfig::parse()`. Wildcards (`*`, `**`, `0.0.0.0/0`, `::/0`, `REMOTE_ADDR`) and empty/invalid entries fail closed (`InvalidArgumentException` in PHP and exit `2` in `docker/backend/entrypoint.sh`).
- `backend/bootstrap/app.php` trusts only `X-Forwarded-For`, `X-Forwarded-Host`, `X-Forwarded-Port`, and `X-Forwarded-Proto` from the configured proxy address(es) (reading `config('trustedproxy.proxies')`, which is `config:cache`-safe).
- When `TRUSTED_PROXIES` is unset/empty (direct local development), `proxies` resolves to `null`, leaving direct development unaffected.

---

## 2. Production PostgreSQL Four-Identity Model

`ai-engine/api/app.py` (`verify_live_connection_identity()`) refuses any PostgreSQL superuser session (`DatabaseConfigError`). The production stack therefore separates four distinct identities:

| Identity (Env Prefix) | Role Attributes | Privileges | Used By |
|---|---|---|---|
| Bootstrap (`DB_BOOTSTRAP_*`) | `initdb` role; after provisioning, password rotated to a discarded 256-bit random value and altered to `NOLOGIN NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS` *(note: PG 17 forbids removing `SUPERUSER` from OID 10 initdb bootstrap role)* | Provisioning only | `docker/postgres/01-provision-roles.sh` on empty volume only. **Never** passed to `api` or `engine`. |
| Migrator (`DB_MIGRATOR_*`) | `LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS` | Owns `DB_DATABASE` and schema `public`; `CONNECT, TEMP` on DB; `USAGE, CREATE` on `public` | Explicit operator-run `php artisan migrate --force` and `itfss-tighten-engine-grants.sh` only. **Never** passed to long-running `api` or `engine` containers. |
| API Runtime (`DB_API_*`) | `LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS` | `CONNECT` on DB; `USAGE` on `public`; `SELECT, INSERT, UPDATE, DELETE` on tables; `USAGE, SELECT, UPDATE` on sequences (incl. default privileges from migrator). **No DDL, no `TRUNCATE`, no ownership.** | Laravel `api` container and `db` `pg_isready` health check. |
| Engine Runtime (`DB_ENGINE_*`) | `LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS` | Provisioned **fail-closed** (`CONNECT` on DB + `USAGE` on `public` only; zero broad table or default `SELECT` grants). Mandatory post-migration `itfss-tighten-engine-grants.sh` grants `SELECT` **strictly on the 12 scheduling tables**: `settings`, `departments`, `subjects`, `sections`, `section_subjects`, `subject_department_access`, `faculties`, `faculty_subjects`, `faculty_availabilities`, `schedules`, `schedule_sessions`, `rooms`. **No write, DDL, or auth/MFA/session/token table access.** | Python `engine` container (also pinned via `AI_ENGINE_EXPECTED_DB` and `AI_ENGINE_EXPECTED_USER`). |

> **Empty-volume caveat**: PostgreSQL runs `/docker-entrypoint-initdb.d/01-provision-roles.sh` **only** when `itfss_pgdata` is empty (first cluster initialization). It does **not** run on an already-initialized volume, and it runs **no** migrations or seeders. For existing volumes, provision the roles explicitly before retiring bootstrap login.

Safe SQL construction: both `01-provision-roles.sh` and `tighten-engine-grants.sh` validate every identifier against `^[a-z_][a-z0-9_]{0,62}$`, reject administrative names (`postgres`, `root`, `supabase_admin`, `rdsadmin`) for runtime/migrator roles, verify all four role names are distinct, read secrets via `psql \getenv`, and use identifier (`:"var"`) and literal (`:'var'`) quoting with zero passwords on command-line arguments.

---

## 3. Application Security Configuration

### 3.1 Production CORS (`backend/config/cors.php`)
- Uses `App\Support\CorsOriginConfig::resolve(env('FRONTEND_URL'), env('APP_ENV', 'production'))`.
- When `APP_ENV=production`: allows **only** the configured `https://` `FRONTEND_URL` origin (no trailing slash, no userinfo/path/query/fragment, no wildcard, no `localhost`/`127.*`/`::1`). Fails closed to `[]` if unset or invalid.
- Outside `production` (`local`, `testing`, `e2e`): retains `http://127.0.0.1:5173`, `http://localhost:5173`, and `http://localhost:3000` alongside `FRONTEND_URL`.
- Credentialed Sanctum SPA flow (`supports_credentials: true`) is preserved.

### 3.2 Edge Security Headers (`docker/caddy/Caddyfile`)
- `Strict-Transport-Security "max-age=31536000"` (no `includeSubDomains` or `preload` until all subdomains are audited and owner-approved).
- `Content-Security-Policy-Report-Only "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self' data:; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'"` — intentionally Report-Only until verified against the live built SPA (`img-src 'self' data:` supports MFA QR SVG data URIs).
- `X-Content-Type-Options "nosniff"`, `X-Frame-Options "DENY"`, `Referrer-Policy "strict-origin-when-cross-origin"`, `-Server`.
- Note: Laravel has no duplicate `SecurityHeaders` middleware, so Caddy is the single source of edge headers.

### 3.3 Internal TLS & Non-Root Engine Key Permissions
- `ai-engine/serve.py` enforces TLS (`AI_ENGINE_REQUIRE_TLS=true`) for any non-loopback bind and fails closed without `AI_ENGINE_AUTH_TOKEN`.
- `AiEngineTransportPolicy` refuses plaintext `http://` for non-loopback hosts and never disables certificate/hostname verification.
- Host-side key permissions (do not make world-readable; `0600 root:root` is unreadable by non-root `appuser`):
  ```bash
  docker compose --env-file /path/to/deploy.env build engine
  ENGINE_GID="$(docker compose --env-file /path/to/deploy.env run --rm --no-deps --entrypoint id engine -g)"
  sudo chown 0:0 "$TLS_CA_CERT_PATH" "$ENGINE_TLS_CERT_PATH"
  sudo chmod 0644 "$TLS_CA_CERT_PATH" "$ENGINE_TLS_CERT_PATH"
  sudo chown "0:${ENGINE_GID}" "$ENGINE_TLS_KEY_PATH"
  sudo chmod 0640 "$ENGINE_TLS_KEY_PATH"
  docker compose --env-file /path/to/deploy.env run --rm --no-deps --entrypoint sh engine -c \
    'test "$(id -u)" != "0" && test -r /run/secrets/engine.crt && test -r /run/secrets/engine.key && test -r /etc/ssl/certs/itfss-internal-ca.crt'
  ```

### 3.3.1 H-2 — PostgreSQL Internal TLS Policy *(Owner Decision Implemented: `verify-full` + Trusted CA)*
- **Enforced production policy**:
  - Production PostgreSQL connections from both Laravel (`api`) and Python AI Engine (`engine`) require `DB_SSLMODE=verify-full` and a non-empty, readable CA certificate at `DB_SSLROOTCERT=/etc/ssl/certs/itfss-internal-ca.crt`.
  - **Laravel enforcement**: `backend/config/database.php` passes `sslmode` and `sslrootcert` to `PostgresConnector`; `App\Support\PostgresTlsPolicy::assertFromRuntime()` (invoked from `AppServiceProvider::boot()`) and `docker/backend/entrypoint.sh` fail closed if `APP_ENV=production` uses any weaker mode, a missing/unreadable CA file, an empty `DB_HOST`, or any `DB_URL`/`DATABASE_URL` override.
  - **AI Engine enforcement**: `ai-engine/api/app.py` (`resolve_db_config()`) requires `DB_SSLMODE=verify-full`, a readable `DB_SSLROOTCERT`, and unset `DB_URL`/`DATABASE_URL` whenever `APP_ENV=production` (or `AI_ENGINE_ENV=production`).
  - **Hostname/SAN verification**: Under `verify-full`, libpq validates the server certificate chain against `DB_SSLROOTCERT` and requires `DB_HOST` to match the server certificate's DNS SAN (`DNS:db` in Docker Compose; do not use an IP literal for `DB_HOST` unless the certificate includes an IP SAN).
  - **Non-production compatibility**: Outside `production` (`local`, `testing`), `DB_SSLMODE=prefer` remains permitted so local development and isolated test suites work without TLS certificates.
- **Externally provisioned PostgreSQL server certificate requirements (never commit certs or private keys)**:
  - Issue a server certificate signed by the internal CA (`TLS_CA_CERT_PATH`) with SAN `DNS:db`, stored externally on the host at `DB_TLS_CERT_PATH` and `DB_TLS_KEY_PATH` (mounted read-only into `db` at `/run/secrets/db.crt` and `/run/secrets/db.key`).
  - PostgreSQL refuses group- or world-readable server private keys; set ownership to the `postgres:17-alpine` `postgres` user (UID/GID `70:70`) and mode `0600`:
    ```bash
    sudo chown 70:70 "$DB_TLS_CERT_PATH" "$DB_TLS_KEY_PATH"
    sudo chmod 0644 "$DB_TLS_CERT_PATH"
    sudo chmod 0600 "$DB_TLS_KEY_PATH"
    ```
  - `docker-compose.yml` starts `db` with `-c ssl=on -c ssl_cert_file=/run/secrets/db.crt -c ssl_key_file=/run/secrets/db.key -c ssl_min_protocol_version=TLSv1.2`. Live TLS handshake verification remains part of Milestone 5 (Staging rehearsal).

### 3.4 Rate Limiting & Authentication
- Named, route-scoped rate limiters in `backend/app/Providers/AppServiceProvider.php` and `backend/routes/api.php`:
  - Public (keyed by client IP): `auth-login` (`5/min`), `mfa-verify` (`10/min`).
  - Authenticated (keyed by user ID with IP fallback): `mfa-enroll` (`5/min`), `mfa-enroll-confirm` (`10/min`), `mfa-recovery-regenerate` (`5/min`), `mfa-disable` (`5/min`), `users-update` (`10/min`).
- Account-scoped throttling (`AccountThrottle`) enforces separate rolling 15-minute failure windows (`5` login, `10` MFA, `5` reauthentication) and fails closed on cache outage.
- Initial admin bootstrap (`AdminBootstrapConfig`) requires explicit `ADMIN_INITIAL_PASSWORD` (≥12 chars, non-default) outside `testing` and never overwrites an existing admin.

### 3.5 Container Logging & Rotation
- All four Compose services (`db`, `engine`, `api`, `web`) use Docker `json-file` logging bounded to `max-size: "10m"` and `max-file: "5"` (≤50 MB per container).
- Laravel logs to `stderr` at `LOG_LEVEL=warning`. Never log passwords, tokens, recovery codes, or private keys.
- **Not yet implemented** (remaining operational-readiness work): external log aggregation, centralized retention, error/uptime alerting, and disk/memory saturation monitoring.

---

## 4. Operator-Controlled Startup, Migration & Tightening Sequence

*Requires explicit deployment-owner authorization on the target host.*

1. Populate an external host-only `deploy.env` from `.env.deploy.example` with unique generated secrets (`APP_KEY`, `AI_ENGINE_AUTH_TOKEN`, and four distinct DB role passwords) and valid external TLS paths (`TLS_CA_CERT_PATH`, `ENGINE_TLS_CERT_PATH`, `ENGINE_TLS_KEY_PATH`, `DB_TLS_CERT_PATH`, `DB_TLS_KEY_PATH`). Apply the `0640 0:${ENGINE_GID}` engine key permissions, the `0600 70:70` PostgreSQL key permissions, and the readability preflight above.
2. Start PostgreSQL first (on an empty volume, `01-provision-roles.sh` provisions all roles and retires bootstrap):
   ```bash
   docker compose --env-file /path/to/deploy.env up -d --build db
   ```
3. Run explicit migrations using the **migrator** identity (`DB_MIGRATOR_USERNAME` / `DB_MIGRATOR_PASSWORD` explicitly mapped to `DB_USERNAME` / `DB_PASSWORD` inside a subshell so credentials never appear on command-line arguments or shell history, and never leak the long-running `api` service's `DB_API_*` credentials):
   ```bash
   (
     set -a
     . /path/to/deploy.env
     set +a
     DB_USERNAME="$DB_MIGRATOR_USERNAME" \
     DB_PASSWORD="$DB_MIGRATOR_PASSWORD" \
     docker compose --env-file /path/to/deploy.env run --rm --no-deps \
       -e DB_USERNAME -e DB_PASSWORD api php artisan migrate --force --no-interaction
   )
   ```
   *(If upgrading an existing dataset, run `php artisan departments:preflight --no-interaction` first.)*
4. **MANDATORY — Tighten and verify `DB_ENGINE_USERNAME` least-privilege grants** (because `01-provision-roles.sh` provisions `DB_ENGINE_USERNAME` fail-closed with zero table grants, the AI engine cannot schedule until this step runs; re-run after every migration that alters schema or on restore):
   ```bash
   # Apply strict 12-table SELECT grants (maps DB_MIGRATOR_PASSWORD -> PGPASSWORD inside a subshell, off argv)
   (
     set -a
     . /path/to/deploy.env
     set +a
     PGPASSWORD="$DB_MIGRATOR_PASSWORD" \
     docker compose --env-file /path/to/deploy.env exec -T -e PGPASSWORD db \
       sh /usr/local/bin/itfss-tighten-engine-grants.sh
   )
   ```
   **MANDATORY verification gate** (must pass before starting `engine` or accepting traffic; run with `PGPASSWORD` set to `DB_ENGINE_PASSWORD` in caller env):
   - Confirm `DB_ENGINE_USERNAME` has `0` role memberships (`pg_auth_members`), `rolsuper=f`, `rolinherit=f`, `CREATE=f` on schema `public`, and `0` default ACL entries (`pg_default_acl`).
   - Confirm live `SELECT COUNT(*) FROM public.users`, `public.mfa_recovery_codes`, `public.sessions`, and `public.personal_access_tokens` as `DB_ENGINE_USERNAME` **all fail with `permission denied`**.
   - Confirm live `SELECT COUNT(*)` succeeds on all 12 scheduling tables (`settings`, `departments`, `subjects`, `sections`, `section_subjects`, `subject_department_access`, `faculties`, `faculty_subjects`, `faculty_availabilities`, `schedules`, `schedule_sessions`, `rooms`).
5. Start `engine`, `api`, and `web`:
   ```bash
   docker compose --env-file /path/to/deploy.env up -d engine api web
   ```
6. Bootstrap the initial admin account (only if none exists) using one-time `ADMIN_INITIAL_EMAIL` and `ADMIN_INITIAL_PASSWORD` environment variables (unset immediately afterward), then cache config and routes:
   ```bash
   docker compose --env-file /path/to/deploy.env exec api php artisan config:cache
   docker compose --env-file /path/to/deploy.env exec api php artisan route:cache
   ```

---

## 5. MFA Enrollment, Recovery & Administrator Recovery Runbook

1. **Mandatory enrollment**: An administrator without `mfa_enabled_at` receives a `restricted` token on `POST /api/login` (`EnsureUserIsAdmin` returns `403` on non-MFA routes) and is routed to `/mfa/enroll`.
2. **Enrollment confirmation**: User confirms current password (`POST /api/mfa/enroll`), scans the sanitized QR `<img>` data URI (accepting optional XML 1.0 UTF-8 declaration emitted by `bacon/bacon-qr-code` v3.1.1 via `frontend/src/utils/qrSvg.ts`), submits a 6-digit TOTP code (`POST /api/mfa/enroll/confirm`), saves the **10 single-use recovery codes**, and signs in fresh with MFA (confirmation revokes the restricted token and invalidates the browser session).
3. **Recovery-code sign-in**: If the authenticator device is lost, use one unused recovery code on `/login` (`use_recovery_code: true`). Successful recovery consumes that code and revokes all prior Sanctum tokens so other devices must reauthenticate.
4. **Regenerate / disable MFA**: Authenticated enrolled admins manage MFA at `/mfa/settings` (`POST /api/mfa/recovery-codes/regenerate`, `POST /api/mfa/disable`), both requiring current password + valid second factor.
5. **Break-glass administrator recovery** (when both TOTP device and all 10 recovery codes are lost): requires authorized host/DB operator access using an elevated/controlled maintenance procedure (audit-logged, never via unauthenticated API). Immediately re-enroll MFA and rotate password and tokens afterward.

---

## 6. Backup, Restore & Rollback

- **Pre-release / pre-migration backup** (sources `deploy.env` in a subshell and passes `PGPASSWORD` by name only, never on argv):
  ```bash
  (
    set -a
    . /path/to/deploy.env
    set +a
    PGPASSWORD="$DB_MIGRATOR_PASSWORD" \
    docker compose --env-file /path/to/deploy.env exec -T -e PGPASSWORD db \
      pg_dump -U "$DB_MIGRATOR_USERNAME" -d "$DB_DATABASE" -Fc > "backup_$(date -u +%Y%m%dT%H%M%SZ).dump"
  )
  ```
- **Restore**: stop `api` and `engine`, stream the dump into `pg_restore` via `docker compose exec -T -e PGPASSWORD db` using the migrator identity, re-run `itfss-tighten-engine-grants.sh`, verify table/role grants, then restart `engine`, `api`, and `web`:
  ```bash
  docker compose --env-file /path/to/deploy.env stop api engine
  (
    set -a
    . /path/to/deploy.env
    set +a
    PGPASSWORD="$DB_MIGRATOR_PASSWORD" \
    docker compose --env-file /path/to/deploy.env exec -T -e PGPASSWORD db \
      pg_restore --clean --if-exists -U "$DB_MIGRATOR_USERNAME" -d "$DB_DATABASE" < backup_YYYYMMDDTHHMMSSZ.dump
  )
  ```
- **Rollback**: check out the previous verified release tag, rebuild/restart previous images, and restore the pre-release dump if schema migrations were applied.
- **Drill status**: Backup/restore/rollback has **not yet been executed** on a staging stack (required in Milestone 5 — Staging rehearsal).

---

## 7. Post-Deployment Verification Checklist *(run against staging/production, not locally)*

1. `https://<domain>/login` loads over TLS; confirm `Strict-Transport-Security`, `Content-Security-Policy-Report-Only`, `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, and absent `Server` header.
2. Confirm two distinct client IPs receive independent `auth-login` (`5/min`) rate-limit buckets behind Caddy (verifying `TRUSTED_PROXIES` works end-to-end).
3. Confirm production CORS rejects `http://localhost:5173` and `http://127.0.0.1:5173` while allowing `https://<domain>`.
4. Complete admin login + MFA enrollment (QR renders) + fresh TOTP sign-in + logout (`GET /api/sections` returns `401` post-logout).
5. Trigger single-section schedule generation (`POST /api/schedules/generate/{section}`) and coordinated batch generation (`POST /api/schedules/generate-batch`) and confirm `engine` succeeds using its non-superuser, 12-table read-only role.
6. Confirm `engine` is denied `SELECT` on `users`, `sessions`, `mfa_recovery_codes`, and `personal_access_tokens`.
7. Confirm Reports → Generation Logs, Approve → Publish (incl. cross-section conflict gate), and printable timetables work.
8. Confirm ports `5432`, `8001`, and `9000` are **not** reachable externally, and no `127.0.0.1` URL remains in the built SPA bundle.

---

## 8. Seven-Milestone Governance Roadmap & Remaining Operational Items

- **Milestone 1 — Release synchronization**: COMPLETE.
- **Milestone 2 — Automated testing and CI**: Local implementation complete; GitHub Actions CI (`ci.yml`, all 7 jobs on PHP 8.4) and fresh `e2e-playwright.yml` verification pending owner-authorized commit & push.
- **Milestone 3 — Security and reliability**: H-1 (AI Engine least privilege), H-2 (production PostgreSQL `verify-full` TLS + trusted CA), H-3 (`/up` readiness), and demo DB guard live host/port verification implemented locally; post-remediation test verification and live Docker staging checks pending.
- **Milestone 4 — Final PR #19 review and merge**: PENDING (focused post-remediation tests, owner-authorized commit & push, full CI + Playwright E2E on pushed SHA, enable branch protection on `main`, transition PR #19 out of draft, human review & merge).
- **Milestone 5 — Staging rehearsal**: PENDING (boot full 4-container stack on disposable staging host; verify empty-volume initdb role provisioning, post-migration grant tightening + verification gate, H-3 `/up` readiness check, upgrade path `departments:preflight`, PostgreSQL `verify-full` + engine TLS handshakes, Caddy headers/CSP reports, and execute backup/restore/rollback drill).
- **Milestone 6 — Production deployment**: NOT STARTED (provision VPS/DNS/firewall `80/443` only, external secrets, internal + edge TLS certs, off-host automated backups, external log aggregation/alerting, and controlled go-live).
- **Milestone 7 — Capstone defense preparation**: PENDING.
- **Deferred / post-staging owner items**: enforce CSP (after reviewing Report-Only reports), HSTS `includeSubDomains`/`preload` (after subdomain audit), signature-before-approval (`Planned-Signature-Approval.md`), `/api/reports/conflicts` rename, and updating `actions/setup-node@v4` in `e2e-playwright.yml`.
