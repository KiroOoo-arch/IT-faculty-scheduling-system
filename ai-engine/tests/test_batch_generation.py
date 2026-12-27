"""
Regression and contract tests for POST /generate-schedule-batch and
ai-engine/api/batch_generation.py.

Uses in-memory scripted DB cursors and ASGI calls without opening any
database or network connection.
"""

import asyncio
import json
import os
import re
import sys
import unittest
from pathlib import Path
from unittest import mock

API_DIR = Path(__file__).resolve().parent.parent / "api"
if str(API_DIR) not in sys.path:
    sys.path.append(str(API_DIR))

SOLVER_DIR = Path(__file__).resolve().parent.parent / "solver"
if str(SOLVER_DIR) not in sys.path:
    sys.path.append(str(SOLVER_DIR))

TESTS_DIR = Path(__file__).resolve().parent
if str(TESTS_DIR) not in sys.path:
    sys.path.append(str(TESTS_DIR))

import app as engine  # noqa: E402
import batch_generation  # noqa: E402
from _asgi_support import AsgiResponse  # noqa: E402


HHMM_RE = re.compile(r"^(?:[01]\d|2[0-3]):[0-5]\d$")


TEST_ENGINE_TOKEN = "test-only-ai-engine-auth-token"


def perform_asgi_json(asgi_app, path: str, payload: dict, method: str = "POST") -> AsgiResponse:
    raw_body = json.dumps(payload).encode("utf-8")
    scope = {
        "type": "http",
        "asgi": {"version": "3.0", "spec_version": "2.3"},
        "http_version": "1.1",
        "method": method,
        "scheme": "http",
        "path": path,
        "raw_path": path.encode("utf-8"),
        "query_string": b"",
        "root_path": "",
        "headers": [
            (b"host", b"testserver"),
            (b"content-type", b"application/json"),
            (b"content-length", str(len(raw_body)).encode("ascii")),
            (b"authorization", f"Bearer {TEST_ENGINE_TOKEN}".encode("ascii")),
        ],
        "client": ("127.0.0.1", 12345),
        "server": ("testserver", 80),
    }

    sent = []
    delivered = False

    async def receive():
        nonlocal delivered
        if not delivered:
            delivered = True
            return {"type": "http.request", "body": raw_body, "more_body": False}
        return {"type": "http.request", "body": b"", "more_body": False}

    async def send(message):
        sent.append(message)

    asyncio.run(asgi_app(scope, receive, send))

    status = None
    headers = {}
    body = b""
    for message in sent:
        if message["type"] == "http.response.start":
            status = message["status"]
            headers = {
                k.decode("latin-1"): v.decode("latin-1")
                for k, v in message.get("headers", [])
            }
        elif message["type"] == "http.response.body":
            body += message.get("body", b"")

    return AsgiResponse(status, headers, body)


class InMemoryBatchCursor:
    """Parameterized in-memory cursor for batch_generation and app.py queries."""

    def __init__(self, state: dict):
        self.state = state
        self._rows = []

    def execute(self, sql: str, params=None):
        params = params or ()
        s = " ".join(sql.split())

        if "SELECT key, value FROM settings" in s:
            self._rows = list(self.state.get("settings", []))
        elif "FROM sections s" in s and "WHERE s.academic_year = %s AND s.semester_name = %s" in s:
            year, sem = params[0], params[1]
            depts = {d["id"]: d["name"] for d in self.state.get("departments", [])}
            self._rows = [
                {**sec, "department_name": depts.get(sec.get("department_id"))}
                for sec in self.state.get("sections", [])
                if sec["academic_year"] == year and sec["semester_name"] == sem
            ]
        elif "FROM sections s" in s and "WHERE s.id = %s" in s:
            # Single-section endpoint (POST /generate-schedule/{section_id}).
            sec_id = params[0]
            depts = {d["id"]: d["name"] for d in self.state.get("departments", [])}
            self._rows = [
                {**sec, "department_name": depts.get(sec.get("department_id"))}
                for sec in self.state.get("sections", [])
                if sec["id"] == sec_id
            ]
        elif "SELECT max_teaching_load FROM faculties WHERE id = %s" in s:
            # Single-section endpoint reads the cap separately from the
            # faculty-qualification query.
            fid = params[0]
            self._rows = [
                {"max_teaching_load": f.get("max_teaching_load")}
                for f in self.state.get("faculties", [])
                if f["id"] == fid
            ]
        elif "SELECT id, section_id, status FROM schedules" in s:
            sec_ids = set(params[0])
            self._rows = [
                sch
                for sch in self.state.get("schedules", [])
                if sch["section_id"] in sec_ids and sch["status"] in ("draft", "approved", "published")
            ]
        elif "FROM rooms WHERE status = 'available'" in s:
            self._rows = [r for r in self.state.get("rooms", []) if r.get("status", "available") == "available"]
        elif "FROM schedule_sessions ss" in s and "COALESCE(SUM" in s:
            fid, exclude_sec_id, year, sem = params[0], params[1], params[2], params[3]
            sched_map = {sch["id"]: sch for sch in self.state.get("schedules", [])}
            sec_map = {sec["id"]: sec for sec in self.state.get("sections", [])}
            total_hrs = 0.0
            for sess in self.state.get("schedule_sessions", []):
                sch = sched_map.get(sess["schedule_id"])
                if not sch or sch["status"] not in ("draft", "approved", "published"):
                    continue
                if sch["section_id"] == exclude_sec_id:
                    continue
                sec = sec_map.get(sch["section_id"])
                if not sec or sec["academic_year"] != year or sec["semester_name"] != sem:
                    continue
                if sess["faculty_id"] == fid:
                    sh, sm = map(int, sess["start_time"][:5].split(":"))
                    eh, em = map(int, sess["end_time"][:5].split(":"))
                    total_hrs += ((eh * 60 + em) - (sh * 60 + sm)) / 60.0
            self._rows = [{"total_hours": total_hrs}]
        elif "FROM schedule_sessions ss" in s and "to_char(ss.start_time" in s:
            # Handle both single-section (3 params) and batch (2 params) queries
            if len(params) == 3:
                exclude_sec_id, year, sem = params[0], params[1], params[2]
            else:
                exclude_sec_id, year, sem = None, params[0], params[1]
            sched_map = {sch["id"]: sch for sch in self.state.get("schedules", [])}
            sec_map = {sec["id"]: sec for sec in self.state.get("sections", [])}
            rows = []
            for sess in self.state.get("schedule_sessions", []):
                sch = sched_map.get(sess["schedule_id"])
                if not sch or sch["status"] not in ("draft", "approved", "published"):
                    continue
                if exclude_sec_id is not None and sch["section_id"] == exclude_sec_id:
                    continue
                sec = sec_map.get(sch["section_id"])
                if not sec or sec["academic_year"] != year or sec["semester_name"] != sem:
                    continue
                rows.append({
                    "day_of_week": sess["day_of_week"],
                    "start_time": sess["start_time"][:5],
                    "end_time": sess["end_time"][:5],
                    "faculty_id": sess["faculty_id"],
                    "room_id": sess["room_id"],
                })
            self._rows = rows
        elif "FROM subjects s JOIN section_subjects ss" in s:
            sec_id = params[0]
            sub_ids = {
                link["subject_id"]
                for link in self.state.get("section_subjects", [])
                if link["section_id"] == sec_id
            }
            depts = {d["id"]: d["name"] for d in self.state.get("departments", [])}
            self._rows = [
                {**sub, "department_name": depts.get(sub.get("department_id"))}
                for sub in self.state.get("subjects", [])
                if sub["id"] in sub_ids
            ]
        elif "FROM subject_department_access" in s:
            sub_ids = set(params[0])
            self._rows = [
                row for row in self.state.get("subject_department_access", [])
                if row["subject_id"] in sub_ids
            ]
        elif "FROM faculties f JOIN faculty_subjects fs" in s:
            sub_ids = set(params[0])
            qualified_fids = {
                link["faculty_id"]
                for link in self.state.get("faculty_subjects", [])
                if link["subject_id"] in sub_ids
            }
            self._rows = [
                f for f in self.state.get("faculties", [])
                if f["id"] in qualified_fids and f.get("is_active", True) and f.get("name") is not None
            ]
        elif "SELECT subject_id FROM faculty_subjects WHERE faculty_id = %s" in s:
            fid = params[0]
            self._rows = [
                {"subject_id": link["subject_id"]}
                for link in self.state.get("faculty_subjects", [])
                if link["faculty_id"] == fid
            ]
        elif "FROM faculty_availabilities WHERE faculty_id = %s" in s:
            fid = params[0]
            self._rows = [
                av for av in self.state.get("faculty_availabilities", [])
                if av["faculty_id"] == fid
            ]
        else:
            self._rows = []

    def fetchall(self):
        return list(self._rows)

    def fetchone(self):
        return self._rows[0] if self._rows else None

    def close(self):
        pass


class InMemoryBatchConnection:
    def __init__(self, state: dict):
        self.state = state

    def cursor(self):
        return InMemoryBatchCursor(self.state)

    def close(self):
        pass


class _EmptyPreflightCursor:
    """Cursor with no rows for direct `_capacity_preflight()` room probes.

    The preflight's faculty query returns no rows, so these probes exercise the
    room-minute stages and stop before any faculty-workload check. No database
    connection is opened.
    """

    def __init__(self):
        self._rows = []

    def execute(self, sql, params=None):
        self._rows = []

    def fetchall(self):
        return list(self._rows)

    def fetchone(self):
        return self._rows[0] if self._rows else None


def _base_state(sections, schedules=None, schedule_sessions=None):
    return {
        "settings": [
            {"key": "lunch_enabled", "value": "true"},
            {"key": "lunch_start", "value": "12:00"},
            {"key": "lunch_end", "value": "13:00"},
        ],
        "departments": [{"id": 1, "name": "Industrial Technology"}],
        "rooms": [
            {"id": 1, "name": "R201", "type": "lecture", "capacity": 50, "status": "available"},
            {"id": 2, "name": "R202", "type": "lecture", "capacity": 50, "status": "available"},
            {"id": 3, "name": "R203", "type": "lecture", "capacity": 50, "status": "available"},
            {"id": 4, "name": "LAB1", "type": "computer_lab", "capacity": 50, "status": "available"},
            {"id": 5, "name": "LAB2", "type": "computer_lab", "capacity": 50, "status": "available"},
        ],
        "sections": sections,
        "subjects": [
            {
                "id": 10,
                "code": "GE101",
                "lecture_hours": 2,
                "lab_hours": 0,
                "lab_room_type": None,
                "classification": "minor",
                "department_id": None,
            },
            {
                "id": 11,
                "code": "PROG101",
                "lecture_hours": 2,
                "lab_hours": 2,
                "lab_room_type": "computer_lab",
                "classification": "major",
                "department_id": 1,
            },
        ],
        "subject_department_access": [
            {"subject_id": 11, "department_id": 1},
        ],
        "section_subjects": [
            {"section_id": sec["id"], "subject_id": 10} for sec in sections
        ],
        "faculties": [
            {"id": 100, "name": "Prof. Alpha", "max_teaching_load": 24, "is_active": True},
            {"id": 101, "name": "Prof. Beta", "max_teaching_load": 24, "is_active": True},
            {"id": 102, "name": "Prof. Gamma", "max_teaching_load": 24, "is_active": True},
        ],
        "faculty_subjects": [
            {"faculty_id": 100, "subject_id": 10},
            {"faculty_id": 101, "subject_id": 10},
            {"faculty_id": 102, "subject_id": 10},
            {"faculty_id": 100, "subject_id": 11},
            {"faculty_id": 101, "subject_id": 11},
        ],
        "faculty_availabilities": [],
        "schedules": schedules or [],
        "schedule_sessions": schedule_sessions or [],
    }


def _assert_no_overlaps(testcase: unittest.TestCase, all_sessions: list[dict]):
    for i in range(len(all_sessions)):
        for j in range(i + 1, len(all_sessions)):
            a, b = all_sessions[i], all_sessions[j]
            if a["day_of_week"] != b["day_of_week"]:
                continue
            sa, ea = engine.parse_minutes(a["start_time"]), engine.parse_minutes(a["end_time"])
            sb, eb = engine.parse_minutes(b["start_time"]), engine.parse_minutes(b["end_time"])
            if sa < eb and sb < ea:
                testcase.assertNotEqual(
                    a["faculty_id"], b["faculty_id"],
                    f"Faculty overlap detected between {a} and {b}",
                )
                testcase.assertNotEqual(
                    a["room_id"], b["room_id"],
                    f"Room overlap detected between {a} and {b}",
                )


