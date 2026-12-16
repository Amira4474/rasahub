#!/usr/bin/env bash
# Back up RasaHub's data while it runs:
#   - every RasaHub database: the central one and each tenant's
#     (MYSQL_DATABASE and MYSQL_DATABASE_*), in one consistent snapshot
#   - uploaded files and other application files (storage/app)
#
# It only reads: nothing in the database or the volumes is changed.
#
#   ./scripts/backup.sh               # writes into docker-aws/backups/
#   BACKUP_DIR=/some/dir ./scripts/backup.sh
#
# Backups on the same disk do not survive losing the server: copy them off it
# (README.md, "Backups").
set -euo pipefail

cd "$(dirname "$0")/.."

stamp="$(date -u +%Y%m%d-%H%M%S)"
dir="${BACKUP_DIR:-./backups}"
db_file="$dir/mysql-$stamp.sql.gz"
files_file="$dir/storage-app-$stamp.tar.gz"

umask 077
mkdir -p "$dir"

cleanup() {
    rm -f "$db_file.partial" "$files_file.partial"
}
trap cleanup EXIT

echo "Backing up databases to $db_file"
# Runs inside the mysql container as root over its local socket. The list of
# databases is read first, so tenants created since the last backup are
# included. --single-transaction gives one consistent snapshot of InnoDB
# tables without locking them.
# The root password goes in a temporary option file inside the container,
# not on the command line.
docker compose exec -T mysql sh -c '
    set -eu
    cnf=$(mktemp)
    trap "rm -f $cnf" EXIT
    printf "[client]\nuser=root\npassword=%s\n" "$MYSQL_ROOT_PASSWORD" > "$cnf"
    dbs=$(mysql --defaults-extra-file="$cnf" -N -B -e "SELECT schema_name FROM information_schema.schemata WHERE schema_name = \"$MYSQL_DATABASE\" OR schema_name LIKE \"${MYSQL_DATABASE}\\_%\" ORDER BY schema_name")
    [ -n "$dbs" ] || { echo "No RasaHub databases found." >&2; exit 1; }
    echo "Databases:" $dbs >&2
    mysqldump --defaults-extra-file="$cnf" \
        --single-transaction --routines --events --triggers --hex-blob \
        --databases $dbs
' | gzip > "$db_file.partial"
mv "$db_file.partial" "$db_file"

echo "Backing up storage/app (uploads) to $files_file"
docker compose exec -T app tar -czf - -C /var/www/html/storage app > "$files_file.partial"
mv "$files_file.partial" "$files_file"

ls -lh "$db_file" "$files_file"
