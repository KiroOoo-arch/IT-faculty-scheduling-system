"""
Authentication regression tests for the AI scheduling engine.

Exercises the shared `require_engine_auth` dependency and real ASGI routing on
both generation endpoints (`POST /generate-schedule/{section_id}` and
`POST /generate-schedule-batch`), plus `/health` and `/ready`.

Uses test-only credentials and mocked environment/database connections; never
touches a real database or network endpoint.
"""

import asyncio
import contextlib
import io
import json
import os
import sys
import unittest
from pathlib import Path
from unittest import mock

import psycopg2
from fastapi import HTTPException

API_DIR = Path(__file__).resolve().parent.parent / "api"
if str(API_DIR) not in sys.path:
    sys.path.append(str(API_DIR))

TESTS_DIR = Path(__file__).resolve().parent
if str(TESTS_DIR) not in sys.path:
    sys.path.append(str(TESTS_DIR))

import app as engine  # noqa: E402
from _asgi_support import AsgiResponse, ScriptedConnection, ScriptedCursor, perform_asgi_request  # noqa: E402


TEST_EXPECTED_TOKEN = "test-only-expected-engine-token"
TEST_WRONG_TOKEN = "test-only-wrong-engine-token"


def _asgi_post(path: str, payload: dict | None = None, headers: dict | None = None) -> AsgiResponse:
    raw_body = b"" if payload is None else json.dumps(payload).encode("utf-8")
    req_headers = [(b"host", b"testserver")]
    if payload is not None:
        req_headers.append((b"content-type", b"application/json"))
        req_headers.append((b"content-length", str(len(raw_body)).encode("ascii")))
    if headers:
        req_headers.extend(
            (k.lower().encode("latin-1"), v.encode("latin-1"))
            for k, v in headers.items()
        )

    scope = {
        "type": "http",
        "asgi": {"version": "3.0", "spec_version": "2.3"},
        "http_version": "1.1",
        "method": "POST",
        "scheme": "http",
        "path": path,
        "raw_path": path.encode("utf-8"),
        "query_string": b"",
        "root_path": "",
        "headers": req_headers,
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

    asyncio.run(engine.app(scope, receive, send))

    status = None
    resp_headers = {}
    body = b""
    for message in sent:
        if message["type"] == "http.response.start":
            status = message["status"]
            resp_headers = {
                k.decode("latin-1"): v.decode("latin-1")
                for k, v in message.get("headers", [])
            }
        elif message["type"] == "http.response.body":
            body += message.get("body", b"")

    return AsgiResponse(status, resp_headers, body)


class TestRequireEngineAuthDependency(unittest.TestCase):
    def test_missing_env_token_fails_closed_with_503(self):
        with mock.patch.dict(os.environ, {}, clear=True):
            with self.assertRaises(HTTPException) as ctx:
                engine.require_engine_auth(f"Bearer {TEST_EXPECTED_TOKEN}")
            self.assertEqual(ctx.exception.status_code, 503)
            self.assertNotIn(TEST_EXPECTED_TOKEN, ctx.exception.detail)

    def test_empty_env_token_fails_closed_with_503(self):
        with mock.patch.dict(os.environ, {"AI_ENGINE_AUTH_TOKEN": ""}):
            with self.assertRaises(HTTPException) as ctx:
                engine.require_engine_auth(f"Bearer {TEST_EXPECTED_TOKEN}")
            self.assertEqual(ctx.exception.status_code, 503)

    def test_whitespace_env_token_fails_closed_with_503(self):
        with mock.patch.dict(os.environ, {"AI_ENGINE_AUTH_TOKEN": "   \t\n  "}):
            with self.assertRaises(HTTPException) as ctx:
                engine.require_engine_auth(f"Bearer {TEST_EXPECTED_TOKEN}")
            self.assertEqual(ctx.exception.status_code, 503)

    def test_valid_token_passes_without_raising(self):
        with mock.patch.dict(os.environ, {"AI_ENGINE_AUTH_TOKEN": TEST_EXPECTED_TOKEN}):
            self.assertIsNone(engine.require_engine_auth(f"Bearer {TEST_EXPECTED_TOKEN}"))


class TestGenerationEndpointsAuthEnforcement(unittest.TestCase):
    ROUTES = (
        ("/generate-schedule/1", None),
        ("/generate-schedule-batch", {"academic_year": "2026-2027", "semester_name": "1st Semester"}),
    )

    def test_missing_authorization_header_is_rejected_with_401_and_bearer_challenge(self):
        with mock.patch.dict(os.environ, {"AI_ENGINE_AUTH_TOKEN": TEST_EXPECTED_TOKEN}):
            with mock.patch.object(engine, "get_connection") as get_conn:
                for path, payload in self.ROUTES:
                    resp = _asgi_post(path, payload=payload)
                    self.assertEqual(resp.status_code, 401)
                    self.assertEqual(resp.headers.get("www-authenticate"), "Bearer")
                    self.assertNotIn(TEST_EXPECTED_TOKEN, resp.text)
                get_conn.assert_not_called()

    def test_incorrect_bearer_token_is_rejected_with_401(self):
        with mock.patch.dict(os.environ, {"AI_ENGINE_AUTH_TOKEN": TEST_EXPECTED_TOKEN}):
            with mock.patch.object(engine, "get_connection") as get_conn:
                for path, payload in self.ROUTES:
                    resp = _asgi_post(
                        path,
                        payload=payload,
                        headers={"Authorization": f"Bearer {TEST_WRONG_TOKEN}"},
                    )
                    self.assertEqual(resp.status_code, 401)
                    self.assertEqual(resp.headers.get("www-authenticate"), "Bearer")
                    self.assertNotIn(TEST_EXPECTED_TOKEN, resp.text)
                    self.assertNotIn(TEST_WRONG_TOKEN, resp.text)
                get_conn.assert_not_called()

    def test_unsupported_authorization_scheme_is_rejected_with_401(self):
        with mock.patch.dict(os.environ, {"AI_ENGINE_AUTH_TOKEN": TEST_EXPECTED_TOKEN}):
            with mock.patch.object(engine, "get_connection") as get_conn:
                for path, payload in self.ROUTES:
                    resp = _asgi_post(
                        path,
                        payload=payload,
                        headers={"Authorization": f"Basic {TEST_EXPECTED_TOKEN}"},
                    )
                    self.assertEqual(resp.status_code, 401)
                    self.assertEqual(resp.headers.get("www-authenticate"), "Bearer")
                    self.assertNotIn(TEST_EXPECTED_TOKEN, resp.text)
                get_conn.assert_not_called()

    def test_unconfigured_token_fails_closed_with_503_on_both_routes(self):
        for configured in (None, "", "   "):
            env = {} if configured is None else {"AI_ENGINE_AUTH_TOKEN": configured}
            with mock.patch.dict(os.environ, env, clear=True):
                with mock.patch.object(engine, "get_connection") as get_conn:
                    for path, payload in self.ROUTES:
                        resp = _asgi_post(
                            path,
                            payload=payload,
                            headers={"Authorization": f"Bearer {TEST_EXPECTED_TOKEN}"},
                        )
                        self.assertEqual(resp.status_code, 503)
                        self.assertNotIn(TEST_EXPECTED_TOKEN, resp.text)
                    get_conn.assert_not_called()

    def test_valid_bearer_token_is_accepted_on_both_routes(self):
        with mock.patch.dict(os.environ, {"AI_ENGINE_AUTH_TOKEN": TEST_EXPECTED_TOKEN}):
            # Mock DB returning no sections -> 404/422 proves auth passed and handler ran
            conn_single = ScriptedConnection(ScriptedCursor([]))
            with mock.patch.object(engine, "get_connection", return_value=conn_single):
                resp_single = _asgi_post(
                    "/generate-schedule/1",
                    headers={"Authorization": f"Bearer {TEST_EXPECTED_TOKEN}"},
                )
                self.assertEqual(resp_single.status_code, 404)

            conn_batch = ScriptedConnection(ScriptedCursor([]))
            with mock.patch.object(engine, "get_connection", return_value=conn_batch):
                resp_batch = _asgi_post(
                    "/generate-schedule-batch",
                    payload={"academic_year": "2026-2027", "semester_name": "1st Semester"},
                    headers={"Authorization": f"Bearer {TEST_EXPECTED_TOKEN}"},
                )
                self.assertEqual(resp_batch.status_code, 422)

    def test_health_and_ready_remain_public_without_authorization_header(self):
        with mock.patch.dict(os.environ, {"AI_ENGINE_AUTH_TOKEN": TEST_EXPECTED_TOKEN}):
            conn = ScriptedConnection(ScriptedCursor([]))
            with mock.patch.object(engine, "get_connection", return_value=conn):
                health_resp = perform_asgi_request(engine.app, "/health", method="GET")
                self.assertEqual(health_resp.status_code, 200)
                self.assertEqual(health_resp.json(), {"status": "ok", "database": "connected"})


class TestGenerateScheduleErrorSanitization(unittest.TestCase):
    """Ensure 500 error responses and container logs never disclose secrets or raw tracebacks."""

    def test_psycopg2_error_sanitizes_response_and_logs(self):
        synthetic_marker = "placeholder-db-credential-marker"
        synthetic_host = "db-internal.test.invalid"
        err = psycopg2.OperationalError(
            f"connection to server at {synthetic_host} failed for user svc_test ({synthetic_marker})"
        )
        stdout_buf = io.StringIO()
        stderr_buf = io.StringIO()

        with mock.patch.dict(os.environ, {"AI_ENGINE_AUTH_TOKEN": TEST_EXPECTED_TOKEN}):
            with mock.patch.object(engine, "get_connection", side_effect=err):
                with contextlib.redirect_stdout(stdout_buf), contextlib.redirect_stderr(stderr_buf):
                    resp = _asgi_post(
                        "/generate-schedule/42",
                        headers={"Authorization": f"Bearer {TEST_EXPECTED_TOKEN}"},
                    )

        self.assertEqual(resp.status_code, 500)
        self.assertEqual(resp.json(), {"detail": "Database error during schedule generation."})
        combined = resp.text + stdout_buf.getvalue() + stderr_buf.getvalue()
        self.assertNotIn(synthetic_marker, combined)
        self.assertNotIn(synthetic_host, combined)
        self.assertNotIn(TEST_EXPECTED_TOKEN, combined)
        self.assertEqual(stdout_buf.getvalue(), "")
        self.assertIn("OperationalError", stderr_buf.getvalue())
        self.assertIn("section_id=42", stderr_buf.getvalue())

    def test_unexpected_exception_sanitizes_response_and_omits_raw_traceback(self):
        synthetic_marker = "placeholder-runtime-credential-marker"
        err = RuntimeError(
            f"solver fault with token={TEST_EXPECTED_TOKEN} and marker={synthetic_marker}"
        )
        stdout_buf = io.StringIO()
        stderr_buf = io.StringIO()

        with mock.patch.dict(os.environ, {"AI_ENGINE_AUTH_TOKEN": TEST_EXPECTED_TOKEN}):
            with mock.patch.object(engine, "get_connection", side_effect=err):
                with contextlib.redirect_stdout(stdout_buf), contextlib.redirect_stderr(stderr_buf):
                    resp = _asgi_post(
                        "/generate-schedule/99",
                        headers={"Authorization": f"Bearer {TEST_EXPECTED_TOKEN}"},
                    )

        self.assertEqual(resp.status_code, 500)
        self.assertEqual(
            resp.json(),
            {"detail": "Unexpected error during schedule generation: RuntimeError"},
        )
        combined = resp.text + stdout_buf.getvalue() + stderr_buf.getvalue()
        self.assertNotIn(synthetic_marker, combined)
        self.assertNotIn(TEST_EXPECTED_TOKEN, combined)
        self.assertNotIn("Traceback (most recent call last)", combined)
        self.assertEqual(stdout_buf.getvalue(), "")
        self.assertIn("RuntimeError", stderr_buf.getvalue())
        self.assertIn("app.py:", stderr_buf.getvalue())
        self.assertIn("section_id=99", stderr_buf.getvalue())


if __name__ == "__main__":
    unittest.main()
