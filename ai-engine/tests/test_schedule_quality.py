"""
Arrangement-independent quality invariants for the scheduling solver.

The other test modules pin specific solver outcomes (exact days, exact gaps,
frozen-span equality for a single scenario). Those are valuable, but they can
only complain about one arrangement. This module asks the complementary
question instead:

    For a representative set of inputs, does the timetable the solver returns
    satisfy every hard constraint re-derived independently from the raw inputs,
    and does it stay inside the daily-span budget the solver itself froze?

Every assertion here is a *property* of a valid schedule, so it holds for any
equally optimal arrangement and cannot flake when two solves legitimately
differ. Nothing compares two independently generated timetables, and nothing
depends on a session landing on a particular day, start time, or room.

The hard constraints are re-derived here (not read back out of the solver) from
the same input dicts `api/app.py` builds, so a regression in the solver's own
constraint code cannot hide behind a matching bug in a shared helper:

  * no faculty, room, or section self-overlap;
  * required contact hours / lecture-lab allocation preserved;
  * the midday break never overlapped;
  * classes inside the section window and on the 30-minute grid;
  * room type matches the session type and room capacity seats the section;
  * faculty qualified, available on the day, inside declared windows, and
    within both the remaining and total teaching-load caps;
  * conflicts with existing (cross-section) sessions avoided.

The soft side is checked only where the implementation gives a guarantee that
is independent of the chosen arrangement:

  * the total daily span never exceeds the span stage 1 used for the SAME
    solve (the compactness guard), and is compacted below it when possible;
  * the largest daily contact is minimized, so work is spread instead of
    concentrated into a one-day marathon (a soft preference, never a cap);
  * the latest dismissal is minimized among otherwise-equivalent timetables,
    with no fixed cutoff and no reward for leaving Friday free;
  * the preferences never reduce the number of scheduled sessions, and a
    timed-out quality solve keeps the valid primary timetable.

`TestStudentCentredQuality` pins each of those consequences on small,
deterministic scenarios; the hard-constraint checks are re-derived for every
scenario above so a quality gain can never hide a broken constraint.

The `TestNegativeControls` class proves these checks are not vacuous: each test
deliberately corrupts a valid schedule and asserts the corresponding violation
is detected. A check that cannot fail is not a check.
"""

import sys
import unittest
from pathlib import Path
from unittest import mock

sys.path.append(str(Path(__file__).resolve().parent.parent / "solver"))

from ortools.sat.python import cp_model  # noqa: E402

import scheduler  # noqa: E402
from scheduler import generate_schedule  # noqa: E402
from time_slots import hhmm_to_minutes, hours_to_minutes  # noqa: E402


# ---------------------------------------------------------------------------
# Fixture builders (same shapes api/app.py builds, matching the other modules)
# ---------------------------------------------------------------------------

def make_section(start="07:00", end="17:00", days=(1, 2, 3, 4, 5),
                 student_count=30, lunch=None):
    data = {
        "id": 1,
        "name": "BSIT 1A",
        "preferred_days": list(days),
        "preferred_start_minutes": hhmm_to_minutes(start),
        "preferred_end_minutes": hhmm_to_minutes(end),
        "student_count": student_count,
    }
    if lunch is not None:
        data["lunch"] = lunch
    return data


def make_subject(subject_id=1, code="PROG1", lecture_hours=2, lab_hours=0,
                 lab_room_type=None):
    return {
        "id": subject_id,
        "code": code,
        "lecture_hours": lecture_hours,
        "lab_hours": lab_hours,
        "lab_room_type": lab_room_type,
    }


def make_faculty(faculty_id=1, name="Prof. Test", subject_ids=None,
                 available_days=None, max_teaching_load=24,
                 existing_load_hours=0, available_windows=None):
    return {
        "id": faculty_id,
        "name": name,
        "can_teach_subject_ids": subject_ids if subject_ids is not None else [1],
        "available_days": available_days if available_days is not None else [1, 2, 3, 4, 5],
        "available_windows": available_windows or [],
        "max_teaching_load": max_teaching_load,
        "existing_load_hours": existing_load_hours,
    }


def make_room(room_id=1, name="R101", room_type="lecture", capacity=40):
    return {"id": room_id, "name": name, "type": room_type, "capacity": capacity}


def scheduled(result):
    return [s for s in result["sessions"] if s["is_scheduled"]]


def unscheduled(result):
    return [s for s in result["sessions"] if not s["is_scheduled"]]


# ---------------------------------------------------------------------------
# Independent re-derivation of the input's constraints
# ---------------------------------------------------------------------------

def _minutes(value, fallback=None):
    if value is None:
        return fallback
    if isinstance(value, str):
        return hhmm_to_minutes(value)
    return int(value)


def _bound(minutes_value, hours_value):
    """Resolve a time that may be minutes (int or 'HH:MM') or whole hours."""
    if minutes_value is not None:
        if isinstance(minutes_value, str):
            return hhmm_to_minutes(minutes_value)
        return int(minutes_value)
    if hours_value is not None:
        return hours_to_minutes(hours_value)
    return None


def as_hhmm(minutes):
    return f"{minutes // 60:02d}:{minutes % 60:02d}"


def read_window(section):
    start = section.get("preferred_start_minutes")
    if start is None:
        start = hours_to_minutes(section.get("preferred_start_hour", 0))
    end = section.get("preferred_end_minutes")
    if end is None:
        end = hours_to_minutes(section.get("preferred_end_hour", 24))
    return start, end


def read_break(section):
    lunch = section.get("lunch")
    if not isinstance(lunch, dict) or not lunch.get("enabled", True):
        return None
    start = _minutes(lunch.get("start_minutes"), _minutes(lunch.get("start")))
    end = _minutes(lunch.get("end_minutes"), _minutes(lunch.get("end")))
    if start is None or end is None or end <= start:
        return None
    return start, end


