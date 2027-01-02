# BIT + ELEC Synthetic Demo Placeholder Dataset

> **SYNTHETIC DEMO DATA ONLY — NOT OFFICIAL CURRICULUM**
>
> All `DEM-E*` subject codes, `DEMO-*` rooms, and `DEMO ...` faculty entries defined in `BitElecDemoPlaceholderSeeder.php` are **synthetic placeholders** created exclusively for demonstrating a 24-section BIT + BindTech Electronics (`ELEC`) scheduling workflow.
>
> They are **not** official institutional Electronics subjects, faculty, or rooms, and are **never** seeded by `DatabaseSeeder` or registered in `DepartmentSeeder`. Replace them once the authoritative institutional Electronics curriculum is supplied.

## Explicit Demo-Only Activation on a Fresh Dedicated Database (Requires Separate Authorization)

> **Never run the local demo against a legacy development database (`scheduling_system`), a forbidden test database, default databases (`laravel`, `postgres`), or the preserved reference database (`itfss_demo_20261228`).** Always provision a fresh dedicated PostgreSQL 17 database and non-superuser runtime role (`rolsuper = false`) first, and do **not** run `DatabaseSeeder` or `DemoDataSeeder` (which would insert unrelated `BSIT 1A` / `BIT-*E` data).
>
> **Local-only `APP_ENV=local` note:** Explicit `APP_ENV=local` is required for local loopback PostgreSQL without production TLS verification. Never use `APP_ENV=local` in production deployments.

```powershell
# Supply explicit process-scoped settings in backend\ (never commit .env or passwords):
$DemoDb   = "<fresh_demo_db>"
$DemoRole = "<dedicated_runtime_role>"
$DemoHost = "127.0.0.1"
$DemoPort = "5432"

$env:APP_ENV = "local"               # local-only demo setting (never use in production)
$env:DB_CONNECTION = "pgsql"
$env:DB_HOST = $DemoHost
$env:DB_PORT = $DemoPort
$env:DB_DATABASE = $DemoDb
$env:DB_USERNAME = $DemoRole
# Set $env:DB_PASSWORD via the hidden Read-Host -AsSecureString / SecureStringToBSTR sequence in defense/04-DEMO-RUNBOOK.md Section 3 (never hardcode or echo it)
$env:DB_URL = ""
$env:DATABASE_URL = ""
$env:ITFSS_DEMO_MODE = "true"
$env:ITFSS_DEMO_EXPECTED_DB = $DemoDb
$env:ITFSS_DEMO_EXPECTED_USER = $DemoRole
$env:ITFSS_DEMO_EXPECTED_HOST = $DemoHost
$env:ITFSS_DEMO_EXPECTED_PORT = $DemoPort

php artisan config:clear
php artisan migrate
php artisan db:seed --class=BitElecDemoPlaceholderSeeder
php artisan departments:preflight
php artisan demo:bootstrap-admin --expected-db=$DemoDb --expected-user=$DemoRole
```

