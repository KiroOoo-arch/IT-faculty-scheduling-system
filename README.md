# IT Faculty Scheduling System (ITFSS) — Track A BIT/ELEC Instructor Demo Release

**AI-Assisted Student-Centered Constraint-Based Faculty, Classroom, and Laboratory Scheduling System**  
*Lapu-Lapu City College — IT Department Capstone Project*

ITFSS automates faculty, classroom, and laboratory scheduling using Google OR-Tools CP-SAT (`ortools==9.15.6755`), subject classification and department ownership enforcement, five conflict-protection layers, and a controlled approval/publication workflow (`draft → approved → published → unpublish → draft`).

> **Scope Notice (Track A Release):** This branch (`demo/bit-elec-track-a-instructor-release`) is scoped specifically to the **24-section BIT + BindTech Electronics (`ELEC`) instructor demonstration** on top of `main`. Multi-factor authentication (MFA), Fairness Scorecard reporting, and production deployment provisioning are outside this Track A release.

---

## Architecture & Ports

| Service | Directory | Local URL / Port | Responsibility |
|---|---|---|---|
| **Web UI** | `frontend/` | `http://127.0.0.1:5173` | React 19 + TypeScript + Vite SPA (proxies `/api` and `/sanctum` to `:8000`) |
| **API** | `backend/` | `http://127.0.0.1:8000` | Laravel 13 + Sanctum Bearer auth, master-data CRUD, validation, approval/publish, DB persistence |
| **AI Engine** | `ai-engine/` | `http://127.0.0.1:8001` | Python FastAPI + OR-Tools CP-SAT solver (read-only against PostgreSQL; never writes schedules) |
| **Database** | PostgreSQL `17.10` | `127.0.0.1:5432` | Dedicated demo PostgreSQL database with a least-privilege non-superuser runtime role |

Laravel is the sole database writer; the AI Engine reads constraints from PostgreSQL and returns candidate schedules to Laravel for atomic persistence.

---

## Important Database & Git Separation Rules

1. **Git transfers source code only — never database contents.** Cloning or pulling this repository gives you migrations, seeders, tests, and code. It does **not** transfer PostgreSQL rows, user accounts, passwords, or pre-generated schedules. A fresh laptop starts with **0 saved schedules** until both semester batches are generated locally.
2. **Always create a fresh, dedicated PostgreSQL database for Track A.** Never reuse a development database, a forbidden test database, or the previously verified MFA-enabled reference database (`itfss_demo_20261228`).
3. **Fail-closed database safety (no silent fallbacks).** Both Laravel (`ITFSS_DEMO_MODE=true`) and the AI Engine (`ai-engine/api/app.py`) require explicit `DB_DATABASE` and `DB_USERNAME`, refuse default/forbidden database names and superuser roles (`postgres`/`root`), reject `DB_URL`/`DATABASE_URL` overrides in demo mode, and verify live `current_database()`, `current_user`, and non-superuser status.
4. **Never commit credentials or database dumps.** Supply secrets (`DB_PASSWORD`, `AI_ENGINE_AUTH_TOKEN`, `ADMIN_INITIAL_PASSWORD`, `APP_KEY`) only through untracked local environment files or protected process environment variables.

---

## Getting the Track A Professor Demo from GitHub

**Use the dedicated demo branch. Do not clone or pull this demo into an existing working directory that contains unrelated or uncommitted project work.** The protected canonical working directory should remain separate.