def expected_sessions(subjects):
    """(subject_id, session_type, duration_minutes) implied by the input."""
    out = []
    for s in subjects:
        if s["lecture_hours"] > 0:
            out.append((s["id"], "lecture", hours_to_minutes(s["lecture_hours"])))
        if s["lab_hours"] > 0:
            out.append((s["id"], "laboratory", hours_to_minutes(s["lab_hours"])))
    return out


def _overlap(a_start, a_end, b_start, b_end):
    return a_start < b_end and b_start < a_end


def validate_hard_constraints(section, subjects, faculty, rooms, existing, result):
    """
    Re-derive every hard constraint from the raw inputs and return a list of
    human-readable violations for `result`. An empty list means the schedule is
    valid for that input. Pure function of its arguments, so the negative
    controls can hand it a deliberately broken schedule.
    """
    violations = []
    window_start, window_end = read_window(section)
    brk = read_break(section)
    student_count = section.get("student_count", 30)
    subjects_by_id = {s["id"]: s for s in subjects}
    faculty_by_id = {f["id"]: f for f in faculty}
    rooms_by_id = {r["id"]: r for r in rooms}

    # --- required contact hours / lecture-lab allocation preserved ---
    got = sorted((s["subject_id"], s["session_type"]) for s in result["sessions"])
    want = sorted((sid, stype) for sid, stype, _ in expected_sessions(subjects))
    if got != want:
        violations.append(f"session allocation changed: got {got}, want {want}")

    placed = []
    for s in scheduled(result):
        missing = [k for k in ("subject_id", "session_type", "day_of_week",
                               "start_time", "end_time", "room_id", "faculty_id")
                   if k not in s]
        if missing:
            violations.append(f"session missing fields {missing}: {s}")
            continue

        start = hhmm_to_minutes(s["start_time"])
        end = hhmm_to_minutes(s["end_time"])
        day = s["day_of_week"]
        subject = subjects_by_id.get(s["subject_id"])
        room = rooms_by_id.get(s["room_id"])
        member = faculty_by_id.get(s["faculty_id"])
        tag = f"{s['session_type']}#{s['subject_id']} d{day} {s['start_time']}-{s['end_time']}"

        # --- inside the section window ---
        if start < window_start or end > window_end:
            violations.append(
                f"outside section window: {tag} (window {window_start}-{window_end})")

        # --- duration equals the declared contact hours ---
        if subject is None:
            violations.append(f"unknown subject: {tag}")
        else:
            hours = (subject["lecture_hours"] if s["session_type"] == "lecture"
                     else subject["lab_hours"])
            if end - start != hours_to_minutes(hours):
                violations.append(
                    f"contact hours wrong: {tag} = {end - start}min, "
                    f"want {hours_to_minutes(hours)}")

        # --- midday break is never overlapped ---
        if brk and _overlap(start, end, brk[0], brk[1]):
            violations.append(f"overlaps lunch break {brk}: {tag}")

        # --- classes start on the 30-minute grid ---
        if start % 30 != 0:
            violations.append(f"start not on the 30-minute grid: {tag}")

        # --- room type matches and room seats the section ---
        if room is None:
            violations.append(f"unknown room {s['room_id']}: {tag}")
        else:
            required = ("lecture" if s["session_type"] == "lecture"
                        else (subject or {}).get("lab_room_type"))
            if required is not None and room["type"] != required:
                violations.append(
                    f"room type mismatch: {tag} in {room['type']}, need {required}")
            if room["capacity"] < student_count:
                violations.append(
                    f"room too small: {tag} seats {room['capacity']} < {student_count}")

        # --- faculty qualification, day availability, declared windows ---
        if member is None:
            violations.append(f"unknown faculty {s['faculty_id']}: {tag}")
        else:
            if s["subject_id"] not in member["can_teach_subject_ids"]:
                violations.append(f"unqualified faculty for subject: {tag}")
            if day not in member["available_days"]:
                violations.append(f"faculty unavailable on day {day}: {tag}")
            windows = member.get("available_windows") or []
            if windows:
                inside = False
                for w in windows:
                    if w["day_of_week"] != day:
                        continue
                    w_start = _bound(w.get("start_minutes"), w.get("start_hour"))
                    w_end = _bound(w.get("end_minutes"), w.get("end_hour"))
                    if w_start is None or w_end is None:
                        continue
                    if w_start <= start and end <= w_end:
                        inside = True
                if not inside:
                    violations.append(f"outside faculty availability window: {tag}")

        placed.append((start, end, day, s, member, room))

    # --- no self-overlap / double-booking between scheduled sessions ---
    for i in range(len(placed)):
        for j in range(i + 1, len(placed)):
            s1, e1, d1, sess1, fac1, room1 = placed[i]
            s2, e2, d2, sess2, fac2, room2 = placed[j]
            if d1 != d2 or not _overlap(s1, e1, s2, e2):
                continue
            violations.append(
                f"section self-overlap: {sess1['subject_id']}/{sess1['session_type']} & "
                f"{sess2['subject_id']}/{sess2['session_type']} on d{d1}")
            if fac1 is not None and fac2 is not None and fac1["id"] == fac2["id"]:
                violations.append(f"faculty double-booked: faculty {fac1['id']} on d{d1}")
            if room1 is not None and room2 is not None and room1["id"] == room2["id"]:
                violations.append(f"room double-booked: room {room1['id']} on d{d1}")

    # --- teaching-load caps (remaining and total) ---
    used_by_faculty = {}
    for start, end, _, _, member, _ in placed:
        if member is not None:
            used_by_faculty[member["id"]] = used_by_faculty.get(member["id"], 0) + (end - start)
    for f in faculty:
        used = used_by_faculty.get(f["id"], 0)
        remaining = hours_to_minutes(f["max_teaching_load"] - f.get("existing_load_hours", 0))
        if used > remaining:
            violations.append(f"teaching load exceeded: faculty {f['id']} used {used} > {remaining}")
        total = used + hours_to_minutes(f.get("existing_load_hours", 0))
        if total > hours_to_minutes(f["max_teaching_load"]):
            violations.append(
                f"total load exceeded: faculty {f['id']} {total} > "
                f"{hours_to_minutes(f['max_teaching_load'])}min")

    # --- conflicts with existing cross-section sessions ---
    for ext in existing or []:
        ext_start = _bound(ext.get("start_minutes"), ext.get("start_hour"))
        ext_end = _bound(ext.get("end_minutes"), ext.get("end_hour"))
        if ext_start is None or ext_end is None:
            continue
        for start, end, day, sess, member, room in placed:
            if day != ext["day_of_week"] or not _overlap(start, end, ext_start, ext_end):
                continue
            if (ext.get("faculty_id") is not None and member is not None
                    and member["id"] == ext["faculty_id"]):
                violations.append(
                    f"clashes with existing faculty {ext['faculty_id']} on d{day}")
            if (ext.get("room_id") is not None and room is not None
                    and room["id"] == ext["room_id"]):
                violations.append(f"clashes with existing room {ext['room_id']} on d{day}")

    return violations


