"""
DB-free unit tests for Track A fail-closed database configuration and live
identity verification in `ai-engine/api/app.py`.

Zero PostgreSQL connections are opened; `psycopg2.connect` is mocked wherever
`get_connection()` is exercised.
"""

import os
import sys
import tempfile
import unittest
from pathlib import Path
from unittest import mock

REPO = Path(__file__).resolve().parents[2]
for _sub in ("api", "solver", "tests"):
    _path = str(REPO / "ai-engine" / _sub)
    if _path not in sys.path:
        sys.path.insert(0, _path)

import app as engine  # noqa: E402


class _FakeCursor:
    def __init__(self, row):
        self._row = row
        self.closed = False
        self.executed = []

    def execute(self, sql, params=None):
        self.executed.append((sql, params))

    def fetchone(self):
        return self._row

    def close(self):
        self.closed = True


class _FakeConn:
    def __init__(self, identity_row):
        self._cursor = _FakeCursor(identity_row)
        self.closed = False

    def cursor(self):
        return self._cursor

    def close(self):
        self.closed = True


class TestAiEngineDbConfigGuard(unittest.TestCase):
    def _valid_demo_env(self, **overrides):
        env = {
            "DB_HOST": "127.0.0.1",
            "DB_PORT": "5432",
            "DB_DATABASE": "itfss_track_a_demo",
            "DB_USERNAME": "itfss_track_a_runtime",
            "DB_PASSWORD": "synthetic-unit-test-only",
            "DB_URL": "",
            "DATABASE_URL": "",
            "ITFSS_DEMO_MODE": "true",
            "AI_ENGINE_EXPECTED_DB": "itfss_track_a_demo",
            "AI_ENGINE_EXPECTED_USER": "itfss_track_a_runtime",
        }
        env.update(overrides)
        return env

    def test_valid_demo_config_resolves_explicit_values(self):
        cfg = engine.resolve_db_config(self._valid_demo_env())
        self.assertEqual(cfg["host"], "127.0.0.1")
        self.assertEqual(cfg["port"], "5432")
        self.assertEqual(cfg["dbname"], "itfss_track_a_demo")
        self.assertEqual(cfg["user"], "itfss_track_a_runtime")

    def test_missing_database_or_username_never_falls_back_to_defaults(self):
        with self.assertRaises(engine.DatabaseConfigError):
            engine.resolve_db_config({"DB_USERNAME": "itfss_track_a_runtime"})

        with self.assertRaises(engine.DatabaseConfigError):
            engine.resolve_db_config({"DB_DATABASE": "itfss_track_a_demo"})

        with self.assertRaises(engine.DatabaseConfigError):
            engine.resolve_db_config({})

    def test_forbidden_databases_are_unconditionally_refused(self):
        forbidden = [
            "scheduling_system",
            "SCHEDULING_SYSTEM",
            "scheduling_system_test_disposable_20261019",
            "scheduling_system_test_disposable_20261017",
            "scheduling_system_test_disposable_20261018",
            "it_faculty_sched_integ05_test",
            "itfss_demo_20261228",
            "postgres",
            "laravel",
        ]
        for db_name in forbidden:
            with self.subTest(db_name=db_name):
                with self.assertRaises(engine.DatabaseConfigError):
                    engine.resolve_db_config(
                        self._valid_demo_env(
                            DB_DATABASE=db_name,
                            AI_ENGINE_EXPECTED_DB=db_name,
                        )
                    )
                # Even outside demo mode, forbidden DBs are refused.
                with self.assertRaises(engine.DatabaseConfigError):
                    engine.resolve_db_config(
                        {
                            "DB_DATABASE": db_name,
                            "DB_USERNAME": "itfss_track_a_runtime",
                            "ITFSS_DEMO_MODE": "false",
                        }
                    )

    def test_superuser_role_names_are_refused(self):
        for role in ("postgres", "POSTGRES", "root"):
            with self.subTest(role=role):
                with self.assertRaises(engine.DatabaseConfigError):
                    engine.resolve_db_config(
                        self._valid_demo_env(
                            DB_USERNAME=role,
                            AI_ENGINE_EXPECTED_USER=role,
                        )
                    )

    def test_demo_mode_requires_expected_db_and_user_and_matching_values(self):
        with self.assertRaises(engine.DatabaseConfigError):
            engine.resolve_db_config(self._valid_demo_env(AI_ENGINE_EXPECTED_DB=""))

        with self.assertRaises(engine.DatabaseConfigError):
            engine.resolve_db_config(self._valid_demo_env(AI_ENGINE_EXPECTED_USER=""))

        with self.assertRaises(engine.DatabaseConfigError):
            engine.resolve_db_config(
                self._valid_demo_env(AI_ENGINE_EXPECTED_DB="other_demo_db")
            )

        with self.assertRaises(engine.DatabaseConfigError):
            engine.resolve_db_config(
                self._valid_demo_env(AI_ENGINE_EXPECTED_USER="other_demo_role")
            )

    def test_demo_mode_rejects_db_url_and_database_url_overrides(self):
        with self.assertRaises(engine.DatabaseConfigError):
            engine.resolve_db_config(
                self._valid_demo_env(DB_URL="postgresql://demo_user:placeholder@127.0.0.1:5432/other")
            )

        with self.assertRaises(engine.DatabaseConfigError):
            engine.resolve_db_config(
                self._valid_demo_env(DATABASE_URL="postgresql://demo_user:placeholder@127.0.0.1:5432/other")
            )

    def test_get_connection_closes_immediately_when_live_identity_fails(self):
        bad_cases = [
            {"db": "wrong_db", "usr": "itfss_track_a_runtime", "is_superuser": False},
            {"db": "itfss_track_a_demo", "usr": "wrong_role", "is_superuser": False},
            {"db": "itfss_track_a_demo", "usr": "itfss_track_a_runtime", "is_superuser": True},
            {"db": "itfss_track_a_demo", "usr": "itfss_track_a_runtime", "is_superuser": None},
        ]
        for row in bad_cases:
            with self.subTest(row=row):
                fake_conn = _FakeConn(row)
                with (
                    mock.patch.dict(engine.os.environ, self._valid_demo_env(), clear=True),
                    mock.patch.object(engine.psycopg2, "connect", return_value=fake_conn),
                ):
                    with self.assertRaises(engine.DatabaseConfigError):
                        engine.get_connection()
                self.assertTrue(fake_conn.closed, "Connection must be closed immediately on identity mismatch")

    def test_get_connection_succeeds_when_live_identity_and_non_superuser_match(self):
        fake_conn = _FakeConn(
            {"db": "itfss_track_a_demo", "usr": "itfss_track_a_runtime", "is_superuser": False}
        )
        with (
            mock.patch.dict(engine.os.environ, self._valid_demo_env(), clear=True),
            mock.patch.object(engine.psycopg2, "connect", return_value=fake_conn),
        ):
            conn = engine.get_connection()
        self.assertIs(conn, fake_conn)
        self.assertFalse(fake_conn.closed)

    def test_health_and_ready_sanitize_config_failures_without_leaking_secrets(self):
        secret_pw = "synthetic-sentinel-not-a-real-credential-999"
        bad_env = self._valid_demo_env(
            DB_DATABASE="scheduling_system",
            AI_ENGINE_EXPECTED_DB="scheduling_system",
            DB_PASSWORD=secret_pw,  # secret-scan:allow (synthetic unit-test sentinel variable)
        )
        with mock.patch.dict(engine.os.environ, bad_env, clear=True):
            health_resp = engine.health()
            ready_resp = engine.ready()

        self.assertEqual(health_resp, {"status": "error", "database": "unavailable"})
        self.assertEqual(ready_resp.status_code, 503)
        body_text = ready_resp.body.decode("utf-8")
        self.assertNotIn(secret_pw, body_text)
        self.assertNotIn("scheduling_system", body_text)
        self.assertNotIn("127.0.0.1", body_text)


    def test_production_requires_verify_full_and_readable_ca_cert(self):
        import tempfile

        with tempfile.NamedTemporaryFile(mode="w", suffix=".crt", delete=False) as tf:
            tf.write("placeholder-ca-file-for-unit-test\n")
            ca_path = tf.name

        try:
            prod_env = {
                "APP_ENV": "production",
                "DB_HOST": "db",
                "DB_PORT": "5432",
                "DB_DATABASE": "itfss_prod",
                "DB_USERNAME": "itfss_prod_engine",
                "DB_PASSWORD": "placeholder-password",
                "DB_SSLMODE": "verify-full",
                "DB_SSLROOTCERT": ca_path,
            }
            cfg = engine.resolve_db_config(prod_env)
            self.assertEqual(cfg["sslmode"], "verify-full")
            self.assertEqual(cfg["sslrootcert"], ca_path)

            for bad_mode in ("", "disable", "allow", "prefer", "require", "verify-ca"):
                with self.subTest(bad_mode=bad_mode):
                    with self.assertRaises(engine.DatabaseConfigError):
                        engine.resolve_db_config({**prod_env, "DB_SSLMODE": bad_mode})

            for bad_ca in ("", "/nonexistent/path/to/ca.crt"):
                with self.subTest(bad_ca=bad_ca):
                    with self.assertRaises(engine.DatabaseConfigError):
                        engine.resolve_db_config({**prod_env, "DB_SSLROOTCERT": bad_ca})

            synthetic_url = "".join(
                (
                    "postgresql",
                    "://",
                    "u",
                    ":",
                    "p",
                    "@",
                    "db",
                    ":5432/itfss_prod?sslmode=disable",
                )
            )
            for url_key in ("DB_URL", "DATABASE_URL"):
                with self.subTest(url_key=url_key):
                    with self.assertRaises(engine.DatabaseConfigError):
                        engine.resolve_db_config(
                            {**prod_env, url_key: synthetic_url}
                        )
        finally:
            if os.path.exists(ca_path):
                os.unlink(ca_path)

    def test_non_production_allows_prefer_without_ca_cert(self):
        cfg = engine.resolve_db_config(self._valid_demo_env(APP_ENV="local", DB_SSLMODE="prefer"))
        self.assertEqual(cfg["sslmode"], "prefer")
        self.assertNotIn("sslrootcert", cfg)



    def test_production_rejects_unix_socket_and_path_like_hosts_and_accepts_tcp_hosts(self):
        with tempfile.NamedTemporaryFile("w", suffix=".crt", delete=False) as handle:
            handle.write("-----BEGIN CERTIFICATE-----\nplaceholder\n-----END CERTIFICATE-----\n")
            ca_path = handle.name

        try:
            prod_env = {
                "APP_ENV": "production",
                "DB_HOST": "db",
                "DB_PORT": "5432",
                "DB_DATABASE": "itfss_prod",
                "DB_USERNAME": "itfss_prod_engine",
                "DB_PASSWORD": "placeholder-password",
                "DB_SSLMODE": "verify-full",
                "DB_SSLROOTCERT": ca_path,
            }

            for bad_host in (
                "/var/run/postgresql",
                "/tmp",
                "@abstract-pg-socket",
                "C:\\pgdata\\sock",
                "../relative/sock",
                "db,/var/run/postgresql",
                "db,",
                "db host",
            ):
                with self.subTest(bad_host=bad_host):
                    with self.assertRaises(engine.DatabaseConfigError):
                        engine.resolve_db_config({**prod_env, "DB_HOST": bad_host})

            for good_host in (
                "db",
                "pg.internal.example",
                "127.0.0.1",
                "::1",
                "[::1]",
                "2001:db8::1",
                "db1.internal,db2.internal",
            ):
                with self.subTest(good_host=good_host):
                    cfg = engine.resolve_db_config({**prod_env, "DB_HOST": good_host})
                    self.assertEqual(cfg["host"], good_host)
                    self.assertEqual(cfg["sslmode"], "verify-full")
        finally:
            if os.path.exists(ca_path):
                os.unlink(ca_path)


if __name__ == "__main__":
    unittest.main()
