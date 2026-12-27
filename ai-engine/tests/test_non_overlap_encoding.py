"""
Regression tests for the same-day non-overlap encoding in
`ai-engine/solver/scheduler.py::generate_schedule`.

The rule under test: two sessions sharing a constrained resource on the same
day must not overlap, *regardless of their `sessions_meta` index order*. An
earlier revision reified only the "v1 ends before v2 starts" half of the
disjunction, so the solver was forced to place the lower-indexed session after
the higher-indexed one. These tests exercise the real production solver and a
real CP-SAT model (no mocks) and would fail under that asymmetric encoding.

Determinism: assertions never depend on CP-SAT tie-breaking. Where a fixture
admits exactly one feasible arrangement, that arrangement is asserted; elsewhere
only counts and hard invariants are asserted. `random_seed` is deliberately not
relied upon, since parallel search is not made deterministic by it.
"""

import sys
import unittest
from pathlib import Path

sys.path.append(str(Path(__file__).resolve().parent.parent / "solver"))

from scheduler import generate_schedule  # noqa: E402

ALL_DAYS = (1, 2, 3, 4, 5)
ALLOWED_SOLVER_STATUSES = {"OPTIMAL", "FEASIBLE", "INFEASIBLE", "UNKNOWN", "MODEL_INVALID"}


# ---------------------------------------------------------------------------
# Fixture builders (shapes mirror api/app.py, as in test_scheduler.py)
# ---------------------------------------------------------------------------

def make_section(days=(1,), start_hour=7, end_hour=11, student_count=30):
    return {
        "id": 1,
        "name": "BSIT 1A",
        "preferred_days": list(days),
        "preferred_start_hour": start_hour,
        "preferred_end_hour": end_hour,
        "student_count": student_count,
    }


def lecture_subject(subject_id, code, hours=2):
    return {"id": subject_id, "code": code, "lecture_hours": hours,
            "lab_hours": 0, "lab_room_type": None}


def lab_subject(subject_id, code, room_type="computer_lab", hours=2):
    return {"id": subject_id, "code": code, "lecture_hours": 0,
            "lab_hours": hours, "lab_room_type": room_type}


def make_faculty(faculty_id, subject_ids, days=ALL_DAYS, max_teaching_load=24):
    return {
        "id": faculty_id,
        "name": f"Prof. {faculty_id}",
        "can_teach_subject_ids": list(subject_ids),
        "available_days": list(days),
        "max_teaching_load": max_teaching_load,
        "existing_load_hours": 0,
        "available_windows": [],
    }


def make_room(room_id, room_type="lecture", name=None, capacity=40):
    return {"id": room_id, "name": name or f"R{room_id}",
            "type": room_type, "capacity": capacity}


def booking(day, start_hour, end_hour, room_id, faculty_id=999):
    """A committed session from another section; faculty_id 999 keeps it off
    this section's faculty rosters so only the room is constrained."""
    return {"day_of_week": day, "start_hour": start_hour, "end_hour": end_hour,
            "faculty_id": faculty_id, "room_id": room_id}


def scheduled(result):
    return [s for s in result["sessions"] if s["is_scheduled"]]


def unscheduled(result):
    return [s for s in result["sessions"] if not s["is_scheduled"]]


def placements(result):
    """(subject_id, session_type) -> (start_time, end_time) for placed sessions."""
    return {(s["subject_id"], s["session_type"]): (s["start_time"], s["end_time"])
            for s in scheduled(result)}


def have_no_overlap(sessions):
    for i in range(len(sessions)):
        for j in range(i + 1, len(sessions)):
            a, b = sessions[i], sessions[j]
            if a["day_of_week"] != b["day_of_week"]:
                continue
            if a["start_hour"] < b["end_hour"] and b["start_hour"] < a["end_hour"]:
                return False
    return True


# ---------------------------------------------------------------------------
# A. Both orderings are legal when they are the only feasible arrangement
# ---------------------------------------------------------------------------

