#!/usr/bin/env bash
#
# Proves that a backup made by a release image restores. It fills a throwaway MySQL server with this
# schema and invented rows, runs the image's own `backup:run` against it as an ordinary database user,
# restores the dump unedited, and compares the two databases.
#
# Usage: scripts/check-image-backup.sh IMAGE
#   MYSQL_IMAGE  the server to test against (default: the version docker-compose.prod.yml names, which
#                may be newer than the running server until that file pins an exact version)
#   CHECK_NAME   prefix for the container and network this creates and removes

set -euo pipefail

IMAGE="${1:?Usage: scripts/check-image-backup.sh IMAGE}"
cd "$(dirname "${BASH_SOURCE[0]}")/.."

MYSQL_IMAGE="${MYSQL_IMAGE:-$(sed -n "s/^ *image: *[\"']\{0,1\}\(mysql:[^ \"']*\).*/\1/p" docker-compose.prod.yml)}"
: "${MYSQL_IMAGE:?No MySQL image found in docker-compose.prod.yml}"
CHECK_NAME="${CHECK_NAME:-crockenhill-backup-check}"
PASSWORD="$(openssl rand -hex 16)"
WORK_DIR="$(mktemp -d)"

cleanup() {
  docker rm -f -v "$CHECK_NAME-mysql" "$CHECK_NAME-app" >/dev/null 2>&1 || true
  docker network rm "$CHECK_NAME" >/dev/null 2>&1 || true
  rm -rf "$WORK_DIR"
}
trap cleanup EXIT

die() {
  echo "Backup check failed: $*" >&2
  exit 1
}

in_mysql() {
  docker exec -i -e MYSQL_PWD="$PASSWORD" "$CHECK_NAME-mysql" "$@"
}

# Everything a database holds, as text: its schema and rows, then a checksum of each table, which also
# covers the generated columns that mysqldump leaves out.
snapshot() {
  in_mysql mysqldump -uroot --skip-comments --order-by-primary --hex-blob --no-tablespaces --set-gtid-purged=OFF "$1"
  in_mysql mysql -uroot -N "$1" \
    -e "SELECT CONCAT('CHECKSUM TABLE \`', table_name, '\`;') FROM information_schema.tables WHERE table_schema = '$1' ORDER BY table_name" \
    | in_mysql mysql -uroot -N "$1" | sed "s/^$1\\.//"
}

echo "Starting $MYSQL_IMAGE."
docker network create "$CHECK_NAME" >/dev/null
# MYSQL_USER gets rights on its own database and nothing server-wide, as in production.
docker run -d --name "$CHECK_NAME-mysql" --network "$CHECK_NAME" \
  -e MYSQL_ROOT_PASSWORD="$PASSWORD" -e MYSQL_DATABASE=original \
  -e MYSQL_USER=app -e MYSQL_PASSWORD="$PASSWORD" \
  "$MYSQL_IMAGE" >/dev/null

# The server that prepares the data directory does not listen on TCP, so this waits for the real one.
for attempt in $(seq 1 60); do
  if in_mysql mysql -h127.0.0.1 -uapp original -e 'SELECT 1' >/dev/null 2>&1; then
    break
  fi
  if [ "$attempt" -eq 60 ]; then
    docker logs --tail 50 "$CHECK_NAME-mysql" >&2 || true
    die "MySQL did not start."
  fi
  sleep 2
done

in_mysql mysql -uroot original <database/schema/mysql-schema.sql
in_mysql mysql -uroot original <tests/Fixtures/Backup/synthetic-rows.sql

echo "Backing up with $IMAGE."
# The real command and settings. Only the destination differs: a folder in the container.
docker run --rm -i --name "$CHECK_NAME-app" --network "$CHECK_NAME" --user www \
  -e APP_ENV=production -e APP_KEY="base64:$(openssl rand -base64 32)" \
  -e CACHE_STORE=array -e QUEUE_CONNECTION=sync -e SESSION_DRIVER=array -e LOG_CHANNEL=stderr \
  -e DB_CONNECTION=mysql -e DB_HOST="$CHECK_NAME-mysql" -e DB_DATABASE=original \
  -e DB_USERNAME=app -e DB_PASSWORD="$PASSWORD" -e BACKUP_ARCHIVE_PASSWORD="$PASSWORD" \
  "$IMAGE" php >"$WORK_DIR/dump.sql" <<'PHP' || die "the image could not make a backup."
<?php

require 'vendor/autoload.php';

$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

config(['filesystems.disks.do_spaces_backups' => ['driver' => 'local', 'root' => '/tmp/backup-check']]);

$status = Illuminate\Support\Facades\Artisan::call('backup:run', ['--only-db' => true, '--disable-notifications' => true]);

$archives = glob('/tmp/backup-check/*/*.zip');
$zip = new ZipArchive;

if ($status !== 0 || count($archives) !== 1 || $zip->open($archives[0]) !== true) {
    fwrite(STDERR, "backup:run did not leave one archive.\n");
    exit(1);
}

$zip->setPassword((string) config('backup.backup.password'));
$sql = $zip->numFiles === 1 ? gzdecode((string) $zip->getFromIndex(0)) : false;

if (! is_string($sql) || $sql === '') {
    fwrite(STDERR, "The archive holds no readable database dump.\n");
    exit(1);
}

echo $sql;
PHP

echo "Restoring the dump into an empty database."
in_mysql mysql -uroot -e 'CREATE DATABASE restored'
in_mysql mysql -uroot restored <"$WORK_DIR/dump.sql" || die "MySQL refused the dump."

snapshot original >"$WORK_DIR/original.txt"
snapshot restored >"$WORK_DIR/restored.txt"
grep -q "INSERT INTO \`church_service_items\`" "$WORK_DIR/original.txt" || die "the invented rows are missing."
diff "$WORK_DIR/original.txt" "$WORK_DIR/restored.txt" || die "the restored database differs from the original."

echo "Backup check passed: $(grep -c '^CREATE TABLE' "$WORK_DIR/restored.txt") tables restored into $MYSQL_IMAGE and match."