- Repository: [IT Faculty Scheduling System](https://github.com/KiroOoo-arch/IT-faculty-scheduling-system)
- Demo branch: `demo/bit-elec-track-a-instructor-release`
- Initial three-commit demo release baseline: `a5cab981d2002d1c3ae9e3d920a1184fa63e0773`
- Branch updates may add later documentation or maintenance commits; use the branch tip returned by GitHub rather than assuming the baseline remains the latest commit.

### Option A — First-time setup on a laptop (recommended)

Open PowerShell and choose a new destination directory that does not already exist. The example below uses `C:\ITFSS\Track-A-Demo`.

```powershell
$repoUrl = "https://github.com/KiroOoo-arch/IT-faculty-scheduling-system.git"
$branch = "demo/bit-elec-track-a-instructor-release"
$target = "C:\ITFSS\Track-A-Demo"

if (Test-Path $target) {
    throw "The destination already exists. Choose a new, empty directory; do not overwrite an existing project."
}

git clone --branch $branch --single-branch $repoUrl $target
if ($LASTEXITCODE -ne 0) {
    throw "Clone failed. Stop and inspect the Git error."
}

Set-Location $target
git branch --show-current
git status --short
git log -1 --oneline
git rev-parse HEAD
```

Confirm the branch is `demo/bit-elec-track-a-instructor-release` and the new clone has no uncommitted changes before continuing. The first clone downloads the source-code branch only; it does not copy PostgreSQL data, database users, passwords, or previously generated schedules.

### Option B — Update an existing clean Track A clone

Use this only inside a dedicated Track A clone. First check its working tree:

```powershell
git status --short
```

If this prints any changes, **stop**. Preserve and review those changes before updating; do not use reset, clean, stash, or discard commands as a shortcut.

When the working tree is clean:

```powershell
git fetch origin
git switch demo/bit-elec-track-a-instructor-release
git pull --ff-only origin demo/bit-elec-track-a-instructor-release

git branch --show-current
git status --short
git log -1 --oneline
git rev-parse HEAD
```

If the local branch does not exist yet, fetch first and create a tracking branch:

```powershell
git fetch origin
git switch --track -c demo/bit-elec-track-a-instructor-release origin/demo/bit-elec-track-a-instructor-release
```

Then use Option B for subsequent updates. The `--ff-only` option prevents Git from creating an unplanned merge commit.

### Important Git and data-safety rules

1. **Do not pull this branch into the protected canonical working directory** at `C:\Users\casia\IT-faculty-scheduling-system`. That directory has its own existing work and must remain separate.
2. Do not merge this demo branch into `main` as part of laptop setup. The demo branch is the intended checkout target.
3. Do not use `git reset --hard`, `git clean`, force-push, or destructive restore commands to resolve a checkout or pull problem. Stop and investigate instead.
4. Git transfers source code and Git history only. It does **not** transfer the demo database, saved schedules, administrator account, passwords, API tokens, or other secrets.
5. To configure a fresh laptop, follow the Windows prerequisites, dedicated PostgreSQL database provisioning, local secret setup, migrations, demo seeding, administrator bootstrap, and three-service startup instructions in the [Quick Start](#quick-start-windows--fresh-dedicated-demo-database) and [demo runbook](defense/04-DEMO-RUNBOOK.md).
6. Never commit `.env` files, credentials, database dumps, or private keys.
7. If Git reports a branch, authentication, or working-tree error, stop and resolve that specific issue before retrying. Do not switch to `main` as a workaround.

---

## BIT + ELEC 24-Section Synthetic Demo Dataset

The explicit demo seeder (`BitElecDemoPlaceholderSeeder`) seeds:

- **2 Departments:** `BIT` (`Industrial Technology`) and `ELEC` (`BindTech Electronics`)
- **24 Sections (`2026-2027`, Mon–Fri `07:00–19:00`):**
  - `BIT`: `BIT-1A..1D` (`1st Semester`), `BIT-2A..2D` (`2nd Semester`), `BIT-3A..3D` (`1st Semester`) — 12 sections
  - `ELEC`: `ELEC-1AE..1DE` (`1st Semester`), `ELEC-2AE..2DE` (`2nd Semester`), `ELEC-3AE..3DE` (`1st Semester`) — 12 sections
- **29 Subjects:** 19 reviewed BIT/shared subjects + **10 clearly labeled synthetic ELEC major placeholders (`DEM-E1-01` through `DEM-E3-04`, titled `DEMO ... (Placeholder)`)** — synthetic demo data only, not official institutional curriculum
- **23 Active Faculty** (`14` baseline + `9` `DEMO ...`), **13 Available Rooms** (`6` baseline + `7` `DEMO-*`), **148 `section_subjects`**, **56 `faculty_subjects`**

See [`backend/database/seeders/BIT_ELEC_DEMO_PLACEHOLDER_README.md`](backend/database/seeders/BIT_ELEC_DEMO_PLACEHOLDER_README.md) for the full dataset specification and [`defense/04-DEMO-RUNBOOK.md`](defense/04-DEMO-RUNBOOK.md) for the complete Windows instructor demonstration runbook.

---

## Quick Start (Windows — Fresh Dedicated Demo Database)

**Prerequisites:** PostgreSQL `17.10`, PHP `8.3+` (tested on `8.5.8`) + Composer, Python `3.11+` (tested on `3.14.6`), Node.js + npm.

### 1. Create a Fresh Dedicated PostgreSQL Database & Least-Privilege Runtime Role

Connect as a PostgreSQL administrator only to provision the fresh database and non-superuser role (choose a strong interactive password — never commit it):

```sql
CREATE ROLE itfss_track_a_runtime LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION PASSWORD '<strong-unique-password>';
CREATE DATABASE itfss_track_a_demo OWNER itfss_track_a_runtime;
```

### 2. Install Dependencies & Prepare Secret-Free Templates

```powershell
# Backend
cd backend
composer install
Copy-Item .env.example .env    # set APP_KEY via key:generate; set DB_* and AI_ENGINE_* locally (never commit .env)
php artisan key:generate
php artisan config:clear

# AI Engine
cd ..\ai-engine
python -m venv .venv
.\.venv\Scripts\python.exe -m pip install -r requirements.txt

# Frontend
cd ..\frontend
npm install
Copy-Item .env.example .env    # keeps VITE_API_BASE_URL=/api for Vite's loopback proxy
```

### 3. Migrate, Seed BIT/ELEC Data, and Bootstrap the Demo Administrator

Run with process-scoped environment variables pointing explicitly to your fresh database (`DB_URL=""`, `DATABASE_URL=""`, never running legacy `DatabaseSeeder` or `DemoDataSeeder`):

```powershell
cd backend
$env:DB_CONNECTION = "pgsql"
$env:DB_HOST = "127.0.0.1"
$env:DB_PORT = "5432"
$env:DB_DATABASE = "itfss_track_a_demo"
$env:DB_USERNAME = "itfss_track_a_runtime"
$env:DB_PASSWORD = "<interactive-runtime-password>"
$env:DB_URL = ""
$env:DATABASE_URL = ""
$env:ITFSS_DEMO_MODE = "true"
$env:ITFSS_DEMO_EXPECTED_DB = "itfss_track_a_demo"
$env:ITFSS_DEMO_EXPECTED_USER = "itfss_track_a_runtime"

php artisan migrate
php artisan db:seed --class=BitElecDemoPlaceholderSeeder
php artisan departments:preflight
php artisan demo:bootstrap-admin --expected-db=itfss_track_a_demo --expected-user=itfss_track_a_runtime
```

`demo:bootstrap-admin` prompts interactively (hidden input + confirmation) for a `>= 12`-character non-default administrator password, creates **only** the admin user, and refuses to overwrite existing accounts or run against forbidden databases.

### 4. Start the Three Services (3 Separate Terminals)

Use the same freshly generated 64-character `AI_ENGINE_AUTH_TOKEN` in Terminal 1 and Terminal 2 (never commit it):

```powershell
# Terminal 1 — FastAPI AI Engine (127.0.0.1:8001)
cd ai-engine
$env:DB_HOST = "127.0.0.1"
$env:DB_PORT = "5432"
$env:DB_DATABASE = "itfss_track_a_demo"
$env:DB_USERNAME = "itfss_track_a_runtime"
$env:DB_PASSWORD = "<interactive-runtime-password>"
$env:DB_URL = ""
$env:DATABASE_URL = ""
$env:ITFSS_DEMO_MODE = "true"
$env:AI_ENGINE_EXPECTED_DB = "itfss_track_a_demo"
$env:AI_ENGINE_EXPECTED_USER = "itfss_track_a_runtime"
$env:AI_ENGINE_AUTH_TOKEN = "<shared-64-char-secret>"
.\.venv\Scripts\python.exe -m uvicorn api.app:app --host 127.0.0.1 --port 8001
```

```powershell
# Terminal 2 — Laravel API (127.0.0.1:8000)
# IMPORTANT on Windows: launch php.exe directly with -d max_execution_time=360.
# Do NOT use `php artisan serve` for batch generation on Windows, because its child
# server enforces PHP's default 30-second max_execution_time while 16-section
# Batch 1 takes ~4 minutes.
cd backend
$env:DB_CONNECTION = "pgsql"
$env:DB_HOST = "127.0.0.1"
$env:DB_PORT = "5432"
$env:DB_DATABASE = "itfss_track_a_demo"
$env:DB_USERNAME = "itfss_track_a_runtime"
$env:DB_PASSWORD = "<interactive-runtime-password>"
$env:DB_URL = ""
$env:DATABASE_URL = ""
$env:ITFSS_DEMO_MODE = "true"
$env:ITFSS_DEMO_EXPECTED_DB = "itfss_track_a_demo"
$env:ITFSS_DEMO_EXPECTED_USER = "itfss_track_a_runtime"
$env:AI_ENGINE_URL = "http://127.0.0.1:8001"
$env:AI_ENGINE_AUTH_TOKEN = "<shared-64-char-secret>"
$env:FRONTEND_URL = "http://127.0.0.1:5173"
php.exe -d max_execution_time=360 -S 127.0.0.1:8000 -t public vendor\laravel\framework\src\Illuminate\Foundation\resources\server.php
```

```powershell
# Terminal 3 — Frontend SPA (http://127.0.0.1:5173)
cd frontend
npm run dev
```

Open **`http://127.0.0.1:5173`** in your browser. Follow [`defense/04-DEMO-RUNBOOK.md`](defense/04-DEMO-RUNBOOK.md) for batch generation (`1st Semester` 16 sections + `2nd Semester` 8 sections), timetable review, honest solver-status & Generation Logs disclosures, and clean shutdown.

---

## Known Limitations (Disclose Transparently During Demonstration)

- **Solver status (`OPTIMAL` vs `FEASIBLE`):** Term-level batch generation (`POST /api/schedules/generate-batch`) normalizes complete CP-SAT outcomes to `"generated"` and does not persist per-section raw CP-SAT statuses in `schedules`. Therefore, batch-generated schedules are proven **complete and hard-constraint conflict-free**, not mathematically proven `OPTIMAL`.
- **Generation Logs tab:** Batch generation persists `schedules` and `schedule_sessions` atomically without inserting `schedule_generation_logs` rows, so **Reports → Generation Logs** displays `0` rows for batch-generated timetables.
- **Exact slot reproducibility across machines:** Because CP-SAT runs multi-threaded search under a 15-second per-section time budget, a fresh laptop generating both batches produces valid, complete, conflict-free timetables whose exact day/time placements may differ from another machine's run.
- **Batch generation UI:** The React dashboard triggers single-section generation; 24-section term batch generation is invoked via the authenticated `POST /api/schedules/generate-batch` endpoint.

---

## Isolated Offline Test Commands (Requires Explicit Authorization Before Running)

- **Backend Track A isolated SQLite suite (never contacts PostgreSQL):**
  ```powershell
  cd backend
  php -d extension=pdo_sqlite vendor\bin\phpunit -c phpunit.demo-sqlite.xml --do-not-cache-result
  ```
- **AI Engine in-memory unit & 24-section oracle suite:**
  ```powershell
  cd ai-engine
  $env:PYTHONDONTWRITEBYTECODE = "1"
  .\.venv\Scripts\python.exe -m unittest discover -s tests -t tests
  ```
- **Frontend lint & build:**
  ```powershell
  cd frontend
  npm run lint
  npm run build
  ```

---

## License

Developed as an academic capstone project (Lapu-Lapu City College — IT Department).
