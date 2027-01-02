# ITFSS — Track A BIT/ELEC Instructor Demo Runbook (Windows)

**Target Scope:** 24-section BIT (`Industrial Technology`, 12 sections) + ELEC (`BindTech Electronics`, 12 sections) instructor demonstration using PostgreSQL `17.10`, Laravel `13` (`127.0.0.1:8000`), FastAPI + OR-Tools CP-SAT (`127.0.0.1:8001`), and React + Vite (`http://127.0.0.1:5173`).

> **CRITICAL SAFETY & SCOPE RULES**
> 1. **Fresh Dedicated Database Only:** Always run the local demo against a **fresh, dedicated PostgreSQL 17 database** with a least-privilege non-superuser runtime role (`rolsuper = false`). **Never** connect to a legacy development database (`scheduling_system`), forbidden test databases, default databases (`laravel`, `postgres`), or the preserved reference database (`itfss_demo_20261228`).
> 2. **Local-Only `APP_ENV=local` Policy:** Explicit `$env:APP_ENV = "local"` is required in both the Laravel and FastAPI terminals for local loopback PostgreSQL without production TLS verification. **This setting is strictly for local-only demos — never set `APP_ENV=local` in production deployments**, where strict PostgreSQL TLS (`verify-full` + CA verification) is enforced. Do not set a conflicting `AI_ENGINE_ENV` variable.
> 3. **Git Does Not Transfer Database Contents:** Cloning this repository transfers source code, migrations, seeders, and tests only — **never** PostgreSQL tables, admin accounts, passwords, MFA secrets, recovery codes, or persisted generated schedules. A fresh machine starts with **0 saved schedules** and must run migrations, `BitElecDemoPlaceholderSeeder`, `demo:bootstrap-admin`, mandatory MFA enrollment, and both semester generation batches locally.
> 4. **No Committed Secrets or Default Passwords:** Never use `password`, never commit `.env` files, never log or echo passwords/tokens/MFA recovery codes, and never export or commit PostgreSQL dumps. Supply all secrets only via hidden prompts or process-scoped terminal variables, and clear them on shutdown.
> 5. **Synthetic Placeholder Disclosure:** All `DEM-E*` subjects, `DEMO-*` rooms, and `DEMO ...` faculty entries are synthetic placeholders for demonstrating 24-section BIT + ELEC scheduling — not official institutional Electronics curriculum.
> 6. **Mandatory Admin MFA Scope & Session Revocation:** This release **enforces mandatory TOTP MFA** for all administrator accounts (`EnsureUserIsAdmin`, `AuthController`, `MfaController`). Protected admin business endpoints behind the `admin` (`EnsureUserIsAdmin`) middleware (scheduling, master-data CRUD, reports, settings, users, and batch generation) return HTTP `403` (`mfa_enrolled: false`) for an unenrolled administrator until MFA is enabled. Routes outside the `admin` group behind `auth:sanctum` — including `/api/me`, `/api/logout`, `/api/terms/acceptance`, and `/api/mfa/*` (which enforces admin role inside `MfaController::deniesNonAdmin()`) — remain governed by their own middleware.
>    - **Session Revocation Note:** Production `docker-compose.yml` configures `SESSION_DRIVER=database`. Database-backed MFA session revocation was exercised successfully by the automated `MfaDatabaseSessionRevocationTest` suite (8 tests, 222 assertions, all passed) using PHP 8.4.29 and an isolated, loopback-only disposable PostgreSQL 17.10 test cluster (`127.0.0.1:61079`, subsequently stopped with port released). The executed tests covered user-scoped session and token revocation on enrollment confirmation, other-session revocation with current-session restriction on MFA disable, prior-session revocation with new-session preservation on recovery-code login, transaction rollback when revocation fails, configured session table/connection handling, and no-op behavior for non-database drivers. **Limitations:** non-database session drivers (`file`, `cookie`, `array`, `redis`) do not receive the same database-backed multi-device session revocation; a separate `SESSION_CONNECTION` is not distributed-atomic with the primary database transaction; the database-backed path was the tested path; and these automated test results do not constitute institutional approval, certification, or production deployment validation.
> 7. **Legal Terms Draft Restriction:** The Terms of Use and Privacy Policy (`backend/config/legal.php`, default `1.0-draft`, `effective_date = null`) are institutional drafts pending formal college adoption. After sign-in, `TermsAcceptanceGate` presents the explicit checkbox `I have read and accept the Terms of Use` and action `Accept and continue` alongside a notice that the text has not been approved by the college.
>    - **Do not record acceptance** until the institution has formally adopted the terms and the appropriate authorized person has approved/accepted them.
>    - **Do not pre-accept or create acceptance records** merely to hide the warning or enable a demonstration.
>    - While the terms remain draft, leave the gate visible and disclose the restriction transparently; a full dashboard walkthrough requiring acceptance must wait for formal institutional approval.
>    - **Do not change** `TERMS_REQUIRE_ACCEPTANCE`, legal versions, effective dates, or acceptance records.

