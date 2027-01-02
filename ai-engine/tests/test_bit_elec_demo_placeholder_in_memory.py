"""
Focused in-memory validation tests for the isolated 24-section BIT + ELEC
synthetic placeholder dataset (`BitElecDemoPlaceholderSeeder.php`).

Data provenance: mirrors `backend/database/seeders/BitElecDemoPlaceholderSeeder.php`
and `backend/database/seeders/DepartmentSeeder.php` verbatim. Uses
`InMemoryBatchCursor` and the real `scheduler.generate_schedule()` +
`batch_generation.run_batch_generation()` with zero database access.

SYNTHETIC DEMO DATA NOTICE: All `DEM-E*` subjects, `DEMO-*` rooms, and
`DEMO ...` faculty entries are synthetic demo placeholders, NOT official
institutional Electronics curriculum.
"""

import sys
import unittest
from pathlib import Path

REPO = Path(__file__).resolve().parents[2]
for _sub in ("api", "solver", "tests"):
    _path = str(REPO / "ai-engine" / _sub)
    if _path not in sys.path:
        sys.path.insert(0, _path)

import app as engine  # noqa: E402
import batch_generation  # noqa: E402
from scheduler import generate_schedule  # noqa: E402
from test_batch_generation import InMemoryBatchCursor  # noqa: E402
from time_slots import hhmm_to_minutes  # noqa: E402

ACADEMIC_YEAR = "2026-2027"
SEMESTER_BY_YEAR = {1: "1st Semester", 2: "2nd Semester", 3: "1st Semester"}
STUDENT_COUNT_BY_YEAR = {1: 40, 2: 35, 3: 30}
BIT_LETTERS = ("A", "B", "C", "D")
ELEC_LETTERS = ("AE", "BE", "CE", "DE")

DEPT_IDS = {"BIT": 1, "ELEC": 2}
DEPT_NAMES = {"BIT": "Industrial Technology", "ELEC": "BindTech Electronics"}

