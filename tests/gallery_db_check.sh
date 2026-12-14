#!/bin/sh
# Run ONLY inside disposable gallery-ga1-db container, never the local demo DB.
set -eu
[ "${GA1_ISOLATED_TEST:-}" = yes ] || exit 2
[ "${HOSTNAME:-}" = gallery-ga1-isolated ] || exit 2
umask 077
printf '[client]\nuser=root\npassword=%s\n' "$(cat /run/secrets/test-root)" > /tmp/ga1-client.cnf
trap 'rm -f /tmp/ga1-client.cnf' EXIT
M='mariadb --defaults-extra-file=/tmp/ga1-client.cnf --default-character-set=utf8mb4'
$M wedding_demo < /tmp/gallery-check.sql > /tmp/gallery-fingerprints.tsv
awk -F '\t' 'NR>1 && $1 ~ /^gallery_/ && $1!="gallery_relations" && $4!=1 {exit 1}' /tmp/gallery-fingerprints.tsv
echo 'PASS installed gallery fingerprint SQL'
set +e
sh /tmp/ga1-migrations/ga1_apply.sh local > /tmp/ga1-migration.out
CODE=$?
set -e
[ "$CODE" = 3 ] || { echo 'FAIL repeated migration'; exit 1; }
echo 'PASS migration rejects pre-existing tables'
$M wedding_demo -e 'DROP TABLE gallery_download_logs,gallery_album_acl,gallery_members,gallery_photos,gallery_albums'
sh /tmp/ga1-migrations/ga1_apply.sh local
echo 'PASS fresh migration'
$M wedding_demo -e 'DROP TABLE gallery_download_logs'
set +e
sh /tmp/ga1-migrations/ga1_apply.sh local > /tmp/ga1-migration.out
CODE=$?
set -e
[ "$CODE" = 3 ] || { echo 'FAIL partial migration guard'; exit 1; }
echo 'PASS partial migration rejected'
$M wedding_demo -e 'DROP TABLE gallery_album_acl,gallery_members,gallery_photos,gallery_albums'
$M wedding_demo < /tmp/gallery-check.sql > /tmp/gallery-before.tsv
echo 'PASS optional fingerprints before installation'
sh /tmp/ga1-migrations/ga1_apply.sh local
rm -f /tmp/gallery-check.sql /tmp/gallery-fingerprints.tsv /tmp/gallery-before.tsv /tmp/ga1-migration.out