class TestBothOrderingsAllowed(unittest.TestCase):
    """
    One lecture subject (index 0) and one lab subject (index 1), one day, a
    07:00-11:00 window, one lecture room and one lab room. Planted commitments
    leave exactly one arrangement, so the required order is not a preference.

    Under the asymmetric encoding only the "index 0 later" arrangement could be
    built, so half of these cases came back PARTIAL with one session unscheduled.
    """

    def run_case(self, existing):
        subjects = [lecture_subject(1, "AAA"), lab_subject(2, "BBB")]
        rooms = [make_room(1, "lecture"), make_room(2, "computer_lab")]
        faculty = [make_faculty(1, [1, 2], days=(1,))]
        return generate_schedule(
            section=make_section(days=(1,)),
            subjects=subjects,
            faculty=faculty,
            rooms=rooms,
            existing_sessions=existing,
        )

    def test_lower_index_session_earlier_is_scheduled(self):
        """AAA (index 0) 07:00-09:00, BBB (index 1) 09:00-11:00."""
        result = self.run_case([
            booking(1, 9, 11, room_id=1),   # lecture room only free 07:00-09:00
            booking(1, 7, 9, room_id=2),    # lab room only free 09:00-11:00
        ])

        assert result["status"] in ("OPTIMAL", "FEASIBLE"), result
        assert len(scheduled(result)) == 2, result
        assert placements(result) == {
            (1, "lecture"): ("07:00", "09:00"),
            (2, "laboratory"): ("09:00", "11:00"),
        }, placements(result)

    def test_higher_index_session_earlier_is_scheduled(self):
        """BBB (index 1) 07:00-09:00, AAA (index 0) 09:00-11:00."""
        result = self.run_case([
            booking(1, 7, 9, room_id=1),    # lecture room only free 09:00-11:00
            booking(1, 9, 11, room_id=2),   # lab room only free 07:00-09:00
        ])

        assert result["status"] in ("OPTIMAL", "FEASIBLE"), result
        assert len(scheduled(result)) == 2, result
        assert placements(result) == {
            (1, "lecture"): ("09:00", "11:00"),
            (2, "laboratory"): ("07:00", "09:00"),
        }, placements(result)


class TestOrderFollowsConstraintsNotIndex(unittest.TestCase):
    """Three sessions that share no faculty and no room: each one's own room is
    only free during its own slot, so the only workable order is ascending in
    index order. Nothing about the pair shares a constrained resource, so the
    ordering must come from the timetable, never from the model's index."""

    def test_ascending_order_is_found(self):
        subjects = [
            lecture_subject(1, "AAA"),
            lab_subject(2, "BBB", room_type="computer_lab"),
            lab_subject(3, "CCC", room_type="electronics_lab"),
        ]
        rooms = [
            make_room(1, "lecture"),
            make_room(2, "computer_lab"),
            make_room(3, "electronics_lab"),
        ]
        faculty = [
            make_faculty(11, [1], days=(1,)),
            make_faculty(12, [2], days=(1,)),
            make_faculty(13, [3], days=(1,)),
        ]
        existing = [
            booking(1, 9, 13, room_id=1),    # lecture room: 07:00-09:00 only
            booking(1, 7, 9, room_id=2),     # computer lab: 09:00-11:00 only
            booking(1, 11, 13, room_id=2),
            booking(1, 7, 11, room_id=3),    # electronics lab: 11:00-13:00 only
        ]

        result = generate_schedule(
            section=make_section(days=(1,), start_hour=7, end_hour=13),
            subjects=subjects, faculty=faculty, rooms=rooms,
            existing_sessions=existing,
        )

        assert result["status"] in ("OPTIMAL", "FEASIBLE"), result
        assert len(scheduled(result)) == 3, result
        assert placements(result) == {
            (1, "lecture"): ("07:00", "09:00"),
            (2, "laboratory"): ("09:00", "11:00"),
            (3, "laboratory"): ("11:00", "13:00"),
        }, placements(result)


# ---------------------------------------------------------------------------
# B. Genuine overlap is still forbidden
# ---------------------------------------------------------------------------

