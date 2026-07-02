#!/usr/bin/env bash
# Nightly DB dump + uploads archive -> Cloudflare R2. Cron as the `deploy` user.
# Retains 30 days of each. rclone remote "r2" is defined in
# /home/deploy/.config/rclone/rclone.conf (see rclone.conf.example).
set -euo pipefail
# cron runs with a minimal PATH; pin it so docker/rclone/gzip are always found.
export PATH="/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"

DIR=/opt/portfelim/deploy
CFG=/home/deploy/.config/rclone/rclone.conf
COMPOSE="docker compose -f $DIR/docker-compose.prod.yml"
STAMP="$(date +%Y%m%d-%H%M%S)"

# Run from the compose dir so `docker compose` can resolve relative paths
# regardless of the caller's cwd (cron uses ~, manual runs may inherit /root).
cd "$DIR"

DB_DATABASE="$(grep -E '^DB_DATABASE=' "$DIR/.env" | cut -d= -f2-)"
DB_USERNAME="$(grep -E '^DB_USERNAME=' "$DIR/.env" | cut -d= -f2-)"

# R2 rejects rclone's unknown-length streaming uploads (rcat -> 501), so we
# stage each archive to a temp file and copyto (a normal known-length PUT).
echo "==> dumping database"
TMPDB="$(mktemp /tmp/portfelim-db-XXXXXX.sql.gz)"
trap 'rm -f "$TMPDB" "${TMPF:-}"' EXIT
# </dev/null on exec -T so it never drains the caller's stdin.
$COMPOSE exec -T db pg_dump -U "$DB_USERNAME" "$DB_DATABASE" </dev/null | gzip > "$TMPDB"
rclone copyto "$TMPDB" "r2:portfelim-backups/db/db-$STAMP.sql.gz" --config "$CFG"

echo "==> archiving uploads"
TMPF="$(mktemp /tmp/portfelim-files-XXXXXX.tar.gz)"
$COMPOSE exec -T app tar -C /var/www/html/storage/app -cf - . </dev/null | gzip > "$TMPF"
rclone copyto "$TMPF" "r2:portfelim-files/uploads/uploads-$STAMP.tar.gz" --config "$CFG"

echo "==> pruning archives older than 30 days"
rclone delete r2:portfelim-backups/db/ --min-age 30d --config "$CFG" || true
rclone delete r2:portfelim-files/uploads/ --min-age 30d --config "$CFG" || true

echo "backup $STAMP complete"
