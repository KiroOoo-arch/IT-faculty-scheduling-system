# Deployment Guide & Remaining Work

## AI-Assisted Student-Centered Constraint-Based Faculty, Classroom, and Laboratory Scheduling System

*Status: **Milestone 2 production-hardening configuration implemented on `release/itfss-production-hardening-20261231`; Milestone 3 CI (`52976153445`), full PostgreSQL 17 backend PHPUnit (`832` tests, `9` SQLite-only skipped), and MFA-focused SQLite suite (`297/297`) have passed on `143d95205ab0055e815c1c956b265736c9b75c16`. Full Python OR-Tools AI engine tests, fresh release-candidate Playwright E2E, and Milestones 4–5 remain pending.** All live runtime validation, staging drills, secret provisioning, TLS certificates, migrations, and go-live require separate owner authorization.*

Companion docs: `Implementation_Status.md`, `System-Architecture.md`, `Data-Privacy-and-Security.md`.

---

## 0. Verified Baseline & Status

| Check | Status | Evidence |
|---|---|---|
| Track A BIT/ELEC demo & scheduling acceptance | Accepted | Baseline `846501135678d88ad04636c7bef8a6aa537dced3` |
| MFA integration & QR SVG XML-declaration fix (ancestor commit only) | E2E Verified (ancestor only) | `635997aaee727fcabf60fe7392030844ceb4e45c` — Run `52915341107` (4/4 Playwright jobs passed: `auth-mfa`, `session-csrf`, `workspace-ui`, `recovery`). **Does not** verify release-candidate head `143d95205ab0055e815c1c956b265736c9b75c16`. |
| Main CI packaging validation (pre-hardening) | Passed on `main` | `847e26a074d19c4e8e2b94c2e18a74ba89a260ed` — Run `52898511915` (4/4 jobs passed: `Secret scan`, `Lint & build`, `Guard & gate self-tests`, `Container & Caddy validation`) |
| Release-candidate CI (incl. Milestone 2 hardening checks) | **Passed** | `143d95205ab0055e815c1c956b265736c9b75c16` — Run `52976153445` (completed, success; 4/4 jobs passed: `Secret scan`, `Guard & gate self-tests`, `Container & Caddy validation`, `Lint & build`). `Container & Caddy validation` covered Compose validation, image builds, engine key-permission checks, and Caddy syntax validation; it did **not** start live services or prove staging runtime behavior. |
| Full PostgreSQL 17 backend PHPUnit suite on release candidate (incl. `TrustedProxyConfigTest` & `CorsOriginConfigTest`) | **Passed** | `832` tests, `5,238` assertions, `0` failures, `0` errors, `9` skipped (SQLite-specific cases: `7` in `SectionSubjectMigrationLifecycleTest` and `2` trigger-based rollback cases in `SectionSubjectUniquenessTest`). Run on the final pre-commit working tree subsequently committed unchanged as `143d95205ab0055e815c1c956b265736c9b75c16`. Log: `C:\Users\casia\AppData\Local\Temp\itfss-phpunit-full-run-20261231-pass3.log`. |
| MFA-focused SQLite PHPUnit suite (`phpunit.mfa.xml`) | **Passed** | `297` tests, `2,915` assertions, `0` failures, `0` errors, `0` skipped. Scoped MFA SQLite suite (not the complete backend suite). |
| Local frontend QR sanitizer & MFA flow Node tests | Passed locally | 2026-12-31: `qrSvg.test.mjs` + `mfaAuthFlow.test.mjs` (14/14 passed), `npm run lint` (0 errors/warnings), `npm run build` |
| Full Python OR-Tools AI engine test suite on release candidate | **Not executed** | Pending Milestone 3 (14 test modules in `ai-engine/tests/`) |
| Fresh Playwright E2E run on release-candidate SHA (`143d95205ab0055e815c1c956b265736c9b75c16`) | **Not executed** | Pending Milestone 3 |
| 4-container Docker Compose runtime, TLS handshake & backup/restore drill | **Not executed** | Pending Milestone 4 |
| Production VPS provisioning, secrets, TLS, go-live smoke checks | **Not started** | Pending Milestone 5 |

---

## 1. Architecture & Network Topology

Four-service Docker Compose stack (`docker-compose.yml`) across **three** networks:

| Service | Image / Build | Networks | Published Ports | Health Check |
|---|---|---|---|---|
| `db` | `postgres:17-alpine` | `itfss_backend` (`internal: true`) | None | `pg_isready -U "$$DB_API_USERNAME" -d "$$POSTGRES_DB"` |
| `engine` | `docker/ai-engine/Dockerfile` (`python:3.14-slim`, non-root `appuser`, `mem_limit: 2g`) | `itfss_backend` (`internal: true`) | None | CA-verified HTTPS `GET https://engine:8001/health` asserting JSON `status == "ok"` and `database == "connected"` |
| `api` | `docker/backend/Dockerfile` (`php:8.4-fpm-alpine`, non-root `www-data`) | `itfss_backend` + `itfss_ingress` | None | `cgi-fcgi` request to `api:9000` `/up` asserting `"Application up"` |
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
| Engine Runtime (`DB_ENGINE_*`) | `LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS` | Initial default `SELECT` on tables (replaced post-migration via `itfss-tighten-engine-grants.sh` with `SELECT` **strictly on the 12 scheduling tables**: `settings`, `departments`, `subjects`, `sections`, `section_subjects`, `subject_department_access`, `faculties`, `faculty_subjects`, `faculty_availabilities`, `schedules`, `schedule_sessions`, `rooms`). **No write, DDL, or auth/MFA/session table access.** | Python `engine` container (also pinned via `AI_ENGINE_EXPECTED_DB` and `AI_ENGINE_EXPECTED_USER`). |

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

1. Populate an external host-only `deploy.env` from `.env.deploy.example` with unique generated secrets (`APP_KEY`, `AI_ENGINE_AUTH_TOKEN`, and four distinct DB role passwords) and valid external TLS paths (`TLS_CA_CERT_PATH`, `ENGINE_TLS_CERT_PATH`, `ENGINE_TLS_KEY_PATH`). Apply the `0640 0:${ENGINE_GID}` key permissions and readability preflight above.
2. Start PostgreSQL first (on an empty volume, `01-provision-roles.sh` provisions all roles and retires bootstrap):
   ```bash
   docker compose --env-file /path/to/deploy.env up -d --build db
   ```
3. Run explicit migrations using the **migrator** identity (never via long-running `api` container env; pass `DB_PASSWORD` via environment export without echoing it on argv):
   ```bash
   docker compose --env-file /path/to/deploy.env run --rm --no-deps \
     -e DB_USERNAME -e DB_PASSWORD api php artisan migrate --force --no-interaction
   ```
   *(If upgrading an existing dataset, run `php artisan departments:preflight --no-interaction` first.)*
4. Tighten `DB_ENGINE_USERNAME` grants to strictly the 12 scheduling tables (with `PGPASSWORD` set to the migrator password in caller environment):
   ```bash
   docker compose --env-file /path/to/deploy.env exec -T -e PGPASSWORD db \
     sh /usr/local/bin/itfss-tighten-engine-grants.sh
   ```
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

- **Pre-release / pre-migration backup** (run with `PGPASSWORD` set to migrator password in caller env):
  ```bash
  docker compose --env-file /path/to/deploy.env exec -T -e PGPASSWORD db \
    pg_dump -U "$DB_MIGRATOR_USERNAME" -d "$DB_DATABASE" -Fc > "backup_$(date -u +%Y%m%dT%H%M%SZ).dump"
  ```
- **Restore**: stop `api` and `engine` (`docker compose stop api engine`), restore with `pg_restore --clean --if-exists -U "$DB_MIGRATOR_USERNAME" -d "$DB_DATABASE"`, re-run `itfss-tighten-engine-grants.sh` if needed, verify table/role grants, then restart `engine`, `api`, and `web`.
- **Rollback**: check out the previous verified release tag, rebuild/restart previous images, and restore the pre-release dump if schema migrations were applied.
- **Drill status**: Backup/restore/rollback has **not yet been executed** on a staging stack (required in Milestone 4).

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

## 8. Remaining Operational & Roadmap Items

- **Milestone 3**: Release-candidate CI (`52976153445`, 4/4 jobs), full PostgreSQL 17 backend PHPUnit suite (`832` tests, `5,238` assertions, `0` failures, `0` errors, `9` SQLite-only skipped, incl. `TrustedProxyConfigTest` & `CorsOriginConfigTest`), and MFA-focused SQLite suite (`297/297`, `2,915` assertions) have **passed** for `143d95205ab0055e815c1c956b265736c9b75c16`. **Still pending:** full Python OR-Tools AI engine test suite and a fresh `e2e-playwright.yml` run on the release-candidate SHA.
- **Milestone 4**: Boot full 4-container stack on disposable staging host; verify empty-volume initdb role provisioning, post-migration grant tightening, upgrade path (`departments:preflight`), TLS handshake, Caddy headers/CSP reports, and execute backup/restore/rollback drill.
- **Milestone 5**: Provision VPS/DNS/firewall (`80/443` only), external secrets, TLS certs, off-host automated backups, external log aggregation/alerting, GitHub branch protection on `main`, and controlled go-live.
- **Deferred (not deploy blockers)**: enforce CSP (after reviewing Report-Only reports), HSTS `includeSubDomains`/`preload` (after subdomain audit), signature-before-approval (`Planned-Signature-Approval.md`), PostgreSQL internal TLS (`DB_SSLMODE=verify-full`), `/api/reports/conflicts` rename, and updating `actions/setup-node@v4` in `e2e-playwright.yml`.