def total_span(result):
    """Total section-day span in minutes: sum over days of last end - first start."""
    by_day = {}
    for s in scheduled(result):
        by_day.setdefault(s["day_of_week"], []).append(s)
    total = 0
    for items in by_day.values():
        items.sort(key=lambda s: hhmm_to_minutes(s["start_time"]))
        total += (hhmm_to_minutes(items[-1]["end_time"])
                  - hhmm_to_minutes(items[0]["start_time"]))
    return total


def span_budget_for(**kwargs):
    """
    Run `generate_schedule` and return `(result, frozen_span)`, where
    `frozen_span` is the total daily span stage 1 used for THIS solve and the
    compactness guard therefore froze stage 2 to.

    Capturing the budget from the same solve keeps the span assertion
    arrangement-independent: it is checked against the very solve it
    constrained, never against a second, independently solved timetable.
    """
    captured = {}
    real = scheduler._span_minutes

    def spy(chosen, session_vars):
        value = real(chosen, session_vars)
        captured["span"] = value
        return value

    with mock.patch.object(scheduler, "_span_minutes", spy):
        result = generate_schedule(**kwargs)
    return result, captured.get("span")


def span_violates_budget(result, budget):
    """True when a result stretched a day past the budget it was given."""
    return total_span(result) > budget


def same_subject_day_pairs(result):
    """Count pairs of scheduled sessions of the SAME subject that share a day."""
    pairs = 0
    placed = scheduled(result)
    for i in range(len(placed)):
        for j in range(i + 1, len(placed)):
            if placed[i]["subject_id"] != placed[j]["subject_id"]:
                continue
            if placed[i]["day_of_week"] == placed[j]["day_of_week"]:
                pairs += 1
    return pairs


def total_contact(result):
    """Sum of the scheduled sessions' durations, in minutes."""
    return sum(
        hhmm_to_minutes(s["end_time"]) - hhmm_to_minutes(s["start_time"])
        for s in scheduled(result)
    )


def daily_contact(result):
    """`{day: contact minutes}` for the scheduled sessions."""
    by_day = {}
    for s in scheduled(result):
        by_day[s["day_of_week"]] = by_day.get(s["day_of_week"], 0) + (
            hhmm_to_minutes(s["end_time"]) - hhmm_to_minutes(s["start_time"])
        )
    return by_day


def max_daily_contact(result):
    """Largest per-day contact total, in minutes."""
    return max(daily_contact(result).values(), default=0)


def latest_end(result):
    """Latest scheduled end time, in minutes since midnight."""
    return max(
        (hhmm_to_minutes(s["end_time"]) for s in scheduled(result)),
        default=0,
    )


def used_days(result):
    """The set of days the section actually uses."""
    return {s["day_of_week"] for s in scheduled(result)}


def bad_transitions(result):
    """
    Consecutive same-day transitions between DIFFERENT subjects that leave less
    than the preferred 30-minute gap. This is the quantity the transition-gap
    preference minimizes.
    """
    by_day = {}
    for s in scheduled(result):
        by_day.setdefault(s["day_of_week"], []).append(s)
    count = 0
    for items in by_day.values():
        items.sort(key=lambda s: hhmm_to_minutes(s["start_time"]))
        for first, second in zip(items, items[1:]):
            if first["subject_id"] == second["subject_id"]:
                continue
            gap = hhmm_to_minutes(second["start_time"]) - hhmm_to_minutes(first["end_time"])
            if gap < 30:
                count += 1
    return count


def single_room_faculty(subjects, days=(1, 2, 3, 4, 5), start="07:00",
                        end="17:00", lunch=None, max_load=24):
    """A compact fixture: one room, one faculty qualified for every subject."""
    return dict(
        section=make_section(start, end, list(days), lunch=lunch),
        subjects=subjects,
        faculty=[make_faculty(1, subject_ids=[s["id"] for s in subjects],
                              max_teaching_load=max_load)],
        rooms=[make_room(1, "R101")],
    )


def run(**kwargs):
    """Solve a scenario, threading the optional existing sessions through."""
    existing = kwargs.pop("existing_sessions", None)
    return generate_schedule(kwargs.pop("section"), kwargs.pop("subjects"),
                             kwargs.pop("faculty"), kwargs.pop("rooms"),
                             existing or None)


# ---------------------------------------------------------------------------
# Representative scenarios (all deterministic, no random seed involved)
# ---------------------------------------------------------------------------

