"""
Term-level sequential batch schedule generation for the AI scheduling engine.

Implements the contract consumed by PHP's
`ScheduleController::generateBatchWithEngine()`:
  - Selects all sections in one `(academic_year, semester_name)` term.
  - Preserves sections that already have a live (`draft`, `approved`, `published`)
    schedule, keeping their sessions and faculty load as constraints.
  - Orders remaining eligible sections deterministically (most-constrained-first,
    tie-breaking on normalized section name and section ID).
  - Runs `scheduler.generate_schedule()` sequentially, accumulating placed
    sessions and faculty teaching hours across the batch.
  - Returns `ok: True` only when every eligible section is completely and validly
    scheduled; otherwise returns `ok: False` with diagnostics and zero generated
    schedules so PHP persists nothing.
"""

import re
from typing import Any, Callable

from fastapi import HTTPException

from scheduler import generate_schedule
from time_slots import hhmm_to_minutes

LIVE_SCHEDULE_STATUSES = ("draft", "approved", "published")
HHMM_RE = re.compile(r"^(?:[01]\d|2[0-3]):[0-5]\d$")


def _normalize_name(name: Any) -> str:
    return str(name or "").strip().lower()


def _is_valid_hhmm(value: Any) -> bool:
    return isinstance(value, str) and HHMM_RE.match(value) is not None


def _session_overlaps(a: dict[str, Any], b: dict[str, Any]) -> bool:
    if int(a["day_of_week"]) != int(b["day_of_week"]):
        return False
    return int(a["start_minutes"]) < int(b["end_minutes"]) and int(b["start_minutes"]) < int(a["end_minutes"])


def _validate_placed_sessions(
    sessions: Any,
    accumulated_sessions: list[dict[str, Any]],
) -> tuple[bool, str | None]:
    if not isinstance(sessions, list) or not sessions:
        return False, "Solver returned no placed sessions."

    batch_local: list[dict[str, Any]] = []

    for sess in sessions:
        if not isinstance(sess, dict):
            return False, "Solver returned a malformed session entry."
        if sess.get("is_scheduled") is not True:
            return False, str(sess.get("reason") or "A required session could not be scheduled.")

        for int_key in ("subject_id", "faculty_id", "room_id", "day_of_week"):
            val = sess.get(int_key)
            if not isinstance(val, int) or isinstance(val, bool):
                return False, f"Invalid {int_key} in generated session."

        if sess["day_of_week"] < 1 or sess["day_of_week"] > 7:
            return False, "Invalid day_of_week in generated session."

        if sess.get("session_type") not in ("lecture", "laboratory"):
            return False, "Invalid session_type in generated session."

        start_time = sess.get("start_time")
        end_time = sess.get("end_time")
        if not _is_valid_hhmm(start_time) or not _is_valid_hhmm(end_time):
            return False, "Invalid HH:MM time in generated session."

        start_min = hhmm_to_minutes(start_time)
        end_min = hhmm_to_minutes(end_time)
        if end_min <= start_min:
            return False, "Generated session end_time must be after start_time."

        candidate = {
            "day_of_week": sess["day_of_week"],
            "start_minutes": start_min,
            "end_minutes": end_min,
            "faculty_id": sess["faculty_id"],
            "room_id": sess["room_id"],
        }

        for existing in accumulated_sessions + batch_local:
            if not _session_overlaps(candidate, existing):
                continue
            if existing.get("faculty_id") is not None and int(existing["faculty_id"]) == int(candidate["faculty_id"]):
                return False, "Generated session conflicts with an existing faculty booking."
            if existing.get("room_id") is not None and int(existing["room_id"]) == int(candidate["room_id"]):
                return False, "Generated session conflicts with an existing room booking."

        batch_local.append(candidate)

    return True, None


def _check_department_ownership(
    section: dict[str, Any],
    subjects: list[dict[str, Any]],
    authorized_departments: dict[int, set[int]],
) -> str | None:
    section_department_id = section.get("department_id")

    for candidate in subjects:
        classification = candidate.get("classification") or "unclassified"
        if classification == "minor":
            continue

        if classification != "major":
            return (
                f"{candidate['code']} has not been classified yet, so it cannot "
                "be scheduled. Classify it as a major (with its owning "
                "department) or as a minor / shared subject first."
            )

        owner = candidate.get("department_id")
        if owner is not None and section_department_id is not None:
            authorized = authorized_departments.get(candidate["id"], set())
            if int(section_department_id) in authorized:
                continue

        owner_label = (
            "no department (the major has no owner)"
            if owner is None
            else (candidate.get("department_name") or f"department #{owner}")
        )
        if section_department_id is None:
            target = f"section {section['name']}, which has no department"
        else:
            section_label = section.get("department_name") or f"department #{section_department_id}"
            target = f"section {section['name']} ({section_label})"

        return f"{candidate['code']} is a major subject of {owner_label} and cannot be scheduled for {target}."

    return None


def _as_minutes_flex(value: Any) -> int | None:
    """Minutes since midnight from an HH:MM string, an int minute count, or None."""
    if value is None:
        return None
    if isinstance(value, bool):
        return None
    if isinstance(value, (int, float)):
        return int(value)
    if isinstance(value, str):
        return hhmm_to_minutes(value)
    return None


