# Deployment Guide & Remaining Work

## AI-Assisted Student-Centered Constraint-Based Faculty, Classroom, and Laboratory Scheduling System

*Status: **Phase 3A + 3B source configuration and container packaging implemented; NOT yet deployed or production-validated.** Deployment-owner secret generation, PostgreSQL preflight/migrations, VPS provisioning, and post-deployment acceptance require explicit deployment-owner authorization.*

Companion docs: `Implementation_Status.md` (what exists), `System-Architecture.md` (how it fits
together), `Data-Privacy-and-Security.md` (data handling).

---

## 0. Where we actually are

| Check | Result |
|---|---|
| App works end-to-end locally | ✅ Yes — Laravel :8000, React :5173, FastAPI solver :8001, PostgreSQL :5432 |
| Backend tests | 289 tests / 1402 assertions (measured 2026-10-13, all passing) |
| Engine tests | ✅ 171 tests across 8 modules |
| Frontend build | ✅ clean (`tsc -b && vite build`) |
| Frontend lint | ✅ exit 0 — 0 errors / 0 warnings (cleared on `main`) |
| `Dockerfile` / `docker-compose.yml` | ✅ Implemented (`docker-compose.yml`, `docker/backend/`, `docker/ai-engine/`, `docker/frontend/`, `docker/caddy/Caddyfile`, `.dockerignore`) — static packaging only; not yet built/deployed on target host |
| CI (`.github/workflows`) | ✅ `.github/workflows/ci.yml` — `Lint & build`, `Secret scan`, `Guard & gate self-tests`, and packaging-guarded `Container & Caddy validation` on pushes and PRs to `main` |
| `Procfile` / `render.yaml` / `vercel.json` | ❌ none exists (Docker Compose VPS target selected) |
| `ai-engine/.env.example` | ✅ Added (`ai-engine/.env.example`, plus root `.env.deploy.example`, `frontend/.env.example`, and updated `backend/.env.example`) |
| Production config (env-driven URLs, real CORS, AI TLS) | ✅ Env-driven (`VITE_API_BASE_URL`, `FRONTEND_URL`, `AI_ENGINE_URL=https://engine:8001`, `AI_ENGINE_CA_BUNDLE`, `ai-engine/serve.py` mandatory TLS) |
| Production credentials | ✅ Universal `password` removed from `DatabaseSeeder`; requires explicit `ADMIN_INITIAL_PASSWORD` outside `testing` |

**Status of the three original pre-deployment blockers:**

1. **Seeded admin password** — Resolved in source via `backend/app/Support/AdminBootstrapConfig.php` and `DatabaseSeeder.php` (fail-closed `ADMIN_INITIAL_PASSWORD`; never overwrites an existing admin).
2. **Hardcoded URLs & AI transport** — Resolved in source (`frontend/src/context/auth.ts`, `backend/app/Services/AiEngineClient.php`, `AiEngineTransportPolicy::resolveTlsVerifyOption()`, and `ai-engine/serve.py` mandatory TLS for non-loopback binds).
3. **Deployment packaging** — Implemented as four-service Docker Compose packaging (`db`, `engine`, `api`, `web`); image build, secret provisioning, migrations, and live acceptance remain deployment-owner tasks.

---

## 1. First: make the app configurable (code/config changes only, ~1–2 hours)

Do this on a branch before touching any hosting. Every item is small and independently testable.

### 1.1 Frontend API base → build-time env var *(implemented)*
- **Where:** `frontend/src/context/auth.ts:10`
- **Implemented:** `const API_BASE_URL = import.meta.env.VITE_API_BASE_URL ?? 'http://127.0.0.1:8000/api'`
- It is exported from `frontend/src/context/auth.ts` and imported by every consumer page/utility.
- Production builds via `docker/frontend/Dockerfile`, `docker-compose.yml`, and `frontend/.env.example` default `VITE_API_BASE_URL=/api` for same-origin Caddy proxying (override with `https://<domain>/api` only if hosting the SPA on a separate origin).

