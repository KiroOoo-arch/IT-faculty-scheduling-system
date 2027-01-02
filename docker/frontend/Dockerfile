# syntax=docker/dockerfile:1
# ITFSS Frontend SPA Build + Caddy Reverse Proxy (SEC-DEPLOY-VAL-01)
# Build context: repository root (.)

FROM node:24-alpine AS builder

WORKDIR /build
COPY frontend/package.json frontend/package-lock.json ./
RUN npm ci

COPY frontend/ ./
RUN rm -f .env .env.*

ARG VITE_API_BASE_URL=/api
ENV VITE_API_BASE_URL=${VITE_API_BASE_URL}

RUN npm run build

FROM caddy:2-alpine AS runtime

# Static SPA assets served directly by Caddy
COPY --from=builder /build/dist /srv/www

# Laravel public entrypoint (needed for php_fastcgi path resolution to api:9000)
COPY backend/public /var/www/html/public

# Production Caddy configuration
COPY docker/caddy/Caddyfile /etc/caddy/Caddyfile

EXPOSE 80 443

HEALTHCHECK --interval=30s --timeout=5s --start-period=10s --retries=3 \
    CMD wget -q --spider http://127.0.0.1:8080/healthz || exit 1