# (code, title, year_level, semester_name, lec_h, lab_h, lab_room_type, classification, owner_code, shared_codes)
CATALOGUE = [
    # Reviewed BIT & shared subjects
    ("GE101", "Understanding the Self", 1, "1st Semester", 3, 0, None, "minor", None, ()),
    ("GE102", "Readings in Philippine History", 1, "1st Semester", 3, 0, None, "minor", None, ()),
    ("MATH101", "Mathematics in the Modern World", 1, "1st Semester", 3, 0, None, "minor", None, ()),
    ("PROG101", "Computer Programming 1", 1, "1st Semester", 2, 3, "computer_lab", "major", "BIT", ()),
    ("ELEC101", "Fundamentals of Electronics", 1, "1st Semester", 2, 3, "electronics_lab", "minor", None, ()),
    ("PROG201", "Object-Oriented Programming", 2, "2nd Semester", 2, 3, "computer_lab", "major", "BIT", ()),
    ("DSA201", "Data Structures and Algorithms", 2, "2nd Semester", 2, 3, "computer_lab", "major", "BIT", ()),
    ("DB201", "Information Management", 2, "2nd Semester", 2, 3, "computer_lab", "major", "BIT", ()),
    ("NET201", "Computer Networking 1", 2, "2nd Semester", 2, 3, "computer_lab", "major", "BIT", ()),
    ("ELEC201", "Electronic Devices and Circuits", 2, "2nd Semester", 2, 3, "electronics_lab", "major", "ELEC", ("BIT",)),
    ("TPCC 311", "Mobile Programming", 3, "1st Semester", 2, 3, "computer_lab", "major", "BIT", ()),
    ("TPCC 312", "System Analysis and Design", 3, "1st Semester", 3, 0, None, "major", "BIT", ()),
    ("TPCC 313", "Project Study 1 with Intellectual Property Rights", 3, "1st Semester", 3, 0, None, "major", "BIT", ()),
    ("TPCC 314", "Information Assurance and Security", 3, "1st Semester", 2, 3, "computer_lab", "major", "BIT", ()),
    ("TACC 311", "Industrial Organization and Management", 3, "1st Semester", 3, 0, None, "major", "BIT", ()),
    ("TACC 312", "Industrial Psychology", 3, "1st Semester", 3, 0, None, "major", "BIT", ()),
    ("GE 7", "The Contemporary World", 3, "1st Semester", 3, 0, None, "minor", None, ()),
    ("GEE 3", "Environmental Science", 3, "1st Semester", 3, 0, None, "minor", None, ()),
    ("FL 1", "Foreign Language 1", 3, "1st Semester", 3, 0, None, "minor", None, ()),
    # Synthetic ELEC-only placeholder majors (DEMO ONLY)
    ("DEM-E1-01", "DEMO Basic Electrical Circuits (Placeholder)", 1, "1st Semester", 2, 3, "electronics_lab", "major", "ELEC", ()),
    ("DEM-E1-02", "DEMO Technical Drafting & Schematics (Placeholder)", 1, "1st Semester", 3, 0, None, "major", "ELEC", ()),
    ("DEM-E2-01", "DEMO Digital Logic & Circuits (Placeholder)", 2, "2nd Semester", 2, 3, "electronics_lab", "major", "ELEC", ()),
    ("DEM-E2-02", "DEMO Analog Electronics & Instrumentation (Placeholder)", 2, "2nd Semester", 2, 3, "electronics_lab", "major", "ELEC", ()),
    ("DEM-E2-03", "DEMO Microprocessors & Control Basics (Placeholder)", 2, "2nd Semester", 2, 3, "computer_lab", "major", "ELEC", ()),
    ("DEM-E2-04", "DEMO Electronics Safety & Workshop Standards (Placeholder)", 2, "2nd Semester", 3, 0, None, "major", "ELEC", ()),
    ("DEM-E3-01", "DEMO Embedded Systems & Interfacing (Placeholder)", 3, "1st Semester", 2, 3, "electronics_lab", "major", "ELEC", ()),
    ("DEM-E3-02", "DEMO Industrial Power Electronics (Placeholder)", 3, "1st Semester", 2, 3, "electronics_lab", "major", "ELEC", ()),
    ("DEM-E3-03", "DEMO Communications & Signal Systems (Placeholder)", 3, "1st Semester", 3, 0, None, "major", "ELEC", ()),
    ("DEM-E3-04", "DEMO Electronics Capstone & Diagnostics (Placeholder)", 3, "1st Semester", 3, 0, None, "major", "ELEC", ()),
]

BIT_CURRICULUM_BY_YEAR = {
    1: ("GE101", "GE102", "MATH101", "PROG101", "ELEC101"),
    2: ("PROG201", "DSA201", "DB201", "NET201", "ELEC201"),
    3: ("TPCC 311", "TPCC 312", "TPCC 313", "TPCC 314", "TACC 311", "TACC 312", "GE 7", "GEE 3", "FL 1"),
}

ELEC_CURRICULUM_BY_YEAR = {
    1: ("GE101", "GE102", "MATH101", "ELEC101", "DEM-E1-01", "DEM-E1-02"),
    2: ("ELEC201", "DEM-E2-01", "DEM-E2-02", "DEM-E2-03", "DEM-E2-04"),
    3: ("GE 7", "GEE 3", "FL 1", "DEM-E3-01", "DEM-E3-02", "DEM-E3-03", "DEM-E3-04"),
}

ROOMS = [
    {"id": 1, "name": "R201", "type": "lecture", "capacity": 40, "status": "available"},
    {"id": 2, "name": "R202", "type": "lecture", "capacity": 40, "status": "available"},
    {"id": 3, "name": "R203", "type": "lecture", "capacity": 45, "status": "available"},
    {"id": 4, "name": "LAB2", "type": "computer_lab", "capacity": 40, "status": "available"},
    {"id": 5, "name": "LAB3", "type": "computer_lab", "capacity": 45, "status": "available"},
    {"id": 6, "name": "ELC1", "type": "electronics_lab", "capacity": 40, "status": "available"},
    {"id": 7, "name": "DEMO-R301", "type": "lecture", "capacity": 40, "status": "available"},
    {"id": 8, "name": "DEMO-R302", "type": "lecture", "capacity": 40, "status": "available"},
    {"id": 9, "name": "DEMO-R303", "type": "lecture", "capacity": 45, "status": "available"},
    {"id": 10, "name": "DEMO-R304", "type": "lecture", "capacity": 45, "status": "available"},
    {"id": 11, "name": "DEMO-ELC2", "type": "electronics_lab", "capacity": 40, "status": "available"},
    {"id": 12, "name": "DEMO-ELC3", "type": "electronics_lab", "capacity": 45, "status": "available"},
    {"id": 13, "name": "DEMO-LAB4", "type": "computer_lab", "capacity": 40, "status": "available"},
]

