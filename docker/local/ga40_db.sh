#!/bin/sh
# GA40 local DB backup/fingerprint/migration helper (gallery GA1+GA2+GA37). Secret contents stay inside the DB container.
set -eu
umask 077
PF=${MARIADB_ROOT_PASSWORD_FILE:-}
[ -n "$PF" ] && [ -r "$PF" ] || { echo 'Local password file unavailable'; exit 2; }
CNF=$(mktemp); ERR=$(mktemp)
trap 'rm -f "$CNF" "$ERR"' EXIT
printf '[client]\nuser=root\npassword=%s\n' "$(cat "$PF")" > "$CNF"
case "${1:-}" in
 dump) mariadb-dump --defaults-extra-file="$CNF" --single-transaction --skip-comments --hex-blob --routines --triggers wedding_demo > /tmp/ga40-demo.sql 2>"$ERR" || { echo 'Local export failed'; exit 3; }; echo 'Local export ready';;
 check) mariadb --defaults-extra-file="$CNF" -B -N wedding_demo < /tmp/ga40-check.sql > /tmp/ga40-check.txt 2>"$ERR" || { echo 'Local fingerprint failed'; exit 4; }; echo 'Local fingerprint ready';;
 migrate) for step in ga1 ga2 ga37; do sh /tmp/${step}_apply.sh local || { echo "Local migration $step failed"; exit 5; }; done;;
 restore-check) mariadb --defaults-extra-file="$CNF" -e 'CREATE DATABASE ga40_restore_check CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci' 2>"$ERR"; mariadb --defaults-extra-file="$CNF" ga40_restore_check < /tmp/ga40-demo.sql 2>"$ERR"; mariadb --defaults-extra-file="$CNF" -B -N ga40_restore_check < /tmp/ga40-check.sql > /tmp/ga40-restored-check.txt 2>"$ERR"; cmp /tmp/ga40-check.txt /tmp/ga40-restored-check.txt; mariadb --defaults-extra-file="$CNF" -e 'DROP DATABASE ga40_restore_check' 2>"$ERR"; echo 'Backup restore verified';;
 *) echo 'Invalid local DB action'; exit 2;;
esac