class TestBatchRouteAndContract(unittest.TestCase):
    def setUp(self):
        env_patch = mock.patch.dict(os.environ, {"AI_ENGINE_AUTH_TOKEN": TEST_ENGINE_TOKEN})
        env_patch.start()
        self.addCleanup(env_patch.stop)

    def test_route_is_registered_on_fastapi_app(self):
        paths = {route.path: route.methods for route in engine.app.routes}
        self.assertIn("/generate-schedule-batch", paths)
        self.assertIn("POST", paths["/generate-schedule-batch"])
        self.assertIn("/generate-schedule/{section_id}", paths)

    def test_missing_or_blank_term_input_is_rejected_with_422(self):
        resp_missing = perform_asgi_json(engine.app, "/generate-schedule-batch", {"academic_year": "2026-2027"})
        self.assertEqual(resp_missing.status_code, 422)

        resp_blank = perform_asgi_json(
            engine.app,
            "/generate-schedule-batch",
            {"academic_year": "   ", "semester_name": "1st Semester"},
        )
        self.assertEqual(resp_blank.status_code, 422)

    def test_only_sections_in_requested_term_are_selected_and_preserved_excluded(self):
        sections = [
            {
                "id": 1, "name": "BIT-1A", "preferred_days": [1, 2, 3, 4, 5],
                "preferred_start_time": "08:00", "preferred_end_time": "17:00",
                "student_count": 30, "department_id": 1,
                "academic_year": "2026-2027", "semester_name": "1st Semester",
            },
            {
                "id": 2, "name": "BIT-1B", "preferred_days": [1, 2, 3, 4, 5],
                "preferred_start_time": "08:00", "preferred_end_time": "17:00",
                "student_count": 30, "department_id": 1,
                "academic_year": "2026-2027", "semester_name": "1st Semester",
            },
            {
                "id": 3, "name": "BIT-2A", "preferred_days": [1, 2, 3, 4, 5],
                "preferred_start_time": "08:00", "preferred_end_time": "17:00",
                "student_count": 30, "department_id": 1,
                "academic_year": "2026-2027", "semester_name": "2nd Semester",
            },
        ]
        state = _base_state(
            sections,
            schedules=[{"id": 50, "section_id": 1, "status": "approved"}],
            schedule_sessions=[{
                "schedule_id": 50, "day_of_week": 1,
                "start_time": "08:00", "end_time": "10:00",
                "faculty_id": 100, "room_id": 1,
            }],
        )

        with mock.patch.object(engine, "get_connection", return_value=InMemoryBatchConnection(state)):
            resp = perform_asgi_json(
                engine.app,
                "/generate-schedule-batch",
                {"academic_year": "2026-2027", "semester_name": "1st Semester"},
            )

        self.assertEqual(resp.status_code, 200)
        body = resp.json()
        self.assertTrue(body["ok"])
        self.assertEqual(body["term"], {"academic_year": "2026-2027", "semester_name": "1st Semester"})
        self.assertTrue(body["validation"]["passed"])
        self.assertEqual([p["section_id"] for p in body["preserved"]], [1])
        self.assertEqual([g["section_id"] for g in body["generated"]], [2])
        self.assertEqual(body["order"], [2])
        # Section 3 (2nd Semester) is neither generated nor preserved
        all_reported = {s["section_id"] for s in body["sections"]}
        self.assertEqual(all_reported, {1, 2})

    def test_deterministic_ordering_and_normalized_name_tie_breaking(self):
        sections = [
            {
                "id": 10, "name": "  bit-1b ", "preferred_days": [1, 2, 3],
                "preferred_start_time": "08:00", "preferred_end_time": "12:00",
                "student_count": 30, "department_id": 1,
                "academic_year": "2026-2027", "semester_name": "1st Semester",
            },
            {
                "id": 20, "name": "BIT-1A", "preferred_days": [1, 2, 3],
                "preferred_start_time": "08:00", "preferred_end_time": "12:00",
                "student_count": 30, "department_id": 1,
                "academic_year": "2026-2027", "semester_name": "1st Semester",
            },
            {
                "id": 30, "name": "BIT-1C", "preferred_days": [1, 2],
                "preferred_start_time": "08:00", "preferred_end_time": "12:00",
                "student_count": 30, "department_id": 1,
                "academic_year": "2026-2027", "semester_name": "1st Semester",
            },
        ]
        state = _base_state(sections)
        with mock.patch.object(engine, "get_connection", return_value=InMemoryBatchConnection(state)):
            resp = perform_asgi_json(
                engine.app,
                "/generate-schedule-batch",
                {"academic_year": "2026-2027", "semester_name": "1st Semester"},
            )
        self.assertEqual(resp.status_code, 200)
        # 30 has fewest days (2); 20 ("bit-1a") beats 10 ("bit-1b") on normalized name
        self.assertEqual(resp.json()["order"], [30, 20, 10])

    def test_single_section_null_cap_does_not_type_error(self):
        # The single-section caller must pass a null/missing cap through as
        # None; the shared scheduler then omits the load restriction instead of
        # doing `None - existing_load`.
        #
        # The preserved 23h load makes the difference observable: an invented
        # 24h cap leaves only 60 minutes, which cannot hold the 2h subject;
        # a genuine null cap must allow it. The final 24h control case proves
        # the two acceptable cases really depend on not inventing a cap.
        def state_for(cap_marker):
            faculty = {"id": 100, "name": "NoCap", "is_active": True}
            if cap_marker != "MISSING":
                faculty["max_teaching_load"] = cap_marker
            return {
                "settings": [
                    {"key": "lunch_enabled", "value": "true"},
                    {"key": "lunch_start", "value": "12:00"},
                    {"key": "lunch_end", "value": "13:00"},
                ],
                "departments": [{"id": 1, "name": "Industrial Technology"}],
                "rooms": [
                    {"id": 1, "name": "R1", "type": "lecture",
                     "capacity": 50, "status": "available"},
                    {"id": 2, "name": "R2", "type": "lecture",
                     "capacity": 50, "status": "available"},
                ],
                "sections": [
                    {
                        "id": 1, "name": "SEC-1",
                        "preferred_days": [1, 2, 3, 4, 5],
                        "preferred_start_time": "08:00",
                        "preferred_end_time": "12:00",
                        "student_count": 30, "department_id": 1,
                        "academic_year": "2026-2027",
                        "semester_name": "1st Semester",
                    },
                    {
                        "id": 2, "name": "SEC-2",
                        "preferred_days": [1, 2, 3, 4, 5],
                        "preferred_start_time": "13:00",
                        "preferred_end_time": "19:00",
                        "student_count": 30, "department_id": 1,
                        "academic_year": "2026-2027",
                        "semester_name": "1st Semester",
                    },
                ],
                "subjects": [{
                    "id": 100, "code": "CAP-101", "lecture_hours": 2,
                    "lab_hours": 0, "lab_room_type": None,
                    "classification": "minor", "department_id": None,
                }],
                "subject_department_access": [],
                "section_subjects": [{"section_id": 1, "subject_id": 100}],
                "faculties": [faculty],
                "faculty_subjects": [{"faculty_id": 100, "subject_id": 100}],
                "faculty_availabilities": [],
                "schedules": [{"id": 50, "section_id": 2, "status": "approved"}],
                # 23h already committed to the same faculty by another section,
                # in a different room and outside the target section's window.
                "schedule_sessions": [
                    {"schedule_id": 50, "day_of_week": 1, "start_time": "13:00",
                     "end_time": "19:00", "faculty_id": 100, "room_id": 2},
                    {"schedule_id": 50, "day_of_week": 2, "start_time": "13:00",
                     "end_time": "19:00", "faculty_id": 100, "room_id": 2},
                    {"schedule_id": 50, "day_of_week": 3, "start_time": "13:00",
                     "end_time": "19:00", "faculty_id": 100, "room_id": 2},
                    {"schedule_id": 50, "day_of_week": 4, "start_time": "13:00",
                     "end_time": "18:00", "faculty_id": 100, "room_id": 2},
                ],
            }

        def generate(cap_marker):
            state = state_for(cap_marker)
            with mock.patch.object(engine, "get_connection",
                                   return_value=InMemoryBatchConnection(state)):
                resp = perform_asgi_json(engine.app, "/generate-schedule/1", {})
            self.assertEqual(resp.status_code, 200, resp.text)
            return resp.json()

        for cap_marker in (None, "MISSING"):
            body = generate(cap_marker)
            self.assertIn(body["status"], ("OPTIMAL", "FEASIBLE"))
            self.assertTrue(any(s.get("is_scheduled") for s in body["sessions"]))

        # Control: a genuine 24h cap is exceeded (23h + 2h), so the subject
        # cannot be placed. Under D-01 / F-001, Max-SAT optimal objective 0
        # maps to public UNKNOWN while preserving raw solver_status=OPTIMAL.
        control = generate(24)
        self.assertEqual(control["status"], "UNKNOWN")
        self.assertEqual(control["solver_status"], "OPTIMAL")
        self.assertFalse(any(s.get("is_scheduled") for s in control["sessions"]))

    def test_earlier_generated_sessions_and_faculty_load_carry_forward(self):
        # Single 2h slot on day 1 (08:00-10:00), 1 room, 1 faculty with 4h max load,
        # two sections with 2h each -> 1st takes 08:00-10:00? If only 1 slot exists, 2nd fails.
        # Give 2 days (Mon, Tue) 08:00-10:00, 1 room, 1 faculty with 4h max load:
        # Both fit on different days; a 3rd section would exceed 4h faculty load and fail!
        sections = [
            {
                "id": 1, "name": "BIT-1A", "preferred_days": [1, 2],
                "preferred_start_time": "08:00", "preferred_end_time": "10:00",
                "student_count": 30, "department_id": 1,
                "academic_year": "2026-2027", "semester_name": "1st Semester",
            },
            {
                "id": 2, "name": "BIT-1B", "preferred_days": [1, 2],
                "preferred_start_time": "08:00", "preferred_end_time": "10:00",
                "student_count": 30, "department_id": 1,
                "academic_year": "2026-2027", "semester_name": "1st Semester",
            },
        ]
        state = _base_state(sections)
        state["rooms"] = [{"id": 1, "name": "R1", "type": "lecture", "capacity": 40, "status": "available"}]
        state["faculties"] = [{"id": 100, "name": "Solo Prof", "max_teaching_load": 4, "is_active": True}]
        state["faculty_subjects"] = [{"faculty_id": 100, "subject_id": 10}]

        with mock.patch.object(engine, "get_connection", return_value=InMemoryBatchConnection(state)):
            resp = perform_asgi_json(
                engine.app,
                "/generate-schedule-batch",
                {"academic_year": "2026-2027", "semester_name": "1st Semester"},
            )
        self.assertEqual(resp.status_code, 200)
        body = resp.json()
        self.assertTrue(body["ok"])
        all_sessions = [s for g in body["generated"] for s in g["sessions"]]
        _assert_no_overlaps(self, all_sessions)

        # Now add a 3rd section when faculty max_teaching_load is 4h -> 3rd must fail (6h > 4h)
        sections.append({
            "id": 3, "name": "BIT-1C", "preferred_days": [1, 2, 3],
            "preferred_start_time": "08:00", "preferred_end_time": "10:00",
            "student_count": 30, "department_id": 1,
            "academic_year": "2026-2027", "semester_name": "1st Semester",
        })
        state2 = _base_state(sections)
        state2["rooms"] = state["rooms"]
        state2["faculties"] = state["faculties"]
        state2["faculty_subjects"] = state["faculty_subjects"]

        with mock.patch.object(engine, "get_connection", return_value=InMemoryBatchConnection(state2)):
            resp2 = perform_asgi_json(
                engine.app,
                "/generate-schedule-batch",
                {"academic_year": "2026-2027", "semester_name": "1st Semester"},
            )
        self.assertEqual(resp2.status_code, 200)
        body2 = resp2.json()
        self.assertFalse(body2["ok"])
        self.assertEqual(body2["failure_category"], "capacity_preflight_failed")
        self.assertEqual(body2["generated"], [])
        self.assertFalse(body2["validation"]["passed"])
        self.assertTrue(len(body2["diagnostics"]) >= 1)

    def test_solver_exception_produces_safe_failed_batch(self):
        sections = [{
            "id": 1, "name": "BIT-1A", "preferred_days": [1],
            "preferred_start_time": "08:00", "preferred_end_time": "12:00",
            "student_count": 30, "department_id": 1,
            "academic_year": "2026-2027", "semester_name": "1st Semester",
        }]
        state = _base_state(sections)
        cur = InMemoryBatchCursor(state)

        def boom(*args, **kwargs):
            raise RuntimeError("synthetic solver crash")

        result = batch_generation.run_batch_generation(
            cur,
            "2026-2027",
            "1st Semester",
            parse_minutes_fn=engine.parse_minutes,
            parse_preferred_days_fn=engine.parse_preferred_days,
            read_lunch_settings_fn=engine.read_lunch_settings,
            solver_fn=boom,
        )
        self.assertFalse(result["ok"])
        self.assertEqual(result["failure_category"], "solver_error")
        self.assertEqual(result["generated"], [])

    def test_invalid_or_conflicting_solver_output_is_rejected(self):
        sections = [
            {
                "id": 1, "name": "BIT-1A", "preferred_days": [1],
                "preferred_start_time": "08:00", "preferred_end_time": "12:00",
                "student_count": 30, "department_id": 1,
                "academic_year": "2026-2027", "semester_name": "1st Semester",
            },
            {
                "id": 2, "name": "BIT-1B", "preferred_days": [1],
                "preferred_start_time": "08:00", "preferred_end_time": "12:00",
                "student_count": 30, "department_id": 1,
                "academic_year": "2026-2027", "semester_name": "1st Semester",
            },
        ]
        state = _base_state(sections)
        cur = InMemoryBatchCursor(state)

        # Fake solver returns overlapping faculty booking on second section
        def conflicting_solver(*args, **kwargs):
            return {
                "status": "OPTIMAL",
                "message": None,
                "sessions": [{
                    "subject_id": 10, "faculty_id": 100, "room_id": 1,
                    "session_type": "lecture", "day_of_week": 1,
                    "start_time": "08:00", "end_time": "10:00",
                    "is_scheduled": True,
                }],
            }

        result = batch_generation.run_batch_generation(
            cur,
            "2026-2027",
            "1st Semester",
            parse_minutes_fn=engine.parse_minutes,
            parse_preferred_days_fn=engine.parse_preferred_days,
            read_lunch_settings_fn=engine.read_lunch_settings,
            solver_fn=conflicting_solver,
        )
        self.assertFalse(result["ok"])
        self.assertEqual(result["failure_category"], "invalid_solver_output")
        self.assertEqual(result["generated"], [])

    def test_half_hour_hhmm_times_are_preserved_and_contract_fields_valid(self):
        sections = [{
            "id": 1, "name": "BIT-1A", "preferred_days": [1],
            "preferred_start_time": "07:30", "preferred_end_time": "09:30",
            "student_count": 30, "department_id": 1,
            "academic_year": "2026-2027", "semester_name": "1st Semester",
        }]
        state = _base_state(sections)
        with mock.patch.object(engine, "get_connection", return_value=InMemoryBatchConnection(state)):
            resp = perform_asgi_json(
                engine.app,
                "/generate-schedule-batch",
                {"academic_year": "2026-2027", "semester_name": "1st Semester"},
            )
        self.assertEqual(resp.status_code, 200)
        body = resp.json()
        self.assertTrue(body["ok"])
        sess = body["generated"][0]["sessions"][0]
        self.assertEqual(sess["start_time"], "07:30")
        self.assertEqual(sess["end_time"], "09:30")
        self.assertRegex(sess["start_time"], HHMM_RE)
        self.assertRegex(sess["end_time"], HHMM_RE)