FACULTY_ROSTER = [
    ("Engr. Alvin Bacalso", ("ELEC101", "ELEC201")),
    ("Dr. Marilou Sanchez", ("GE101", "GEE 3")),
    ("Prof. Noel Abella", ("GE102", "GE 7")),
    ("Ms. Kristine Dela Cruz", ("MATH101", "TPCC 312")),
    ("Mr. Jayson Velasco", ("PROG101", "PROG201")),
    ("Ms. Andrea Lim", ("DSA201", "TPCC 311")),
    ("Mr. Ronald Espina", ("DB201", "TPCC 314")),
    ("Ms. Shiela Marie Ocampo", ("NET201", "TPCC 312")),
    ("Prof. Eduardo Narciso", ("TPCC 313", "FL 1")),
    ("Mrs. Grace Villanueva", ("TACC 311", "TACC 312")),
    ("Mr. Dennis Cabahug", ("FL 1", "GE 7")),
    ("Ms. Aileen Torregosa", ("TPCC 311", "DSA201")),
    ("Mr. Philip Andaya", ("ELEC201", "PROG101")),
    ("Ms. Ruby Salazar", ("TACC 312", "GEE 3")),
    ("DEMO Instr. Clara Bautista (Shared Minors)", ("GE101", "GEE 3")),
    ("DEMO Instr. Marco Villanueva (Shared Minors)", ("GE102", "GE 7")),
    ("DEMO Instr. Teresa Dizon (Shared Minors)", ("MATH101", "FL 1")),
    ("DEMO Engr. Rafael Mendoza (ELEC)", ("ELEC101", "DEM-E1-01", "ELEC201", "DEM-E2-01")),
    ("DEMO Engr. Lorna Castillo (ELEC)", ("ELEC101", "DEM-E1-01", "DEM-E2-01", "DEM-E2-04")),
    ("DEMO Engr. Victor Soriano (ELEC)", ("DEM-E1-02", "DEM-E3-03", "DEM-E2-02", "DEM-E2-04")),
    ("DEMO Engr. Hannah Morales (ELEC)", ("DEM-E3-01", "DEM-E3-03", "DEM-E2-02")),
    ("DEMO Engr. Dante Navarro (ELEC)", ("DEM-E3-01", "DEM-E3-02", "DEM-E2-03")),
    ("DEMO Engr. Sofia Pascual (ELEC)", ("DEM-E3-02", "DEM-E3-04", "DEM-E2-03", "ELEC201")),
]


