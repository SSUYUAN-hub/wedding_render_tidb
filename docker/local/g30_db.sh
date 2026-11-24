#!/bin/sh
# Local DB backup/fingerprint/migration helper. Secret contents stay inside the DB container.
set -eu
umask 077
PF=${MARIADB_ROOT_PASSWORD_FILE:-}
[ -n "$PF" ] && [ -r "$PF" ] || { echo 'Local password file unavailable'; exit 2; }
CNF=$(mktemp); ERR=$(mktemp)
trap 'rm -f "$CNF" "$ERR"' EXIT
printf '[client]\nuser=root\npassword=%s\n' "$(cat "$PF")" > "$CNF"
case "${1:-}" in
 dump) mariadb-dump --defaults-extra-file="$CNF" --single-transaction --skip-comments --hex-blob --routines --triggers wedding_demo > /tmp/g30-demo.sql 2>"$ERR" || { echo 'Local export failed'; exit 3; }; echo 'Local export ready';;
 check) mariadb --defaults-extra-file="$CNF" -B -N wedding_demo < /tmp/g30-check.sql > /tmp/g30-check.txt 2>"$ERR" || { echo 'Local fingerprint failed'; exit 4; }; echo 'Local fingerprint ready';;
 migrate) sh /tmp/g30_apply.sh local;;
 restore-check) mariadb --defaults-extra-file="$CNF" -e 'CREATE DATABASE g30_restore_check CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci' 2>"$ERR"; mariadb --defaults-extra-file="$CNF" g30_restore_check < /tmp/g30-demo.sql 2>"$ERR"; mariadb --defaults-extra-file="$CNF" -B -N g30_restore_check < /tmp/g30-check.sql > /tmp/g30-restored-check.txt 2>"$ERR"; cmp /tmp/g30-check.txt /tmp/g30-restored-check.txt; mariadb --defaults-extra-file="$CNF" -e 'DROP DATABASE g30_restore_check' 2>"$ERR"; echo 'Backup restore verified';;
 *) echo 'Invalid local DB action'; exit 2;;
esac
