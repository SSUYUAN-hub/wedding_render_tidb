#!/bin/sh
set -eu
for route in gallery/login.php gallery/index.php gallery/api/albums.php api/gallery_admin/index.php; do
    result=$(php -r '$_SERVER["REQUEST_METHOD"]="GET"; require $argv[1];' "$route")
    [ "$result" = '相簿尚未開放' ] || { echo 'FAIL disabled route attempted application work'; exit 1; }
done
echo 'PASS disabled family and administrator routes need no database connection or R2 credentials'
