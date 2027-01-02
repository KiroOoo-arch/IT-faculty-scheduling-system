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
            "APP_ENV": "local",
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
        for env_name in ("local", "LOCAL", " local ", "testing", "Testing"):
            with self.subTest(app_env=env_name):
                cfg = engine.resolve_db_config(
                    self._valid_demo_env(APP_ENV=env_name, DB_SSLMODE="prefer")
                )
                self.assertEqual(cfg["sslmode"], "prefer")
                self.assertNotIn("sslrootcert", cfg)

            with self.subTest(ai_engine_env=env_name):
                env = self._valid_demo_env(DB_SSLMODE="prefer")
                env.pop("APP_ENV", None)
                env["AI_ENGINE_ENV"] = env_name
                cfg = engine.resolve_db_config(env)
                self.assertEqual(cfg["sslmode"], "prefer")
                self.assertNotIn("sslrootcert", cfg)

    def test_unset_or_empty_env_enforces_production_tls(self):
        cases = [
            ("both_unset", {}),
            ("app_env_empty", {"APP_ENV": ""}),
            ("app_env_whitespace", {"APP_ENV": "   "}),
            ("both_empty", {"APP_ENV": "", "AI_ENGINE_ENV": ""}),
            ("empty_app_env_with_local_ai_env", {"APP_ENV": "", "AI_ENGINE_ENV": "local"}),
            ("whitespace_app_env_with_local_ai_env", {"APP_ENV": "  ", "AI_ENGINE_ENV": "local"}),
            ("local_app_env_with_empty_ai_env", {"APP_ENV": "local", "AI_ENGINE_ENV": ""}),
            ("testing_app_env_with_empty_ai_env", {"APP_ENV": "testing", "AI_ENGINE_ENV": "   "}),
        ]
        for label, env_vars in cases:
            with self.subTest(case=label):
                env = self._valid_demo_env(DB_SSLMODE="prefer")
                env.pop("APP_ENV", None)
                env.pop("AI_ENGINE_ENV", None)
                env.update(env_vars)
                with self.assertRaises(engine.DatabaseConfigError):
                    engine.resolve_db_config(env)

    def test_prod_staging_and_misspelled_envs_enforce_production_tls(self):
        for bad_env in ("prod", "staging", "produciton", "production", "dev", "uat", "loc al"):
            with self.subTest(app_env=bad_env):
                env = self._valid_demo_env(APP_ENV=bad_env, DB_SSLMODE="prefer")
                with self.assertRaises(engine.DatabaseConfigError):
                    engine.resolve_db_config(env)

            with self.subTest(ai_engine_env=bad_env):
                env = self._valid_demo_env(DB_SSLMODE="prefer")
                env.pop("APP_ENV", None)
                env["AI_ENGINE_ENV"] = bad_env
                with self.assertRaises(engine.DatabaseConfigError):
                    engine.resolve_db_config(env)

    def test_conflicting_app_env_and_ai_engine_env_fails_closed(self):
        conflicts = [
            ("local", "production"),
            ("production", "local"),
            ("local", "testing"),
            ("testing", "staging"),
        ]
        for app_env, ai_env in conflicts:
            with self.subTest(app_env=app_env, ai_env=ai_env):
                env = self._valid_demo_env(APP_ENV=app_env, AI_ENGINE_ENV=ai_env, DB_SSLMODE="prefer")
                with self.assertRaises(engine.DatabaseConfigError) as ctx:
                    engine.resolve_db_config(env)
                msg = str(ctx.exception)
                self.assertIn("APP_ENV", msg)
                self.assertIn("AI_ENGINE_ENV", msg)
                self.assertNotIn("synthetic-unit-test-only", msg)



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


    def _local_env(self, **overrides):
        env = {
            "APP_ENV": "local",
            "DB_HOST": "127.0.0.1",
            "DB_PORT": "5432",
            "DB_DATABASE": "itfss_local_app",
            "DB_USERNAME": "itfss_local_runtime",
            "DB_PASSWORD": "synthetic-unit-test-only",
            "DB_SSLMODE": "prefer",
            "ITFSS_DEMO_MODE": "false",
        }
        env.update(overrides)
        return env

    def test_local_and_testing_allow_relaxed_tls_for_canonical_loopback_hosts(self):
        loopback_cases = [
            ("local", "127.0.0.1", "127.0.0.1"),
            ("testing", "localhost", "localhost"),
            ("local", "LOCALHOST", "LOCALHOST"),
            ("testing", " LocalHost ", "LocalHost"),
            ("local", " 127.0.0.1 ", "127.0.0.1"),
            ("local", "127.0.0.0", "127.0.0.0"),
            ("testing", "127.255.255.255", "127.255.255.255"),
            ("local", "127.12.34.56", "127.12.34.56"),
            ("local", "::1", "::1"),
            ("testing", "[::1]", "[::1]"),
            ("local", " ::1 ", "::1"),
            ("testing", " [::1] ", "[::1]"),
            ("local", "127.0.0.1,localhost,::1,[::1]", "127.0.0.1,localhost,::1,[::1]"),
            ("testing", " 127.0.0.1 , LOCALHOST , [::1] ", "127.0.0.1 , LOCALHOST , [::1]"),
        ]
        for env_name, raw_host, expected_host in loopback_cases:
            with self.subTest(env=env_name, raw_host=raw_host):
                cfg = engine.resolve_db_config(
                    self._local_env(APP_ENV=env_name, DB_HOST=raw_host, DB_SSLMODE="prefer")
                )
                self.assertEqual(cfg["host"], expected_host)
                self.assertEqual(cfg["sslmode"], "prefer")
                self.assertNotIn("sslrootcert", cfg)

    def test_local_and_testing_reject_weak_tls_for_remote_or_ambiguous_hosts(self):
        bad_hosts = [
            "db.remote.example",
            "10.0.0.5",
            "128.0.0.1",
            "127.0.0.256",
            "2001:db8::1",
            "127.0.0.1,db.remote.example",
            "localhost,10.0.0.5",
            "127.0.0.1,,localhost",
            "127.0.0.1,",
            ",127.0.0.1",
            "127.1",
            "127.0.1",
            "127.0.0.01",
            "127.00.0.1",
            "0x7f.0.0.1",
            "0x7f000001",
            "0177.0.0.1",
            "2130706433",
            "::ffff:127.0.0.1",
            "[::ffff:127.0.0.1]",
            "localhost.example",
            "localhost.",
            "/var/run/postgresql",
            "@abstract-pg-socket",
            "127.0.0 .1",
            "local host",
        ]
        for env_name in ("local", "testing"):
            for bad_host in bad_hosts:
                for mode in ("prefer", "disable", ""):
                    with self.subTest(env=env_name, bad_host=bad_host, mode=mode):
                        with self.assertRaises(engine.DatabaseConfigError) as ctx:
                            engine.resolve_db_config(
                                self._local_env(
                                    APP_ENV=env_name,
                                    DB_HOST=bad_host,
                                    DB_SSLMODE=mode,
                                )
                            )
                        msg = str(ctx.exception)
                        self.assertNotIn("Production", msg)
                        self.assertNotIn("synthetic-unit-test-only", msg)

    def test_local_and_testing_remote_host_succeeds_with_verify_full_and_readable_ca(self):
        with tempfile.NamedTemporaryFile(mode="w", suffix=".crt", delete=False) as tf:
            tf.write("-----BEGIN CERTIFICATE-----\nplaceholder\n-----END CERTIFICATE-----\n")
            ca_path = tf.name

        try:
            for env_name, remote_host in (
                ("local", "db.remote.example"),
                ("testing", "10.0.0.5"),
                ("local", "2001:db8::1"),
                ("testing", "127.0.0.1,db.remote.example"),
            ):
                with self.subTest(env=env_name, remote_host=remote_host):
                    cfg = engine.resolve_db_config(
                        self._local_env(
                            APP_ENV=env_name,
                            DB_HOST=remote_host,
                            DB_SSLMODE="verify-full",
                            DB_SSLROOTCERT=ca_path,
                        )
                    )
                    self.assertEqual(cfg["host"], remote_host)
                    self.assertEqual(cfg["sslmode"], "verify-full")
                    self.assertEqual(cfg["sslrootcert"], ca_path)

            for bad_ca in ("", "/nonexistent/path/to/ca.crt"):
                with self.subTest(bad_ca=bad_ca):
                    with self.assertRaises(engine.DatabaseConfigError):
                        engine.resolve_db_config(
                            self._local_env(
                                APP_ENV="local",
                                DB_HOST="db.remote.example",
                                DB_SSLMODE="verify-full",
                                DB_SSLROOTCERT=bad_ca,
                            )
                        )
        finally:
            if os.path.exists(ca_path):
                os.unlink(ca_path)

    def test_local_and_testing_reject_url_overrides_even_with_loopback_host(self):
        with tempfile.NamedTemporaryFile(mode="w", suffix=".crt", delete=False) as tf:
            tf.write("-----BEGIN CERTIFICATE-----\nplaceholder\n-----END CERTIFICATE-----\n")
            ca_path = tf.name

        synthetic_url = "".join(
            ("postgresql", "://", "u", ":", "p", "@", "db.remote.example", ":5432/app?sslmode=disable")
        )
        try:
            for env_name in ("local", "testing"):
                for url_key in ("DB_URL", "DATABASE_URL"):
                    for host, sslmode, ca in (
                        ("127.0.0.1", "prefer", ""),
                        ("localhost", "verify-full", ca_path),
                        ("db.remote.example", "prefer", ""),
                        ("db.remote.example", "verify-full", ca_path),
                    ):
                        with self.subTest(env=env_name, url_key=url_key, host=host, sslmode=sslmode):
                            with self.assertRaises(engine.DatabaseConfigError) as ctx:
                                engine.resolve_db_config(
                                    self._local_env(
                                        APP_ENV=env_name,
                                        DB_HOST=host,
                                        DB_SSLMODE=sslmode,
                                        DB_SSLROOTCERT=ca,
                                        **{url_key: synthetic_url},
                                    )
                                )
                            msg = str(ctx.exception)
                            self.assertNotIn("db.remote.example", msg)
                            self.assertNotIn("sslmode=disable", msg)
        finally:
            if os.path.exists(ca_path):
                os.unlink(ca_path)

    def test_demo_mode_local_loopback_compatibility_and_remote_fail_closed(self):
        for host in ("127.0.0.1", "localhost", "::1", "[::1]"):
            with self.subTest(demo_loopback=host):
                cfg = engine.resolve_db_config(
                    self._valid_demo_env(DB_HOST=host, DB_SSLMODE="prefer")
                )
                self.assertEqual(cfg["host"], host)
                self.assertEqual(cfg["sslmode"], "prefer")
                self.assertEqual(cfg["dbname"], "itfss_track_a_demo")
                self.assertEqual(cfg["user"], "itfss_track_a_runtime")

        for bad_host in ("db.remote.example", "127.0.0.1,db.remote.example", "127.0.0.1,"):
            with self.subTest(demo_bad_host=bad_host):
                with self.assertRaises(engine.DatabaseConfigError):
                    engine.resolve_db_config(
                        self._valid_demo_env(DB_HOST=bad_host, DB_SSLMODE="prefer")
                    )

    def test_policy_evaluates_exact_host_passed_to_connection_config(self):
        with tempfile.NamedTemporaryFile(mode="w", suffix=".crt", delete=False) as tf:
            tf.write("-----BEGIN CERTIFICATE-----\nplaceholder\n-----END CERTIFICATE-----\n")
            ca_path = tf.name

        try:
            fake_conn = _FakeConn(
                {"db": "itfss_local_app", "usr": "itfss_local_runtime", "is_superuser": False}
            )
            env_loopback = self._local_env(DB_HOST=" 127.0.0.1 ", DB_SSLMODE="prefer")
            with (
                mock.patch.dict(engine.os.environ, env_loopback, clear=True),
                mock.patch.object(engine.psycopg2, "connect", return_value=fake_conn) as mock_connect,
            ):
                engine.get_connection()
            self.assertEqual(mock_connect.call_args.kwargs["host"], "127.0.0.1")

            fake_conn_remote = _FakeConn(
                {"db": "itfss_local_app", "usr": "itfss_local_runtime", "is_superuser": False}
            )
            env_remote = self._local_env(
                DB_HOST=" db.remote.example ",
                DB_SSLMODE="verify-full",
                DB_SSLROOTCERT=ca_path,
            )
            with (
                mock.patch.dict(engine.os.environ, env_remote, clear=True),
                mock.patch.object(engine.psycopg2, "connect", return_value=fake_conn_remote) as mock_connect_remote,
            ):
                engine.get_connection()
            self.assertEqual(mock_connect_remote.call_args.kwargs["host"], "db.remote.example")
            self.assertEqual(mock_connect_remote.call_args.kwargs["sslmode"], "verify-full")
        finally:
            if os.path.exists(ca_path):
                os.unlink(ca_path)


    def test_loopback_helper_php_trim_parity_and_non_php_whitespace_rejection(self):
        php_trim_chars = ("\x00", "\t", "\n", "\x0b", "\r", " ")
        for ch in php_trim_chars:
            for base_host in ("localhost", "127.0.0.1", "::1", "[::1]"):
                for variant in (
                    f"{ch}{base_host}",
                    f"{base_host}{ch}",
                    f"{ch}{base_host}{ch}",
                    f"127.0.0.1,{ch}{base_host}",
                    f"{base_host}{ch},::1",
                ):
                    with self.subTest(trim_char=repr(ch), variant=repr(variant)):
                        self.assertTrue(engine._is_loopback_host_list(variant))

        non_php_ws = ("\x0c", "\u00a0", "\u2003", "\u3000", "\ufeff")
        for ch in non_php_ws:
            for variant in (
                f"{ch}127.0.0.1",
                f"127.0.0.1{ch}",
                f"{ch}localhost{ch}",
                f"127.0.0.1,{ch}::1",
                f"127.0.0.1{ch},::1",
                f"127.{ch}0.0.1",
                f"local{ch}host",
            ):
                with self.subTest(non_php_ws=repr(ch), variant=repr(variant)):
                    self.assertFalse(engine._is_loopback_host_list(variant))

        for bad_direct in ("", "   ", "\x00\t\n\x0b\r ", ",", "127.0.0.1,,::1", "127.0.0.1\n127.0.0.1"):
            with self.subTest(bad_direct=repr(bad_direct)):
                self.assertFalse(engine._is_loopback_host_list(bad_direct))

    def test_non_php_whitespace_around_loopback_hosts_refuses_relaxed_tls(self):
        non_php_variants = [
            "\x0c127.0.0.1",
            "127.0.0.1\x0c",
            "127.0.0.1,\x0c::1",
            "127.0.0.1\x0c,::1",
            "\u00a0127.0.0.1",
            "127.0.0.1\u00a0",
            "127.0.0.1,\u00a0::1",
            "127.0.0.1\u00a0,::1",
            "\u2003127.0.0.1",
            "127.0.0.1,\u2003::1",
            "\u3000127.0.0.1",
            "127.0.0.1,\u3000::1",
        ]
        for env_name in ("local", "testing"):
            for raw_host in non_php_variants:
                for mode in ("prefer", "disable", ""):
                    with self.subTest(env=env_name, raw_host=repr(raw_host), mode=mode):
                        env = self._local_env(APP_ENV=env_name, DB_HOST=raw_host, DB_SSLMODE=mode)
                        self.assertTrue(engine._requires_full_tls(env, raw_host))
                        with self.assertRaises(engine.DatabaseConfigError):
                            engine.resolve_db_config(env)

    def test_absent_db_host_defaults_to_loopback_while_explicit_empty_fails_closed(self):
        absent_env = self._local_env(APP_ENV="local", DB_SSLMODE="prefer")
        del absent_env["DB_HOST"]
        cfg = engine.resolve_db_config(absent_env)
        self.assertEqual(cfg["host"], "127.0.0.1")
        self.assertEqual(cfg["sslmode"], "prefer")

        absent_demo_env = self._valid_demo_env(DB_SSLMODE="prefer")
        del absent_demo_env["DB_HOST"]
        demo_cfg = engine.resolve_db_config(absent_demo_env)
        self.assertEqual(demo_cfg["host"], "127.0.0.1")
        self.assertEqual(demo_cfg["sslmode"], "prefer")

        for env_name in ("local", "testing"):
            for empty_host in ("", "   ", "\t\r\n\x0b ", "\u00a0", "\x0c"):
                with self.subTest(env=env_name, empty_host=repr(empty_host)):
                    env = self._local_env(APP_ENV=env_name, DB_HOST=empty_host, DB_SSLMODE="prefer")
                    normalized = empty_host.strip(engine._PHP_TRIM_CHARS)
                    self.assertTrue(engine._requires_full_tls(env, normalized))
                    with (
                        mock.patch.dict(engine.os.environ, env, clear=True),
                        mock.patch.object(engine.psycopg2, "connect") as mock_connect,
                    ):
                        with self.assertRaises(engine.DatabaseConfigError):
                            engine.get_connection()
                        mock_connect.assert_not_called()

    def test_php_trim_chars_normalize_same_host_for_policy_and_connection(self):
        for raw_host, expected_host in (
            ("\t127.0.0.1\r\n", "127.0.0.1"),
            ("\x0blocalhost\x0b", "localhost"),
            (" \t[::1]\n ", "[::1]"),
        ):
            with self.subTest(raw_host=repr(raw_host)):
                fake_conn = _FakeConn(
                    {"db": "itfss_local_app", "usr": "itfss_local_runtime", "is_superuser": False}
                )
                env = self._local_env(DB_HOST=raw_host, DB_SSLMODE="prefer")
                with (
                    mock.patch.dict(engine.os.environ, env, clear=True),
                    mock.patch.object(engine.psycopg2, "connect", return_value=fake_conn) as mock_connect,
                ):
                    engine.get_connection()
                self.assertEqual(mock_connect.call_args.kwargs["host"], expected_host)

if __name__ == "__main__":
    unittest.main()