def _build_fixture():
    subjects = []
    subject_by_code = {}
    subject_department_access = []

    for idx, (code, title, year, sem, lec, lab, lab_type, cls, owner, shared) in enumerate(CATALOGUE, start=1):
        owner_id = DEPT_IDS[owner] if owner is not None else None
        row = {
            "id": idx,
            "code": code,
            "title": title,
            "year_level": year,
            "semester_name": sem,
            "lecture_hours": lec,
            "lab_hours": lab,
            "lab_room_type": lab_type,
            "classification": cls,
            "department_id": owner_id,
        }
        subjects.append(row)
        subject_by_code[code] = row
        if cls == "major":
            subject_department_access.append({"subject_id": idx, "department_id": owner_id})
            for shared_code in shared:
                subject_department_access.append({"subject_id": idx, "department_id": DEPT_IDS[shared_code]})

    sections = []
    section_subjects = []
    sec_id = 1
    for dept_code, letters, curriculum_map in (
        ("BIT", BIT_LETTERS, BIT_CURRICULUM_BY_YEAR),
        ("ELEC", ELEC_LETTERS, ELEC_CURRICULUM_BY_YEAR),
    ):
        for year in (1, 2, 3):
            for letter in letters:
                sec = {
                    "id": sec_id,
                    "name": f"{dept_code}-{year}{letter}",
                    "year_level": year,
                    "academic_year": ACADEMIC_YEAR,
                    "semester_name": SEMESTER_BY_YEAR[year],
                    "preferred_days": [1, 2, 3, 4, 5],
                    "preferred_start_time": "07:00",
                    "preferred_end_time": "19:00",
                    "student_count": STUDENT_COUNT_BY_YEAR[year],
                    "department_id": DEPT_IDS[dept_code],
                }
                sections.append(sec)
                for code in curriculum_map[year]:
                    section_subjects.append({
                        "section_id": sec_id,
                        "subject_id": subject_by_code[code]["id"],
                    })
                sec_id += 1

    faculties = []
    faculty_subjects = []
    faculty_availabilities = []
    for fid, (name, codes) in enumerate(FACULTY_ROSTER, start=1):
        faculties.append({"id": fid, "name": name, "max_teaching_load": 24, "is_active": True})
        for code in codes:
            faculty_subjects.append({"faculty_id": fid, "subject_id": subject_by_code[code]["id"]})
        for day in (1, 2, 3, 4, 5):
            faculty_availabilities.append({
                "faculty_id": fid,
                "day_of_week": day,
                "start_time": "07:00",
                "end_time": "19:00",
            })

    return {
        "settings": [
            {"key": "lunch_enabled", "value": "true"},
            {"key": "lunch_start", "value": "12:00"},
            {"key": "lunch_end", "value": "13:00"},
        ],
        "departments": [
            {"id": DEPT_IDS["BIT"], "name": DEPT_NAMES["BIT"]},
            {"id": DEPT_IDS["ELEC"], "name": DEPT_NAMES["ELEC"]},
        ],
        "rooms": list(ROOMS),
        "sections": sections,
        "subjects": subjects,
        "subject_department_access": subject_department_access,
        "section_subjects": section_subjects,
        "faculties": faculties,
        "faculty_subjects": faculty_subjects,
        "faculty_availabilities": faculty_availabilities,
        "schedules": [],
        "schedule_sessions": [],
    }


def _overlaps(a_start: int, a_end: int, b_start: int, b_end: int) -> bool:
    return a_start < b_end and b_start < a_end