class TestOverlapStaysProhibited(unittest.TestCase):
    def test_pair_that_can_only_overlap_is_not_both_scheduled(self):
        """Two 2h sessions in a 2h window: the only start forces an overlap."""
        subjects = [lecture_subject(1, "AAA"), lecture_subject(2, "BBB")]
        result = generate_schedule(
            section=make_section(days=(1,), start_hour=7, end_hour=9),
            subjects=subjects,
            faculty=[make_faculty(1, [1, 2], days=(1,))],
            rooms=[make_room(1, "lecture")],
        )

        assert result["status"] == "PARTIAL", result
        assert len(scheduled(result)) == 1, result
        assert len(unscheduled(result)) == 1
        assert unscheduled(result)[0].get("reason")

    def test_same_room_is_never_double_booked(self):
        """Three subjects, three faculty, one room, exactly 6h of window: they
        all fit, but only sequentially."""
        subjects = [lecture_subject(i, f"S{i}") for i in (1, 2, 3)]
        rooms = [make_room(1, "lecture")]
        faculty = [make_faculty(i, [i], days=(1,)) for i in (1, 2, 3)]

        result = generate_schedule(
            section=make_section(days=(1,), start_hour=7, end_hour=13),
            subjects=subjects, faculty=faculty, rooms=rooms,
        )

        assert result["status"] in ("OPTIMAL", "FEASIBLE"), result
        placed = scheduled(result)
        assert len(placed) == 3, result
        assert have_no_overlap(placed), placed
        assert {s["room_id"] for s in placed} == {1}

    def test_faculty_is_never_double_booked(self):
        """Three subjects, one faculty, three rooms, 6h window: sequential."""
        subjects = [lecture_subject(i, f"S{i}") for i in (1, 2, 3)]
        rooms = [make_room(i, "lecture") for i in (1, 2, 3)]
        faculty = [make_faculty(1, [1, 2, 3], days=(1,))]

        result = generate_schedule(
            section=make_section(days=(1,), start_hour=7, end_hour=13),
            subjects=subjects, faculty=faculty, rooms=rooms,
        )

        assert result["status"] in ("OPTIMAL", "FEASIBLE"), result
        placed = scheduled(result)
        assert len(placed) == 3, result
        assert have_no_overlap(placed), placed
        assert {s["faculty_id"] for s in placed} == {1}

    def test_section_self_overlap_is_prohibited_across_resources(self):
        """Different faculty and different rooms are not enough: one section's
        students cannot sit in two classes at once."""
        subjects = [lecture_subject(1, "AAA"), lecture_subject(2, "BBB")]
        result = generate_schedule(
            section=make_section(days=(1,), start_hour=7, end_hour=9),
            subjects=subjects,
            faculty=[make_faculty(11, [1], days=(1,)),
                     make_faculty(12, [2], days=(1,))],
            rooms=[make_room(1, "lecture"), make_room(2, "lecture")],
        )

        assert result["status"] == "PARTIAL", result
        assert len(scheduled(result)) == 1, result


# ---------------------------------------------------------------------------
# C. Optional / unscheduled sessions create no false conflicts
# ---------------------------------------------------------------------------

class TestOptionalSessions(unittest.TestCase):
    def test_unscheduled_sessions_do_not_block_the_placeable_ones(self):
        """Four 3h sessions, one faculty, one room, a 6h window: two fit."""
        subjects = [lecture_subject(i, f"S{i}", hours=3) for i in (1, 2, 3, 4)]
        result = generate_schedule(
            section=make_section(days=(1,), start_hour=7, end_hour=13),
            subjects=subjects,
            faculty=[make_faculty(1, [1, 2, 3, 4], days=(1,))],
            rooms=[make_room(1, "lecture")],
        )

        assert result["status"] == "PARTIAL", result
        placed = scheduled(result)
        assert len(placed) == 2, result
        assert have_no_overlap(placed), placed
        assert all(s.get("reason") for s in unscheduled(result))

    def test_structurally_impossible_session_costs_no_time(self):
        """A lab with no lab room is unschedulable up front; the two lectures
        must still fill the window completely rather than leave it half-used."""
        subjects = [
            lecture_subject(1, "AAA"),
            lecture_subject(2, "BBB"),
            lab_subject(3, "CCC", room_type="computer_lab"),
        ]
        result = generate_schedule(
            section=make_section(days=(1,), start_hour=7, end_hour=11),
            subjects=subjects,
            faculty=[make_faculty(1, [1, 2, 3], days=(1,))],
            rooms=[make_room(1, "lecture")],
        )

        assert result["status"] == "PARTIAL", result
        placed = scheduled(result)
        assert len(placed) == 2, result
        assert have_no_overlap(placed), placed
        assert {s["start_time"] for s in placed} == {"07:00", "09:00"}, placed
        lab = [s for s in unscheduled(result) if s["session_type"] == "laboratory"]
        assert lab and "room" in lab[0]["reason"].lower()