def quality_scenarios():
    return {
        # Two independent subjects, two faculty, one lecture room.
        "two_subjects_two_faculty": dict(
            section=make_section("07:00", "17:00", [1, 2, 3, 4, 5]),
            subjects=[make_subject(1, "PROG1", lecture_hours=2),
                      make_subject(2, "PROG2", lecture_hours=2)],
            faculty=[make_faculty(1, subject_ids=[1]),
                     make_faculty(2, "Prof. Two", subject_ids=[2])],
            rooms=[make_room(1, "R101")],
        ),
        # One subject whose lecture and laboratory need different rooms.
        "lecture_and_laboratory": dict(
            section=make_section("07:00", "17:00", [1, 2, 3, 4, 5]),
            subjects=[make_subject(1, "PROG1", lecture_hours=2, lab_hours=2,
                                   lab_room_type="computer_lab")],
            faculty=[make_faculty(1, subject_ids=[1])],
            rooms=[make_room(1, "R101"),
                   make_room(2, "LAB1", room_type="computer_lab")],
        ),
        # Three subjects sharing one day with a mandatory midday break.
        "midday_break_kept": dict(
            section=make_section("07:00", "18:00", [1],
                                 lunch={"enabled": True, "start": "12:00", "end": "13:00"}),
            subjects=[make_subject(1, "A", lecture_hours=2),
                      make_subject(2, "B", lecture_hours=3),
                      make_subject(3, "C", lecture_hours=2)],
            faculty=[make_faculty(1, subject_ids=[1, 2, 3])],
            rooms=[make_room(1, "R101")],
        ),
        # A narrow window on a half-hour boundary.
        "half_hour_window": dict(
            section=make_section("07:30", "09:30", [1, 2]),
            subjects=[make_subject(1, "A", lecture_hours=2)],
            faculty=[make_faculty(1, subject_ids=[1])],
            rooms=[make_room(1, "R101")],
        ),
        # Faculty may only teach on two of the section's five days.
        "faculty_day_availability": dict(
            section=make_section("07:00", "17:00", [1, 2, 3, 4, 5]),
            subjects=[make_subject(1, "A", lecture_hours=2),
                      make_subject(2, "B", lecture_hours=2)],
            faculty=[make_faculty(1, subject_ids=[1, 2], available_days=[1, 2])],
            rooms=[make_room(1, "R101")],
        ),
        # Faculty declares daily windows: sessions must sit inside them.
        "faculty_available_windows": dict(
            section=make_section("07:00", "17:00", [1, 2, 3, 4, 5]),
            subjects=[make_subject(1, "A", lecture_hours=2)],
            faculty=[make_faculty(
                1, subject_ids=[1],
                available_windows=[{"day_of_week": d,
                                    "start_minutes": 8 * 60,
                                    "end_minutes": 12 * 60} for d in (1, 2, 3, 4, 5)])],
            rooms=[make_room(1, "R101")],
        ),
        # Remaining teaching load is 4h while the section needs 6h.
        "teaching_load_cap": dict(
            section=make_section("07:00", "17:00", [1, 2, 3, 4, 5]),
            subjects=[make_subject(1, "A", lecture_hours=2),
                      make_subject(2, "B", lecture_hours=2),
                      make_subject(3, "C", lecture_hours=2)],
            faculty=[make_faculty(1, subject_ids=[1, 2, 3],
                                  max_teaching_load=6, existing_load_hours=2)],
            rooms=[make_room(1, "R101")],
        ),
        # The only lecture room is too small for the section.
        "room_capacity_too_small": dict(
            section=make_section("07:00", "17:00", [1, 2, 3, 4, 5], student_count=50),
            subjects=[make_subject(1, "A", lecture_hours=2)],
            faculty=[make_faculty(1, subject_ids=[1])],
            rooms=[make_room(1, "R101", capacity=40)],
        ),
        # A laboratory with no laboratory room available at all.
        "missing_laboratory_room": dict(
            section=make_section("07:00", "17:00", [1, 2, 3, 4, 5]),
            subjects=[make_subject(1, "A", lecture_hours=2, lab_hours=2,
                                   lab_room_type="computer_lab")],
            faculty=[make_faculty(1, subject_ids=[1])],
            rooms=[make_room(1, "R101")],
        ),
        # An existing session already occupies day 1 in the only room.
        "existing_session_conflict": dict(
            section=make_section("07:00", "17:00", [1, 2, 3, 4, 5]),
            subjects=[make_subject(1, "A", lecture_hours=2)],
            faculty=[make_faculty(1, subject_ids=[1])],
            rooms=[make_room(1, "R101")],
            existing_sessions=[{"day_of_week": 1, "start_minutes": 7 * 60,
                                "end_minutes": 9 * 60, "faculty_id": 1, "room_id": 1}],
        ),
    }


# ---------------------------------------------------------------------------
# Hard constraints: the returned schedule is valid for its own input
# ---------------------------------------------------------------------------

class TestHardConstraints(unittest.TestCase):
    def test_every_scenario_satisfies_all_hard_constraints(self):
        """
        Independently re-derives each constraint from the raw inputs; any
        violation is a real defect regardless of which arrangement the solver
        picked.
        """
        for name, kwargs in quality_scenarios().items():
            with self.subTest(scenario=name):
                result = run(**kwargs)
                self.assertNotEqual(result["status"], "ERROR", result)
                violations = validate_hard_constraints(
                    kwargs["section"], kwargs["subjects"], kwargs["faculty"],
                    kwargs["rooms"], kwargs.get("existing_sessions"), result)
                self.assertEqual(violations, [], f"{name}: {violations}")

    def test_every_unscheduled_session_explains_itself(self):
        """A session left out must carry a non-empty, human-readable reason."""
        for name, kwargs in quality_scenarios().items():
            with self.subTest(scenario=name):
                result = run(**kwargs)
                for s in unscheduled(result):
                    self.assertTrue(s.get("reason"), f"{name}: {s}")

    def test_room_capacity_and_missing_lab_are_reported_not_placed(self):
        """
        The two deliberately under-provisioned scenarios must leave work out
        (never place it in an impossible room) and say why.
        """
        capacity = run(**quality_scenarios()["room_capacity_too_small"])
        self.assertTrue(unscheduled(capacity))
        self.assertTrue(any("large enough" in s["reason"] for s in unscheduled(capacity)))

        missing_lab = run(**quality_scenarios()["missing_laboratory_room"])
        lab = [s for s in unscheduled(missing_lab) if s["session_type"] == "laboratory"]
        self.assertTrue(lab)
        self.assertIn("computer_lab", lab[0]["reason"])