def _capacity_preflight(
    cur: Any,
    academic_year: str,
    semester_name: str,
    eligible_rows: list[dict[str, Any]],
    subjects_by_section: dict[int, list[dict[str, Any]]],
    rooms: list[dict[str, Any]],
    accumulated_sessions: list[dict[str, Any]],
    parse_minutes_fn: Callable[[Any], int],
    parse_preferred_days_fn: Callable[[Any], list[int]],
    read_lunch_settings_fn: Callable[[Any], dict[str, Any]],
) -> tuple[bool, str | None, list[dict[str, Any]]]:
    """
    Fail-fast capacity preflight.

    Returns (blocked, reason, diagnostics). When blocked is True, the caller
    must not invoke the solver and must return a capacity_preflight_failed
    response. When blocked is False, the solver path proceeds unchanged.

    The preflight only proves infeasibility; it never produces false
    infeasibility from ambiguous or missing resource data.
    """
    diagnostics: list[dict[str, Any]] = []
    eligible_section_ids = [int(r["id"]) for r in eligible_rows]
    if not eligible_section_ids:
        return False, None, diagnostics

    # --- Gather all subject IDs across eligible sections ---
    all_subject_ids: set[int] = set()
    section_subject_map: dict[int, list[dict[str, Any]]] = {}
    for row in eligible_rows:
        sec_id = int(row["id"])
        subj_list = subjects_by_section.get(sec_id, [])
        section_subject_map[sec_id] = subj_list
        for s in subj_list:
            all_subject_ids.add(int(s["id"]))

    if not all_subject_ids:
        return False, None, diagnostics

    # --- Step 1: Room-minute lower-bound detection (aggregate) ---
    lecture_demand_minutes = 0
    for sec_id, subj_list in section_subject_map.items():
        for s in subj_list:
            if int(s.get("lecture_hours") or 0) > 0:
                lecture_demand_minutes += int(s["lecture_hours"]) * 60

    lecture_rooms = [r for r in rooms if r.get("type") == "lecture"]
    lunch = read_lunch_settings_fn(cur)
    b_start = None
    b_end = None
    if isinstance(lunch, dict) and lunch.get("enabled", True):
        b_start = _as_minutes_flex(lunch.get("start_minutes", lunch.get("start")))
        b_end = _as_minutes_flex(lunch.get("end_minutes", lunch.get("end")))
        if b_start is not None and b_end is not None and b_end <= b_start:
            b_start = None
            b_end = None

    # Union of all sections' days and windows. A section whose window is
    # absent, unparseable, or reversed makes the union unsound, so the
    # aggregate room check is treated as indeterminate rather than inferring a
    # window from bad data.
    all_days: set[int] = set()
    window_start: int | None = None
    window_end: int | None = None
    window_malformed = False

    def _window_bound(row: dict[str, Any], minutes_key: str, time_key: str) -> int | None:
        """One window bound, or None when it is absent or malformed.

        `hhmm_to_minutes(None)` returns 0, which would silently turn a missing
        window into midnight, so absence is detected before the parser is
        called. Values the parser would silently map to midnight are rejected
        rather than treated as a real 00:00 bound.
        """
        raw_minutes = row.get(minutes_key)
        if raw_minutes is not None:
            return _as_minutes_flex(raw_minutes)

        raw_time = row.get(time_key)
        if raw_time is None:
            return None
        if isinstance(raw_time, str):
            text = raw_time.strip()
            if not text:
                return None
            parts = text.split(":")
            if len(parts) not in (2, 3):
                return None
            try:
                hours = int(parts[0])
                minutes = int(parts[1])
            except (TypeError, ValueError):
                return None
            if not (0 <= hours <= 23 and 0 <= minutes <= 59):
                return None
        elif not (
            (isinstance(raw_time, (int, float)) and not isinstance(raw_time, bool))
            or (hasattr(raw_time, "hour") and hasattr(raw_time, "minute"))
        ):
            return None
        return parse_minutes_fn(raw_time)

    for row in eligible_rows:
        days = parse_preferred_days_fn(row.get("preferred_days"))
        all_days.update(days)
        s_m = _window_bound(row, "preferred_start_minutes", "preferred_start_time")
        e_m = _window_bound(row, "preferred_end_minutes", "preferred_end_time")
        if s_m is None or e_m is None or e_m < s_m:
            window_malformed = True
            continue
        window_start = s_m if window_start is None else min(window_start, s_m)
        window_end = e_m if window_end is None else max(window_end, e_m)

    room_blocked = False
    room_reason: str | None = None
    if (
        not lecture_rooms
        or not all_days
        or window_malformed
        or window_start is None
        or window_end is None
    ):
        # Missing or ambiguous room/window data: cannot prove a shortage.
        pass
    else:
        # Only subtract the lunch break when it overlaps the union window.
        break_overlap = 0
        if b_start is not None and b_end is not None:
            overlap_start = max(window_start, b_start)
            overlap_end = min(window_end, b_end)
            if overlap_end > overlap_start:
                break_overlap = overlap_end - overlap_start
        daily_span = window_end - window_start - break_overlap

        if daily_span <= 0:
            # A valid window with no usable time cannot hold lecture minutes.
            # Report a shortage only when there is lecture demand; zero demand
            # (e.g. a lab-only section) must not manufacture a failure.
            if lecture_demand_minutes > 0:
                room_blocked = True
                room_reason = (
                    f"Lecture-room capacity shortage: {lecture_demand_minutes} "
                    f"minutes of lecture demand but the usable daily window is "
                    f"{daily_span} minutes."
                )
                diagnostics.append({
                    "check": "room_minute_lower_bound",
                    "demand_minutes": lecture_demand_minutes,
                    "capacity_minutes": 0,
                    "lecture_rooms": len(lecture_rooms),
                    "days": len(all_days),
                    "daily_span_minutes": daily_span,
                })
        else:
            # Deduct preserved lecture-room occupancy from aggregate capacity.
            # We compute the union of occupied usable time per (room_id, day),
            # excluding lunch, clipped to the scheduling horizon.
            lecture_room_ids = {r["id"] for r in lecture_rooms}

            # Group preserved sessions by (room_id, day) for interval-union accounting.
            # Each entry will be a list of (start, end) intervals within the
            # scheduling window and outside lunch.
            occupied_by_room_day = {}
            for sess in accumulated_sessions:
                rid = sess.get("room_id")
                if rid not in lecture_room_ids:
                    continue
                day = sess.get("day_of_week")
                if day not in all_days:
                    continue
                start = sess.get("start_minutes", 0)
                end = sess.get("end_minutes", 0)
                if not isinstance(start, (int, float)) or not isinstance(end, (int, float)):
                    continue
                if end <= start:
                    continue

                clip_start = max(start, window_start)
                clip_end = min(end, window_end)
                if clip_end <= clip_start:
                    continue

                # Exclude lunch from the occupied interval, matching the solver's
                # exclude_break behavior. The break is a hard constraint: sessions
                # cannot overlap it, so it must not consume usable capacity.
                intervals = []
                if b_start is not None and b_end is not None and b_end > b_start:
                    if clip_end > b_start and clip_start < b_end:
                        if clip_start < b_start:
                            intervals.append((clip_start, min(clip_end, b_start)))
                        if clip_end > b_end:
                            intervals.append((max(clip_start, b_end), clip_end))
                    else:
                        intervals.append((clip_start, clip_end))
                else:
                    intervals.append((clip_start, clip_end))

                for iv_start, iv_end in intervals:
                    if iv_end > iv_start:
                        occupied_by_room_day.setdefault((rid, day), []).append((iv_start, iv_end))

            preserved_occupied_minutes = 0
            for (rid, day), intervals in occupied_by_room_day.items():
                if not intervals:
                    continue
                intervals.sort(key=lambda x: x[0])
                merged = []
                cur_start, cur_end = intervals[0]
                for iv_start, iv_end in intervals[1:]:
                    if iv_start <= cur_end:  # Overlaps or touches
                        cur_end = max(cur_end, iv_end)
                    else:
                        merged.append((cur_start, cur_end))
                        cur_start, cur_end = iv_start, iv_end

                merged.append((cur_start, cur_end))
                for iv_start, iv_end in merged:
                    preserved_occupied_minutes += iv_end - iv_start

            room_capacity_minutes = max(0,
                len(lecture_rooms) * len(all_days) * daily_span
                - preserved_occupied_minutes
            )
            if room_capacity_minutes < 0:
                room_capacity_minutes = 0
            if lecture_demand_minutes > room_capacity_minutes:
                room_blocked = True
                room_reason = (
                    f"Lecture-room capacity shortage: {lecture_demand_minutes} minutes "
                    f"of lecture demand exceeds {room_capacity_minutes} minutes of "
                    f"available lecture-room time across {len(lecture_rooms)} room(s)."
                )
                diagnostics.append({
                    "check": "room_minute_lower_bound",
                    "demand_minutes": lecture_demand_minutes,
                    "capacity_minutes": room_capacity_minutes,
                    "lecture_rooms": len(lecture_rooms),
                    "days": len(all_days),
                    "daily_span_minutes": daily_span,
                })

    if room_blocked:
        return True, room_reason, diagnostics

    # --- Step 2: Per-section room-minute lower bound ---
    # Each section's own lecture demand must fit within its own available
    # lecture-room capacity. A section can occupy only one room at a time, so
    # its per-section upper bound is days * daily_span (one room). The
    # aggregate check (Step 1) accounts for multiple rooms because different
    # sections can use separate rooms simultaneously.
    # This is an aggregate upper-bound comparison, not a contiguous-slot
    # feasibility analysis.
    for row in eligible_rows:
        sec_id = int(row["id"])
        sec_lecture_minutes = 0
        for s in section_subject_map.get(sec_id, []):
            if int(s.get("lecture_hours") or 0) > 0:
                sec_lecture_minutes += int(s["lecture_hours"]) * 60

        if sec_lecture_minutes == 0:
            continue

        sec_days = set(parse_preferred_days_fn(row.get("preferred_days")))
        s_m = _window_bound(row, "preferred_start_minutes", "preferred_start_time")
        e_m = _window_bound(row, "preferred_end_minutes", "preferred_end_time")

        if not sec_days or s_m is None or e_m is None or e_m < s_m:
            continue  # Ambiguous or reversed data: cannot prove infeasibility

        # Lunch break overlap with this section's own window
        sec_break_overlap = 0
        if b_start is not None and b_end is not None:
            overlap_start = max(s_m, b_start)
            overlap_end = min(e_m, b_end)
            if overlap_end > overlap_start:
                sec_break_overlap = overlap_end - overlap_start
        sec_daily_span = e_m - s_m - sec_break_overlap
        if sec_daily_span < 0:
            continue  # Defensive: a reversed window cannot prove infeasibility

        if sec_daily_span == 0:
            # The window is valid but leaves no usable time outside lunch. A
            # section with positive lecture demand can never be placed, so this
            # is a mathematically proven shortage rather than ambiguous data.
            diagnostics.append({
                "check": "section_room_minute_lower_bound",
                "section_id": sec_id,
                "demand_minutes": sec_lecture_minutes,
                "capacity_minutes": 0,
            })
            return True, (
                f"Section {sec_id} requires {sec_lecture_minutes} lecture minutes "
                f"but its preferred window leaves zero usable lecture-room minutes "
                f"outside the midday break."
            ), diagnostics

        sec_room_capacity = len(sec_days) * sec_daily_span
        if sec_lecture_minutes > sec_room_capacity:
            diagnostics.append({
                "check": "section_room_minute_lower_bound",
                "section_id": sec_id,
                "demand_minutes": sec_lecture_minutes,
                "capacity_minutes": sec_room_capacity,
            })
            return True, (
                f"Section {sec_id} requires {sec_lecture_minutes} lecture minutes "
                f"but only {sec_room_capacity} lecture-room minutes are available "
                f"in its preferred window (one room at a time)."
            ), diagnostics

    # --- Step 3: Sole-qualified-faculty workload lower-bound detection ---
    cur.execute(
        """
        SELECT DISTINCT f.id, f.name, f.max_teaching_load
        FROM faculties f
        JOIN faculty_subjects fs ON fs.faculty_id = f.id
        WHERE fs.subject_id = ANY(%s)
          AND f.is_active = true
          AND f.name IS NOT NULL
        ORDER BY f.id
        """,
        (sorted(all_subject_ids),),
    )
    faculty_rows = [dict(r) for r in cur.fetchall()]

    if not faculty_rows:
        # No qualified faculty at all: not a preflight shortage; let the
        # per-section "no_qualified_faculty" path handle it with better context.
        return False, None, diagnostics

    # Build subject -> set of qualified faculty IDs
    subject_qualified_faculty: dict[int, set[int]] = {sid: set() for sid in all_subject_ids}
    for f in faculty_rows:
        fid = int(f["id"])
        cur.execute("SELECT subject_id FROM faculty_subjects WHERE faculty_id = %s", (fid,))
        can_teach = {int(r["subject_id"]) for r in cur.fetchall()}
        for sid in can_teach:
            if sid in subject_qualified_faculty:
                subject_qualified_faculty[sid].add(fid)

    # Find faculties who are the SOLE qualified teacher for at least one subject
    sole_qualified_faculties: set[int] = set()
    for sid, fids in subject_qualified_faculty.items():
        if len(fids) == 1:
            sole_qualified_faculties.add(next(iter(fids)))

    if not sole_qualified_faculties:
        return False, None, diagnostics

    # Faculty max loads. A missing or null cap cannot be established
    # authoritatively, so that faculty's workload check is treated as
    # indeterminate and does not block the batch. Zero is a valid configured
    # cap and is preserved as-is.
    faculty_max_load: dict[int, float | None] = {}
    for f in faculty_rows:
        fid = int(f["id"])
        raw_cap = f.get("max_teaching_load")
        if raw_cap is None:
            faculty_max_load[fid] = None
        else:
            faculty_max_load[fid] = float(raw_cap)

    # Existing committed load for sole-qualified faculties (preserved sections)
    faculty_existing_load: dict[int, float] = {fid: 0.0 for fid in sole_qualified_faculties}
    for fid in sole_qualified_faculties:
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
            (fid, 0, academic_year, semester_name),
        )
        row = cur.fetchone()
        faculty_existing_load[fid] = float(row["total_hours"] or 0) if row else 0.0

    # Required hours per sole-qualified faculty (subjects where they're the only option)
    faculty_required_hours: dict[int, float] = {fid: 0.0 for fid in sole_qualified_faculties}
    for sid, fids in subject_qualified_faculty.items():
        if len(fids) == 1:
            fid = next(iter(fids))
            for sec_id, subj_list in section_subject_map.items():
                for s in subj_list:
                    if int(s["id"]) == sid:
                        faculty_required_hours[fid] += (
                            float(s.get("lecture_hours") or 0) + float(s.get("lab_hours") or 0)
                        )

    # Check for overload (lower bound exceeds cap). A missing or None cap is
    # indeterminate and does not block the batch on that faculty.
    for fid in sorted(sole_qualified_faculties):
        total_hours = faculty_existing_load[fid] + faculty_required_hours[fid]
        cap = faculty_max_load[fid]
        if cap is None:
            continue
        if total_hours > cap:
            diagnostics.append({
                "check": "sole_qualified_faculty_workload",
                "faculty_id": fid,
                "existing_load_hours": round(faculty_existing_load[fid], 2),
                "required_hours": round(faculty_required_hours[fid], 2),
                "total_lower_bound_hours": round(total_hours, 2),
                "max_teaching_load_hours": cap,
            })
            return True, (
                f"Faculty {fid} is the sole qualified teacher for subject(s) requiring "
                f"{faculty_required_hours[fid]:g} hours and already carries "
                f"{faculty_existing_load[fid]:g} hours of committed load, totaling "
                f"{total_hours:g}h which exceeds the {cap}h maximum teaching load."
            ), diagnostics

    return False, None, diagnostics


