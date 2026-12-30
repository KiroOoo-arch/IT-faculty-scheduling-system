# BIT + ELEC Synthetic Demo Placeholder Dataset

> **SYNTHETIC DEMO DATA ONLY — NOT OFFICIAL CURRICULUM**
>
> All `DEM-E*` subject codes, `DEMO-*` rooms, and `DEMO ...` faculty entries defined in `BitElecDemoPlaceholderSeeder.php` are **synthetic placeholders** created exclusively for demonstrating a 24-section BIT + BindTech Electronics (`ELEC`) scheduling workflow.
>
> They are **not** official institutional Electronics subjects, faculty, or rooms, and are **never** seeded by `DatabaseSeeder` or registered in `DepartmentSeeder`. Replace them once the authoritative institutional Electronics curriculum is supplied.

## Explicit Demo-Only Activation on a Fresh Dedicated Database (Requires Separate Authorization)

> **Never run Track A against a legacy development database, a forbidden test database, or the
> preserved MFA-enabled reference database (`itfss_demo_20261228`).** Always provision a fresh
> dedicated PostgreSQL 17 database and non-superuser runtime role first, and do **not** run
> `DatabaseSeeder` or `DemoDataSeeder` (which would insert unrelated `BSIT 1A` / `BIT-*E` data).

```powershell
# Supply explicit DB_CONNECTION=pgsql, DB_HOST=127.0.0.1, DB_PORT=5432, DB_DATABASE=<fresh_demo_db>,
# DB_USERNAME=<runtime_role>, DB_PASSWORD=<interactive>, DB_URL="", DATABASE_URL="",
# ITFSS_DEMO_MODE=true, ITFSS_DEMO_EXPECTED_DB=<fresh_demo_db>, ITFSS_DEMO_EXPECTED_USER=<runtime_role>
php artisan migrate
php artisan db:seed --class=BitElecDemoPlaceholderSeeder
php artisan departments:preflight
php artisan demo:bootstrap-admin --expected-db=<fresh_demo_db> --expected-user=<runtime_role>
```

> **Note:** Git transfers migrations and seeders only, not database rows or pre-generated
> timetables. A fresh database starts with `0` schedules until both semester batches (`1st Semester`
> 16 sections + `2nd Semester` 8 sections) are generated locally. See `defense/04-DEMO-RUNBOOK.md`.

## Structure Summary

- **24 Demo Sections (`2026-2027`, Mon–Fri `07:00–19:00`, no `BIT-*E` sections):**
  - **BIT (`Industrial Technology`):** `BIT-1A..1D` (`1st Semester`, 40 students), `BIT-2A..2D` (`2nd Semester`, 35 students), `BIT-3A..3D` (`1st Semester`, 30 students) — 12 sections.
  - **ELEC (`BindTech Electronics`):** `ELEC-1AE..1DE` (`1st Semester`, 40 students), `ELEC-2AE..2DE` (`2nd Semester`, 35 students), `ELEC-3AE..3DE` (`1st Semester`, 30 students) — 12 sections.
- **Synthetic ELEC Majors (`classification = 'major'`, owned by `ELEC`, `[ELEC]`-only access):**
  - Year 1 (`1st Semester`): `DEM-E1-01` (2h lec + 3h `electronics_lab`), `DEM-E1-02` (3h lec)
  - Year 2 (`2nd Semester`, alongside reviewed `ELEC201`): `DEM-E2-01` (2h + 3h `electronics_lab`), `DEM-E2-02` (2h + 3h `electronics_lab`), `DEM-E2-03` (2h + 3h `computer_lab`), `DEM-E2-04` (3h lec)
  - Year 3 (`1st Semester`): `DEM-E3-01` (2h + 3h `electronics_lab`), `DEM-E3-02` (2h + 3h `electronics_lab`), `DEM-E3-03` (3h lec), `DEM-E3-04` (3h lec)
- **Preserved Shared Minors & Cross-Department Major:**
  - `GE101`, `GE102`, `MATH101`, `ELEC101` (Year 1), `GE 7`, `GEE 3`, `FL 1` (Year 3) retain `classification = 'minor'` from `DepartmentSeeder` (`ELEC101` is intentionally not reclassified).
  - `ELEC201` (Year 2) retains `classification = 'major'`, owner `ELEC`, `subject_department_access = [ELEC, BIT]`.
- **Synthetic Demo Capacity Additions (all `max_teaching_load = 24h`, rooms `>= 40` seats):**
  - 7 rooms: `DEMO-R301..R304` (`lecture`), `DEMO-ELC2..ELC3` (`electronics_lab`), `DEMO-LAB4` (`computer_lab`).
  - 9 faculty: 3 `DEMO Instr. ... (Shared Minors)` + 6 `DEMO Engr. ... (ELEC)`.