---

## 1. Fresh Laptop vs Preserved Reference Database

| Environment | How to Handle |
|---|---|
| **Fresh Demo Laptop / Fresh Local Demo Database** | Provision a brand-new PostgreSQL 17 database and non-superuser runtime role -> set explicit `APP_ENV=local` and all `ITFSS_DEMO_EXPECTED_*` guard vars -> run `php artisan config:clear`, `migrate`, `BitElecDemoPlaceholderSeeder`, `departments:preflight`, `demo:bootstrap-admin` -> start all 3 services and check `/health`, `/ready`, `/up` -> complete first-time admin MFA enrollment and save recovery codes offline -> sign in with password + strictly newer TOTP step -> generate Batch 1 (`1st Semester`, 16 sections) and Batch 2 (`2nd Semester`, 8 sections) -> verify counts read-only. |
| **Preserved Reference Database (`itfss_demo_20261228`)** | **Do NOT connect this demo to `itfss_demo_20261228`.** Both `DemoDatabaseTargetGuard` (Laravel) and `ai-engine/api/app.py` explicitly refuse `itfss_demo_20261228` before opening any query to preserve it untouched. |

---

## 2. One-Time Fresh Database Provisioning (PostgreSQL 17.10)

Connect to PostgreSQL `127.0.0.1:5432` as a local database administrator solely to create the dedicated database and least-privilege runtime role (replace placeholder names/passwords locally; never record passwords in files or shell history):

```sql
CREATE ROLE itfss_track_a_runtime
    LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS NOINHERIT
    PASSWORD '<enter-unique-runtime-password>';

CREATE DATABASE itfss_track_a_demo OWNER itfss_track_a_runtime;
```

Verify that the runtime role is non-superuser (`rolsuper = false`) and holds `CONNECT` on `itfss_track_a_demo` and `USAGE, CREATE` on schema `public`.

---

## 3. Migrations, BIT/ELEC Seeding, and Standalone Admin Bootstrap

Open a Windows PowerShell terminal in `backend\`. Ensure `backend\bootstrap\cache\config.php` does not exist (`php artisan config:clear`), and set explicit process-scoped variables.

**Host & Port Guard Rule (`DemoDatabaseTargetGuard`):**
- `ITFSS_DEMO_EXPECTED_HOST` and `ITFSS_DEMO_EXPECTED_PORT` are mandatory alongside `ITFSS_DEMO_EXPECTED_DB` and `ITFSS_DEMO_EXPECTED_USER`.
- They must match the discrete `DB_HOST` and `DB_PORT` settings (`127.0.0.1` and `5432` below) and are verified against the live PostgreSQL TCP endpoint (`host(inet_server_addr())` and `inet_server_port()`; Unix-domain sockets fail closed).
- `DB_URL` and `DATABASE_URL` must stay empty so nothing overrides discrete connection settings.
- `php artisan demo:bootstrap-admin` accepts `--expected-db` and `--expected-user` as CLI options and reads `ITFSS_DEMO_EXPECTED_HOST` and `ITFSS_DEMO_EXPECTED_PORT` from the process environment.

```powershell
$DemoDb   = "itfss_track_a_demo"
$DemoRole = "itfss_track_a_runtime"
$DemoHost = "127.0.0.1"
$DemoPort = "5432"