- `DemoDatabaseTargetGuard` requires `ITFSS_DEMO_EXPECTED_HOST` and `ITFSS_DEMO_EXPECTED_PORT` to match `DB_HOST`/`DB_PORT` and verifies the live PostgreSQL `current_database()`, `current_user`, `rolsuper = false`, `host(inet_server_addr())`, and `inet_server_port()`.
- `demo:bootstrap-admin` accepts `--expected-db` and `--expected-user` as CLI flags and reads `ITFSS_DEMO_EXPECTED_HOST` and `ITFSS_DEMO_EXPECTED_PORT` from the process environment.
- **Mandatory MFA before batch generation:** Git transfers migrations and seeders only, not database rows or pre-generated timetables. A fresh database starts with `0` saved schedules and an unenrolled admin account (`mfa_enabled_at = null`). Protected admin business endpoints behind the `admin` (`EnsureUserIsAdmin`) middleware (including `POST /api/schedules/generate-batch`) return HTTP `403` (`mfa_enrolled: false`) until MFA is enabled, while `auth:sanctum` routes outside that group (`/api/me`, `/api/logout`, `/api/terms/acceptance`, and `/api/mfa/*`) remain governed by their own middleware. Complete mandatory MFA enrollment (`/mfa/enroll`), store the 10 single-use recovery codes offline, and sign in with password + a strictly newer TOTP step (`POST /api/login` -> `POST /api/mfa/verify`) before calling `POST /api/schedules/generate-batch` for `1st Semester` (`16` sections: `8` BIT + `8` ELEC, `140` expected sessions) and `2nd Semester` (`8` sections: `4` BIT + `4` ELEC, `76` expected sessions). *(Session revocation note: production `docker-compose.yml` uses `SESSION_DRIVER=database`. Database-backed MFA session revocation was exercised successfully by the automated `MfaDatabaseSessionRevocationTest` suite (8 tests, 222 assertions, all passed) using PHP 8.4.29 and an isolated, loopback-only disposable PostgreSQL 17.10 test cluster (`127.0.0.1:61079`, subsequently stopped with port released), covering user scoping, intended current-session preservation/restriction, and transaction rollback. Non-database session drivers (`file`, `cookie`, `array`, `redis`) do not receive the same database-backed multi-device revocation, a separate `SESSION_CONNECTION` is not distributed-atomic with the primary database transaction, and the database-backed path was the tested path; see `defense/04-DEMO-RUNBOOK.md`. No institutional approval, certification, or production deployment validation is claimed.)*
- **Legal Terms draft restriction:** Terms of Use / Privacy Policy default to `1.0-draft` with no effective date (`backend/config/legal.php`), and `TermsAcceptanceGate` displays `I have read and accept the Terms of Use` / `Accept and continue` alongside a notice that the text has not been approved by the college. **Do not record acceptance** until the institution has formally adopted the terms and the appropriate authorized person has approved/accepted them; **do not pre-accept or create acceptance records** merely to hide the warning or enable a demonstration, and **do not change** `TERMS_REQUIRE_ACCEPTANCE`, legal versions, effective dates, or acceptance records. Leave the gate visible and disclose the restriction while draft; a full dashboard walkthrough requiring acceptance must wait for formal institutional approval.

## Structure Summary

- **24 Demo Sections (`2026-2027`, Mon–Fri `07:00–19:00`, no `BIT-*E` sections) — 12 BIT + 12 ELEC:**
  - **BIT (`Industrial Technology`):** `BIT-1A..1D` (`1st Semester`, 40 students), `BIT-2A..2D` (`2nd Semester`, 35 students), `BIT-3A..3D` (`1st Semester`, 30 students) — **12 sections**.
  - **ELEC (`BindTech Electronics`):** `ELEC-1AE..1DE` (`1st Semester`, 40 students), `ELEC-2AE..2DE` (`2nd Semester`, 35 students), `ELEC-3AE..3DE` (`1st Semester`, 30 students) — **12 sections**.
  - **Semester Split:** `1st Semester` = `16` sections (`8` BIT + `8` ELEC, `140` expected sessions); `2nd Semester` = `8` sections (`4` BIT + `4` ELEC, `76` expected sessions); total = `148` `section_subjects` and `216` expected sessions.
- **Synthetic ELEC Majors (`classification = 'major'`, owned by `ELEC`, `[ELEC]`-only access):**
  - Year 1 (`1st Semester`): `DEM-E1-01` (2h lec + 3h `electronics_lab`), `DEM-E1-02` (3h lec)
  - Year 2 (`2nd Semester`, alongside reviewed `ELEC201`): `DEM-E2-01` (2h + 3h `electronics_lab`), `DEM-E2-02` (2h + 3h `electronics_lab`), `DEM-E2-03` (2h + 3h `computer_lab`), `DEM-E2-04` (3h lec)
  - Year 3 (`1st Semester`): `DEM-E3-01` (2h + 3h `electronics_lab`), `DEM-E3-02` (2h + 3h `electronics_lab`), `DEM-E3-03` (3h lec), `DEM-E3-04` (3h lec)
- **Preserved Shared Minors & Cross-Department Major:**
  - `GE101`, `GE102`, `MATH101`, `ELEC101` (Year 1), `GE 7`, `GEE 3`, `FL 1` (Year 3) retain `classification = 'minor'` from `DepartmentSeeder` (`ELEC101` is intentionally not reclassified).
  - `ELEC201` (Year 2) retains `classification = 'major'`, owner `ELEC`, `subject_department_access = [ELEC, BIT]`.
- **Synthetic Demo Capacity Additions (all `max_teaching_load = 24h`, rooms `>= 40` seats):**
  - 13 total available rooms (6 baseline + 7 synthetic): `7` lecture (`R201..R203`, `DEMO-R301..R304`), `3` computer labs (`LAB2..LAB3`, `DEMO-LAB4`), `3` electronics labs (`ELC1`, `DEMO-ELC2..ELC3`).
  - 23 total active faculty (14 baseline + 9 synthetic): 3 `DEMO Instr. ... (Shared Minors)` + 6 `DEMO Engr. ... (ELEC)`.