# ---------------------------------------------------------------------------
# Soft preferences: only the guarantees that do not depend on the arrangement
# ---------------------------------------------------------------------------

class TestDailySpanBudget(unittest.TestCase):
    def test_result_never_stretches_past_its_own_frozen_stage_one_span(self):
        """
        The compactness guard freezes the stage-1 daily span as a hard budget.
        The budget is captured from the same solve, so this holds for whichever
        stage-1 arrangement the solver happened to pick.
            """
        scenarios_with_a_budget = 0
        for name, kwargs in quality_scenarios().items():
            with self.subTest(scenario=name):
                result, budget = span_budget_for(**kwargs)
                if budget is None:
                    continue  # no preference terms, so no guarded second stage
                scenarios_with_a_budget += 1
                self.assertLessEqual(
                    total_span(result), budget,
                    f"{name}: span {total_span(result)} exceeded frozen budget {budget}")
        self.assertGreater(scenarios_with_a_budget, 0,
                           "the span check never ran; it would be vacuous")


class TestPreferencesPreservePrimaryOutcome(unittest.TestCase):
    def test_preferences_never_reduce_the_scheduled_count(self):
        """
        The primary objective (number of scheduled sessions) is frozen before
        either preference is optimised, so disabling the preference terms must
        not change that count. This compares the *primary objective value* — a
        unique maximum — not two arrangements.
        """
        for name, kwargs in quality_scenarios().items():
            with self.subTest(scenario=name):
                with_prefs = run(**kwargs)
                with mock.patch.object(scheduler, "_gap_penalty_terms",
                                       lambda *a, **k: []), \
                     mock.patch.object(scheduler, "_same_subject_day_terms",
                                       lambda *a, **k: []):
                    without_prefs = run(**kwargs)
                self.assertEqual(len(scheduled(with_prefs)),
                                 len(scheduled(without_prefs)),
                                 f"{name}: preferences cost a session")


class TestSameSubjectDistribution(unittest.TestCase):
    def test_subject_components_are_spread_when_a_valid_split_exists(self):
        """
        A property, not a placement: when a subject's lecture and laboratory
        can sit on different days inside the frozen span, they must not share a
        day. This mirrors the discriminating scenario in
        test_same_subject_days.py but asserts only the arrangement-independent
        invariant.
        """
        kwargs = dict(
            section=make_section("07:00", "17:00", [1, 2]),
            subjects=[make_subject(1, "PROG101", lecture_hours=3, lab_hours=2,
                                   lab_room_type="computer_lab")],
            faculty=[make_faculty(1, subject_ids=[1])],
            rooms=[make_room(1, "R101"),
                   make_room(2, "LAB1", room_type="computer_lab")],
        )
        result = run(**kwargs)
        self.assertEqual(len(scheduled(result)), 2, result)
        self.assertEqual(same_subject_day_pairs(result), 0, result)


# ---------------------------------------------------------------------------
# SEC-SCHED-OPT-01B: student-centred quality objectives
#
# The primary objective (maximum scheduled sessions) is still never traded.
# Inside that plateau the solver now minimizes, in order: total daily span,
# largest daily contact, latest dismissal, then the existing same-subject and
# transition-gap preferences. These tests pin the observable consequences.
# ---------------------------------------------------------------------------