$DbPassSec = Read-Host "Enter PostgreSQL runtime password for $DemoRole" -AsSecureString
$Bstr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($DbPassSec)
try {
    $env:DB_PASSWORD = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($Bstr)
} finally {
    [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($Bstr)
}

# Local-only demo setting (never use APP_ENV=local in production deployments)
$env:APP_ENV = "local"
$env:DB_CONNECTION = "pgsql"
$env:DB_HOST = $DemoHost
$env:DB_PORT = $DemoPort
$env:DB_DATABASE = $DemoDb
$env:DB_USERNAME = $DemoRole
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

**Expected Verification Counts After Seeding & Bootstrap:**
- `departments:preflight` exits `0` and prints **`READY`**.
- `2` departments (`BIT` = *Industrial Technology*, `ELEC` = *BindTech Electronics*).
- `24` sections total: **12 BIT** (`BIT-1A..1D`, `BIT-2A..2D`, `BIT-3A..3D`) + **12 ELEC** (`ELEC-1AE..1DE`, `ELEC-2AE..2DE`, `ELEC-3AE..3DE`), zero `BIT-*E`, zero `BSIT 1A`.
  - Semester split: `1st Semester` = `16` sections (`8` BIT + `8` ELEC); `2nd Semester` = `8` sections (`4` BIT + `4` ELEC).
- `29` subjects (`19` reviewed + `10` synthetic `DEM-E*`), `23` active faculty (`<= 24h/week`), `13` available rooms (`7` lecture, `3` computer labs, `3` electronics labs), `148` `section_subjects`, `56` `faculty_subjects`, `1` administrator account (`mfa_enabled_at = null`).
- **Do NOT run `php artisan db:seed` (`DatabaseSeeder`) or `DemoDataSeeder`**, which would contaminate the 24-section BIT/ELEC dataset with legacy `BSIT 1A` or `BIT-*E` rows.

---

## 4. Starting the Three Services on Windows (3 Separate Terminals)

First generate a fresh session-only shared Bearer token (64 hex characters) for the Laravel <-> FastAPI link (keep it only in terminal memory, never committed to Git):

```powershell
$SharedToken = -join ((1..32) | ForEach-Object { "{0:x2}" -f (Get-Random -Maximum 256) })
```

### Terminal 1 — AI Scheduling Engine (`127.0.0.1:8001`)

Set `$env:APP_ENV = "local"` explicitly (local-only demo setting; do not set a conflicting `AI_ENGINE_ENV` variable):

```powershell
Set-Location "<repo>\ai-engine"
$DemoDb   = "itfss_track_a_demo"
$DemoRole = "itfss_track_a_runtime"
$DemoHost = "127.0.0.1"
$DemoPort = "5432"

# Local-only demo setting (never use APP_ENV=local in production deployments)
$env:APP_ENV = "local"
Remove-Item Env:AI_ENGINE_ENV -ErrorAction SilentlyContinue
$env:DB_HOST = $DemoHost
$env:DB_PORT = $DemoPort
$env:DB_DATABASE = $DemoDb
$env:DB_USERNAME = $DemoRole
# Set $env:DB_PASSWORD via Read-Host -AsSecureString (same pattern as Section 3)
$env:DB_URL = ""
$env:DATABASE_URL = ""
$env:ITFSS_DEMO_MODE = "true"
$env:AI_ENGINE_EXPECTED_DB = $DemoDb
$env:AI_ENGINE_EXPECTED_USER = $DemoRole
$env:AI_ENGINE_AUTH_TOKEN = "<paste-session-shared-token>"

.\.venv\Scripts\python.exe -m uvicorn api.app:app --host 127.0.0.1 --port 8001
```

### Terminal 2 — Laravel API (`127.0.0.1:8000`)

> **Why direct `php.exe -d max_execution_time=360` is required on Windows:**  
> `php artisan serve` spawns a child PHP built-in server that does **not** forward `-d` overrides and enforces PHP's default `max_execution_time=30`. Because generating all 16 First-Semester sections takes approximately 4 minutes (~249 seconds in historical runs), `php artisan serve` aborts Batch 1 with HTTP `500 Maximum execution time of 30 seconds exceeded`. Launch `php.exe` directly with `-d max_execution_time=360`:

```powershell
Set-Location "<repo>\backend"
$DemoDb   = "itfss_track_a_demo"
$DemoRole = "itfss_track_a_runtime"
$DemoHost = "127.0.0.1"
$DemoPort = "5432"

# Local-only demo setting (never use APP_ENV=local in production deployments)
$env:APP_ENV = "local"
$env:DB_CONNECTION = "pgsql"
$env:DB_HOST = $DemoHost
$env:DB_PORT = $DemoPort
$env:DB_DATABASE = $DemoDb
$env:DB_USERNAME = $DemoRole
# Set $env:DB_PASSWORD via Read-Host -AsSecureString (same pattern as Section 3)
$env:DB_URL = ""
$env:DATABASE_URL = ""
$env:ITFSS_DEMO_MODE = "true"
$env:ITFSS_DEMO_EXPECTED_DB = $DemoDb
$env:ITFSS_DEMO_EXPECTED_USER = $DemoRole
$env:ITFSS_DEMO_EXPECTED_HOST = $DemoHost
$env:ITFSS_DEMO_EXPECTED_PORT = $DemoPort
$env:AI_ENGINE_URL = "http://127.0.0.1:8001"
$env:AI_ENGINE_AUTH_TOKEN = "<paste-session-shared-token>"
$env:FRONTEND_URL = "http://127.0.0.1:5173"

php.exe -d max_execution_time=360 -S 127.0.0.1:8000 -t public vendor\laravel\framework\src\Illuminate\Foundation\resources\server.php
```

### Terminal 3 — Frontend React SPA (`http://127.0.0.1:5173`)

```powershell
Set-Location "<repo>\frontend"
npm run dev
```

Vite binds strictly to `http://127.0.0.1:5173` (`strictPort: true`) and proxies `/api` and `/sanctum` to `http://127.0.0.1:8000`.

### Pre-Demo Health & Readiness Checks (Non-Secret)

```powershell
Invoke-RestMethod http://127.0.0.1:8001/health   # expect status=ok, database=connected
Invoke-RestMethod http://127.0.0.1:8001/ready    # expect status=ready, schema=department_ownership
Invoke-RestMethod http://127.0.0.1:8000/up       # expect status=ok, database=connected
```

**What each probe actually verifies (without exposing credentials or DSNs):**
- `GET :8001/health` (FastAPI liveness): opens a PostgreSQL connection passing FastAPI's `resolve_db_config()` and live `current_database()`/`current_user`/`rolsuper = false` checks. It does **not** verify schema migrations or seeded classifications.
- `GET :8001/ready` (FastAPI readiness): verifies DB connectivity, department ownership tables/columns (`departments`, `subject_department_access`, `subjects.department_id`, `subjects.classification`, `sections.department_id`), and that at least one department and at least one classified (`major`/`minor`) subject exist.
- `GET :8000/up` (Laravel readiness): runs after the global `EnforceDemoDatabaseTarget` middleware (which enforces `DemoDatabaseTargetGuard::verify()` over live DB name, non-superuser role, `inet_server_addr()`, and `inet_server_port()` when `ITFSS_DEMO_MODE=true`) and executes `SELECT 1`. It does **not** verify FastAPI reachability or schedule counts.

---

## 5. Mandatory First-Time Admin MFA Enrollment & Populating All 24 Schedules

Because a fresh database starts with **0 saved schedules** and **mandatory MFA is enforced for all admin routes**, complete these steps once before the professor arrives:

### Step 5A — Complete First-Time Mandatory MFA Enrollment (Browser UI)

1. Open **`http://127.0.0.1:5173/login`** and sign in with your bootstrapped administrator email and password (`>= 12` chars).
   - `POST /api/login` returns `200` with `restricted: true, mfa_enrolled: false, mfa_required: true` and a restricted token. Protected admin business endpoints behind the `admin` (`EnsureUserIsAdmin`) middleware answer HTTP `403` (`mfa_enrolled: false`) until MFA is enabled, while `auth:sanctum` routes outside that group (`/api/me`, `/api/logout`, `/api/terms/acceptance`, and `/api/mfa/*`) remain governed by their own middleware.
   - The UI redirects automatically to **`/mfa/enroll`**.
2. Re-enter your current password (**Continue**, calls `POST /api/mfa/enroll`) to generate the temporary TOTP secret and QR SVG.
3. Scan the QR code (or enter the 32-character Base32 setup key) in your authenticator app, then submit the 6-digit TOTP code (**Confirm and enable**, calls `POST /api/mfa/enroll/confirm`).
   - Confirmation enables MFA, records `mfa_last_totp_step`, **revokes all pre-MFA Sanctum tokens and the current browser session**, and displays **10 single-use recovery codes** once.
4. **Preserve the 10 recovery codes securely offline** (e.g., offline password manager or printed vault note). **Never** paste them into logs, command history, screenshots, or committed files.
5. Tick *"I have saved these codes somewhere safe"* and click **Continue to sign in** (returns to `/login`).
6. Wait for the **next 30-second TOTP step** before signing in again: `MfaController` enforces replay protection via `mfa_last_totp_step`, so reusing the exact 6-digit code just used for enrollment confirmation is rejected with HTTP `422`.

### Step 5B — Obtain an MFA-Verified Bearer Token and Run Both Semester Batches

> **Rate-Limit Reminder:** `POST /api/login` is throttled at **5 requests/minute per IP** (`throttle:auth-login`) and `POST /api/mfa/verify` at **10 requests/minute per IP** (`throttle:mfa-verify`), with up to 5 attempts per 5-minute challenge. Avoid rapid repeated retries.

In a separate PowerShell terminal (keep tokens and passwords in process memory only — never echo or log them):

```powershell
$AdminEmail = "<bootstrapped-admin-email>"
$AdminPassSec = Read-Host "Enter demo admin password" -AsSecureString
$Bstr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($AdminPassSec)
try {
    $AdminPass = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($Bstr)
} finally {
    [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($Bstr)
}

# 1. Password step -> returns { mfa_required: true, challenge: "...", expires_in: 300 } (no token yet)
$LoginBody = @{ email = $AdminEmail; password = $AdminPass } | ConvertTo-Json
$LoginResp = Invoke-RestMethod -Method Post -Uri "http://127.0.0.1:8000/api/login" `
    -ContentType "application/json" -Headers @{ Accept = "application/json" } -Body $LoginBody
Remove-Variable AdminPass, LoginBody -ErrorAction SilentlyContinue

# 2. Second-factor step (use a strictly newer 6-digit TOTP code than enrollment) -> returns { user, token }
$TotpCode = Read-Host "Enter current 6-digit authenticator TOTP code"
$VerifyBody = @{ challenge = $LoginResp.challenge; code = $TotpCode.Trim() } | ConvertTo-Json
$VerifyResp = Invoke-RestMethod -Method Post -Uri "http://127.0.0.1:8000/api/mfa/verify" `
    -ContentType "application/json" -Headers @{ Accept = "application/json" } -Body $VerifyBody
$BearerToken = $VerifyResp.token
Remove-Variable TotpCode, VerifyBody, LoginResp, VerifyResp -ErrorAction SilentlyContinue

$AuthHeaders = @{
    Authorization = "Bearer $BearerToken"
    Accept        = "application/json"
}

# 3. Batch 1 — First Semester (2026-2027, 1st Semester): 16 sections (8 BIT + 8 ELEC) -> expected 140 sessions
$Batch1 = Invoke-RestMethod -Method Post -Uri "http://127.0.0.1:8000/api/schedules/generate-batch" `
    -ContentType "application/json" -Headers $AuthHeaders `
    -Body '{"academic_year":"2026-2027","semester_name":"1st Semester"}'
$Batch1 | Select-Object status, persisted, @{N='generated_count';E={$_.generated.Count}}

# 4. Batch 2 — Second Semester (2026-2027, 2nd Semester): 8 sections (4 BIT + 4 ELEC) -> expected 76 sessions
$Batch2 = Invoke-RestMethod -Method Post -Uri "http://127.0.0.1:8000/api/schedules/generate-batch" `
    -ContentType "application/json" -Headers $AuthHeaders `
    -Body '{"academic_year":"2026-2027","semester_name":"2nd Semester"}'
$Batch2 | Select-Object status, persisted, @{N='generated_count';E={$_.generated.Count}}
```

### Step 5C — Read-Only Verification After Both Batches Complete

Verify persisted state using actual read-only API endpoints (no secrets printed):

```powershell
# Schedule status overview: returns { statuses: [{ status, count }], total }
$StatusOverview = Invoke-RestMethod -Method Get -Uri "http://127.0.0.1:8000/api/reports/schedule-status" -Headers $AuthHeaders
$StatusOverview.total
$StatusOverview.statuses

# Full schedules list: expect 24 schedules (12 BIT + 12 ELEC) and 216 total sessions
$Schedules = Invoke-RestMethod -Method Get -Uri "http://127.0.0.1:8000/api/schedules" -Headers $AuthHeaders
$TotalSessions = ($Schedules | ForEach-Object { $_.sessions.Count } | Measure-Object -Sum).Sum
"Schedules: $($Schedules.Count) | Sessions: $TotalSessions"

# Revoke the CLI setup token once verified and clear memory variables
Invoke-RestMethod -Method Post -Uri "http://127.0.0.1:8000/api/logout" -Headers $AuthHeaders | Out-Null
Remove-Variable BearerToken, AuthHeaders, Batch1, Batch2, StatusOverview, Schedules, TotalSessions -ErrorAction SilentlyContinue
```

**Cross-Machine Reproducibility Note:** Exact day/time slot placements may vary across runs or laptops because OR-Tools CP-SAT executes multi-threaded constraint search within its per-section time budget, while all hard invariants (`24/24` complete assignments — `12` BIT + `12` ELEC, `216` expected sessions, `0` section/faculty/room overlaps, availability, capacity, room type, lunch break, and `<= 24h` faculty load cap) are enforced.

---

## 6. Scripted Instructor Walkthrough

1. **Login, Mandatory 2FA & Legal Terms Disclosure (`http://127.0.0.1:5173/login`):**
   - Sign in with the administrator email and password (`>= 12` chars), then complete **Two-step verification** with a live 6-digit TOTP code from the authenticator app. Explain that only the Department Head / Administrator has login access (with mandatory TOTP MFA and single-use recovery codes); faculty are scheduling entities, not login accounts.
   - **Terms of Use Gate (Draft Restriction):** If the account has not yet accepted the current version, `TermsAcceptanceGate` presents the institutional Terms of Use (`1.0-draft`, no effective date), the notice *"Draft pending college adoption — this text has not been approved by the college yet"*, the checkbox `I have read and accept the Terms of Use`, and the action `Accept and continue`.
     - **Do not record acceptance** until the institution has formally adopted the terms and the appropriate authorized person has approved/accepted them.
     - **Do not pre-accept or create acceptance records** merely to hide the warning or enable a demonstration, and **do not change** `TERMS_REQUIRE_ACCEPTANCE`, legal versions, effective dates, or acceptance records.
     - While the terms remain draft, leave the gate visible and disclose the restriction transparently; a full dashboard walkthrough requiring acceptance must wait for formal institutional approval.
2. **Department & Master Data Review:**
   - **Sections:** Show all `24` sections: **12 BIT** (`BIT-1A..3D` under *Industrial Technology*) and **12 ELEC** (`ELEC-1AE..3DE` under *BindTech Electronics*), organized into `16` `1st Semester` sections (`8` BIT + `8` ELEC) and `8` `2nd Semester` sections (`4` BIT + `4` ELEC).
   - **Subjects:** Show `0` unclassified subjects in *Subjects Needing Review*, explain shared minors (`GE101`, `GE102`, `MATH101`, `ELEC101`, `GE 7`, `GEE 3`, `FL 1`), cross-department shared major (`ELEC201`), and clearly label the `10` `DEM-E*` subjects as **synthetic demo placeholders**.
   - **Faculty & Rooms:** Show `23` active faculty (each `<= 24h/week`, Mon–Fri `07:00–19:00`) and `13` rooms (`7` lecture, `3` computer labs, `3` electronics labs, capacity `40–45`).
3. **24-Section Timetable & Conflict Prevention:**
   - On **Dashboard**, walk through representative BIT (blue accent) and ELEC (teal accent) schedules across Years 1–3 (`24` schedules, `216` total sessions).
   - Explain the **five conflict-protection layers**: (1) OR-Tools CP-SAT hard constraints, (2) per-term coordination lock + pre-write conflict gate, (3) server-side manual-edit conflict validation, (4) `ScheduleCompleteness` + publish-time cross-section conflict gate, and (5) published-reference delete guard.
4. **Controlled Lifecycle Demonstration:**
   - Select one representative BIT draft schedule (e.g., `BIT-3A`) and/or ELEC draft schedule (e.g., `ELEC-3AE`), demonstrate **Approve** (`draft -> approved`), **Publish** (`approved -> published`), **Print / PDF** (published timetable in Subject List and Weekly Grid views), and **Unpublish** (`published -> draft`) to restore clean draft state.
   - Note: Only published schedules appear in published-only faculty workload/schedule reports and Dashboard Print links.
5. **Reports & Honest Limitations Disclosure:**
   - Open **Reports** (`Overview`, `Faculty Load`, `Room Usage`, `Sections`, `Generation Logs`). Confirm Overview counts all 3 room categories (`7 lecture, 3 computer labs, 3 electronics labs`) and Room Usage accurately labels `Lecture`, `Computer Lab`, and `Electronics Lab`.
   - **Disclose transparently:**
     - **Generation Logs displays `0` rows** for batch-generated schedules because `POST /api/schedules/generate-batch` persists schedules/sessions atomically without writing `schedule_generation_logs` rows.
     - **Do NOT claim every schedule is mathematically `OPTIMAL`:** raw per-section CP-SAT statuses (`OPTIMAL` vs `FEASIBLE`) are not stored by batch generation; what is enforced is **100% subject/hour completeness and zero hard scheduling conflicts** across all `24` sections and `216` sessions.

---

## 7. Clean Shutdown & Secret Cleanup

1. Click **Log out** in the web UI (calls `POST /api/logout`, which revokes the Sanctum Bearer token and invalidates the stateful browser session).
2. Press `Ctrl+C` in Terminal 3 (Vite), Terminal 2 (Laravel `php.exe`), and Terminal 1 (FastAPI `uvicorn`).
3. Clear all secrets and process-scoped demo/database guard overrides in **every** PowerShell terminal used (never print secret values):
   ```powershell
   Remove-Item Env:DB_PASSWORD, Env:AI_ENGINE_AUTH_TOKEN, Env:ADMIN_INITIAL_PASSWORD, `
       Env:APP_ENV, Env:AI_ENGINE_ENV, `
       Env:ITFSS_DEMO_MODE, Env:ITFSS_DEMO_EXPECTED_DB, Env:ITFSS_DEMO_EXPECTED_USER, `
       Env:ITFSS_DEMO_EXPECTED_HOST, Env:ITFSS_DEMO_EXPECTED_PORT, `
       Env:AI_ENGINE_EXPECTED_DB, Env:AI_ENGINE_EXPECTED_USER, `
       Env:DB_CONNECTION, Env:DB_HOST, Env:DB_PORT, Env:DB_DATABASE, Env:DB_USERNAME, `
       Env:DB_URL, Env:DATABASE_URL, Env:AI_ENGINE_URL, Env:FRONTEND_URL `
       -ErrorAction SilentlyContinue
   Remove-Variable SharedToken, BearerToken, AuthHeaders, AdminPass, TotpCode -ErrorAction SilentlyContinue
   ```
4. Verify no orphan service processes or listeners remain on ports `8000`, `8001`, and `5173`:
   ```powershell
   Get-NetTCPConnection -LocalPort 8000,8001,5173 -State Listen -ErrorAction SilentlyContinue
   ```
   Expected: empty output (zero listeners).