class TestTwelveSectionSameTermAndMultiTermFixtures(unittest.TestCase):
    def setUp(self):
        env_patch = mock.patch.dict(os.environ, {"AI_ENGINE_AUTH_TOKEN": TEST_ENGINE_TOKEN})
        env_patch.start()
        self.addCleanup(env_patch.stop)

    def test_same_term_twelve_section_batch_succeeds_with_zero_conflicts(self):
        names = [f"BIT-{yr}{let}" for yr in (1, 2, 3) for let in ("A", "B", "C", "D")]
        sections = [
            {
                "id": idx + 1,
                "name": name,
                "preferred_days": [1, 2, 3, 4, 5],
                "preferred_start_time": "07:00",
                "preferred_end_time": "19:00",
                "student_count": 35,
                "department_id": 1,
                "academic_year": "2026-2027",
                "semester_name": "1st Semester",
            }
            for idx, name in enumerate(names)
        ]
        state = _base_state(sections)
        # Provision 4 lecture rooms + 4 faculty (each 24h max -> 96h total capacity for 24h needed)
        state["rooms"] = [
            {"id": i + 1, "name": f"R20{i+1}", "type": "lecture", "capacity": 45, "status": "available"}
            for i in range(4)
        ]
        state["faculties"] = [
            {"id": 100 + i, "name": f"Prof. {i}", "max_teaching_load": 24, "is_active": True}
            for i in range(4)
        ]
        state["faculty_subjects"] = [
            {"faculty_id": 100 + i, "subject_id": 10} for i in range(4)
        ]

        with mock.patch.object(engine, "get_connection", return_value=InMemoryBatchConnection(state)):
            resp = perform_asgi_json(
                engine.app,
                "/generate-schedule-batch",
                {"academic_year": "2026-2027", "semester_name": "1st Semester"},
            )

        self.assertEqual(resp.status_code, 200)
        body = resp.json()
        self.assertTrue(body["ok"])
        self.assertEqual(len(body["generated"]), 12)
        generated_ids = [g["section_id"] for g in body["generated"]]
        self.assertEqual(len(set(generated_ids)), 12)
        all_sessions = [s for g in body["generated"] for s in g["sessions"]]
        self.assertEqual(len(all_sessions), 12)
        _assert_no_overlaps(self, all_sessions)

    def test_demo_data_multi_term_layout_isolates_first_and_second_semester_batches(self):
        # DemoDataSeeder layout: Year 1 & Year 3 in 1st Semester; Year 2 in 2nd Semester
        sections = []
        sid = 1
        for yr, sem in ((1, "1st Semester"), (2, "2nd Semester"), (3, "1st Semester")):
            for let in ("A", "B", "C", "D"):
                sections.append({
                    "id": sid,
                    "name": f"BIT-{yr}{let}",
                    "preferred_days": [1, 2, 3, 4, 5],
                    "preferred_start_time": "07:00",
                    "preferred_end_time": "19:00",
                    "student_count": 35,
                    "department_id": 1,
                    "academic_year": "2026-2027",
                    "semester_name": sem,
                })
                sid += 1

        state = _base_state(sections)
        with mock.patch.object(engine, "get_connection", return_value=InMemoryBatchConnection(state)):
            resp_sem1 = perform_asgi_json(
                engine.app,
                "/generate-schedule-batch",
                {"academic_year": "2026-2027", "semester_name": "1st Semester"},
            )
            resp_sem2 = perform_asgi_json(
                engine.app,
                "/generate-schedule-batch",
                {"academic_year": "2026-2027", "semester_name": "2nd Semester"},
            )

        self.assertEqual(resp_sem1.status_code, 200)
        self.assertEqual(resp_sem2.status_code, 200)
        sem1_ids = {g["section_id"] for g in resp_sem1.json()["generated"]}
        sem2_ids = {g["section_id"] for g in resp_sem2.json()["generated"]}
        # 1st Semester: Year 1 (1..4) + Year 3 (9..12) = 8 sections
        self.assertEqual(sem1_ids, {1, 2, 3, 4, 9, 10, 11, 12})
        # 2nd Semester: Year 2 (5..8) = 4 sections
        self.assertEqual(sem2_ids, {5, 6, 7, 8})
        self.assertTrue(sem1_ids.isdisjoint(sem2_ids))


