# ITFSS — Track A BIT/ELEC Instructor Demo Runbook (Windows)

**Target Scope:** 24-section BIT (`Industrial Technology`) + ELEC (`BindTech Electronics`) instructor demonstration using PostgreSQL `17.10`, Laravel `13` (`127.0.0.1:8000`), FastAPI + OR-Tools CP-SAT (`127.0.0.1:8001`), and React + Vite (`http://127.0.0.1:5173`).

> **CRITICAL SAFETY & SCOPE RULES**
> 1. **Fresh Dedicated Database Only:** Always run Track A against a **fresh, dedicated PostgreSQL 17 database** with a least-privilege non-superuser runtime role. **Never** run Track A against a legacy development database, forbidden test databases, or the previously verified MFA-enabled reference database (`itfss_demo_20261228`).
> 2. **Git Does Not Transfer Database Contents:** Cloning this repository transfers source code, migrations, seeders, and tests only — **never** PostgreSQL tables, admin accounts, passwords, or persisted generated schedules. A second laptop starts with **0 saved schedules** and must run migrations, `BitElecDemoPlaceholderSeeder`, `demo:bootstrap-admin`, and both semester generation batches locally.
> 3. **No Committed Secrets or Default Passwords:** Never use `password`, never commit `.env` files, and never export or commit PostgreSQL dumps. Supply all passwords and tokens only via interactive prompts or protected session environment variables.
> 4. **Synthetic Placeholder Disclosure:** All `DEM-E*` subjects, `DEMO-*` rooms, and `DEMO ...` faculty entries are synthetic placeholders for demonstrating 24-section BIT + ELEC scheduling — not official institutional Electronics curriculum.
> 5. **Track A Auth Scope:** This branch uses Sanctum Bearer-token admin login without MFA. Do not claim Track A enforces MFA.

---

## 1. Fresh Laptop vs Preserved Reference Database

| Environment | How to Handle |
|---|---|
| **Fresh Demo Laptop / Fresh Track A Database** | Provision a brand-new PostgreSQL 17 database and non-superuser runtime role -> run `php artisan migrate` -> `BitElecDemoPlaceholderSeeder` -> `departments:preflight` -> `demo:bootstrap-admin` -> start all 3 services -> generate Batch 1 (`1st Semester`, 16 sections) and Batch 2 (`2nd Semester`, 8 sections). |
| **Preserved MFA-Enabled Reference Database (`itfss_demo_20261228`)** | **Do NOT connect Track A to `itfss_demo_20261228`.** Both `DemoDatabaseTargetGuard` (Laravel) and `ai-engine/api/app.py` explicitly refuse `itfss_demo_20261228` to preserve it untouched as the historical reference dataset. |

---

## 2. One-Time Fresh Database Provisioning (PostgreSQL 17.10)

Connect to PostgreSQL `127.0.0.1:5432` as a local database administrator solely to create the dedicated database and least-privilege runtime role (replace placeholder names/passwords locally; never record passwords in files or shell history):

```sql
CREATE ROLE itfss_track_a_runtime
    LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS NOINHERIT
    PASSWORD '<enter-unique-runtime-password>';

CREATE DATABASE itfss_track_a_demo OWNER itfss_track_a_runtime;
```

Verify that the runtime role is non-superuser and holds `CONNECT` on `itfss_track_a_demo` and `USAGE, CREATE` on schema `public`.

---

## 3. Migrations, BIT/ELEC Seeding, and Standalone Admin Bootstrap