class TestStudentCentredQuality(unittest.TestCase):
    def test_preferences_never_cost_a_session(self):
        """
        The quality objectives are reached only after the scheduled count is
        frozen, so a roomy section keeps every session and a capped section
        still gets its maximum.
        """
        roomy = single_room_faculty(
            [make_subject(i, f"S{i}", lecture_hours=2) for i in (1, 2, 3, 4)],
            days=(1, 2),
        )
        result = run(**roomy)
        self.assertEqual(len(scheduled(result)), 4, result)
        self.assertEqual(unscheduled(result), [], result)

        capped = single_room_faculty(
            [make_subject(i, f"S{i}", lecture_hours=2) for i in (1, 2, 3, 4)],
            max_load=6,
        )
        capped_result = run(**capped)
        self.assertEqual(len(scheduled(capped_result)), 3, capped_result)
        self.assertEqual(capped_result["status"], "PARTIAL", capped_result)

    def test_span_is_minimized_to_the_contact_time(self):
        """
        Four 2h sessions over two days fit with no idle time, so the total
        daily span must collapse to exactly the total contact time.
        """
        kwargs = single_room_faculty(
            [make_subject(i, f"S{i}", lecture_hours=2) for i in (1, 2, 3, 4)],
            days=(1, 2),
        )
        result = run(**kwargs)
        self.assertEqual(len(scheduled(result)), 4, result)
        self.assertEqual(total_contact(result), 8 * 60, result)
        self.assertEqual(total_span(result), total_contact(result), result)

    def test_idle_is_reduced_to_the_unavoidable_break(self):
        """
        Three 2h sessions in one day with a 12:00-13:00 break cannot avoid that
        one-hour gap, but no additional idle time may be left around it.
        """
        kwargs = single_room_faculty(
            [make_subject(i, f"S{i}", lecture_hours=2) for i in (1, 2, 3)],
            days=(1,),
            lunch={"enabled": True, "start": "12:00", "end": "13:00"},
        )
        result = run(**kwargs)
        self.assertEqual(len(scheduled(result)), 3, result)
        self.assertEqual(total_contact(result), 6 * 60, result)
        # 6h of contact + the unavoidable 1h break.
        self.assertEqual(total_span(result), 7 * 60, result)
        self.assertEqual(total_span(result) - total_contact(result), 60, result)

    def test_work_is_spread_instead_of_concentrated_on_one_day(self):
        """
        Three 2h sessions over three available days: the largest daily contact
        must be one session, not a single 6h marathon.
        """
        kwargs = single_room_faculty(
            [make_subject(i, f"S{i}", lecture_hours=2) for i in (1, 2, 3)],
            days=(1, 2, 3),
        )
        result = run(**kwargs)
        self.assertEqual(len(scheduled(result)), 3, result)
        self.assertEqual(max_daily_contact(result), 2 * 60, result)
        self.assertEqual(len(used_days(result)), 3, result)

    def test_earlier_dismissal_is_preferred(self):
        """
        With span and daily contact tied, two 2h sessions must both start at
        07:00, so the section's latest dismissal is 09:00.
        """
        kwargs = single_room_faculty(
            [make_subject(i, f"S{i}", lecture_hours=2) for i in (1, 2)],
            days=(1, 2),
        )
        result = run(**kwargs)
        self.assertEqual(len(scheduled(result)), 2, result)
        self.assertEqual(max_daily_contact(result), 2 * 60, result)
        self.assertEqual(latest_end(result), 9 * 60, result)

    def test_a_free_day_is_not_forced_into_the_schedule(self):
        """
        Two 2h sessions have a five-day window but only need two days. A free
        Friday is neither rewarded nor penalized, and it is not invented.
        """
        kwargs = single_room_faculty(
            [make_subject(i, f"S{i}", lecture_hours=2) for i in (1, 2)],
            days=(1, 2, 3, 4, 5),
        )
        result = run(**kwargs)
        self.assertEqual(len(scheduled(result)), 2, result)
        self.assertEqual(len(used_days(result)), 2, result)
        self.assertLess(len(used_days(result)), 5, result)

    def test_lunch_and_faculty_availability_stay_hard(self):
        """
        The new soft objectives may not move a class into the break or onto a
        day the faculty does not work.
        """
        kwargs = dict(
            section=make_section(
                "07:00", "17:00", [1, 2, 3],
                lunch={"enabled": True, "start": "12:00", "end": "13:00"},
            ),
            subjects=[make_subject(i, f"S{i}", lecture_hours=2) for i in (1, 2, 3)],
            faculty=[make_faculty(1, subject_ids=[1, 2, 3],
                                  available_days=[1, 2])],
            rooms=[make_room(1, "R101")],
        )
        result = run(**kwargs)
        self.assertEqual(len(scheduled(result)), 3, result)
        self.assertTrue(used_days(result) <= {1, 2}, result)
        violations = validate_hard_constraints(
            kwargs["section"], kwargs["subjects"], kwargs["faculty"],
            kwargs["rooms"], None, result)
        self.assertEqual(violations, [], violations)

    def test_no_arbitrary_daily_contact_cap_is_invented(self):
        """
        A 12-hour single-day window with four 3h sessions must use all 12h. The
        only ceiling is the day itself, never an arbitrary contact cap.
        """
        kwargs = single_room_faculty(
            [make_subject(i, f"S{i}", lecture_hours=3) for i in (1, 2, 3, 4)],
            days=(1,),
            start="07:00",
            end="19:00",
        )
        result = run(**kwargs)
        self.assertEqual(len(scheduled(result)), 4, result)
        self.assertEqual(max_daily_contact(result), 12 * 60, result)
        self.assertLessEqual(max_daily_contact(result), 24 * 60, result)

    def test_existing_same_subject_and_gap_preferences_still_hold(self):
        """
        The new objectives refine ties but do not discard the two shipped
        preferences: a subject's components still spread across days when they
        can, and short different-subject transitions are still avoided.
        """
        # (a) Same-subject distribution: 3h lecture + 2h lab on two days.
        split = dict(
            section=make_section("07:00", "17:00", [1, 2]),
            subjects=[make_subject(1, "PROG101", lecture_hours=3, lab_hours=2,
                                   lab_room_type="computer_lab")],
            faculty=[make_faculty(1, subject_ids=[1])],
            rooms=[make_room(1, "R101"),
                   make_room(2, "LAB1", room_type="computer_lab")],
        )
        split_result = run(**split)
        self.assertEqual(len(scheduled(split_result)), 2, split_result)
        self.assertEqual(same_subject_day_pairs(split_result), 0, split_result)

        # (b) Transition gaps: with one day and a lunch break, the same-subject
        # pair can sit on the short side of the break, leaving both
        # different-subject transitions with a full 30+ minute gap.
        gap = dict(
            section=make_section(
                "07:00", "17:00", [1],
                lunch={"enabled": True, "start": "12:00", "end": "13:00"},
            ),
            subjects=[make_subject(1, "PAIR", lecture_hours=2, lab_hours=2,
                                   lab_room_type="computer_lab"),
                      make_subject(2, "OTHER", lecture_hours=2)],
            faculty=[make_faculty(1, subject_ids=[1, 2])],
            rooms=[make_room(1, "R101"),
                   make_room(2, "LAB1", room_type="computer_lab")],
        )
        gap_result = run(**gap)
        self.assertEqual(len(scheduled(gap_result)), 3, gap_result)
        # The same-subject pair is forced onto the only day, but the gap
        # preference still removes every short different-subject transition.
        self.assertEqual(same_subject_day_pairs(gap_result), 1, gap_result)
        self.assertEqual(bad_transitions(gap_result), 0, gap_result)

    def test_timeout_keeps_a_valid_incumbent(self):
        """
        If the quality solve runs out of time, the valid primary timetable must
        still be returned unchanged, with no lost sessions and no hard-constraint
        breakage.
        """
        kwargs = single_room_faculty(
            [make_subject(i, f"S{i}", lecture_hours=2) for i in (1, 2, 3)],
            days=(1, 2, 3),
        )
        real_solve = cp_model.CpSolver.Solve
        calls = {"count": 0}

        def timeout_second_solve(solver_self, model):
            calls["count"] += 1
            if calls["count"] >= 2:
                return cp_model.UNKNOWN
            return real_solve(solver_self, model)

        with mock.patch.object(cp_model.CpSolver, "Solve", timeout_second_solve):
            result = run(**kwargs)

        self.assertGreaterEqual(calls["count"], 2,
                                "the quality solve was never attempted")
        self.assertEqual(len(scheduled(result)), 3, result)
        self.assertEqual(result["solver_status"], "OPTIMAL", result)
        violations = validate_hard_constraints(
            kwargs["section"], kwargs["subjects"], kwargs["faculty"],
            kwargs["rooms"], None, result)
        self.assertEqual(violations, [], violations)