class TestBitElecDemoPlaceholderInMemory(unittest.TestCase):
    def _assert_term_batch_valid(self, semester: str, expected_section_count: int) -> None:
        state = _build_fixture()
        term_sections = [s for s in state["sections"] if s["semester_name"] == semester]
        self.assertEqual(len(term_sections), expected_section_count)

        result = batch_generation.run_batch_generation(
            InMemoryBatchCursor(state),
            ACADEMIC_YEAR,
            semester,
            parse_minutes_fn=engine.parse_minutes,
            parse_preferred_days_fn=engine.parse_preferred_days,
            read_lunch_settings_fn=engine.read_lunch_settings,
            solver_fn=generate_schedule,
        )

        self.assertTrue(result.get("ok"), f"{semester} batch failed: {result.get('failure_category')} {result.get('diagnostics')}")
        self.assertTrue(result.get("validation", {}).get("passed"))
        self.assertEqual(len(result.get("generated", [])), expected_section_count)

        subjects_by_id = {s["id"]: s for s in state["subjects"]}
        rooms_by_id = {r["id"]: r for r in state["rooms"]}
        sections_by_id = {s["id"]: s for s in term_sections}
        qualified_by_faculty = {}
        for link in state["faculty_subjects"]:
            qualified_by_faculty.setdefault(link["faculty_id"], set()).add(link["subject_id"])

        placed = []
        faculty_minutes = {}

        for gen in result["generated"]:
            sec = sections_by_id[gen["section_id"]]
            expected_ids = {
                link["subject_id"]
                for link in state["section_subjects"]
                if link["section_id"] == sec["id"]
            }
            expected_comp_count = sum(
                (1 if subjects_by_id[sid]["lecture_hours"] > 0 else 0)
                + (1 if subjects_by_id[sid]["lab_hours"] > 0 else 0)
                for sid in expected_ids
            )
            scheduled = [sess for sess in gen["sessions"] if sess.get("is_scheduled") is True]
            unscheduled = [sess for sess in gen["sessions"] if sess.get("is_scheduled") is not True]
            self.assertEqual(unscheduled, [], f"Unscheduled components in {sec['name']}: {unscheduled}")
            self.assertEqual(len(scheduled), expected_comp_count, f"Incomplete components for {sec['name']}")

            seen_components = set()
            for sess in scheduled:
                comp_key = (sess["subject_id"], sess["session_type"])
                self.assertNotIn(comp_key, seen_components, f"Duplicate component {comp_key} in {sec['name']}")
                seen_components.add(comp_key)
                st = hhmm_to_minutes(sess["start_time"])
                en = hhmm_to_minutes(sess["end_time"])
                self.assertGreaterEqual(st, 420)
                self.assertLessEqual(en, 1140)
                self.assertFalse(_overlaps(st, en, 720, 780), f"Lunch overlap in {sec['name']}")
                self.assertEqual((en - st) % 30, 0)

                room = rooms_by_id[sess["room_id"]]
                sub = subjects_by_id[sess["subject_id"]]
                expected_room_type = "lecture" if sess["session_type"] == "lecture" else sub["lab_room_type"]
                self.assertEqual(room["type"], expected_room_type)
                self.assertGreaterEqual(room["capacity"], sec["student_count"])
                self.assertIn(sess["subject_id"], qualified_by_faculty[sess["faculty_id"]])

                faculty_minutes[sess["faculty_id"]] = faculty_minutes.get(sess["faculty_id"], 0) + (en - st)
                placed.append({
                    "section_id": sec["id"],
                    "day": sess["day_of_week"],
                    "start": st,
                    "end": en,
                    "room_id": sess["room_id"],
                    "faculty_id": sess["faculty_id"],
                })

        # Teaching-load cap <= 24h (1440 min) per faculty.
        for fid, used in faculty_minutes.items():
            self.assertLessEqual(used, 24 * 60, f"Faculty #{fid} exceeded 24h cap ({used / 60:.2f}h)")

        # Zero faculty, room, or section overlaps across the whole term.
        for i in range(len(placed)):
            for j in range(i + 1, len(placed)):
                a, b = placed[i], placed[j]
                if a["day"] != b["day"] or not _overlaps(a["start"], a["end"], b["start"], b["end"]):
                    continue
                self.assertNotEqual(a["faculty_id"], b["faculty_id"], "Faculty overlap detected")
                self.assertNotEqual(a["room_id"], b["room_id"], "Room overlap detected")
                self.assertNotEqual(a["section_id"], b["section_id"], "Section overlap detected")

    def test_first_semester_16_sections_bit_and_elec_schedule_completely(self):
        self._assert_term_batch_valid("1st Semester", 16)

    def test_second_semester_8_sections_bit_and_elec_schedule_completely(self):
        self._assert_term_batch_valid("2nd Semester", 8)

    def test_future_sole_qualified_load_reservation_prevents_greedy_starvation(self):
        """
        Regression test for D-4: Faculty 1 is co-qualified with Faculty 2 for a
        heavy shared subject (SH-101, 4h) in an earlier section AND is the SOLE
        qualified teacher for SOLO-102 (4h) in a later section (cap=6h).
        Without reserving Faculty 1's future sole-qualified load, the earlier
        section could assign Faculty 1 to SH-101 (4h), leaving only 2h < 4h and
        starving the later section.
        """
        mini_state = {
            "settings": [],
            "departments": [{"id": 1, "name": "ELEC"}],
            "rooms": [
                {"id": 1, "name": "R1", "type": "lecture", "capacity": 40, "status": "available"},
                {"id": 2, "name": "R2", "type": "lecture", "capacity": 40, "status": "available"},
            ],
            "sections": [
                {
                    "id": 1, "name": "ELEC-3AE", "year_level": 3,
                    "academic_year": ACADEMIC_YEAR, "semester_name": "1st Semester",
                    "preferred_days": [1, 2], "preferred_start_time": "08:00",
                    "preferred_end_time": "17:00", "student_count": 30, "department_id": 1,
                },
                {
                    "id": 2, "name": "ELEC-3DE", "year_level": 3,
                    "academic_year": ACADEMIC_YEAR, "semester_name": "1st Semester",
                    "preferred_days": [1, 2], "preferred_start_time": "08:00",
                    "preferred_end_time": "17:00", "student_count": 30, "department_id": 1,
                },
            ],
            "subjects": [
                {
                    "id": 10, "code": "SH-101", "title": "Shared Major",
                    "year_level": 3, "semester_name": "1st Semester",
                    "lecture_hours": 4, "lab_hours": 0, "lab_room_type": None,
                    "classification": "major", "department_id": 1,
                },
                {
                    "id": 20, "code": "SOLO-102", "title": "Sole Major",
                    "year_level": 3, "semester_name": "1st Semester",
                    "lecture_hours": 4, "lab_hours": 0, "lab_room_type": None,
                    "classification": "major", "department_id": 1,
                },
            ],
            "subject_department_access": [
                {"subject_id": 10, "department_id": 1},
                {"subject_id": 20, "department_id": 1},
            ],
            "section_subjects": [
                {"section_id": 1, "subject_id": 10},
                {"section_id": 2, "subject_id": 20},
            ],
            "faculties": [
                {"id": 1, "name": "Sole Faculty", "max_teaching_load": 6, "is_active": True},
                {"id": 2, "name": "Co Faculty", "max_teaching_load": 6, "is_active": True},
            ],
            "faculty_subjects": [
                {"faculty_id": 1, "subject_id": 10},
                {"faculty_id": 2, "subject_id": 10},
                {"faculty_id": 1, "subject_id": 20},
            ],
            "faculty_availabilities": [],
            "schedules": [],
            "schedule_sessions": [],
        }

        captured_loads = []

        def spy_solver(section, subjects, faculty, rooms, existing_sessions):
            captured_loads.append((
                section["id"],
                {f["id"]: f["existing_load_hours"] for f in faculty},
            ))
            return generate_schedule(section, subjects, faculty, rooms, existing_sessions)

        result = batch_generation.run_batch_generation(
            InMemoryBatchCursor(mini_state),
            ACADEMIC_YEAR,
            "1st Semester",
            parse_minutes_fn=engine.parse_minutes,
            parse_preferred_days_fn=engine.parse_preferred_days,
            read_lunch_settings_fn=engine.read_lunch_settings,
            solver_fn=spy_solver,
        )

        self.assertTrue(result.get("ok"), result)
        self.assertEqual(len(result.get("generated", [])), 2)
        # Section 1 must see Faculty 1's 4h future sole-qualified demand reserved.
        self.assertEqual(captured_loads[0][0], 1)
        self.assertEqual(captured_loads[0][1][1], 4.0)
        self.assertEqual(captured_loads[0][1][2], 0.0)
        # Therefore Section 1 assigns SH-101 to Faculty 2, and Section 2 assigns SOLO-102 to Faculty 1.
        sec1_sess = result["generated"][0]["sessions"][0]
        sec2_sess = result["generated"][1]["sessions"][0]
        self.assertEqual(sec1_sess["faculty_id"], 2)
        self.assertEqual(sec2_sess["faculty_id"], 1)

    def test_partial_section_result_always_aborts_batch(self):
        """
        Contract check (Section 8D): an incomplete PARTIAL section must abort
        the entire batch with ok=False and zero generated schedules.
        """
        state = _build_fixture()

        def partial_solver(section, subjects, faculty, rooms, existing_sessions):
            return {
                "status": "PARTIAL",
                "solver_status": "FEASIBLE",
                "message": "8 of 9 sessions scheduled. See individual reasons for the rest.",
                "sessions": [],
            }

        result = batch_generation.run_batch_generation(
            InMemoryBatchCursor(state),
            ACADEMIC_YEAR,
            "1st Semester",
            parse_minutes_fn=engine.parse_minutes,
            parse_preferred_days_fn=engine.parse_preferred_days,
            read_lunch_settings_fn=engine.read_lunch_settings,
            solver_fn=partial_solver,
        )
        self.assertFalse(result.get("ok"))
        self.assertEqual(result.get("failure_category"), "infeasible_section")
        self.assertEqual(result.get("generated"), [])
        self.assertEqual(result.get("validation"), {"passed": False})


if __name__ == "__main__":
    unittest.main()