def _classify_section_failure(status: Any, solver_status: Any) -> str:
    """Classify a non-success section solver result for batch abort (D-01 / R-006).

    - Public ``UNKNOWN`` (or transitional ``INFEASIBLE`` with raw
      ``solver_status == "UNKNOWN"``) is classified as ``solver_unknown``.
    - Public ``MODEL_INVALID`` (or transitional ``INFEASIBLE`` with raw
      ``solver_status == "MODEL_INVALID"``) is classified as
      ``solver_model_invalid``.
    - Public ``ERROR`` is classified as ``solver_error``.
    - Proven ``INFEASIBLE`` (and ``PARTIAL`` / other incomplete outcomes) keep
      ``infeasible_section``.
    """
    if status == "UNKNOWN" or (status == "INFEASIBLE" and solver_status == "UNKNOWN"):
        return "solver_unknown"
    if status == "MODEL_INVALID" or (
        status == "INFEASIBLE" and solver_status == "MODEL_INVALID"
    ):
        return "solver_model_invalid"
    if status == "ERROR":
        return "solver_error"
    return "infeasible_section"


def _aborted_response(
    academic_year: str,
    semester_name: str,
    failure_category: str,
    sections_report: list[dict[str, Any]],
    preserved: list[dict[str, Any]],
    order: list[int],
    diagnostics: list[dict[str, Any]],
) -> dict[str, Any]:
    return {
        "ok": False,
        "term": {
            "academic_year": academic_year,
            "semester_name": semester_name,
        },
        "failure_category": failure_category,
        "sections": sections_report,
        "generated": [],
        "preserved": preserved,
        "order": order,
        "validation": {"passed": False},
        "diagnostics": diagnostics,
        "fairness_note": None,
    }