# ---------------------------------------------------------------------------
# Shared solver time budget (SEC-SCHED-OPT-01B.1)
#
# The primary (max sessions) and quality solves must share ONE 15-second
# budget: the primary solve gets the full remaining shared budget, and the
# quality solve is given only the time left after the primary solve.
# ---------------------------------------------------------------------------

class TestSharedSolverTimeBudget(unittest.TestCase):
    """
    The two solver phases share one monotonic deadline. The primary solve
    receives the full shared budget; after the primary solve the quality
    solve may only receive the *remaining* time. If the shared budget is
    exhausted, the quality solve is skipped and the primary incumbent is
    kept.
    """

    def setUp(self):
        # A scenario with four different subjects over two days: the quality
        # phase (span/contact/dismissal + preference terms) runs, so both
        # solver solves are exercised.
        self.kwargs = dict(
            section=make_section("07:00", "17:00", [1, 2]),
            subjects=[make_subject(i, f"S{i}", lecture_hours=2) for i in (1, 2, 3, 4)],
            faculty=[make_faculty(1, subject_ids=[1, 2, 3, 4], max_teaching_load=24)],
            rooms=[make_room(1, "R101")],
        )

    # --- helpers -----------------------------------------------------------

    def _install_fake_clock(self):
        clock = {"t": 0.0}

        def fake_monotonic():
            return clock["t"]

        patcher = mock.patch.object(scheduler.time, "monotonic", fake_monotonic)
        patcher.start()
        self.addCleanup(patcher.stop)
        return clock

    def _run_with_clock(self, kwargs=None, advance_after_first=0.0,
                        second_result=None):
        """
        Run `generate_schedule` with a fake monotonic clock. After the first
        (primary) solver call the clock is advanced by `advance_after_first`
        seconds; if `second_result` is not None the second (quality) solver
        call returns that value instead of solving.
        Returns (result, limits) where `limits` records the
        `max_time_in_seconds` value each Solve call was given.
        """
        clock = self._install_fake_clock()
        limits = []
        real_solve = cp_model.CpSolver.Solve

        def spy(self, model):
            limits.append(self.parameters.max_time_in_seconds)
            if advance_after_first and len(limits) == 1:
                clock["t"] += advance_after_first
            if second_result is not None and len(limits) == 2:
                return second_result
            return real_solve(self, model)

        with mock.patch.object(cp_model.CpSolver, "Solve", spy):
            result = run(**(kwargs if kwargs is not None else self.kwargs))
        return result, limits

    # --- tests -------------------------------------------------------------

    def test_primary_solve_gets_full_shared_budget(self):
        result, limits = self._run_with_clock(self.kwargs)
        self.assertGreaterEqual(len(limits), 1,
                                "the primary solve was never attempted")
        # The primary solve is given the whole shared budget.
        self.assertAlmostEqual(limits[0], 15.0, places=3)

    def test_quality_solve_gets_only_the_remaining_time(self):
        result, limits = self._run_with_clock(self.kwargs, advance_after_first=5.0)
        self.assertEqual(len(limits), 2,
                        "both solver phases should run when time remains")
        # Primary: full 15s. Quality: only the remaining 10s.
        self.assertAlmostEqual(limits[0], 15.0, places=3)
        self.assertAlmostEqual(limits[1], 10.0, places=3)
        # The quality limit must not exceed the remaining shared budget.
        self.assertLessEqual(limits[1], 15.0 - 5.0)

    def test_quality_solve_skipped_when_primary_consumes_budget(self):
        result, limits = self._run_with_clock(self.kwargs,
                                              advance_after_first=15.0)
        self.assertEqual(len(limits), 1,
                         "with the shared budget exhausted the quality solve "
                         "must be skipped")
        # The valid primary incumbent is preserved.
        self.assertEqual(len(scheduled(result)), 4, result)
        self.assertEqual(result["status"], "OPTIMAL", result)
        self.assertEqual(result["solver_status"], "OPTIMAL", result)

    def test_valid_primary_incumbent_preserved_when_quality_time_insufficient(self):
        # Advance past the shared deadline so no quality time remains.
        result, limits = self._run_with_clock(self.kwargs,
                                              advance_after_first=16.0)
        self.assertEqual(len(limits), 1,
                         "no quality solve should be attempted")
        self.assertEqual(len(scheduled(result)), 4, result)
        self.assertEqual(result["status"], "OPTIMAL", result)

    def test_quality_unknown_preserves_primary_incumbent(self):
        result, limits = self._run_with_clock(
            self.kwargs, advance_after_first=5.0, second_result=cp_model.UNKNOWN)
        self.assertEqual(len(limits), 2)
        self.assertAlmostEqual(limits[1], 10.0, places=3)
        # The primary incumbent is kept; the quality UNKNOWN does not
        # replace it.
        self.assertEqual(len(scheduled(result)), 4, result)
        self.assertEqual(result["status"], "OPTIMAL", result)
        self.assertEqual(result["solver_status"], "OPTIMAL", result)

    def test_successful_quality_solution_can_replace_primary_incumbent(self):
        """
        Use a scenario where the stage-1 span is not minimal: with the
        shared budget the quality solve still gets time, so the reported
        timetable's span is minimized (no idle); when the budget is
        exhausted after the primary, the span stays at the stage-1 value.
        """
        kwargs = dict(
            section=make_section(
                "07:00", "17:00", [1],
                lunch={"enabled": True, "start": "12:00", "end": "13:00"},
            ),
            subjects=[make_subject(i, f"S{i}", lecture_hours=2) for i in (1, 2, 3)],
            faculty=[make_faculty(1, subject_ids=[1, 2, 3], max_teaching_load=24)],
            rooms=[make_room(1, "R101")],
        )
        # With quality time available: span should be minimal (6h contact +
        # the unavoidable 1h break).
        result_with_quality, limits_with = self._run_with_clock(
            kwargs, advance_after_first=5.0)
        self.assertEqual(len(limits_with), 2)
        span_with = total_span(result_with_quality)
        # Without quality time (budget exhausted after primary): the span
        # is whatever the primary left, which is >= the quality minimum.
        result_without_quality, limits_without = self._run_with_clock(
            kwargs, advance_after_first=16.0)
        self.assertEqual(len(limits_without), 1)
        span_without = total_span(result_without_quality)
        self.assertLessEqual(span_with, span_without,
                             "the quality solve should not increase the span")
        self.assertEqual(span_with, 7 * 60, result_with_quality)