Open a Windows PowerShell terminal in `backend\`. Ensure `backend\bootstrap\cache\config.php` does not exist (`php artisan config:clear`), and set explicit process-scoped variables (clearing `DB_URL` and `DATABASE_URL` so nothing overrides discrete settings):

```powershell
$DemoDb   = "itfss_track_a_demo"
$DemoRole = "itfss_track_a_runtime"
$DbPassSec = Read-Host "Enter PostgreSQL runtime password for $DemoRole" -AsSecureString
$Bstr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($DbPassSec)
try {
    $env:DB_PASSWORD = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($Bstr)
} finally {
    [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($Bstr)
}

$env:DB_CONNECTION = "pgsql"
$env:DB_HOST = "127.0.0.1"
$env:DB_PORT = "5432"
$env:DB_DATABASE = $DemoDb
$env:DB_USERNAME = $DemoRole
$env:DB_URL = ""
$env:DATABASE_URL = ""
$env:ITFSS_DEMO_MODE = "true"
$env:ITFSS_DEMO_EXPECTED_DB = $DemoDb
$env:ITFSS_DEMO_EXPECTED_USER = $DemoRole

php artisan config:clear
php artisan migrate
php artisan db:seed --class=BitElecDemoPlaceholderSeeder
php artisan departments:preflight
php artisan demo:bootstrap-admin --expected-db=$DemoDb --expected-user=$DemoRole
```

**Expected Verification Counts After Seeding & Bootstrap:**
- `departments:preflight` exits `0` and prints **`READY`**.
- `2` departments (`BIT`, `ELEC`), `24` sections (`BIT-1A..3D` + `ELEC-1AE..3DE`, zero `BIT-*E`, zero `BSIT 1A`), `29` subjects (`19` reviewed + `10` synthetic `DEM-E*`), `23` active faculty, `13` available rooms, `148` `section_subjects`, `56` `faculty_subjects`, `1` administrator account.
- **Do NOT run `php artisan db:seed` (`DatabaseSeeder`) or `DemoDataSeeder`**, which would contaminate the 24-section BIT/ELEC dataset with legacy `BSIT 1A` or `BIT-*E` rows.

---

## 4. Starting the Three Services on Windows (3 Separate Terminals)

First generate a fresh session-only shared Bearer token (64 hex characters) for the Laravel <-> FastAPI link (keep it only in terminal memory, never committed to Git):

```powershell
$SharedToken = -join ((1..32) | ForEach-Object { "{0:x2}" -f (Get-Random -Maximum 256) })
```

### Terminal 1 — AI Scheduling Engine (`127.0.0.1:8001`)

```powershell
Set-Location "<repo>\ai-engine"
$env:DB_HOST = "127.0.0.1"
$env:DB_PORT = "5432"
$env:DB_DATABASE = "itfss_track_a_demo"
$env:DB_USERNAME = "itfss_track_a_runtime"
# Set $env:DB_PASSWORD via Read-Host -AsSecureString (same pattern as Section 3)
$env:DB_URL = ""
$env:DATABASE_URL = ""
$env:ITFSS_DEMO_MODE = "true"
$env:AI_ENGINE_EXPECTED_DB = "itfss_track_a_demo"
$env:AI_ENGINE_EXPECTED_USER = "itfss_track_a_runtime"
$env:AI_ENGINE_AUTH_TOKEN = "<paste-session-shared-token>"

.\.venv\Scripts\python.exe -m uvicorn api.app:app --host 127.0.0.1 --port 8001
```

### Terminal 2 — Laravel API (`127.0.0.1:8000`)

> **Why direct `php.exe -d max_execution_time=360` is required on Windows:**  
> `php artisan serve` spawns a child PHP built-in server that does **not** forward `-d` overrides and enforces PHP's default `max_execution_time=30`. Because generating all 16 First-Semester sections takes approximately 4 minutes (~249 seconds), `php artisan serve` aborts Batch 1 with HTTP `500 Maximum execution time of 30 seconds exceeded`. Launch `php.exe` directly with `-d max_execution_time=360`:

```powershell
Set-Location "<repo>\backend"
$env:DB_CONNECTION = "pgsql"
$env:DB_HOST = "127.0.0.1"
$env:DB_PORT = "5432"
$env:DB_DATABASE = "itfss_track_a_demo"
$env:DB_USERNAME = "itfss_track_a_runtime"
# Set $env:DB_PASSWORD via Read-Host -AsSecureString (same pattern as Section 3)
$env:DB_URL = ""
$env:DATABASE_URL = ""
$env:ITFSS_DEMO_MODE = "true"
$env:ITFSS_DEMO_EXPECTED_DB = "itfss_track_a_demo"
$env:ITFSS_DEMO_EXPECTED_USER = "itfss_track_a_runtime"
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

### Pre-Demo Health Checks (Non-Secret)

```powershell
Invoke-RestMethod http://127.0.0.1:8001/health   # expect status=ok, database=connected
Invoke-RestMethod http://127.0.0.1:8001/ready    # expect status=ready, schema=department_ownership
Invoke-WebRequest http://127.0.0.1:8000/up       # expect HTTP 200
```

---

## 5. Populating All 24 Schedules on a Fresh Database

Because a fresh database starts with **0 saved schedules**, run both term batches once before the instructor arrives (authenticated via `POST /api/login` using your locally bootstrapped admin password):

1. **Batch 1 — First Semester (`2026-2027`, `1st Semester`):** `16` sections (`8` BIT + `8` ELEC) -> expected `140` persisted sessions (~4 minutes).
   - Payload: `POST http://127.0.0.1:8000/api/schedules/generate-batch` with `{"academic_year":"2026-2027","semester_name":"1st Semester"}`.
2. **Batch 2 — Second Semester (`2026-2027`, `2nd Semester`):** `8` sections (`4` BIT + `4` ELEC) -> expected `76` persisted sessions (~2 minutes).
   - Payload: `POST http://127.0.0.1:8000/api/schedules/generate-batch` with `{"academic_year":"2026-2027","semester_name":"2nd Semester"}`.

**Cross-Machine Reproducibility Note:** Exact day/time slot placements may vary across runs or laptops because OR-Tools CP-SAT executes multi-threaded constraint search within its per-section time budget, while all hard invariants (`24/24` complete assignments, `216` sessions, `0` section/faculty/room overlaps, availability, capacity, room type, lunch break, and `<= 24h` faculty load cap) are preserved.

---

## 6. Scripted Instructor Walkthrough

1. **Login (`http://127.0.0.1:5173/login`):** Sign in with your bootstrapped administrator email and password (`>= 12` chars). Explain that only the Department Head / Administrator has login access; faculty are scheduling entities, not login accounts.
2. **Department & Master Data Review:**
   - **Sections:** Show all `24` sections (`BIT-1A..3D` under *Industrial Technology* and `ELEC-1AE..3DE` under *BindTech Electronics*).
   - **Subjects:** Show `0` unclassified subjects in *Subjects Needing Review*, explain shared minors (`GE101`, `GE102`, `MATH101`, `ELEC101`, `GE 7`, `GEE 3`, `FL 1`), cross-department shared major (`ELEC201`), and clearly label the `10` `DEM-E*` subjects as **synthetic demo placeholders**.
   - **Faculty & Rooms:** Show `23` active faculty (each `<= 24h/week`, Mon–Fri `07:00–19:00`) and `13` rooms (`7` lecture, `3` computer labs, `3` electronics labs, capacity `40–45`).
3. **24-Section Timetable & Conflict Prevention:**
   - On **Dashboard**, walk through representative BIT and ELEC schedules across Years 1–3 (`216` total sessions).
   - Explain the **five conflict-protection layers**: (1) OR-Tools CP-SAT hard constraints, (2) per-term coordination lock + pre-write conflict gate, (3) server-side manual-edit conflict validation, (4) `ScheduleCompleteness` + publish-time cross-section conflict gate, and (5) published-reference delete guard.
4. **Controlled Lifecycle Demonstration:**
   - Select one representative draft schedule (e.g., `BIT-3A`), demonstrate **Approve** (`draft -> approved`), **Publish** (`approved -> published`), **Print / PDF** (published-only printable timetable), and **Unpublish** (`published -> draft`) to restore clean draft state.
   - Note: Only published schedules appear in printable views and published-only faculty schedule reports.
5. **Reports & Honest Limitations Disclosure:**
   - Open **Reports** (`Overview`, `Faculty Load`, `Room Usage`, `Sections`, `Generation Logs`).
   - **Disclose transparently:**
     - **Generation Logs displays `0` rows** for batch-generated schedules because `POST /api/schedules/generate-batch` persists schedules/sessions atomically without writing `schedule_generation_logs` rows.
     - **Do NOT claim every schedule is mathematically `OPTIMAL`:** raw per-section CP-SAT statuses (`OPTIMAL` vs `FEASIBLE`) are not stored by batch generation; what is verified is **100% subject/hour completeness and zero hard scheduling conflicts** across all `24` sections and `216` sessions.

---

## 7. Clean Shutdown & Secret Cleanup

1. Click **Log out** in the web UI (revokes the Sanctum Bearer token via `POST /api/logout`).
2. Press `Ctrl+C` in Terminal 3 (Vite), Terminal 2 (Laravel `php.exe`), and Terminal 1 (FastAPI `uvicorn`).
3. Clear sensitive environment variables in every terminal used:
   ```powershell
   Remove-Item Env:DB_PASSWORD, Env:AI_ENGINE_AUTH_TOKEN, Env:ADMIN_INITIAL_PASSWORD -ErrorAction SilentlyContinue
   ```
4. Verify no orphan service processes or listeners remain on ports `8000`, `8001`, and `5173`:
   ```powershell
   Get-NetTCPConnection -LocalPort 8000,8001,5173 -State Listen -ErrorAction SilentlyContinue
   ```
   Expected: empty output (zero listeners).