class TestCapacityPreflight(unittest.TestCase):
    """Focused tests for the fail-fast capacity preflight in batch_generation.py."""

    def setUp(self):
        env_patch = mock.patch.dict(os.environ, {"AI_ENGINE_AUTH_TOKEN": TEST_ENGINE_TOKEN})
        env_patch.start()
        self.addCleanup(env_patch.stop)

    def _make_state(self, sections, subjects, rooms, faculties, faculty_subjects,
                    section_subjects, schedules=None, schedule_sessions=None):
        return {
            "settings": [
                {"key": "lunch_enabled", "value": "true"},
                {"key": "lunch_start", "value": "12:00"},
                {"key": "lunch_end", "value": "13:00"},
            ],
            "departments": [{"id": 1, "name": "Industrial Technology"}],
            "rooms": rooms,
            "sections": sections,
            "subjects": subjects,
            "subject_department_access": [
                {"subject_id": s["id"], "department_id": s.get("department_id", 1)}
                for s in subjects if s.get("classification") == "major"
            ],
            "section_subjects": section_subjects,
            "faculties": faculties,
            "faculty_subjects": faculty_subjects,
            "faculty_availabilities": [],
            "schedules": schedules or [],
            "schedule_sessions": schedule_sessions or [],
        }

    def _run(self, state, year="2026-2027", semester="1st Semester"):
        cur = InMemoryBatchCursor(state)
        return batch_generation.run_batch_generation(
            cur, year, semester,
            parse_minutes_fn=engine.parse_minutes,
            parse_preferred_days_fn=engine.parse_preferred_days,
            read_lunch_settings_fn=engine.read_lunch_settings,
        )

    def _section(self, sid, name, year, semester, days=None, start="07:00", end="19:00",
                 dept_id=1, student_count=30):
        return {
            "id": sid, "name": name, "preferred_days": days or [1, 2, 3, 4, 5],
            "preferred_start_time": start, "preferred_end_time": end,
            "student_count": student_count, "department_id": dept_id,
            "academic_year": year, "semester_name": semester,
        }

    def _subject(self, sid, code, lec_hours, lab_hours=0, lab_type=None, dept_id=1,
                 classification="major"):
        return {
            "id": sid, "code": code, "lecture_hours": lec_hours, "lab_hours": lab_hours,
            "lab_room_type": lab_type, "classification": classification,
            "department_id": dept_id,
        }

    def _preflight_command(self, sessions, lecture_hours_by_section=None, *,
                           rooms=None, lunch=("12:00", "13:00"),
                           start="07:00", end="19:00", days=None,
                           subject_extra=None):
        """Call the real `_capacity_preflight()` with no faculty rows.

        Sections default to 07:00-19:00 on Monday-Friday, which is 660 usable
        minutes per day after the 12:00-13:00 break (3300 per room-week).
        """
        rooms = rooms or [
            {"id": 1, "name": "R1", "type": "lecture", "capacity": 50,
             "status": "available"},
        ]
        if lecture_hours_by_section is None:
            lecture_hours_by_section = {1: 2}

        sections = []
        subjects_by_section = {}
        for sec_id, hours in lecture_hours_by_section.items():
            sections.append(self._section(
                sec_id, f"SEC-{sec_id}", "2026-2027", "1st Semester",
                days=days, start=start, end=end,
            ))
            subject = {"id": 100 + sec_id, "lecture_hours": hours}
            if subject_extra:
                subject.update(subject_extra)
            subjects_by_section[sec_id] = [subject]

        return batch_generation._capacity_preflight(
            _EmptyPreflightCursor(),
            "2026-2027",
            "1st Semester",
            sections,
            subjects_by_section,
            rooms,
            sessions,
            engine.parse_minutes,
            engine.parse_preferred_days,
            lambda cur: {"enabled": True, "start": lunch[0], "end": lunch[1]},
        )

    def _assert_union_capacity(self, sessions, lecture_hours_by_section,
                               expected_capacity, *, rooms=None,
                               lunch=("12:00", "13:00")):
        """Prove the union result, not a naive per-interval sum.

        The exact union capacity must pass, and one extra hour per section must
        block and report that same capacity. Naive summation yields a smaller
        capacity, so the "exact capacity passes" assertion fails when merging
        is removed.
        """
        blocked, reason, diagnostics = self._preflight_command(
            sessions, lecture_hours_by_section, rooms=rooms, lunch=lunch,
        )
        self.assertFalse(blocked, reason)
        self.assertEqual(diagnostics, [])

        over = {
            sec_id: hours + 1
            for sec_id, hours in lecture_hours_by_section.items()
        }
        blocked, reason, diagnostics = self._preflight_command(
            sessions, over, rooms=rooms, lunch=lunch,
        )
        self.assertTrue(blocked, "one extra hour must exceed the union capacity")
        self.assertTrue(diagnostics)
        self.assertEqual(diagnostics[0]["check"], "room_minute_lower_bound")
        self.assertEqual(diagnostics[0]["capacity_minutes"], expected_capacity)

    def _run_recording_preflight(self, state):
        """Run the batch while capturing what the preflight actually received."""
        captured = {}
        real_preflight = batch_generation._capacity_preflight

        def recording(*args, **kwargs):
            captured["eligible_rows"] = list(args[3])
            captured["rooms"] = list(args[5])
            captured["accumulated_sessions"] = list(args[6])
            return real_preflight(*args, **kwargs)

        with mock.patch.object(batch_generation, "_capacity_preflight",
                               side_effect=recording):
            result = self._run(state)
        return result, captured

    def test_three_room_first_semester_room_shortage(self):
        # Three lecture rooms, 5 days, 07:00-19:00 (minus 1h lunch) = 600 min/day/room
        # Capacity: 3 x 5 x 600 = 9,000 lecture minutes
        # 10 sections x 18 lecture hours (1,080 min) = 10,800 > 9,000 → proven shortage
        sections = [self._section(i + 1, f"SEC-{i + 1}", "2026-2027", "1st Semester")
                    for i in range(10)]
        subjects = [self._subject(100 + i, f"SUB-{i + 1}", 18) for i in range(10)]
        rooms = [
            {"id": 1, "name": "R1", "type": "lecture", "capacity": 40, "status": "available"},
            {"id": 2, "name": "R2", "type": "lecture", "capacity": 40, "status": "available"},
            {"id": 3, "name": "R3", "type": "lecture", "capacity": 40, "status": "available"},
        ]
        faculties = [
            {"id": 10, "name": "Faculty A", "max_teaching_load": 24, "is_active": True},
            {"id": 11, "name": "Faculty B", "max_teaching_load": 24, "is_active": True},
        ]
        faculty_subjects = [
            {"faculty_id": 10, "subject_id": s["id"]} for s in subjects
        ] + [
            {"faculty_id": 11, "subject_id": s["id"]} for s in subjects
        ]
        section_subjects = [
            {"section_id": s["id"], "subject_id": subj["id"]}
            for s in sections for subj in subjects
        ]

        state = self._make_state(sections, subjects, rooms, faculties, faculty_subjects,
                                 section_subjects)
        result = self._run(state)

        self.assertFalse(result["ok"])
        self.assertEqual(result["failure_category"], "capacity_preflight_failed")
        self.assertEqual(result["generated"], [])
        self.assertFalse(result["validation"]["passed"])
        self.assertTrue(any(d["check"] == "room_minute_lower_bound"
                            for d in result["diagnostics"]))

    def test_four_room_first_semester_faculty_shortage(self):
        # Four rooms clear the room-minute shortage, but a sole-qualified faculty
        # exceeds the 24h cap → preflight blocks on faculty workload.
        sections = [self._section(i + 1, f"SEC-{i + 1}", "2026-2027", "1st Semester")
                    for i in range(5)]
        subjects = [self._subject(100, "SOLO-101", 6)]  # 6 lecture hours per section
        rooms = [
            {"id": i + 1, "name": f"R{i + 1}", "type": "lecture", "capacity": 40,
             "status": "available"} for i in range(4)
        ]
        # Only faculty 20 can teach SOLO-101; 5 sections x 6h = 30h > 24h cap
        faculties = [
            {"id": 20, "name": "Solo Faculty", "max_teaching_load": 24, "is_active": True},
        ]
        faculty_subjects = [{"faculty_id": 20, "subject_id": 100}]
        section_subjects = [
            {"section_id": s["id"], "subject_id": 100} for s in sections
        ]

        state = self._make_state(sections, subjects, rooms, faculties, faculty_subjects,
                                 section_subjects)
        result = self._run(state)

        self.assertFalse(result["ok"])
        self.assertEqual(result["failure_category"], "capacity_preflight_failed")
        self.assertEqual(result["generated"], [])
        self.assertFalse(result["validation"]["passed"])
        self.assertTrue(any(d["check"] == "sole_qualified_faculty_workload"
                            for d in result["diagnostics"]))

    def test_second_semester_faculty_shortages(self):
        # Second semester: multiple sole-qualified faculty each over 24h cap.
        sections = [self._section(i + 1, f"SEC-{i + 1}", "2026-2027", "2nd Semester")
                    for i in range(5)]
        subjects = [
            self._subject(200, "PROG-201", 6),
            self._subject(201, "DB-201", 6),
            self._subject(202, "NET-201", 6),
        ]
        rooms = [
            {"id": i + 1, "name": f"R{i + 1}", "type": "lecture", "capacity": 40,
             "status": "available"} for i in range(4)
        ]
        faculties = [
            {"id": 30, "name": "Faculty Prog", "max_teaching_load": 24, "is_active": True},
            {"id": 31, "name": "Faculty Db", "max_teaching_load": 24, "is_active": True},
            {"id": 32, "name": "Faculty Net", "max_teaching_load": 24, "is_active": True},
        ]
        faculty_subjects = [
            {"faculty_id": 30, "subject_id": 200},
            {"faculty_id": 31, "subject_id": 201},
            {"faculty_id": 32, "subject_id": 202},
        ]
        section_subjects = [
            {"section_id": s["id"], "subject_id": subj["id"]}
            for s in sections for subj in subjects
        ]

        state = self._make_state(sections, subjects, rooms, faculties, faculty_subjects,
                                 section_subjects)
        result = self._run(state, semester="2nd Semester")

        self.assertFalse(result["ok"])
        self.assertEqual(result["failure_category"], "capacity_preflight_failed")
        self.assertEqual(result["generated"], [])
        self.assertFalse(result["validation"]["passed"])
        # At least one sole-qualified faculty workload diagnostic
        self.assertTrue(any(d["check"] == "sole_qualified_faculty_workload"
                            for d in result["diagnostics"]))

    def test_no_solver_invocation_after_blocking_preflight(self):
        # When preflight blocks, solver_fn must never be called.
        sections = [self._section(1, "SEC-1", "2026-2027", "1st Semester")]
        subjects = [self._subject(100, "SOLO-101", 30)]  # 30h > 24h cap
        rooms = [{"id": 1, "name": "R1", "type": "lecture", "capacity": 40,
                  "status": "available"}]
        faculties = [{"id": 10, "name": "Solo", "max_teaching_load": 24,
                      "is_active": True}]
        faculty_subjects = [{"faculty_id": 10, "subject_id": 100}]
        section_subjects = [{"section_id": 1, "subject_id": 100}]

        state = self._make_state(sections, subjects, rooms, faculties, faculty_subjects,
                                 section_subjects)
        solver_calls = []

        def recording_solver(*args, **kwargs):
            solver_calls.append(True)
            return {"status": "OPTIMAL", "message": None, "sessions": []}

        cur = InMemoryBatchCursor(state)
        result = batch_generation.run_batch_generation(
            cur, "2026-2027", "1st Semester",
            parse_minutes_fn=engine.parse_minutes,
            parse_preferred_days_fn=engine.parse_preferred_days,
            read_lunch_settings_fn=engine.read_lunch_settings,
            solver_fn=recording_solver,
        )

        self.assertFalse(result["ok"])
        self.assertEqual(result["failure_category"], "capacity_preflight_failed")
        self.assertEqual(solver_calls, [])

    def test_required_response_compatibility(self):
        # capacity_preflight_failed preserves all existing response keys.
        sections = [self._section(1, "SEC-1", "2026-2027", "1st Semester")]
        subjects = [self._subject(100, "SOLO-101", 30)]
        rooms = [{"id": 1, "name": "R1", "type": "lecture", "capacity": 40,
                  "status": "available"}]
        faculties = [{"id": 10, "name": "Solo", "max_teaching_load": 24,
                      "is_active": True}]
        faculty_subjects = [{"faculty_id": 10, "subject_id": 100}]
        section_subjects = [{"section_id": 1, "subject_id": 100}]

        state = self._make_state(sections, subjects, rooms, faculties, faculty_subjects,
                                 section_subjects)
        result = self._run(state)

        self.assertFalse(result["ok"])
        self.assertEqual(result["failure_category"], "capacity_preflight_failed")
        self.assertIn("term", result)
        self.assertIn("sections", result)
        self.assertIn("generated", result)
        self.assertIn("preserved", result)
        self.assertIn("order", result)
        self.assertIn("validation", result)
        self.assertIn("diagnostics", result)
        self.assertIn("fairness_note", result)
        self.assertEqual(result["generated"], [])
        self.assertEqual(result["validation"], {"passed": False})

    def test_exact_workload_equal_to_cap(self):
        # Workload exactly at 24h cap must NOT trigger preflight.
        sections = [self._section(1, "SEC-1", "2026-2027", "1st Semester")]
        subjects = [self._subject(100, "EXACT-101", 24)]  # 24h == cap
        rooms = [{"id": 1, "name": "R1", "type": "lecture", "capacity": 40,
                  "status": "available"}]
        faculties = [{"id": 10, "name": "Exact", "max_teaching_load": 24,
                      "is_active": True}]
        faculty_subjects = [{"faculty_id": 10, "subject_id": 100}]
        section_subjects = [{"section_id": 1, "subject_id": 100}]

        state = self._make_state(sections, subjects, rooms, faculties, faculty_subjects,
                                 section_subjects)
        result = self._run(state)

        # Preflight passes (24h == cap, not > cap); solver gets invoked.
        self.assertNotEqual(result["failure_category"], "capacity_preflight_failed")

    def test_missing_or_ambiguous_data(self):
        # A valid lecture room is present, so the run really reaches the
        # preflight; the section window is absent. Missing window data is
        # indeterminate for the preflight and must not crash or block.
        sections = [self._section(1, "SEC-1", "2026-2027", "1st Semester",
                                  start=None, end=None)]
        subjects = [self._subject(100, "AMB-101", 2)]
        rooms = [{"id": 1, "name": "R1", "type": "lecture", "capacity": 40,
                  "status": "available"}]
        faculties = [{"id": 10, "name": "Fac", "max_teaching_load": 24,
                      "is_active": True}]
        faculty_subjects = [{"faculty_id": 10, "subject_id": 100}]
        section_subjects = [{"section_id": 1, "subject_id": 100}]

        state = self._make_state(sections, subjects, rooms, faculties, faculty_subjects,
                                 section_subjects)
        result, captured = self._run_recording_preflight(state)

        # The preflight was reached and treated the window as indeterminate.
        self.assertEqual([r["id"] for r in captured["eligible_rows"]], [1])
        self.assertNotEqual(result.get("failure_category"), "capacity_preflight_failed")
        # Under D-01 / F-001, the empty-model unschedulable section returns
        # status=UNKNOWN with raw solver_status=OPTIMAL (classified solver_unknown)
        # rather than raising UnboundLocalError or false capacity preflight.
        self.assertFalse(result["ok"])
        self.assertEqual(result["failure_category"], "solver_unknown")
        self.assertEqual(result["diagnostics"][0]["status"], "UNKNOWN")
        self.assertEqual(result["diagnostics"][0]["solver_status"], "OPTIMAL")

    def test_multiple_qualified_teacher_subjects(self):
        # Subjects with multiple qualified teachers must not trigger
        # sole-qualified-faculty preflight.
        sections = [self._section(i + 1, f"SEC-{i + 1}", "2026-2027", "1st Semester")
                    for i in range(5)]
        subjects = [self._subject(100, "SHARED-101", 6)]
        rooms = [{"id": 1, "name": "R1", "type": "lecture", "capacity": 40,
                  "status": "available"}]
        faculties = [
            {"id": 10, "name": "Faculty A", "max_teaching_load": 24, "is_active": True},
            {"id": 11, "name": "Faculty B", "max_teaching_load": 24, "is_active": True},
        ]
        faculty_subjects = [
            {"faculty_id": 10, "subject_id": 100},
            {"faculty_id": 11, "subject_id": 100},
        ]
        section_subjects = [
            {"section_id": s["id"], "subject_id": 100} for s in sections
        ]

        state = self._make_state(sections, subjects, rooms, faculties, faculty_subjects,
                                 section_subjects)
        result = self._run(state)

        # Multiple qualified teachers: no sole-qualified-faculty block.
        self.assertNotEqual(result.get("failure_category"), "capacity_preflight_failed")

    def test_existing_workload_and_preserved_session_accounting(self):
        # Preserved sessions count toward faculty load in the preflight.
        # Section 99 has a preserved schedule with 20h of faculty 10 load;
        # section 1 is eligible and needs 6h from the same sole-qualified faculty.
        sections = [
            self._section(99, "SEC-99", "2026-2027", "1st Semester"),
            self._section(1, "SEC-1", "2026-2027", "1st Semester"),
        ]
        subjects = [self._subject(100, "PRE-101", 6)]
        rooms = [{"id": 1, "name": "R1", "type": "lecture", "capacity": 40,
                  "status": "available"}]
        faculties = [{"id": 10, "name": "Preserved", "max_teaching_load": 24,
                      "is_active": True}]
        faculty_subjects = [{"faculty_id": 10, "subject_id": 100}]
        # Both sections need subject 100 (section 99 is preserved, section 1 is eligible)
        section_subjects = [
            {"section_id": 99, "subject_id": 100},
            {"section_id": 1, "subject_id": 100},
        ]
        # Preserved schedule with 5 sessions x 4h = 20h for faculty 10
        schedules = [{"id": 50, "section_id": 99, "status": "approved"}]
        schedule_sessions = [
            {"schedule_id": 50, "day_of_week": d, "start_time": "08:00",
             "end_time": "12:00", "faculty_id": 10, "room_id": 1}
            for d in (1, 2, 3, 4, 5)
        ]

        state = self._make_state(sections, subjects, rooms, faculties, faculty_subjects,
                                 section_subjects, schedules, schedule_sessions)
        result = self._run(state)

        # 20h existing + 6h required = 26h > 24h cap → preflight blocks.
        self.assertFalse(result["ok"])
        self.assertEqual(result["failure_category"], "capacity_preflight_failed")
        self.assertEqual(result["generated"], [])
        self.assertEqual(len(result["preserved"]), 1)

    def test_existing_feasible_batch_behavior(self):
        # When no blocking shortage exists, the solver is invoked normally.
        sections = [self._section(1, "SEC-1", "2026-2027", "1st Semester")]
        subjects = [self._subject(100, "FEAS-101", 2)]
        rooms = [{"id": 1, "name": "R1", "type": "lecture", "capacity": 40,
                  "status": "available"}]
        faculties = [{"id": 10, "name": "Feasible", "max_teaching_load": 24,
                      "is_active": True}]
        faculty_subjects = [{"faculty_id": 10, "subject_id": 100}]
        section_subjects = [{"section_id": 1, "subject_id": 100}]

        state = self._make_state(sections, subjects, rooms, faculties, faculty_subjects,
                                 section_subjects)
        result = self._run(state)

        self.assertTrue(result["ok"])
        self.assertIsNone(result.get("failure_category"))
        self.assertTrue(result["validation"]["passed"])
        self.assertEqual(len(result["generated"]), 1)

    # --- Defect A regression: faculty workload counted exactly once ---

    def test_twelve_hour_preserved_plus_twelve_hour_required_equals_cap(self):
        # 12h preserved + 12h required = 24h == cap → must NOT be rejected.
        # This scenario would have been falsely rejected by the old
        # double-counting calculation (12 SQL + 12 accumulated + 12 required = 36h).
        sections = [
            self._section(99, "SEC-99", "2026-2027", "1st Semester"),
            self._section(1, "SEC-1", "2026-2027", "1st Semester"),
        ]
        subjects = [self._subject(100, "EXACT-101", 12)]
        rooms = [{"id": 1, "name": "R1", "type": "lecture", "capacity": 40,
                  "status": "available"}]
        faculties = [{"id": 10, "name": "Exact", "max_teaching_load": 24,
                      "is_active": True}]
        faculty_subjects = [{"faculty_id": 10, "subject_id": 100}]
        section_subjects = [
            {"section_id": 99, "subject_id": 100},
            {"section_id": 1, "subject_id": 100},
        ]
        # 3 sessions x 4h = 12h preserved for faculty 10
        schedules = [{"id": 50, "section_id": 99, "status": "approved"}]
        schedule_sessions = [
            {"schedule_id": 50, "day_of_week": d, "start_time": "08:00",
             "end_time": "12:00", "faculty_id": 10, "room_id": 1}
            for d in (1, 2, 3)
        ]
        state = self._make_state(sections, subjects, rooms, faculties, faculty_subjects,
                                 section_subjects, schedules, schedule_sessions)
        result = self._run(state)
        self.assertNotEqual(result.get("failure_category"), "capacity_preflight_failed")
        for d in result.get("diagnostics", []):
            if d.get("check") == "sole_qualified_faculty_workload":
                self.assertEqual(d["existing_load_hours"], 12.0)
                self.assertEqual(d["total_lower_bound_hours"], 24.0)

    def test_preserved_faculty_load_counted_exactly_once(self):
        # Verify preserved sessions are counted exactly once, not double-counted.
        sections = [
            self._section(99, "SEC-99", "2026-2027", "1st Semester"),
            self._section(1, "SEC-1", "2026-2027", "1st Semester"),
        ]
        subjects = [self._subject(100, "ONCE-101", 10)]
        rooms = [{"id": 1, "name": "R1", "type": "lecture", "capacity": 40,
                  "status": "available"}]
        faculties = [{"id": 10, "name": "Once", "max_teaching_load": 24,
                      "is_active": True}]
        faculty_subjects = [{"faculty_id": 10, "subject_id": 100}]
        section_subjects = [
            {"section_id": 99, "subject_id": 100},
            {"section_id": 1, "subject_id": 100},
        ]
        # 2 sessions x 4h + 1 session x 2h = 10h preserved
        schedules = [{"id": 50, "section_id": 99, "status": "approved"}]
        schedule_sessions = [
            {"schedule_id": 50, "day_of_week": 1, "start_time": "08:00",
             "end_time": "12:00", "faculty_id": 10, "room_id": 1},
            {"schedule_id": 50, "day_of_week": 2, "start_time": "08:00",
             "end_time": "12:00", "faculty_id": 10, "room_id": 1},
            {"schedule_id": 50, "day_of_week": 3, "start_time": "08:00",
             "end_time": "10:00", "faculty_id": 10, "room_id": 1},
        ]
        state = self._make_state(sections, subjects, rooms, faculties, faculty_subjects,
                                 section_subjects, schedules, schedule_sessions)
        result = self._run(state)
        self.assertNotEqual(result.get("failure_category"), "capacity_preflight_failed")
        for d in result.get("diagnostics", []):
            if d.get("check") == "sole_qualified_faculty_workload":
                self.assertEqual(d["existing_load_hours"], 10.0)
                self.assertEqual(d["required_hours"], 10.0)
                self.assertEqual(d["total_lower_bound_hours"], 20.0)

    def test_workload_above_cap_is_rejected(self):
        # 13h preserved + 12h required = 25h > 24h → rejected.
        sections = [
            self._section(99, "SEC-99", "2026-2027", "1st Semester"),
            self._section(1, "SEC-1", "2026-2027", "1st Semester"),
        ]
        subjects = [self._subject(100, "OVER-101", 12)]
        rooms = [{"id": 1, "name": "R1", "type": "lecture", "capacity": 40,
                  "status": "available"}]
        faculties = [{"id": 10, "name": "Over", "max_teaching_load": 24,
                      "is_active": True}]
        faculty_subjects = [{"faculty_id": 10, "subject_id": 100}]
        section_subjects = [
            {"section_id": 99, "subject_id": 100},
            {"section_id": 1, "subject_id": 100},
        ]
        # 3 sessions x 4h + 1 session x 1h = 13h preserved
        schedules = [{"id": 50, "section_id": 99, "status": "approved"}]
        schedule_sessions = [
            {"schedule_id": 50, "day_of_week": d, "start_time": "08:00",
             "end_time": "12:00", "faculty_id": 10, "room_id": 1}
            for d in (1, 2, 3)
        ] + [
            {"schedule_id": 50, "day_of_week": 4, "start_time": "08:00",
             "end_time": "09:00", "faculty_id": 10, "room_id": 1},
        ]
        state = self._make_state(sections, subjects, rooms, faculties, faculty_subjects,
                                 section_subjects, schedules, schedule_sessions)
        result = self._run(state)
        self.assertFalse(result["ok"])
        self.assertEqual(result["failure_category"], "capacity_preflight_failed")
        self.assertEqual(result["generated"], [])

    def test_workload_below_cap_is_not_rejected(self):
        # 10h preserved + 12h required = 22h < 24h → not rejected.
        sections = [
            self._section(99, "SEC-99", "2026-2027", "1st Semester"),
            self._section(1, "SEC-1", "2026-2027", "1st Semester"),
        ]
        subjects = [self._subject(100, "UNDER-101", 12)]
        rooms = [{"id": 1, "name": "R1", "type": "lecture", "capacity": 40,
                  "status": "available"}]
        faculties = [{"id": 10, "name": "Under", "max_teaching_load": 24,
                      "is_active": True}]
        faculty_subjects = [{"faculty_id": 10, "subject_id": 100}]
        section_subjects = [
            {"section_id": 99, "subject_id": 100},
            {"section_id": 1, "subject_id": 100},
        ]
        # 2 sessions x 4h + 1 session x 2h = 10h preserved
        schedules = [{"id": 50, "section_id": 99, "status": "approved"}]
        schedule_sessions = [
            {"schedule_id": 50, "day_of_week": 1, "start_time": "08:00",
             "end_time": "12:00", "faculty_id": 10, "room_id": 1},
            {"schedule_id": 50, "day_of_week": 2, "start_time": "08:00",
             "end_time": "12:00", "faculty_id": 10, "room_id": 1},
            {"schedule_id": 50, "day_of_week": 3, "start_time": "08:00",
             "end_time": "10:00", "faculty_id": 10, "room_id": 1},
        ]
        state = self._make_state(sections, subjects, rooms, faculties, faculty_subjects,
                                 section_subjects, schedules, schedule_sessions)
        result = self._run(state)
        self.assertNotEqual(result.get("failure_category"), "capacity_preflight_failed")

    # --- Defect B regression: per-section room capacity ---

    def test_section_capacity_does_not_increase_with_more_rooms(self):
        # Section 1: Monday only, 720 min demand > 660 min per-section capacity.
        # Section 2: Tuesday only, 100 min demand < 660 → passes per-section.
        # Aggregate: 1 room x 2 days x 660 min = 1320 min. Total demand: 820 min
        # < 1320 → aggregate passes. Per-section section 1: 720 > 660 → rejected.
        # Old buggy code: per-section = 2 rooms x 1 x 660 = 1320 > 720 → false accept.
        sections = [
            self._section(1, "SEC-1", "2026-2027", "1st Semester", days=[1],
                          start="07:00", end="19:00"),
            self._section(2, "SEC-2", "2026-2027", "1st Semester", days=[2],
                          start="07:00", end="19:00"),
        ]
        subjects = [self._subject(100, "BIG-101", 12), self._subject(101, "SMALL-101", 1)]
        faculties = [
            {"id": 10, "name": "A", "max_teaching_load": 24, "is_active": True},
            {"id": 11, "name": "B", "max_teaching_load": 24, "is_active": True},
        ]
        faculty_subjects = [
            {"faculty_id": 10, "subject_id": 100},
            {"faculty_id": 11, "subject_id": 100},
            {"faculty_id": 10, "subject_id": 101},
            {"faculty_id": 11, "subject_id": 101},
        ]
        section_subjects = [
            {"section_id": 1, "subject_id": 100},
            {"section_id": 2, "subject_id": 101},
        ]

        # One room: per-section capacity = 1 x 1 x 660 = 660 min. 720 > 660 → rejected.
        rooms_1 = [{"id": 1, "name": "R1", "type": "lecture", "capacity": 40,
                    "status": "available"}]
        state_1 = self._make_state(sections, subjects, rooms_1, faculties, faculty_subjects,
                                   section_subjects)
        result_1 = self._run(state_1)
        self.assertEqual(result_1.get("failure_category"), "capacity_preflight_failed")
        self.assertEqual(result_1["diagnostics"][0]["check"],
                         "section_room_minute_lower_bound")
        self.assertEqual(result_1["diagnostics"][0]["capacity_minutes"], 660)

        # Two rooms: per-section capacity must still be 660 min (one room at a time).
        # 720 > 660 → still rejected. Old code: 2 x 660 = 1320 > 720 → false accept.
        rooms_2 = [
            {"id": 1, "name": "R1", "type": "lecture", "capacity": 40,
             "status": "available"},
            {"id": 2, "name": "R2", "type": "lecture", "capacity": 40,
             "status": "available"},
        ]
        state_2 = self._make_state(sections, subjects, rooms_2, faculties, faculty_subjects,
                                   section_subjects)
        result_2 = self._run(state_2)
        self.assertEqual(result_2.get("failure_category"), "capacity_preflight_failed")
        self.assertEqual(result_2["diagnostics"][0]["capacity_minutes"], 660)

    def test_aggregate_capacity_accounts_for_multiple_rooms(self):
        # 10 sections x 60 min = 600 min total lecture demand.
        # Aggregate: 1 room x 5 days x 660 min = 3300 min → passes.
        # Aggregate: 3 rooms x 5 days x 660 min = 9900 min → passes with more headroom.
        # Multiple rooms correctly increase aggregate capacity (different sections
        # can use separate rooms simultaneously).
        sections = [self._section(i + 1, f"SEC-{i + 1}", "2026-2027", "1st Semester")
                    for i in range(10)]
        subjects = [self._subject(100 + i, f"SUB-{i + 1}", 1) for i in range(10)]
        faculties = [
            {"id": 10, "name": "A", "max_teaching_load": 24, "is_active": True},
            {"id": 11, "name": "B", "max_teaching_load": 24, "is_active": True},
        ]
        faculty_subjects = [
            {"faculty_id": 10, "subject_id": s["id"]} for s in subjects
        ] + [
            {"faculty_id": 11, "subject_id": s["id"]} for s in subjects
        ]
        # Each section gets exactly one subject (not a cross product)
        section_subjects = [
            {"section_id": sections[i]["id"], "subject_id": subjects[i]["id"]}
            for i in range(10)
        ]

        rooms_1 = [{"id": 1, "name": "R1", "type": "lecture", "capacity": 40,
                    "status": "available"}]
        state_1 = self._make_state(sections, subjects, rooms_1, faculties, faculty_subjects,
                                   section_subjects)
        result_1 = self._run(state_1)
        self.assertNotEqual(result_1.get("failure_category"), "capacity_preflight_failed")

        rooms_3 = [
            {"id": i + 1, "name": f"R{i + 1}", "type": "lecture", "capacity": 40,
             "status": "available"} for i in range(3)
        ]
        state_3 = self._make_state(sections, subjects, rooms_3, faculties, faculty_subjects,
                                   section_subjects)
        result_3 = self._run(state_3)
        self.assertNotEqual(result_3.get("failure_category"), "capacity_preflight_failed")

    # --- Defect C regression: preserved room occupancy ---

    def test_preserved_lecture_room_occupancy_reduces_remaining_capacity(self):
        # 1 room x 5 days x 660 min = 3300 min theoretical.
        # 5 sections x 4h = 1200 min total demand.
        # Per-section: 240 min < 660 min → passes individually.
        # Preserved: 2200 min in lecture room → remaining = 1100 min.
        # Aggregate: 1200 > 1100 → REJECTED with deduction.
        # Without deduction: 1200 < 3300 → would PASS (false accept).
        sections = [self._section(i + 1, f"SEC-{i + 1}", "2026-2027", "1st Semester")
                    for i in range(5)]
        # Section 99 has preserved sessions; it must be in the sections list
        # for the accumulated_sessions query to find its sessions.
        sections.append(self._section(99, "SEC-99", "2026-2027", "1st Semester"))
        subjects = [self._subject(100 + i, f"SUB-{i + 1}", 4) for i in range(5)]
        rooms = [{"id": 1, "name": "R1", "type": "lecture", "capacity": 40,
                  "status": "available"}]
        faculties = [
            {"id": 10, "name": "A", "max_teaching_load": 24, "is_active": True},
            {"id": 11, "name": "B", "max_teaching_load": 24, "is_active": True},
        ]
        faculty_subjects = [
            {"faculty_id": 10, "subject_id": s["id"]} for s in subjects
        ] + [
            {"faculty_id": 11, "subject_id": s["id"]} for s in subjects
        ]
        section_subjects = [
            {"section_id": sections[i]["id"], "subject_id": subjects[i]["id"]}
            for i in range(5)
        ]
        # Preserved: 5 days x 2 sessions x 2h + 5 days x 1 session x 2h = 5 x 6h = 30h = 1800 min
        # Need 2200 min: add more
        schedules = [{"id": 50, "section_id": 99, "status": "approved"}]
        schedule_sessions = []
        for d in (1, 2, 3, 4, 5):
            schedule_sessions.append({
                "schedule_id": 50, "day_of_week": d, "start_time": "08:00",
                "end_time": "10:00", "faculty_id": 10, "room_id": 1,
            })
            schedule_sessions.append({
                "schedule_id": 50, "day_of_week": d, "start_time": "10:00",
                "end_time": "12:00", "faculty_id": 10, "room_id": 1,
            })
            schedule_sessions.append({
                "schedule_id": 50, "day_of_week": d, "start_time": "13:00",
                "end_time": "15:00", "faculty_id": 10, "room_id": 1,
            })
        # 5 days x 3 sessions x 2h = 30h = 1800 min preserved
        # Remaining: 3300 - 1800 = 1500 min. Demand: 1200 min. 1200 < 1500 → passes.
        # Need more preserved. Add 2 more sessions:
        schedule_sessions.append({
            "schedule_id": 50, "day_of_week": 1, "start_time": "15:00",
            "end_time": "17:00", "faculty_id": 10, "room_id": 1,
        })
        schedule_sessions.append({
            "schedule_id": 50, "day_of_week": 2, "start_time": "15:00",
            "end_time": "17:00", "faculty_id": 10, "room_id": 1,
        })
        # Total preserved: 1800 + 240 = 2040 min. Remaining: 3300 - 2040 = 1260 min.
        # Demand: 1200 min. 1200 < 1260 → still passes. Need more.
        schedule_sessions.append({
            "schedule_id": 50, "day_of_week": 3, "start_time": "15:00",
            "end_time": "17:00", "faculty_id": 10, "room_id": 1,
        })
        # Total preserved: 2040 + 120 = 2160 min. Remaining: 3300 - 2160 = 1140 min.
        # Demand: 1200 min. 1200 > 1140 → REJECTED with deduction.

        state = self._make_state(sections, subjects, rooms, faculties, faculty_subjects,
                                 section_subjects, schedules, schedule_sessions)
        result = self._run(state)
        self.assertFalse(result["ok"])
        self.assertEqual(result["failure_category"], "capacity_preflight_failed")
        self.assertEqual(result["generated"], [])
        self.assertEqual(result["diagnostics"][0]["check"], "room_minute_lower_bound")

    def test_preserved_lab_room_sessions_do_not_reduce_lecture_capacity(self):
        # Section 99 is present in the cursor's sections data so its preserved
        # sessions really load into accumulated_sessions. Those sessions sit in
        # a computer_lab room and cover 2700 usable minutes. The eligible
        # lecture demand is 5 sections x 3h = 900 min. If lab occupancy were
        # wrongly deducted, lecture capacity would fall to 3300-2700=600 and
        # the batch would block; correct filtering leaves 3300 and succeeds.
        sections = [self._section(i + 1, f"SEC-{i + 1}", "2026-2027", "1st Semester")
                    for i in range(5)]
        sections.append(self._section(99, "SEC-99", "2026-2027", "1st Semester"))
        subjects = [self._subject(100 + i, f"SUB-{i + 1}", 3) for i in range(5)]
        rooms = [
            {"id": 1, "name": "R1", "type": "lecture", "capacity": 40,
             "status": "available"},
            {"id": 2, "name": "LAB1", "type": "computer_lab", "capacity": 40,
             "status": "available"},
        ]
        faculties = [
            {"id": 10, "name": "A", "max_teaching_load": 24, "is_active": True},
            {"id": 11, "name": "B", "max_teaching_load": 24, "is_active": True},
        ]
        faculty_subjects = [
            {"faculty_id": 10, "subject_id": s["id"]} for s in subjects
        ] + [
            {"faculty_id": 11, "subject_id": s["id"]} for s in subjects
        ]
        section_subjects = [
            {"section_id": sections[i]["id"], "subject_id": subjects[i]["id"]}
            for i in range(5)
        ]
        schedules = [{"id": 50, "section_id": 99, "status": "approved"}]
        schedule_sessions = []
        for d in (1, 2, 3, 4, 5):
            schedule_sessions.append({
                "schedule_id": 50, "day_of_week": d, "start_time": "08:00",
                "end_time": "12:00", "faculty_id": 10, "room_id": 2,
            })
            schedule_sessions.append({
                "schedule_id": 50, "day_of_week": d, "start_time": "13:00",
                "end_time": "18:00", "faculty_id": 10, "room_id": 2,
            })

        state = self._make_state(sections, subjects, rooms, faculties, faculty_subjects,
                                 section_subjects, schedules, schedule_sessions)
        result, captured = self._run_recording_preflight(state)

        # The preserved lab sessions are present in the preflight input and
        # belong to a lab room.
        lab_sessions = [s for s in captured["accumulated_sessions"]
                        if s["room_id"] == 2]
        self.assertTrue(lab_sessions)
        self.assertEqual(len(lab_sessions), 10)
        lab_rooms = [r for r in captured["rooms"]
                     if r["id"] == 2 and r["type"] == "computer_lab"]
        self.assertEqual(len(lab_rooms), 1)

        # Lecture capacity is not reduced by the lab occupancy.
        self.assertEqual(result.get("failure_category"), None)
        self.assertTrue(result["ok"], result.get("failure_category"))
        self.assertEqual(len(result["generated"]), 5)

    def test_missing_room_or_window_does_not_cause_false_infeasibility(self):
        # A valid lecture room is present; the section window is reversed.
        # Reversed windows are malformed data, so the preflight must skip the
        # room check rather than crash or claim a proven shortage.
        sections = [self._section(1, "SEC-1", "2026-2027", "1st Semester",
                                  start="15:00", end="10:00")]
        subjects = [self._subject(100, "AMB-101", 2)]
        rooms = [{"id": 1, "name": "R1", "type": "lecture", "capacity": 40,
                  "status": "available"}]
        faculties = [{"id": 10, "name": "Fac", "max_teaching_load": 24,
                      "is_active": True}]
        faculty_subjects = [{"faculty_id": 10, "subject_id": 100}]
        section_subjects = [{"section_id": 1, "subject_id": 100}]

        state = self._make_state(sections, subjects, rooms, faculties, faculty_subjects,
                                 section_subjects)
        result, captured = self._run_recording_preflight(state)

        self.assertEqual([r["id"] for r in captured["eligible_rows"]], [1])
        self.assertNotEqual(result.get("failure_category"), "capacity_preflight_failed")
        self.assertFalse(result["ok"])
        self.assertEqual(result["failure_category"], "solver_unknown")
        self.assertEqual(result["diagnostics"][0]["status"], "UNKNOWN")
        self.assertEqual(result["diagnostics"][0]["solver_status"], "OPTIMAL")

    # --- Faculty cap data regression ---

    def test_missing_max_teaching_load_does_not_invent_cap(self):
        # Faculty with no max_teaching_load field: cap is indeterminate,
        # must not block the batch.
        sections = [self._section(1, "SEC-1", "2026-2027", "1st Semester")]
        subjects = [self._subject(100, "NOCAP-101", 30)]  # 30h required
        rooms = [{"id": 1, "name": "R1", "type": "lecture", "capacity": 40,
                  "status": "available"}]
        faculties = [{"id": 10, "name": "NoCap", "is_active": True}]  # no max_teaching_load
        faculty_subjects = [{"faculty_id": 10, "subject_id": 100}]
        section_subjects = [{"section_id": 1, "subject_id": 100}]

        state = self._make_state(sections, subjects, rooms, faculties, faculty_subjects,
                                 section_subjects)
        result = self._run(state)
        # Missing cap: indeterminate → not rejected on faculty workload
        self.assertNotEqual(result.get("failure_category"), "capacity_preflight_failed")

    def test_null_max_teaching_load_does_not_invent_cap(self):
        # Faculty with max_teaching_load = null: same as missing.
        sections = [self._section(1, "SEC-1", "2026-2027", "1st Semester")]
        subjects = [self._subject(100, "NULLCAP-101", 30)]
        rooms = [{"id": 1, "name": "R1", "type": "lecture", "capacity": 40,
                  "status": "available"}]
        faculties = [{"id": 10, "name": "NullCap", "max_teaching_load": None,
                      "is_active": True}]
        faculty_subjects = [{"faculty_id": 10, "subject_id": 100}]
        section_subjects = [{"section_id": 1, "subject_id": 100}]

        state = self._make_state(sections, subjects, rooms, faculties, faculty_subjects,
                                 section_subjects)
        result = self._run(state)
        self.assertNotEqual(result.get("failure_category"), "capacity_preflight_failed")

    def test_zero_max_teaching_load_is_not_replaced_with_24(self):
        # Faculty with max_teaching_load = 0: zero is a valid cap, not missing.
        # Any required hours > 0 exceeds the cap → rejected.
        sections = [self._section(1, "SEC-1", "2026-2027", "1st Semester")]
        subjects = [self._subject(100, "ZEROCAP-101", 1)]  # 1h required
        rooms = [{"id": 1, "name": "R1", "type": "lecture", "capacity": 40,
                  "status": "available"}]
        faculties = [{"id": 10, "name": "ZeroCap", "max_teaching_load": 0,
                      "is_active": True}]
        faculty_subjects = [{"faculty_id": 10, "subject_id": 100}]
        section_subjects = [{"section_id": 1, "subject_id": 100}]

        state = self._make_state(sections, subjects, rooms, faculties, faculty_subjects,
                                 section_subjects)
        result = self._run(state)
        self.assertFalse(result["ok"])
        self.assertEqual(result["failure_category"], "capacity_preflight_failed")

    def test_valid_configured_cap_is_respected(self):
        # Faculty with max_teaching_load = 40: 30h required < 40h → not rejected.
        sections = [self._section(1, "SEC-1", "2026-2027", "1st Semester")]
        subjects = [self._subject(100, "BIGCAP-101", 30)]
        rooms = [{"id": 1, "name": "R1", "type": "lecture", "capacity": 40,
                  "status": "available"}]
        faculties = [{"id": 10, "name": "BigCap", "max_teaching_load": 40,
                      "is_active": True}]
        faculty_subjects = [{"faculty_id": 10, "subject_id": 100}]
        section_subjects = [{"section_id": 1, "subject_id": 100}]

        state = self._make_state(sections, subjects, rooms, faculties, faculty_subjects,
                                 section_subjects)
        result = self._run(state)
        self.assertNotEqual(result.get("failure_category"), "capacity_preflight_failed")

    # --- Daily-window regression (Correction A) ---

    def test_preflight_missing_window_is_indeterminate_not_crash(self):
        # Missing window data must not be read as midnight and must not raise
        # UnboundLocalError. The preflight skips the room check.
        blocked, reason, diagnostics = self._preflight_command(
            [], {1: 2}, start=None, end=None,
        )
        self.assertFalse(blocked, reason)
        self.assertEqual(diagnostics, [])

        # Missing end only.
        blocked, reason, diagnostics = self._preflight_command(
            [], {1: 2}, start="08:00", end=None,
        )
        self.assertFalse(blocked, reason)
        self.assertEqual(diagnostics, [])

    def test_preflight_zero_length_window_blocks_positive_demand(self):
        # A valid 08:00-08:00 window has zero usable minutes; a section that
        # requires lecture time can never be placed.
        blocked, reason, diagnostics = self._preflight_command(
            [], {1: 2}, start="08:00", end="08:00",
        )
        self.assertTrue(blocked)
        self.assertIsNotNone(reason)
        self.assertEqual(diagnostics[0]["check"], "room_minute_lower_bound")
        self.assertEqual(diagnostics[0]["capacity_minutes"], 0)

    def test_preflight_reversed_window_is_indeterminate_not_crash(self):
        # Malformed (reversed) windows are ambiguous data: skip, do not crash
        # and do not manufacture a capacity failure.
        blocked, reason, diagnostics = self._preflight_command(
            [], {1: 2}, start="15:00", end="10:00",
        )
        self.assertFalse(blocked, reason)
        self.assertEqual(diagnostics, [])

    def test_preflight_entirely_lunch_window_blocks_positive_demand(self):
        # A valid 12:00-13:00 window lies entirely inside the midday break, so
        # it has zero usable minutes even though the times parse.
        blocked, reason, diagnostics = self._preflight_command(
            [], {1: 2}, start="12:00", end="13:00",
        )
        self.assertTrue(blocked)
        self.assertIsNotNone(reason)
        self.assertEqual(diagnostics[0]["check"], "room_minute_lower_bound")
        self.assertEqual(diagnostics[0]["capacity_minutes"], 0)

    def test_preflight_zero_lecture_demand_with_zero_usable_window(self):
        # A lab-only section has no lecture demand; a zero-usable window must
        # not manufacture a lecture-room shortage.
        blocked, reason, diagnostics = self._preflight_command(
            [], {1: 0}, start="12:00", end="13:00",
            subject_extra={"lab_hours": 2, "lab_room_type": "computer_lab"},
        )
        self.assertFalse(blocked, reason)
        self.assertEqual(diagnostics, [])

    # --- Faculty workload-cap regression (Correction B) ---

    def _cap_state(self, cap_marker):
        """One preserved section (23h) plus one eligible 2h section.

        `cap_marker` is either the string "MISSING" (the key is absent) or the
        value to store under `max_teaching_load`.
        """
        sections = [
            self._section(99, "SEC-99", "2026-2027", "1st Semester"),
            self._section(1, "SEC-1", "2026-2027", "1st Semester"),
        ]
        subjects = [self._subject(100, "CAP-101", 2)]
        rooms = [{"id": 1, "name": "R1", "type": "lecture", "capacity": 40,
                  "status": "available"}]
        faculty = {"id": 10, "name": "NoCap", "is_active": True}
        if cap_marker != "MISSING":
            faculty["max_teaching_load"] = cap_marker
        schedules = [{"id": 50, "section_id": 99, "status": "approved"}]
        schedule_sessions = [
            {"schedule_id": 50, "day_of_week": d, "start_time": "08:00",
             "end_time": "12:00", "faculty_id": 10, "room_id": 1}
            for d in (1, 2, 3, 4, 5)
        ] + [
            {"schedule_id": 50, "day_of_week": 1, "start_time": "13:00",
             "end_time": "16:00", "faculty_id": 10, "room_id": 1},
        ]
        return self._make_state(
            sections, subjects, rooms, [faculty],
            [{"faculty_id": 10, "subject_id": 100}],
            [{"section_id": 99, "subject_id": 100},
             {"section_id": 1, "subject_id": 100}],
            schedules, schedule_sessions,
        )

    def test_missing_cap_does_not_invent_24_hour_limit(self):
        # 23h preserved + 2h required would be 25h, but the faculty has no
        # configured cap. The solver must not invent 24 and reject a feasible
        # section.
        result = self._run(self._cap_state("MISSING"))
        self.assertTrue(result["ok"], result.get("failure_category"))
        self.assertEqual(len(result["generated"]), 1)

    def test_null_cap_does_not_invent_24_hour_limit(self):
        # An explicit null is the same as an absent cap.
        result = self._run(self._cap_state(None))
        self.assertTrue(result["ok"], result.get("failure_category"))
        self.assertEqual(len(result["generated"]), 1)

    def test_zero_cap_faculty_is_not_assigned_when_other_faculty_unavailable(self):
        # Faculty 10 has a real zero cap; faculty 11 is qualified but only
        # available on Tuesday while the section only runs Monday. No valid
        # assignment exists, and the zero-cap faculty must not receive one.
        sections = [self._section(1, "SEC-1", "2026-2027", "1st Semester", days=[1])]
        subjects = [self._subject(100, "ZERO-101", 2)]
        rooms = [{"id": 1, "name": "R1", "type": "lecture", "capacity": 40,
                  "status": "available"}]
        faculties = [
            {"id": 10, "name": "ZeroCap", "max_teaching_load": 0, "is_active": True},
            {"id": 11, "name": "Unavailable", "max_teaching_load": 24,
             "is_active": True},
        ]
        state = self._make_state(
            sections, subjects, rooms, faculties,
            [{"faculty_id": 10, "subject_id": 100},
             {"faculty_id": 11, "subject_id": 100}],
            [{"section_id": 1, "subject_id": 100}],
        )
        state["faculty_availabilities"] = [
            {"faculty_id": 11, "day_of_week": 2,
             "start_time": "08:00", "end_time": "12:00"},
        ]
        result = self._run(state)
        self.assertFalse(result["ok"])
        self.assertEqual(result["generated"], [])
        self.assertEqual(result["failure_category"], "solver_unknown")
        self.assertEqual(result["diagnostics"][0]["status"], "UNKNOWN")
        self.assertEqual(result["diagnostics"][0]["solver_status"], "OPTIMAL")

    def test_all_zero_cap_faculty_produce_no_assignment(self):
        # Two qualified faculty at zero capacity: the solver must not assign
        # the positive-duration session to either one.
        sections = [self._section(1, "SEC-1", "2026-2027", "1st Semester")]
        subjects = [self._subject(100, "ZERO-101", 2)]
        rooms = [{"id": 1, "name": "R1", "type": "lecture", "capacity": 40,
                  "status": "available"}]
        faculties = [
            {"id": 10, "name": "ZeroA", "max_teaching_load": 0, "is_active": True},
            {"id": 11, "name": "ZeroB", "max_teaching_load": 0, "is_active": True},
        ]
        state = self._make_state(
            sections, subjects, rooms, faculties,
            [{"faculty_id": 10, "subject_id": 100},
             {"faculty_id": 11, "subject_id": 100}],
            [{"section_id": 1, "subject_id": 100}],
        )
        result = self._run(state)
        self.assertFalse(result["ok"])
        self.assertEqual(result["generated"], [])
        self.assertEqual(result["failure_category"], "solver_unknown")
        self.assertEqual(result["diagnostics"][0]["status"], "UNKNOWN")
        self.assertEqual(result["diagnostics"][0]["solver_status"], "OPTIMAL")

    def test_positive_cap_is_enforced_by_the_solver(self):
        # Each qualified faculty can teach at most 4h, but the subject needs
        # 6h: the solver must not exceed the cap or split the subject.
        sections = [self._section(1, "SEC-1", "2026-2027", "1st Semester")]
        subjects = [self._subject(100, "POS-101", 6)]
        rooms = [{"id": 1, "name": "R1", "type": "lecture", "capacity": 40,
                  "status": "available"}]
        faculties = [
            {"id": 10, "name": "CapA", "max_teaching_load": 4, "is_active": True},
            {"id": 11, "name": "CapB", "max_teaching_load": 4, "is_active": True},
        ]
        state = self._make_state(
            sections, subjects, rooms, faculties,
            [{"faculty_id": 10, "subject_id": 100},
             {"faculty_id": 11, "subject_id": 100}],
            [{"section_id": 1, "subject_id": 100}],
        )
        result = self._run(state)
        self.assertFalse(result["ok"])
        self.assertEqual(result["generated"], [])
        self.assertEqual(result["failure_category"], "solver_unknown")
        self.assertEqual(result["diagnostics"][0]["status"], "UNKNOWN")
        self.assertEqual(result["diagnostics"][0]["solver_status"], "OPTIMAL")

    def test_exact_cap_workload_is_allowed(self):
        # A 2h subject with a 2h cap and no prior load is exactly at the cap.
        sections = [self._section(1, "SEC-1", "2026-2027", "1st Semester")]
        subjects = [self._subject(100, "EXACT-101", 2)]
        rooms = [{"id": 1, "name": "R1", "type": "lecture", "capacity": 40,
                  "status": "available"}]
        faculties = [{"id": 10, "name": "Exact", "max_teaching_load": 2,
                      "is_active": True}]
        state = self._make_state(
            sections, subjects, rooms, faculties,
            [{"faculty_id": 10, "subject_id": 100}],
            [{"section_id": 1, "subject_id": 100}],
        )
        result = self._run(state)
        self.assertTrue(result["ok"], result.get("failure_category"))
        self.assertEqual(len(result["generated"]), 1)
        self.assertEqual(result["generated"][0]["sessions"][0]["faculty_id"], 10)

    # --- Interval-union regression (Correction C) ---
    # Baseline: 1 lecture room x 5 days x (07:00-19:00 minus 12:00-13:00)
    # = 3300 usable minutes. Each expected capacity below is the union result;
    # a naive per-interval sum yields a smaller value and fails the
    # "exact capacity passes" assertion.

    def test_overlapping_same_room_intervals_count_as_union(self):
        # 08:00-12:00 and 10:00-14:00: union 08:00-14:00 minus lunch
        # (12:00-13:00) = 300 min, not the naive 240+180=420.
        self._assert_union_capacity(
            [
                {"day_of_week": 1, "start_minutes": 480, "end_minutes": 720,
                 "room_id": 1},
                {"day_of_week": 1, "start_minutes": 600, "end_minutes": 840,
                 "room_id": 1},
            ],
            {1: 50},  # 3000 min demand == union capacity
            3000,
        )

    def test_identical_duplicate_intervals_count_once(self):
        # The same 08:00-12:00 session twice: union 240 min, not 480.
        self._assert_union_capacity(
            [
                {"day_of_week": 1, "start_minutes": 480, "end_minutes": 720,
                 "room_id": 1},
                {"day_of_week": 1, "start_minutes": 480, "end_minutes": 720,
                 "room_id": 1},
            ],
            {1: 51},  # 3060 == 3300 - 240
            3060,
        )

    def test_adjacent_and_overlapping_intervals_merge_at_boundaries(self):
        # 08:00-10:00 and 10:00-12:00 touch at 10:00; 09:00-11:00 overlaps
        # both. Union is 08:00-12:00 = 240 min, not 120+120+120=360.
        self._assert_union_capacity(
            [
                {"day_of_week": 1, "start_minutes": 480, "end_minutes": 600,
                 "room_id": 1},
                {"day_of_week": 1, "start_minutes": 600, "end_minutes": 720,
                 "room_id": 1},
                {"day_of_week": 1, "start_minutes": 540, "end_minutes": 660,
                 "room_id": 1},
            ],
            {1: 51},  # 3060 == 3300 - 240
            3060,
        )

    def test_overlapping_intervals_in_different_rooms_are_independent(self):
        # Room 1 has a duplicate 08:00-12:00 pair; room 2 has one
        # 08:00-12:00. Per-room unions are 240 + 240 = 480, not
        # 240+240+240; two rooms double the theoretical capacity.
        rooms = [
            {"id": 1, "name": "R1", "type": "lecture", "capacity": 50,
             "status": "available"},
            {"id": 2, "name": "R2", "type": "lecture", "capacity": 50,
             "status": "available"},
        ]
        self._assert_union_capacity(
            [
                {"day_of_week": 1, "start_minutes": 480, "end_minutes": 720,
                 "room_id": 1},
                {"day_of_week": 1, "start_minutes": 480, "end_minutes": 720,
                 "room_id": 1},
                {"day_of_week": 1, "start_minutes": 480, "end_minutes": 720,
                 "room_id": 2},
            ],
            {1: 51, 2: 51},  # 6120 == 2*3300 - 480
            6120,
            rooms=rooms,
        )

    def test_partial_window_clipping_counts_only_usable_minutes(self):
        # 06:00-09:00 clips to 07:00-09:00 = 120 min, not 180.
        self._assert_union_capacity(
            [{"day_of_week": 1, "start_minutes": 360, "end_minutes": 540,
              "room_id": 1}],
            {1: 53},  # 3180 == 3300 - 120
            3180,
        )

    def test_fully_outside_window_intervals_are_ignored(self):
        # 20:00-22:00 is outside 07:00-19:00: contributes 0, not 120.
        self._assert_union_capacity(
            [{"day_of_week": 1, "start_minutes": 1200, "end_minutes": 1320,
              "room_id": 1}],
            {1: 55},  # 3300 == full capacity
            3300,
        )

    def test_lunch_crossing_intervals_exclude_lunch(self):
        # 11:00-14:00 becomes 11:00-12:00 + 13:00-14:00 = 120 min, not 180.
        self._assert_union_capacity(
            [{"day_of_week": 1, "start_minutes": 660, "end_minutes": 840,
              "room_id": 1}],
            {1: 53},  # 3180 == 3300 - 120
            3180,
        )

    def test_intervals_entirely_during_lunch_are_ignored(self):
        # 12:30-12:45 lies wholly inside the midday break: 0 min, not 15.
        self._assert_union_capacity(
            [{"day_of_week": 1, "start_minutes": 750, "end_minutes": 765,
              "room_id": 1}],
            {1: 55},  # 3300 == full capacity
            3300,
        )

    def test_exact_lunch_boundaries_are_usable(self):
        # 10:00-12:00 ends exactly at the break and 13:00-14:00 starts exactly
        # at its end: 120 + 60 = 180 usable minutes.
        self._assert_union_capacity(
            [
                {"day_of_week": 1, "start_minutes": 600, "end_minutes": 720,
                 "room_id": 1},
                {"day_of_week": 1, "start_minutes": 780, "end_minutes": 840,
                 "room_id": 1},
            ],
            {1: 52},  # 3120 == 3300 - 180
            3120,
        )