# ---------------------------------------------------------------------------
# Negative controls: prove each check can actually fail
# ---------------------------------------------------------------------------

class TestNegativeControls(unittest.TestCase):
    """
    Each test corrupts a valid schedule and asserts the corresponding violation
    is detected. Without these, a validator that always returned [] could look
    like a passing suite.
    """

    def _two_session_result(self):
        kwargs = dict(
            section=make_section("07:00", "17:00", [1, 2, 3]),
            subjects=[make_subject(1, "A", lecture_hours=2),
                      make_subject(2, "B", lecture_hours=2)],
            faculty=[make_faculty(1, subject_ids=[1, 2])],
            rooms=[make_room(1, "R101")],
        )
        return kwargs, run(**kwargs)

    def test_checker_accepts_a_valid_schedule(self):
        kwargs, result = self._two_session_result()
        self.assertEqual(len(scheduled(result)), 2, result)
        self.assertEqual(
            validate_hard_constraints(kwargs["section"], kwargs["subjects"],
                                      kwargs["faculty"], kwargs["rooms"], None, result),
            [])

    def test_detects_overlap_and_double_booking(self):
        kwargs, result = self._two_session_result()
        first, second = scheduled(result)
        second["day_of_week"] = first["day_of_week"]
        second["start_time"] = first["start_time"]
        second["end_time"] = first["end_time"]
        second["room_id"] = first["room_id"]
        violations = validate_hard_constraints(
            kwargs["section"], kwargs["subjects"], kwargs["faculty"],
            kwargs["rooms"], None, result)
        joined = " | ".join(violations)
        self.assertIn("self-overlap", joined, violations)
        self.assertIn("room double-booked", joined, violations)
        self.assertIn("faculty double-booked", joined, violations)

    def test_detects_lunch_break_overlap(self):
        kwargs = dict(
            section=make_section("07:00", "18:00", [1],
                                 lunch={"enabled": True, "start": "12:00", "end": "13:00"}),
            subjects=[make_subject(1, "A", lecture_hours=2)],
            faculty=[make_faculty(1, subject_ids=[1])],
            rooms=[make_room(1, "R101")],
        )
        result = run(**kwargs)
        target = scheduled(result)[0]
        target["start_time"], target["end_time"] = "12:30", "14:30"
        violations = validate_hard_constraints(
            kwargs["section"], kwargs["subjects"], kwargs["faculty"],
            kwargs["rooms"], None, result)
        self.assertTrue(any("lunch break" in v for v in violations), violations)

    def test_detects_lost_contact_hours(self):
        kwargs, result = self._two_session_result()
        target = scheduled(result)[0]
        start = hhmm_to_minutes(target["start_time"])
        target["end_time"] = as_hhmm(start + 30)  # 2h lecture shrunk to 30 min
        violations = validate_hard_constraints(
            kwargs["section"], kwargs["subjects"], kwargs["faculty"],
            kwargs["rooms"], None, result)
        self.assertTrue(any("contact hours wrong" in v for v in violations), violations)

    def test_detects_unqualified_or_unknown_faculty(self):
        kwargs, result = self._two_session_result()
        scheduled(result)[0]["faculty_id"] = 999
        violations = validate_hard_constraints(
            kwargs["section"], kwargs["subjects"], kwargs["faculty"],
            kwargs["rooms"], None, result)
        self.assertTrue(any("unknown faculty" in v for v in violations), violations)

    def test_detects_a_span_overrun(self):
        kwargs, result = self._two_session_result()
        span = total_span(result)
        self.assertGreater(span, 0)              # the control is meaningful
        self.assertFalse(span_violates_budget(result, span))
        self.assertTrue(span_violates_budget(result, span - 1))


if __name__ == "__main__":
    unittest.main()