# ---------------------------------------------------------------------------
# D. The non-overlap rule stays scoped to a shared day
# ---------------------------------------------------------------------------

class TestSameDayScope(unittest.TestCase):
    def test_different_days_are_not_ordered(self):
        """A 2h window on two days: both sessions schedule, one per day."""
        subjects = [lecture_subject(1, "AAA"), lecture_subject(2, "BBB")]
        result = generate_schedule(
            section=make_section(days=(1, 2), start_hour=7, end_hour=9),
            subjects=subjects,
            faculty=[make_faculty(1, [1, 2], days=(1, 2))],
            rooms=[make_room(1, "lecture")],
        )

        assert result["status"] in ("OPTIMAL", "FEASIBLE"), result
        placed = scheduled(result)
        assert len(placed) == 2, result
        assert {s["day_of_week"] for s in placed} == {1, 2}, placed

    def test_unrelated_sessions_may_share_a_day_without_being_ordered(self):
        """Different faculty and rooms, 4h window, 2h each: both fit."""
        subjects = [lecture_subject(1, "AAA"), lecture_subject(2, "BBB")]
        result = generate_schedule(
            section=make_section(days=(1,), start_hour=7, end_hour=11),
            subjects=subjects,
            faculty=[make_faculty(11, [1], days=(1,)),
                     make_faculty(12, [2], days=(1,))],
            rooms=[make_room(1, "lecture"), make_room(2, "lecture")],
        )

        assert result["status"] in ("OPTIMAL", "FEASIBLE"), result
        assert len(scheduled(result)) == 2, result


# ---------------------------------------------------------------------------
# E. Solver status transparency (additive, contract-preserving)
# ---------------------------------------------------------------------------

class TestSolverStatusReported(unittest.TestCase):
    def test_complete_schedule_reports_a_solver_status(self):
        result = generate_schedule(
            section=make_section(),
            subjects=[lecture_subject(1, "AAA")],
            faculty=[make_faculty(1, [1])],
            rooms=[make_room(1, "lecture")],
        )

        assert result["status"] in ("OPTIMAL", "FEASIBLE")
        assert result["solver_status"] in ("OPTIMAL", "FEASIBLE")

    def test_partial_outcome_keeps_partial_status_and_exposes_the_solver_status(self):
        result = generate_schedule(
            section=make_section(days=(1,), start_hour=7, end_hour=9),
            subjects=[lecture_subject(1, "AAA"), lecture_subject(2, "BBB")],
            faculty=[make_faculty(1, [1, 2], days=(1,))],
            rooms=[make_room(1, "lecture")],
        )

        assert result["status"] == "PARTIAL"
        assert result["solver_status"] in ALLOWED_SOLVER_STATUSES

    def test_infeasible_status_vocabulary_is_unchanged(self):
        from unittest import mock
        from ortools.sat.python import cp_model

        # D-01 / F-001: when all sessions are structurally filtered out, CP-SAT
        # solves an empty model as OPTIMAL; public status stays conservative
        # UNKNOWN while exposing raw solver_status=OPTIMAL.
        empty_model_result = generate_schedule(
            section=make_section(),
            subjects=[lecture_subject(1, "AAA")],
            faculty=[make_faculty(1, [999])],  # nobody qualified
            rooms=[make_room(1, "lecture")],
        )

        assert empty_model_result["status"] == "UNKNOWN"
        assert empty_model_result["solver_status"] == "OPTIMAL"
        assert empty_model_result["solver_status"] in ALLOWED_SOLVER_STATUSES

        # Genuine primary cp_model.INFEASIBLE still reports INFEASIBLE.
        with mock.patch.object(
            cp_model.CpSolver, "Solve", return_value=cp_model.INFEASIBLE
        ):
            infeasible_result = generate_schedule(
                section=make_section(),
                subjects=[lecture_subject(1, "AAA")],
                faculty=[make_faculty(1, [1])],
                rooms=[make_room(1, "lecture")],
            )

        assert infeasible_result["status"] == "INFEASIBLE"
        assert infeasible_result["solver_status"] == "INFEASIBLE"
        assert infeasible_result["solver_status"] in ALLOWED_SOLVER_STATUSES


if __name__ == "__main__":
    unittest.main()