### 1.2 Solver URL & Mandatory Internal TLS
- **Where:** `backend/app/Services/AiEngineClient.php`, `backend/app/Support/AiEngineTransportPolicy.php`, `backend/config/scheduling.php`, and `ai-engine/serve.py`.
- `ScheduleController.php` delegates to `AiEngineClient`, which validates `AI_ENGINE_URL` through `AiEngineTransportPolicy`.
- **Plaintext `http://` is refused for any non-loopback host.** Inside Docker Compose, set `AI_ENGINE_URL=https://engine:8001` and mount an externally provisioned internal CA certificate at `AI_ENGINE_CA_BUNDLE=/etc/ssl/certs/itfss-internal-ca.crt`.
- The AI engine starts via `python serve.py` on `0.0.0.0:8001` with `AI_ENGINE_REQUIRE_TLS=true` and read-only mounts for `AI_ENGINE_TLS_CERT_FILE=/run/secrets/engine.crt` (SAN `DNS:engine`) and `AI_ENGINE_TLS_KEY_FILE=/run/secrets/engine.key`. Certificate and hostname verification are never disabled.

### 1.3 CORS → the real domain
- **Where:** `backend/config/cors.php:9-13`
- **Now:** `FRONTEND_URL` env (default `http://localhost:5173`), plus `localhost:5173` and `localhost:3000`.
- Set `FRONTEND_URL=https://<domain>`. Keep or drop the localhost entries depending on whether dev
  machines will talk to the deployed API.
- **Gotcha already hit once:** `127.0.0.1` is *not* in this list. Never serve the frontend from
  `127.0.0.1` or you get an opaque "Failed to fetch".

### 1.4 Secrets out of tracked files + fail-closed admin bootstrap *(implemented)*
- Real `.env` files are gitignored (root `.gitignore`, `backend/.gitignore`) and excluded from Docker build contexts via `.dockerignore`.
- `DatabaseSeeder.php` no longer seeds a universal `password`: `backend/app/Support/AdminBootstrapConfig.php` fails closed outside `testing` unless `ADMIN_INITIAL_PASSWORD` (≥12 chars, non-default) is explicitly supplied, and never overwrites an existing administrator.
- If promoting a legacy local dataset (section 4), rotate the administrator password immediately after restore.
- Generate fresh `APP_KEY`, DB password, and token secrets per environment.
- **Shared AI-engine Bearer token (`AI_ENGINE_AUTH_TOKEN`):** Both the PHP backend and the Python AI engine must receive the same `AI_ENGINE_AUTH_TOKEN` through their respective process environments. The engine rejects unauthenticated requests on generation routes and fails closed if the variable is unset or empty.

