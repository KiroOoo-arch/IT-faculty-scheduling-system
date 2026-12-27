"""
Fail-closed Uvicorn launcher for the ITFSS FastAPI AI scheduling engine
(SEC-DEPLOY-VAL-01 Phase 3B).

Security invariants:
- Refuses to start if `AI_ENGINE_AUTH_TOKEN` is unset or blank.
- Any non-loopback bind host (such as `0.0.0.0` inside Docker Compose) REQUIRES
  TLS with both `AI_ENGINE_TLS_CERT_FILE` and `AI_ENGINE_TLS_KEY_FILE` pointing
  to existing, readable regular files. Plaintext HTTP on a non-loopback
  interface is unconditionally refused so Bearer tokens are never sent in clear.
- Loopback-only binds (`127.0.0.1`, `::1`, `localhost`) may run without TLS
  only when `AI_ENGINE_REQUIRE_TLS` is explicitly set to a false value.
- Never prints or logs `AI_ENGINE_AUTH_TOKEN`, `DB_PASSWORD`, or private keys.
"""

from __future__ import annotations

import ipaddress
import os
import sys
from pathlib import Path
from typing import Any, Mapping

from dotenv import load_dotenv

DEFAULT_HOST = "127.0.0.1"
DEFAULT_PORT = 8001

_FALSE_VALUES = {"0", "false", "no", "off"}
_TRUE_VALUES = {"1", "true", "yes", "on"}


class EngineStartupConfigError(ValueError):
    """Raised when required engine security or TLS configuration is invalid."""


def is_loopback_host(host: str) -> bool:
    """Return True only for literal loopback addresses or `localhost`."""
    normalized = host.strip().lower()
    if normalized == "localhost":
        return True
    bare = normalized[1:-1] if normalized.startswith("[") and normalized.endswith("]") else normalized
    try:
        return ipaddress.ip_address(bare).is_loopback
    except ValueError:
        return False


def _parse_bool_flag(raw: str | None, default: bool, name: str) -> bool:
    if raw is None or raw.strip() == "":
        return default
    lowered = raw.strip().lower()
    if lowered in _TRUE_VALUES:
        return True
    if lowered in _FALSE_VALUES:
        return False
    raise EngineStartupConfigError(f"{name} must be a boolean value (true/false).")


def _validate_readable_file(path_value: str, label: str) -> str:
    if any(ord(ch) < 32 or ord(ch) == 127 for ch in path_value):
        raise EngineStartupConfigError(f"{label} contains invalid control characters.")
    candidate = Path(path_value)
    if not candidate.is_file():
        raise EngineStartupConfigError(f"{label} does not exist or is not a regular file.")
    if not os.access(candidate, os.R_OK):
        raise EngineStartupConfigError(f"{label} is not readable.")
    return str(candidate)


def build_uvicorn_config(env: Mapping[str, str] | None = None) -> dict[str, Any]:
    """Build and validate Uvicorn keyword arguments from environment variables."""
    source = os.environ if env is None else env

    token = (source.get("AI_ENGINE_AUTH_TOKEN") or "").strip()
    if not token:
        raise EngineStartupConfigError(
            "AI_ENGINE_AUTH_TOKEN must be set before starting the AI engine."
        )

    host = (source.get("AI_ENGINE_HOST") or DEFAULT_HOST).strip()
    if not host:
        raise EngineStartupConfigError("AI_ENGINE_HOST must not be empty.")

    port_raw = (source.get("AI_ENGINE_PORT") or str(DEFAULT_PORT)).strip()
    try:
        port = int(port_raw)
    except ValueError as exc:
        raise EngineStartupConfigError("AI_ENGINE_PORT must be an integer between 1 and 65535.") from exc
    if not (1 <= port <= 65535):
        raise EngineStartupConfigError("AI_ENGINE_PORT must be between 1 and 65535.")

    loopback = is_loopback_host(host)
    require_tls = _parse_bool_flag(
        source.get("AI_ENGINE_REQUIRE_TLS"),
        default=not loopback,
        name="AI_ENGINE_REQUIRE_TLS",
    )

    if not loopback and not require_tls:
        raise EngineStartupConfigError(
            "Plaintext HTTP is refused on non-loopback interfaces; TLS is mandatory when binding outside loopback."
        )

    cert_raw = (source.get("AI_ENGINE_TLS_CERT_FILE") or "").strip()
    key_raw = (source.get("AI_ENGINE_TLS_KEY_FILE") or "").strip()

    if bool(cert_raw) != bool(key_raw):
        raise EngineStartupConfigError(
            "Both AI_ENGINE_TLS_CERT_FILE and AI_ENGINE_TLS_KEY_FILE must be provided together."
        )

    tls_enabled = require_tls or bool(cert_raw)

    config: dict[str, Any] = {
        "app": "api.app:app",
        "host": host,
        "port": port,
        "proxy_headers": False,
    }

    if tls_enabled:
        if not cert_raw or not key_raw:
            raise EngineStartupConfigError(
                "TLS is required: set AI_ENGINE_TLS_CERT_FILE and AI_ENGINE_TLS_KEY_FILE to readable PEM files."
            )
        config["ssl_certfile"] = _validate_readable_file(cert_raw, "AI_ENGINE_TLS_CERT_FILE")
        config["ssl_keyfile"] = _validate_readable_file(key_raw, "AI_ENGINE_TLS_KEY_FILE")

    return config


def main() -> int:
    # Load optional local .env without overriding container-provided environment variables.
    load_dotenv(Path(__file__).resolve().parent / ".env", override=False)

    try:
        uvicorn_kwargs = build_uvicorn_config(os.environ)
    except EngineStartupConfigError as exc:
        sys.stderr.write(f"FATAL: AI engine startup blocked: {exc}\n")
        return 2

    import uvicorn

    uvicorn.run(**uvicorn_kwargs)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