def _compute_future_sole_qualified_load(
    cur: Any,
    ordered_rows: list[dict[str, Any]],
    subjects_by_section: dict[int, list[dict[str, Any]]],
    all_subject_ids: set[int],
) -> list[dict[int, float]]:
    """
    For each position `pos` in `ordered_rows`, compute the mandatory teaching
    load (in hours) that each faculty member must preserve for *later* eligible
    sections (`ordered_rows[pos + 1:]`) where they are the SOLE active
    qualified instructor for a subject.

    This is a mathematically sound necessary condition: in any complete valid
    batch schedule, a sole-qualified instructor must teach all remaining
    sections of that subject, so reserving those hours prevents greedy earlier
    sections from exhausting that instructor on co-taught subjects and starving
    a later section. It never excludes any globally valid complete batch
    solution.
    """
    reservations: list[dict[int, float]] = [{} for _ in ordered_rows]
    if not all_subject_ids or len(ordered_rows) <= 1:
        return reservations

    cur.execute(
        """
        SELECT DISTINCT f.id, f.name, f.max_teaching_load
        FROM faculties f
        JOIN faculty_subjects fs ON fs.faculty_id = f.id
        WHERE fs.subject_id = ANY(%s)
          AND f.is_active = true
          AND f.name IS NOT NULL
        ORDER BY f.id
        """,
        (sorted(all_subject_ids),),
    )
    faculty_rows = [dict(r) for r in cur.fetchall()]
    if not faculty_rows:
        return reservations

    subject_qualified_faculty: dict[int, set[int]] = {sid: set() for sid in all_subject_ids}
    for f in faculty_rows:
        fid = int(f["id"])
        cur.execute("SELECT subject_id FROM faculty_subjects WHERE faculty_id = %s", (fid,))
        for r in cur.fetchall():
            sid = int(r["subject_id"])
            if sid in subject_qualified_faculty:
                subject_qualified_faculty[sid].add(fid)

    sole_faculty_by_subject: dict[int, int] = {
        sid: next(iter(fids))
        for sid, fids in subject_qualified_faculty.items()
        if len(fids) == 1
    }
    if not sole_faculty_by_subject:
        return reservations

    running_future: dict[int, float] = {}
    for pos in range(len(ordered_rows) - 1, -1, -1):
        reservations[pos] = dict(running_future)
        sec_id = int(ordered_rows[pos]["id"])
        for subj in subjects_by_section.get(sec_id, []):
            sid = int(subj["id"])
            sole_fid = sole_faculty_by_subject.get(sid)
            if sole_fid is None:
                continue
            hours = float(subj.get("lecture_hours") or 0) + float(subj.get("lab_hours") or 0)
            if hours > 0:
                running_future[sole_fid] = running_future.get(sole_fid, 0.0) + hours

    return reservations


