"""
SEC-DEPLOY-VAL-01 Phase 3B: database-free, socket-free unit tests for the
fail-closed AI engine TLS launcher (`ai-engine/serve.py`).
"""

import sys
import tempfile
import unittest
from pathlib import Path

AI_ENGINE_DIR = Path(__file__).resolve().parent.parent
if str(AI_ENGINE_DIR) not in sys.path:
    sys.path.insert(0, str(AI_ENGINE_DIR))

import serve  # noqa: E402


class TestEngineServeTlsConfig(unittest.TestCase):
    def _make_pem_pair(self, tmpdir: str) -> tuple[str, str]:
        cert = Path(tmpdir) / "engine.crt"
        key = Path(tmpdir) / "engine.key"
        # Use non-PEM synthetic placeholder content so the test exercises
        # readable-file validation without embedding a private-key header.
        cert.write_text("synthetic-test-certificate-placeholder\n", encoding="utf-8")
        key.write_text("synthetic-test-key-placeholder\n", encoding="utf-8")
        return str(cert), str(key)

    def test_missing_auth_token_fails_closed(self):
        with self.assertRaises(serve.EngineStartupConfigError) as ctx:
            serve.build_uvicorn_config({
                "AI_ENGINE_HOST": "127.0.0.1",
                "AI_ENGINE_REQUIRE_TLS": "false",
            })
        self.assertIn("AI_ENGINE_AUTH_TOKEN", str(ctx.exception))

    def test_non_loopback_bind_requires_tls_and_refuses_plaintext_override(self):
        with self.assertRaises(serve.EngineStartupConfigError) as ctx:
            serve.build_uvicorn_config({
                "AI_ENGINE_AUTH_TOKEN": "test-only-synthetic-token",
                "AI_ENGINE_HOST": "0.0.0.0",
                "AI_ENGINE_PORT": "8001",
                "AI_ENGINE_REQUIRE_TLS": "false",
            })
        self.assertIn("Plaintext HTTP is refused", str(ctx.exception))
        self.assertNotIn("test-only-synthetic-token", str(ctx.exception))

    def test_non_loopback_bind_without_cert_and_key_fails_closed(self):
        with self.assertRaises(serve.EngineStartupConfigError) as ctx:
            serve.build_uvicorn_config({
                "AI_ENGINE_AUTH_TOKEN": "test-only-synthetic-token",
                "AI_ENGINE_HOST": "0.0.0.0",
                "AI_ENGINE_PORT": "8001",
                "AI_ENGINE_REQUIRE_TLS": "true",
            })
        self.assertIn("AI_ENGINE_TLS_CERT_FILE", str(ctx.exception))

    def test_partial_tls_configuration_fails_closed(self):
        with tempfile.TemporaryDirectory() as tmpdir:
            cert, _ = self._make_pem_pair(tmpdir)
            with self.assertRaises(serve.EngineStartupConfigError):
                serve.build_uvicorn_config({
                    "AI_ENGINE_AUTH_TOKEN": "test-only-synthetic-token",
                    "AI_ENGINE_HOST": "0.0.0.0",
                    "AI_ENGINE_TLS_CERT_FILE": cert,
                })

    def test_missing_or_directory_tls_file_fails_closed(self):
        with tempfile.TemporaryDirectory() as tmpdir:
            cert, _ = self._make_pem_pair(tmpdir)
            with self.assertRaises(serve.EngineStartupConfigError):
                serve.build_uvicorn_config({
                    "AI_ENGINE_AUTH_TOKEN": "test-only-synthetic-token",
                    "AI_ENGINE_HOST": "0.0.0.0",
                    "AI_ENGINE_TLS_CERT_FILE": cert,
                    "AI_ENGINE_TLS_KEY_FILE": tmpdir,  # directory, not file
                })

    def test_non_loopback_bind_with_valid_tls_files_returns_https_uvicorn_config(self):
        with tempfile.TemporaryDirectory() as tmpdir:
            cert, key = self._make_pem_pair(tmpdir)
            cfg = serve.build_uvicorn_config({
                "AI_ENGINE_AUTH_TOKEN": "test-only-synthetic-token",
                "AI_ENGINE_HOST": "0.0.0.0",
                "AI_ENGINE_PORT": "8001",
                "AI_ENGINE_REQUIRE_TLS": "true",
                "AI_ENGINE_TLS_CERT_FILE": cert,
                "AI_ENGINE_TLS_KEY_FILE": key,
            })
            self.assertEqual(cfg["app"], "api.app:app")
            self.assertEqual(cfg["host"], "0.0.0.0")
            self.assertEqual(cfg["port"], 8001)
            self.assertEqual(cfg["ssl_certfile"], cert)
            self.assertEqual(cfg["ssl_keyfile"], key)
            self.assertFalse(cfg["proxy_headers"])

    def test_loopback_bind_allows_local_non_tls_when_explicitly_disabled(self):
        cfg = serve.build_uvicorn_config({
            "AI_ENGINE_AUTH_TOKEN": "test-only-synthetic-token",
            "AI_ENGINE_HOST": "127.0.0.1",
            "AI_ENGINE_PORT": "8001",
            "AI_ENGINE_REQUIRE_TLS": "false",
        })
        self.assertEqual(cfg["host"], "127.0.0.1")
        self.assertEqual(cfg["port"], 8001)
        self.assertNotIn("ssl_certfile", cfg)
        self.assertNotIn("ssl_keyfile", cfg)

    def test_invalid_port_fails_closed(self):
        for bad_port in ("0", "70000", "not-a-port"):
            with self.assertRaises(serve.EngineStartupConfigError):
                serve.build_uvicorn_config({
                    "AI_ENGINE_AUTH_TOKEN": "test-only-synthetic-token",
                    "AI_ENGINE_HOST": "127.0.0.1",
                    "AI_ENGINE_PORT": bad_port,
                    "AI_ENGINE_REQUIRE_TLS": "false",
                })


if __name__ == "__main__":
    unittest.main()
