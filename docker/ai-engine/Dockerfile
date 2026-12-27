# syntax=docker/dockerfile:1
# ITFSS Python FastAPI + OR-Tools CP-SAT Scheduling Engine (SEC-DEPLOY-VAL-01)
# Build context: repository root (.)

FROM python:3.14-slim AS runtime

ENV PYTHONDONTWRITEBYTECODE=1 \
    PYTHONUNBUFFERED=1 \
    AI_ENGINE_HOST=0.0.0.0 \
    AI_ENGINE_PORT=8001 \
    AI_ENGINE_REQUIRE_TLS=true \
    AI_ENGINE_TLS_CERT_FILE=/run/secrets/engine.crt \
    AI_ENGINE_TLS_KEY_FILE=/run/secrets/engine.key

WORKDIR /app

COPY ai-engine/requirements.txt ./requirements.txt
RUN pip install --no-cache-dir --upgrade pip \
    && pip install --no-cache-dir -r requirements.txt

COPY ai-engine/api ./api
COPY ai-engine/solver ./solver
COPY ai-engine/serve.py ./serve.py

RUN addgroup --system appgroup \
    && adduser --system --ingroup appgroup --no-create-home appuser \
    && chown -R appuser:appgroup /app

USER appuser

EXPOSE 8001

# Verify HTTPS liveness against the mounted internal CA without disabling TLS.
HEALTHCHECK --interval=30s --timeout=5s --start-period=20s --retries=3 \
    CMD python -c "import os, ssl, urllib.request; ctx = ssl.create_default_context(cafile=os.environ.get('TLS_CA_CERT_FILE', '/etc/ssl/certs/itfss-internal-ca.crt')); urllib.request.urlopen('https://engine:8001/health', context=ctx, timeout=4)"

CMD ["python", "serve.py"]
