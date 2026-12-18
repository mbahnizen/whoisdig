#!/bin/bash
set -e

# =============================================================================
# WHOISDIG — Docker Entrypoint
# Configures the Apache port at runtime (hosts such as Render inject $PORT)
# =============================================================================

# Default to 8080 when the host does not inject PORT
PORT="${PORT:-8080}"

# ── Configure Apache to listen on the correct port ───────────────────────────
sed -i "s/Listen 80$/Listen ${PORT}/" /etc/apache2/ports.conf
sed -i "s/<VirtualHost \*:80>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf

# ── Ensure storage directories exist and are writable ────────────────────────
# (Handles fresh volume mounts where dirs might not exist yet)
mkdir -p /app/storage/cache /app/storage/logs /app/storage/uploads
chown -R www-data:www-data /app/storage

echo "[WHOISDIG] Starting on port ${PORT}..."

# ── Start Apache in foreground ───────────────────────────────────────────────
exec apache2-foreground
