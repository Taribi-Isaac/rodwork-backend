#!/bin/bash
# =============================================================================
# Rodwork app-server backup — .env + storage/app (non-DB)
#
# Run on the Lightsail instance as deploy (or via root cron that su's to deploy).
# Does NOT dump MySQL (use Lightsail managed DB snapshots / mysqldump separately).
#
# Install (once, as ubuntu/root):
#   sudo install -m 755 /var/www/backend/scripts/backup.sh /usr/local/bin/rodwork-backup.sh
#   # or keep in-repo and point cron at the absolute path below
#
# Cron (as root — daily 02:15 UTC):
#   15 2 * * * /usr/local/bin/rodwork-backup.sh >> /var/log/rodwork-backup.log 2>&1
#
# Or as deploy crontab:
#   15 2 * * * /var/www/backend/scripts/backup.sh >> /var/www/backend/storage/logs/backup.log 2>&1
# =============================================================================
set -euo pipefail

APP_ROOT="${APP_ROOT:-/var/www/backend}"
BACKUP_DIR="${BACKUP_DIR:-/var/backups/rodwork}"
RETENTION_DAYS="${RETENTION_DAYS:-7}"
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
ARCHIVE="${BACKUP_DIR}/rodwork-app-${STAMP}.tar.gz"

mkdir -p "${BACKUP_DIR}"

if [[ ! -f "${APP_ROOT}/.env" ]]; then
  echo "ERROR: missing ${APP_ROOT}/.env" >&2
  exit 1
fi

TMP="$(mktemp -d)"
trap 'rm -rf "${TMP}"' EXIT

mkdir -p "${TMP}/rodwork-backup"
cp -a "${APP_ROOT}/.env" "${TMP}/rodwork-backup/.env"
if [[ -d "${APP_ROOT}/storage/app" ]]; then
  cp -a "${APP_ROOT}/storage/app" "${TMP}/rodwork-backup/storage-app"
else
  mkdir -p "${TMP}/rodwork-backup/storage-app"
fi

tar -C "${TMP}" -czf "${ARCHIVE}" rodwork-backup
chmod 600 "${ARCHIVE}"

echo "Wrote ${ARCHIVE}"

# Retention: delete archives older than RETENTION_DAYS
find "${BACKUP_DIR}" -maxdepth 1 -type f -name 'rodwork-app-*.tar.gz' -mtime "+${RETENTION_DAYS}" -print -delete || true