def run_batch_generation(
    cur: Any,
    academic_year: str,
    semester_name: str,
    *,
    parse_minutes_fn: Callable[[Any], int],
    parse_preferred_days_fn: Callable[[Any], list[int]],
    read_lunch_settings_fn: Callable[[Any], dict[str, Any]],
    solver_fn: Callable[..., dict[str, Any]] = generate_schedule,
) -> dict[str, Any]:
    """
    Execute sequential batch scheduling for all unscheduled sections in one term.
    """
    cur.execute(
        "SELECT s.id, s.name, s.preferred_days, s.preferred_start_time, s.preferred_end_time, "
        "s.student_count, s.department_id, d.name AS department_name, "
        "s.academic_year, s.semester_name "
        "FROM sections s "
        "LEFT JOIN departments d ON d.id = s.department_id "
        "WHERE s.academic_year = %s AND s.semester_name = %s "
        "ORDER BY s.id",
        (academic_year, semester_name),
    )
    section_rows = [dict(row) for row in cur.fetchall()]
    if not section_rows:
        raise HTTPException(
            status_code=422,
            detail="No sections are registered for that academic year and semester.",
        )

    section_ids = [int(r["id"]) for r in section_rows]

    # Check live schedules in this term to identify preserved vs eligible sections.
    cur.execute(
        "SELECT id, section_id, status FROM schedules "
        "WHERE section_id = ANY(%s) AND status IN ('draft', 'approved', 'published') "
        "ORDER BY id",
        (section_ids,),
    )
    live_by_section: dict[int, list[dict[str, Any]]] = {}
    for row in cur.fetchall():
        live_by_section.setdefault(int(row["section_id"]), []).append(dict(row))

    ambiguous = [
        sec_id for sec_id, scheds in live_by_section.items() if len(scheds) > 1
    ]
    if ambiguous:
        raise HTTPException(
            status_code=422,
            detail="Batch generation aborted: a section has more than one live schedule.",
        )

    preserved: list[dict[str, Any]] = []
    eligible_rows: list[dict[str, Any]] = []
    sections_report: list[dict[str, Any]] = []

    for row in section_rows:
        sec_id = int(row["id"])
        live = live_by_section.get(sec_id, [])
        if live:
            preserved.append({
                "section_id": sec_id,
                "schedule_id": int(live[0]["id"]),
                "status": live[0]["status"],
            })
            sections_report.append({
                "section_id": sec_id,
                "status": "preserved",
            })
        else:
            eligible_rows.append(row)

    lunch = read_lunch_settings_fn(cur)

    # Rooms (institutional, shared across sections).
    cur.execute("SELECT id, name, type, capacity FROM rooms WHERE status = 'available' ORDER BY id")
    rooms = [dict(row) for row in cur.fetchall()]
    if not rooms and eligible_rows:
        return _aborted_response(
            academic_year,
            semester_name,
            "no_available_rooms",
            sections_report
            + [{"section_id": int(r["id"]), "status": "failed", "reason": "No available rooms found."} for r in eligible_rows],
            preserved,
            [int(r["id"]) for r in eligible_rows],
            [{"section_id": int(eligible_rows[0]["id"]), "reason": "No available rooms found."}],
        )

    # Existing live sessions from preserved sections in this term.
    cur.execute(
        """
        SELECT ss.day_of_week,
               to_char(ss.start_time, 'HH24:MI') AS start_time,
               to_char(ss.end_time, 'HH24:MI') AS end_time,
               ss.faculty_id, ss.room_id
        FROM schedule_sessions ss
        JOIN schedules sch ON sch.id = ss.schedule_id
        JOIN sections sec ON sec.id = sch.section_id
        WHERE sch.status IN ('draft', 'approved', 'published')
          AND sec.academic_year = %s
          AND sec.semester_name = %s
        """,
        (academic_year, semester_name),
    )
    accumulated_sessions: list[dict[str, Any]] = []
    for row in cur.fetchall():
        accumulated_sessions.append({
            "day_of_week": int(row["day_of_week"]),
            "start_minutes": parse_minutes_fn(row["start_time"]),
            "end_minutes": parse_minutes_fn(row["end_time"]),
            "faculty_id": row["faculty_id"],
            "room_id": row["room_id"],
        })

    # Pre-load subjects per eligible section so deterministic ordering can use
    # required hours alongside preferred days, window width, and normalized name.
    subjects_by_section: dict[int, list[dict[str, Any]]] = {}
    all_subject_ids: set[int] = set()
    for row in eligible_rows:
        sec_id = int(row["id"])
        cur.execute(
            """
            SELECT s.id, s.code, s.lecture_hours, s.lab_hours, s.lab_room_type,
                   s.classification, s.department_id, d.name AS department_name
            FROM subjects s
            JOIN section_subjects ss ON ss.subject_id = s.id
            LEFT JOIN departments d ON d.id = s.department_id
            WHERE ss.section_id = %s
            ORDER BY s.id
            """,
            (sec_id,),
        )
        subj_list = [dict(r) for r in cur.fetchall()]
        subjects_by_section[sec_id] = subj_list
        for s in subj_list:
            all_subject_ids.add(int(s["id"]))

    authorized_departments: dict[int, set[int]] = {}
    if all_subject_ids:
        cur.execute(
            "SELECT subject_id, department_id FROM subject_department_access "
            "WHERE subject_id = ANY(%s)",
            (sorted(all_subject_ids),),
        )
        for row in cur.fetchall():
            authorized_departments.setdefault(int(row["subject_id"]), set()).add(
                int(row["department_id"])
            )

    def _order_key(row: dict[str, Any]) -> tuple[int, int, int, str, int]:
        sec_id = int(row["id"])
        days = parse_preferred_days_fn(row["preferred_days"])
        start_m = parse_minutes_fn(row["preferred_start_time"])
        end_m = parse_minutes_fn(row["preferred_end_time"])
        req_hours = sum(
            int(s.get("lecture_hours") or 0) + int(s.get("lab_hours") or 0)
            for s in subjects_by_section.get(sec_id, [])
        )
        return (len(days), max(0, end_m - start_m), -req_hours, _normalize_name(row.get("name")), sec_id)

    ordered_rows = sorted(eligible_rows, key=_order_key)
    order = [int(r["id"]) for r in ordered_rows]

    # --- Fail-fast capacity preflight ---
    # Only runs once, before any solver invocation. If a mathematically proven
    # blocking shortage exists, return capacity_preflight_failed without
    # touching the solver.
    preflight_blocked, preflight_reason, preflight_diagnostics = _capacity_preflight(
        cur,
        academic_year,
        semester_name,
        eligible_rows,
        subjects_by_section,
        rooms,
        accumulated_sessions,
        parse_minutes_fn,
        parse_preferred_days_fn,
        read_lunch_settings_fn,
    )
    if preflight_blocked:
        return _aborted_response(
            academic_year,
            semester_name,
            "capacity_preflight_failed",
            sections_report
            + [
                {"section_id": int(r["id"]), "status": "failed", "reason": preflight_reason}
                for r in eligible_rows
            ],
            preserved,
            order,
            preflight_diagnostics,
        )

    future_sole_load_by_pos = _compute_future_sole_qualified_load(
        cur, ordered_rows, subjects_by_section, all_subject_ids
    )

    added_load_by_faculty: dict[int, float] = {}
    generated: list[dict[str, Any]] = []
    diagnostics: list[dict[str, Any]] = []

    for pos, row in enumerate(ordered_rows):
        sec_id = int(row["id"])
        section = {
            "id": sec_id,
            "name": row["name"],
            "preferred_days": parse_preferred_days_fn(row["preferred_days"]),
            "preferred_start_minutes": parse_minutes_fn(row["preferred_start_time"]),
            "preferred_end_minutes": parse_minutes_fn(row["preferred_end_time"]),
            "student_count": row.get("student_count") if row.get("student_count") is not None else 30,
            "department_id": row.get("department_id"),
            "department_name": row.get("department_name"),
            "lunch": lunch,
        }
        subjects = subjects_by_section.get(sec_id, [])

        if not subjects:
            reason = f"Section {sec_id} has no subjects assigned."
            sections_report.append({"section_id": sec_id, "status": "failed", "reason": reason})
            diagnostics.append({"section_id": sec_id, "reason": reason})
            return _aborted_response(
                academic_year, semester_name, "invalid_input",
                sections_report, preserved, order, diagnostics,
            )

        ownership_error = _check_department_ownership(section, subjects, authorized_departments)
        if ownership_error is not None:
            sections_report.append({"section_id": sec_id, "status": "failed", "reason": ownership_error})
            diagnostics.append({"section_id": sec_id, "reason": ownership_error})
            return _aborted_response(
                academic_year, semester_name, "department_ownership_violation",
                sections_report, preserved, order, diagnostics,
            )

        sec_subject_ids = [int(s["id"]) for s in subjects]
        cur.execute(
            """
            SELECT DISTINCT f.id, f.name, f.max_teaching_load
            FROM faculties f
            JOIN faculty_subjects fs ON fs.faculty_id = f.id
            WHERE fs.subject_id = ANY(%s)
              AND f.is_active = true
              AND f.name IS NOT NULL
            ORDER BY f.id
            """,
            (sec_subject_ids,),
        )
        faculty_rows = [dict(r) for r in cur.fetchall()]

        faculty: list[dict[str, Any]] = []
        for f in faculty_rows:
            fid = int(f["id"])
            cur.execute("SELECT subject_id FROM faculty_subjects WHERE faculty_id = %s", (fid,))
            can_teach = [int(r["subject_id"]) for r in cur.fetchall()]

            cur.execute(
                "SELECT day_of_week, start_time, end_time FROM faculty_availabilities WHERE faculty_id = %s",
                (fid,),
            )
            availability_rows = cur.fetchall()
            available_windows = []
            for arow in availability_rows:
                if arow["start_time"] is None or arow["end_time"] is None:
                    continue
                w_start = parse_minutes_fn(arow["start_time"])
                w_end = parse_minutes_fn(arow["end_time"])
                if w_end <= w_start:
                    continue
                available_windows.append({
                    "day_of_week": int(arow["day_of_week"]),
                    "start_minutes": w_start,
                    "end_minutes": w_end,
                })

            if availability_rows:
                available_days = sorted({w["day_of_week"] for w in available_windows})
            else:
                available_windows = []
                available_days = section["preferred_days"]

            raw_max_load = f.get("max_teaching_load")
            max_teaching_load = float(raw_max_load) if raw_max_load is not None else None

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
                (fid, sec_id, academic_year, semester_name),
            )
            total_hours_row = cur.fetchone()
            db_existing_hours = float(total_hours_row["total_hours"] or 0) if total_hours_row else 0.0
            existing_load_hours = db_existing_hours + added_load_by_faculty.get(fid, 0.0)
            reserved_future_hours = future_sole_load_by_pos[pos].get(fid, 0.0)
            effective_existing_load_hours = (
                existing_load_hours + reserved_future_hours
                if max_teaching_load is not None
                else existing_load_hours
            )

            faculty.append({
                "id": fid,
                "name": f["name"],
                "can_teach_subject_ids": can_teach,
                "available_days": available_days,
                "available_windows": available_windows,
                "max_teaching_load": max_teaching_load,
                "existing_load_hours": effective_existing_load_hours,
            })

        if not faculty:
            reason = "No faculty found who can teach any subject in this section."
            sections_report.append({"section_id": sec_id, "status": "failed", "reason": reason})
            diagnostics.append({"section_id": sec_id, "reason": reason})
            return _aborted_response(
                academic_year, semester_name, "no_qualified_faculty",
                sections_report, preserved, order, diagnostics,
            )

        try:
            result = solver_fn(section, subjects, faculty, rooms, list(accumulated_sessions))
        except Exception as exc:
            reason = f"Solver failed for section {sec_id}: {type(exc).__name__}."
            sections_report.append({"section_id": sec_id, "status": "failed", "reason": reason})
            diagnostics.append({"section_id": sec_id, "reason": reason})
            return _aborted_response(
                academic_year, semester_name, "solver_error",
                sections_report, preserved, order, diagnostics,
            )

        status = result.get("status") if isinstance(result, dict) else None
        if status not in ("OPTIMAL", "FEASIBLE"):
            solver_status = result.get("solver_status") if isinstance(result, dict) else None
            failure_category = _classify_section_failure(status, solver_status)
            reason = (
                (result.get("message") if isinstance(result, dict) else None)
                or f"Section {sec_id} could not be completely scheduled (status: {status})."
            )
            section_entry: dict[str, Any] = {
                "section_id": sec_id,
                "status": "failed",
                "reason": reason,
            }
            diagnostic_entry: dict[str, Any] = {
                "section_id": sec_id,
                "status": status,
                "reason": reason,
            }
            if status is not None:
                section_entry["engine_status"] = status
            if solver_status is not None:
                section_entry["solver_status"] = solver_status
                diagnostic_entry["solver_status"] = solver_status
            sections_report.append(section_entry)
            diagnostics.append(diagnostic_entry)
            return _aborted_response(
                academic_year, semester_name, failure_category,
                sections_report, preserved, order, diagnostics,
            )

        sessions = result.get("sessions", [])
        valid, validation_error = _validate_placed_sessions(sessions, accumulated_sessions)
        if not valid:
            sections_report.append({"section_id": sec_id, "status": "failed", "reason": validation_error})
            diagnostics.append({"section_id": sec_id, "reason": validation_error})
            return _aborted_response(
                academic_year, semester_name, "invalid_solver_output",
                sections_report, preserved, order, diagnostics,
            )

        generated.append({
            "section_id": sec_id,
            "sessions": sessions,
        })
        sections_report.append({
            "section_id": sec_id,
            "status": "generated",
        })

        for sess in sessions:
            start_min = hhmm_to_minutes(sess["start_time"])
            end_min = hhmm_to_minutes(sess["end_time"])
            accumulated_sessions.append({
                "day_of_week": sess["day_of_week"],
                "start_minutes": start_min,
                "end_minutes": end_min,
                "faculty_id": sess["faculty_id"],
                "room_id": sess["room_id"],
            })
            fid = int(sess["faculty_id"])
            added_load_by_faculty[fid] = added_load_by_faculty.get(fid, 0.0) + ((end_min - start_min) / 60.0)

    return {
        "ok": True,
        "term": {
            "academic_year": academic_year,
            "semester_name": semester_name,
        },
        "sections": sections_report,
        "generated": generated,
        "preserved": preserved,
        "order": order,
        "validation": {"passed": True},
        "diagnostics": [],
        "fairness_note": None,
    }