### 1.5 `ai-engine/.env.example` *(implemented)*
- The engine reads its own optional `.env` from the `ai-engine/` root (`serve.py`, `api/app.py`, without overriding container environment variables) and reads `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, `AI_ENGINE_AUTH_TOKEN`, `AI_ENGINE_HOST`, `AI_ENGINE_PORT`, `AI_ENGINE_REQUIRE_TLS`, `AI_ENGINE_TLS_CERT_FILE`, and `AI_ENGINE_TLS_KEY_FILE`.
- `ai-engine/.env.example` ships all of those keys with safe, secret-free placeholders (never defaulting `DB_DATABASE` to `scheduling_system`).
- The engine has **no CORS middleware** and is never called by a browser — keep it that way and keep it
  off the public internet (see 3.3).

### 1.6 Frontend lint and TypeScript debt — cleared on `main`
- `npm run lint` exits 0 with **0 errors and 0 warnings**, and `npm run build` (`tsc -b && vite build`) passes cleanly on `main`.
- Historical clearance covered the original 11 lint errors (2026-10-13) followed by the remaining 5 React Hooks findings (`ReportsPage.tsx`, `RoomsPage.tsx`, `UsersPage.tsx`) and 7 `AuthContext`→`auth` TypeScript import fixes on `main`.
- `.github/workflows/ci.yml` gates on `Lint & build`, `Secret scan`, `Guard & gate self-tests`, and the 15-file guarded `Container & Caddy validation` on every push and pull request to `main` (see section 0).

### 1.7 Verify nothing regressed
```bash
cd backend && php artisan test                 # historical local baseline: 289 tests / 1402 assertions (do not run against production DB)
cd ai-engine && ./.venv/Scripts/python.exe -m unittest discover -s tests   # expect Python engine tests passing
cd frontend && npm run build && npm run lint   # expect clean build; lint exits 0 (0 errors, 0 warnings)
```

---

## 2. Second: package layout and operator-controlled startup

Implemented packaging files:

| Artifact | Purpose |
|---|---|
| `docker-compose.yml` | Four-service production Compose stack (`db`, `engine`, `api`, `web`) with fail-closed `${VAR:?}` checks |
| `docker/backend/Dockerfile` + `entrypoint.sh` | PHP 8.4-FPM production image (`pdo_pgsql`, `intl`, `bcmath`, `opcache`, `zip`), non-root `www-data`, no auto-migrate/seed |
| `docker/ai-engine/Dockerfile` | Python 3.14-slim image with `ai-engine/requirements.txt` and `serve.py` TLS launcher, non-root `appuser`, `2g` memory limit |
| `docker/frontend/Dockerfile` + `docker/caddy/Caddyfile` | Multi-stage Node 24 Alpine Vite build + Caddy 2 automatic HTTPS proxy (`80/443` only) forwarding `/api/*`, `/sanctum/*`, `/up` to `api:9000` |
| `.dockerignore` | Excludes `.env*`, private keys/certs, `.git`, `graphify-out`, local `vendor`/`node_modules`/`.venv`, and `recovery-*` |
| `.env.deploy.example`, `backend/.env.example`, `ai-engine/.env.example`, `frontend/.env.example` | Secret-free configuration templates (never default `DB_DATABASE` to `scheduling_system`) |

### Network exposure and TLS requirements

- `db` (`postgres:17-alpine`) and `engine` (`https://engine:8001`) sit strictly on `itfss_internal` (`internal: true`) with **zero published host ports**.
- `api` (`api:9000` PHP-FPM) sits strictly on `itfss_internal` with **zero published host ports**.
- `web` (Caddy 2) is the only service on `itfss_public` and publishes only `80:80` and `443:443`.
- Before starting the stack, the deployment owner must provision an internal CA certificate (`TLS_CA_CERT_PATH`) and an `engine` server certificate + private key (`ENGINE_TLS_CERT_PATH`, `ENGINE_TLS_KEY_PATH`, SAN `DNS:engine`) outside the repository and reference their host paths in the deployment environment.

#### Non-root AI engine TLS private-key permission model

The `engine` container runs as non-root `appuser` (primary group `appgroup`, created via Debian `addgroup --system appgroup` / `adduser --system --ingroup appgroup --no-create-home appuser` in `docker/ai-engine/Dockerfile`). A host private key with `0600 root:root` permissions is **not** readable by `appuser`, causing `ai-engine/serve.py` to fail closed on startup.

Apply least-privilege root-owned, group-readable permissions using the actual primary GID of `appuser` from the built `engine` image (never make `ENGINE_TLS_KEY_PATH` world-readable):

1. Build the `engine` image and query the configured non-root user's primary GID:
   ```bash
   docker compose --env-file /path/to/deploy.env build engine
   ENGINE_GID="$(docker compose --env-file /path/to/deploy.env run --rm --no-deps --entrypoint id engine -g)"
   ```
2. Set host ownership and permissions on the externally provisioned TLS files:
   ```bash
   sudo chown 0:0 "$TLS_CA_CERT_PATH" "$ENGINE_TLS_CERT_PATH"
   sudo chmod 0644 "$TLS_CA_CERT_PATH" "$ENGINE_TLS_CERT_PATH"
   sudo chown "0:${ENGINE_GID}" "$ENGINE_TLS_KEY_PATH"
   sudo chmod 0640 "$ENGINE_TLS_KEY_PATH"
   ```
3. Run a pre-start container-side readability preflight as non-root `appuser` against the exact Compose mount destinations (`/run/secrets/engine.crt`, `/run/secrets/engine.key`, `/etc/ssl/certs/itfss-internal-ca.crt`):
   ```bash
   docker compose --env-file /path/to/deploy.env run --rm --no-deps --entrypoint sh engine -c \
     'test "$(id -u)" != "0" && test -r /run/secrets/engine.crt && test -r /run/secrets/engine.key && test -r /etc/ssl/certs/itfss-internal-ca.crt'
   ```

### Operator-controlled startup, preflight, and migration sequence *(requires deployment-owner authorization)*

Containers **do not** run migrations or seeders automatically on startup. Once the deployment owner has generated secrets, provisioned TLS certificates, applied the `0640 0:${ENGINE_GID}` key permissions, and passed the pre-start readability preflight above:

1. Build and start the stack: `docker compose --env-file /path/to/deploy.env up -d --build` (deployment-owner authorized step only).
2. Run the department preflight check (when upgrading an existing dataset): `docker compose exec api php artisan departments:preflight --no-interaction` inside the Alpine `api` container (the `php:8.4-fpm-alpine` image does not install `bash`; on a `bash`-equipped host/runner, `backend/scripts/preflight-gate.sh` wraps `departments:preflight` and explicitly refuses `SOURCE_DATABASE=scheduling_system` unless `PREFLIGHT_ALLOW_SOURCE=1`).
3. Run migrations explicitly under operator control: `docker compose exec api php artisan migrate --force`.
4. Bootstrap the initial administrator account (only if no admin exists) by supplying a one-time `ADMIN_INITIAL_PASSWORD` (≥12 chars, non-default) and `ADMIN_INITIAL_EMAIL` via environment variable to an authorized seed/creation command, then unset the variable immediately.
5. Cache Laravel config/routes inside the running container: `docker compose exec api php artisan config:cache && docker compose exec api php artisan route:cache`.

### Backup, restore, and rollback *(deployment-owner authorized)*

- **Backup before any release or migration:** `docker compose exec -T db pg_dump -U "$DB_USERNAME" -d "$DB_DATABASE" -Fc > backup_$(date -u +%Y%m%dT%H%M%SZ).dump`
- **Restore:** stop `api` and `engine` writes (`docker compose stop api engine`), restore into the target database with `pg_restore --clean --if-exists -U "$DB_USERNAME" -d "$DB_DATABASE" < backup.dump`, and restart services.
- **Rollback:** check out the previous verified release tag, rebuild/restart the previous images, and restore the pre-release database dump if schema changes were applied.

---

## 3. Third: pick a host and deploy

### 3.1 Recommendation: a single small VPS running Docker Compose

**Ranking: VPS (Docker Compose) → Railway → Render (demo only) → Vercel (frontend only).**

Why the VPS wins for this project:

- **≥2 GB RAM** for the solver, PHP, and Postgres together. Hetzner from ~€5/mo, DigitalOcean from $4/mo.
- All four services live in one private network, so the Laravel → solver hop stays internal.
- No cold starts, no expiration, no private-networking restrictions.
- One `docker compose up -d` is the whole deploy; Caddy gives automatic TLS from a domain name.

Why the alternatives lose:

- **Render free tier** — 750 instance-hours/month, spins down after 15 minutes idle (~1 min wake),
  free Postgres **expires 30 days after creation** (deleted after a 14-day grace), the docs say
  "do not use for production", and **free web services cannot receive private network traffic** — which
  kills the Laravel → solver hop. Fine as a throwaway demo, not as the deployment.
- **Railway** — ~$5/mo Hobby, no real free tier, but multi-service with working private networking.
  Good middle option if you would rather not touch a server.
- **Fly.io** — cheapest raw compute, but CLI-first and unmanaged Postgres by default.
- **Vercel** — can host the React build and nothing else. Useful only for the frontend half.

### 3.2 Provision
1. Create the VPS (2 GB RAM / 1–2 vCPU, Ubuntu LTS).
2. Point an A record at it.
3. Install Docker + the Compose plugin.
4. Clone the repo, populate an external host-only `deploy.env` from `.env.deploy.example`, provision the external internal TLS CA + `engine` certificate/key files referenced by `TLS_CA_CERT_PATH`, `ENGINE_TLS_CERT_PATH`, and `ENGINE_TLS_KEY_PATH`, and apply the non-root `0640 0:${ENGINE_GID}` private-key ownership + readability preflight in section 2.
5. `docker compose --env-file /path/to/deploy.env up -d --build`.

### 3.3 Network shape
- Public: Caddy on 80/443 only (terminates TLS, serves the built frontend, proxies `/api` to PHP).
- Internal: Postgres 5432 and the solver 8001 — **published to no host port at all**.
- The solver is read-only against the DB and is never called from a browser, so it needs no CORS and no
  public listener.

---

## 4. Fourth: load the data

The app has no production seeder for real institutional data. Two options:

- **Fresh start:** `php artisan migrate --force`, create one admin via tinker, then enter the real
  sections / subjects / rooms / faculty through the UI. Cleanest for a real term.
- **Promote the working dataset:** `pg_dump` the local `scheduling_system` database and restore it
  into the container. Fastest for a defense demo — but remember to change the admin password
  immediately afterwards (step 1.4).

For a defense demo, promote the dataset **after** verifying the fresh instance migrates cleanly, so a
broken migration cannot surface during the presentation.

---

## 5. Fifth: verify the deployment (do not skip)

Run these against the deployed instance, not locally:

1. `https://<domain>/login` loads; login with the **new** admin password succeeds.
2. Dashboard → pick a real section → **Generate Schedule** → engine is reached and a draft appears
   (`POST /generate-schedule/{id}` must not 502).
3. Reports → Generation Logs renders the human-readable unscheduled reasons.
4. Approve → Publish, including the cross-section conflict gate rejecting a real clash.
5. Print both timetables and confirm the letterhead renders.
6. Confirm the solver port and Postgres port are **not** reachable from outside.
7. Confirm no `127.0.0.1` string remains in any production build output.

---

## 6. Later (not deploy blockers)

- **Signature-before-approval** — designed and agreed, not built: `Planned-Signature-Approval.md`.
  The open fork is whether a sub-Head tier's approval is a recommendation the Head then signs to
  publish, or whether signing itself is the approval.
- **Rename `/api/reports/conflicts`** — it returns generation logs, not conflicts. Left alone because
  renaming changes the public API.
- **Login rate limiting** — harden `POST /api/login` against brute force.
- **Role tiers** — `users.role` currently permits only `admin` and `faculty`; the `faculty` role is
  effectively dead (removed by
  `2026_09_08_000001_detach_faculty_users_and_add_name_to_faculties_table.php:38`), the whole API sits
  behind one `admin` group (`backend/routes/api.php:25`), and the frontend does no role gating. Any
  real multi-role rollout needs this designed first.
- **CI** — `.github/workflows/ci.yml` runs `Lint & build`, `Secret scan`, `Guard & gate self-tests`, and the packaging-guarded `Container & Caddy validation` on pushes and PRs to `main`. Still separate: database-backed PHPUnit and OR-Tools solver integration suites, which require PostgreSQL and solver runtimes.

---

## 7. The short answer to "what do we do next?"

Source configurability (section 1) and the four-service Docker Compose packaging (section 2) are now implemented in source. The next deployment-owner-authorized steps are: (1) verify container image builds and offline Caddy validation via CI `Container & Caddy validation`, (2) provision the target VPS, secrets (`deploy.env`), and internal TLS CA/server certificate outside the repository, and (3) execute the controlled startup, preflight, migration, initial admin bootstrap, and live verification checklist in sections 2 and 5.