class TestBatchSolverStatusClassificationD01(unittest.TestCase):
    """D-01 / R-006 — Batch failure classification and diagnostic preservation for UNKNOWN and MODEL_INVALID."""

    def _one_section_state(self):
        return _base_state([
            {
                "id": 1, "name": "BIT-1A", "preferred_days": [1],
                "preferred_start_time": "08:00", "preferred_end_time": "12:00",
                "student_count": 30, "department_id": 1,
                "academic_year": "2026-2027", "semester_name": "1st Semester",
            },
        ])

    def _two_section_state(self):
        return _base_state([
            {
                "id": 1, "name": "BIT-1A", "preferred_days": [1],
                "preferred_start_time": "08:00", "preferred_end_time": "12:00",
                "student_count": 30, "department_id": 1,
                "academic_year": "2026-2027", "semester_name": "1st Semester",
            },
            {
                "id": 2, "name": "BIT-1B", "preferred_days": [1],
                "preferred_start_time": "08:00", "preferred_end_time": "12:00",
                "student_count": 30, "department_id": 1,
                "academic_year": "2026-2027", "semester_name": "1st Semester",
            },
        ])

    def _run(self, state, solver_fn):
        cur = InMemoryBatchCursor(state)
        result = batch_generation.run_batch_generation(
            cur, "2026-2027", "1st Semester",
            parse_minutes_fn=engine.parse_minutes,
            parse_preferred_days_fn=engine.parse_preferred_days,
            read_lunch_settings_fn=engine.read_lunch_settings,
            solver_fn=solver_fn,
        )
        return result, cur

    def test_direct_unknown_classified_as_solver_unknown_with_diagnostics(self):
        def solver(section, subjects, faculty, rooms, accumulated_sessions):
            return {
                "status": "UNKNOWN",
                "solver_status": "UNKNOWN",
                "message": "The scheduling engine could not determine a feasible schedule within its time budget.",
                "sessions": [],
            }

        result, _ = self._run(self._one_section_state(), solver)
        self.assertFalse(result["ok"])
        self.assertEqual(result["failure_category"], "solver_unknown")
        self.assertEqual(result["generated"], [])
        self.assertEqual(result["validation"], {"passed": False})
        self.assertEqual(result["sections"][0]["status"], "failed")
        self.assertEqual(result["sections"][0]["engine_status"], "UNKNOWN")
        self.assertEqual(result["sections"][0]["solver_status"], "UNKNOWN")
        self.assertEqual(result["diagnostics"][0]["status"], "UNKNOWN")
        self.assertEqual(result["diagnostics"][0]["solver_status"], "UNKNOWN")

    def test_transitional_infeasible_with_raw_unknown_classified_as_solver_unknown(self):
        def solver(section, subjects, faculty, rooms, accumulated_sessions):
            return {
                "status": "INFEASIBLE",
                "solver_status": "UNKNOWN",
                "message": "No sessions could be scheduled.",
                "sessions": [],
            }

        result, _ = self._run(self._one_section_state(), solver)
        self.assertFalse(result["ok"])
        self.assertEqual(result["failure_category"], "solver_unknown")
        self.assertEqual(result["generated"], [])
        self.assertEqual(result["sections"][0]["engine_status"], "INFEASIBLE")
        self.assertEqual(result["sections"][0]["solver_status"], "UNKNOWN")
        self.assertEqual(result["diagnostics"][0]["status"], "INFEASIBLE")
        self.assertEqual(result["diagnostics"][0]["solver_status"], "UNKNOWN")

    def test_direct_model_invalid_classified_as_solver_model_invalid_not_infeasible(self):
        def solver(section, subjects, faculty, rooms, accumulated_sessions):
            return {
                "status": "MODEL_INVALID",
                "solver_status": "MODEL_INVALID",
                "message": "The scheduling model was rejected as invalid by the solver.",
                "sessions": [],
            }

        result, _ = self._run(self._one_section_state(), solver)
        self.assertFalse(result["ok"])
        self.assertEqual(result["failure_category"], "solver_model_invalid")
        self.assertNotEqual(result["failure_category"], "infeasible_section")
        self.assertEqual(result["generated"], [])
        self.assertEqual(result["validation"], {"passed": False})
        self.assertEqual(result["sections"][0]["status"], "failed")
        self.assertEqual(result["sections"][0]["engine_status"], "MODEL_INVALID")
        self.assertEqual(result["sections"][0]["solver_status"], "MODEL_INVALID")
        self.assertEqual(result["diagnostics"][0]["status"], "MODEL_INVALID")
        self.assertEqual(result["diagnostics"][0]["solver_status"], "MODEL_INVALID")

    def test_transitional_infeasible_with_raw_model_invalid_classified_as_solver_model_invalid(self):
        def solver(section, subjects, faculty, rooms, accumulated_sessions):
            return {
                "status": "INFEASIBLE",
                "solver_status": "MODEL_INVALID",
                "message": "No sessions could be scheduled.",
                "sessions": [],
            }

        result, _ = self._run(self._one_section_state(), solver)
        self.assertFalse(result["ok"])
        self.assertEqual(result["failure_category"], "solver_model_invalid")
        self.assertEqual(result["sections"][0]["engine_status"], "INFEASIBLE")
        self.assertEqual(result["sections"][0]["solver_status"], "MODEL_INVALID")
        self.assertEqual(result["diagnostics"][0]["status"], "INFEASIBLE")
        self.assertEqual(result["diagnostics"][0]["solver_status"], "MODEL_INVALID")

    def test_error_status_classified_as_solver_error_not_infeasible(self):
        def solver(section, subjects, faculty, rooms, accumulated_sessions):
            return {
                "status": "ERROR",
                "message": "The scheduling engine stopped with an unexpected solver status.",
                "sessions": [],
            }

        result, _ = self._run(self._one_section_state(), solver)
        self.assertFalse(result["ok"])
        self.assertEqual(result["failure_category"], "solver_error")
        self.assertEqual(result["generated"], [])
        self.assertEqual(result["sections"][0]["engine_status"], "ERROR")
        self.assertEqual(result["diagnostics"][0]["status"], "ERROR")

    def test_proven_infeasible_remains_infeasible_section(self):
        for raw_status in ("INFEASIBLE", "OPTIMAL"):
            def solver(section, subjects, faculty, rooms, accumulated_sessions, rs=raw_status):
                return {
                    "status": "INFEASIBLE",
                    "solver_status": rs,
                    "message": "No sessions could be scheduled.",
                    "sessions": [],
                }

            result, _ = self._run(self._one_section_state(), solver)
            self.assertFalse(result["ok"])
            self.assertEqual(result["failure_category"], "infeasible_section")
            self.assertEqual(result["generated"], [])
            self.assertEqual(result["diagnostics"][0]["status"], "INFEASIBLE")
            self.assertEqual(result["diagnostics"][0]["solver_status"], raw_status)

    def test_unknown_on_later_section_aborts_batch_with_no_generated_payload(self):
        def solver(section, subjects, faculty, rooms, accumulated_sessions):
            if section["id"] == 1:
                return {
                    "status": "OPTIMAL",
                    "solver_status": "OPTIMAL",
                    "message": None,
                    "sessions": [{
                        "subject_id": 10, "faculty_id": 100, "room_id": 1,
                        "session_type": "lecture", "day_of_week": 1,
                        "start_time": "08:00", "end_time": "10:00",
                        "is_scheduled": True,
                    }],
                }
            return {
                "status": "UNKNOWN",
                "solver_status": "UNKNOWN",
                "message": "Solver timed out on section 2.",
                "sessions": [],
            }

        result, _ = self._run(self._two_section_state(), solver)
        self.assertFalse(result["ok"])
        self.assertEqual(result["failure_category"], "solver_unknown")
        self.assertEqual(result["generated"], [])
        self.assertEqual(result["sections"][0]["status"], "generated")
        self.assertEqual(result["sections"][1]["status"], "failed")
        self.assertEqual(result["sections"][1]["solver_status"], "UNKNOWN")
        self.assertEqual(result["diagnostics"][0]["section_id"], 2)
        self.assertEqual(result["diagnostics"][0]["status"], "UNKNOWN")
        self.assertEqual(result["diagnostics"][0]["solver_status"], "UNKNOWN")

    def test_real_scheduler_unknown_propagates_to_solver_unknown_batch_abort(self):
        from ortools.sat.python import cp_model
        import scheduler as real_scheduler

        with mock.patch.object(
            cp_model.CpSolver, "Solve", return_value=cp_model.UNKNOWN
        ):
            result, _ = self._run(
                self._one_section_state(),
                real_scheduler.generate_schedule,
            )

        self.assertFalse(result["ok"])
        self.assertEqual(result["failure_category"], "solver_unknown")
        self.assertEqual(result["generated"], [])
        self.assertEqual(result["diagnostics"][0]["status"], "UNKNOWN")
        self.assertEqual(result["diagnostics"][0]["solver_status"], "UNKNOWN")

    def test_real_scheduler_model_invalid_propagates_to_solver_model_invalid_batch_abort(self):
        from ortools.sat.python import cp_model
        import scheduler as real_scheduler

        with mock.patch.object(
            cp_model.CpSolver, "Solve", return_value=cp_model.MODEL_INVALID
        ):
            result, _ = self._run(
                self._one_section_state(),
                real_scheduler.generate_schedule,
            )

        self.assertFalse(result["ok"])
        self.assertEqual(result["failure_category"], "solver_model_invalid")
        self.assertEqual(result["generated"], [])
        self.assertEqual(result["sections"][0]["engine_status"], "MODEL_INVALID")
        self.assertEqual(result["sections"][0]["solver_status"], "MODEL_INVALID")
        self.assertEqual(result["diagnostics"][0]["status"], "MODEL_INVALID")
        self.assertEqual(result["diagnostics"][0]["solver_status"], "MODEL_INVALID")

    def test_public_unknown_with_raw_optimal_classified_as_solver_unknown_preserving_both_statuses(self):
        """F-001: public UNKNOWN with raw solver_status=OPTIMAL (injected and real
        all-blocked empty-model path) must abort as solver_unknown without marking
        success and preserve both status and solver_status in diagnostics."""
        def injected_solver(section, subjects, faculty, rooms, accumulated_sessions):
            return {
                "status": "UNKNOWN",
                "solver_status": "OPTIMAL",
                "message": "No sessions could be scheduled. See individual reasons.",
                "sessions": [
                    {
                        "subject_id": 10,
                        "session_type": "lecture",
                        "is_scheduled": False,
                        "reason": "No 'lecture' room is large enough.",
                    },
                ],
            }

        injected_result, _ = self._run(self._one_section_state(), injected_solver)
        self.assertFalse(injected_result["ok"])
        self.assertEqual(injected_result["failure_category"], "solver_unknown")
        self.assertEqual(injected_result["generated"], [])
        self.assertEqual(injected_result["validation"], {"passed": False})
        self.assertEqual(injected_result["sections"][0]["status"], "failed")
        self.assertEqual(injected_result["sections"][0]["engine_status"], "UNKNOWN")
        self.assertEqual(injected_result["sections"][0]["solver_status"], "OPTIMAL")
        self.assertEqual(injected_result["diagnostics"][0]["status"], "UNKNOWN")
        self.assertEqual(injected_result["diagnostics"][0]["solver_status"], "OPTIMAL")

        import scheduler as real_scheduler

        state = self._one_section_state()
        for room in state["rooms"]:
            room["capacity"] = 10  # section has 30 students -> structurally unschedulable
        real_result, _ = self._run(state, real_scheduler.generate_schedule)
        self.assertFalse(real_result["ok"])
        self.assertEqual(real_result["failure_category"], "solver_unknown")
        self.assertEqual(real_result["generated"], [])
        self.assertEqual(real_result["validation"], {"passed": False})
        self.assertEqual(real_result["sections"][0]["status"], "failed")
        self.assertEqual(real_result["sections"][0]["engine_status"], "UNKNOWN")
        self.assertEqual(real_result["sections"][0]["solver_status"], "OPTIMAL")
        self.assertEqual(real_result["diagnostics"][0]["status"], "UNKNOWN")
        self.assertEqual(real_result["diagnostics"][0]["solver_status"], "OPTIMAL")


if __name__ == "__main__":
    unittest.main()
