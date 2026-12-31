#!/bin/bash
# Updates a throwaway 4.x site to the code of this checkout and checks that no
# data changed, the right people read the right content, and pages still open.
# Both orders (free first, Pro first), then a rollback to 4.x.
#
# Usage: DB_HOST=127.0.0.1:3306 DB_USER=root DB_PASS=x run.sh <work dir> <wp core dir> <4.x free dir> <4.x pro dir> <new pro dir>
# The database wpuf_update_test is dropped and created again: never a site's own.
set -u
W=$1; CORE=$2; OLDF=$3; OLDP=$4; NEWP=$5; HERE=$(cd "$(dirname "$0")" && pwd); NEWF=$(cd "$HERE/../.." && pwd)
SITE=$W/site; PL=$SITE/wp-content/plugins; PORT=${PORT:-8877}; FIX=$HERE/../e2e/parity; FAILED=0
w() { wp --path="$SITE" --quiet "$@" 2>>"$W/wp.log"; }
put() { rsync -a --delete --exclude node_modules --exclude .git --exclude /tests --exclude /src --exclude /plugins "$1/" "$PL/$2/"; }
new_free() { put "$NEWF" wp-user-frontend; perl -pi -e "s/^(Version: ).*/\${1}5.0.0/; s/('WPUF_VERSION', ')[^']+/\${1}5.0.0/" "$PL/wp-user-frontend/wpuf.php"; }
new_pro() { put "$NEWP" wp-user-frontend-pro; perl -pi -e "s/^(Version: ).*/\${1}5.0.0/; s/('WPUF_PRO_VERSION', ')[^']+/\${1}5.0.0/" "$PL/wp-user-frontend-pro/wpuf-pro.php"; }
old() { put "$OLDF" wp-user-frontend; put "$OLDP" wp-user-frontend-pro; }
check() { echo "== $1"; shift; w eval-file "$HERE/check.php" "$@" || FAILED=1; }

# A new 4.x site with its data.
fresh() {
  old
  php -r '[$h,$p]=explode(":",getenv("DB_HOST").":3306");$m=new mysqli($h,getenv("DB_USER"),getenv("DB_PASS"),"",(int)$p);$m->query("DROP DATABASE IF EXISTS wpuf_update_test");$m->query("CREATE DATABASE wpuf_update_test");'
  w core install --url="http://127.0.0.1:$PORT" --title=Update --admin_user=admin --admin_password="$(openssl rand -hex 12)" --admin_email=admin@example.org --skip-email
  w plugin activate wp-user-frontend; w plugin activate wp-user-frontend-pro
  w eval-file "$FIX/wp/seed-form.php" "$FIX/fixtures/post-form-all-fields.json" 'Update all fields'
  w eval-file "$FIX/wp/seed-form.php" "$FIX/fixtures/post-form-parity.json" 'Update simple'
  w eval-file "$FIX/wp/seed-form.php" "$FIX/fixtures/post-form-conditions.json" 'Update conditions'
  w eval-file "$FIX/wp/seed-form.php" "$FIX/fixtures/registration-form.json" 'Update registration'
  w eval-file "$HERE/seed.php"
}

mkdir -p "$SITE"; rsync -a --exclude wp-content/plugins --exclude wp-config.php "$CORE/" "$SITE/"; mkdir -p "$PL"; : >"$W/wp.log"; : >"$W/php.log"
w config create --force --dbname=wpuf_update_test --dbuser="$DB_USER" --dbpass="$DB_PASS" --dbhost="$DB_HOST" --skip-check --extra-php <<P
define( 'WP_DEBUG', true ); define( 'WP_DEBUG_DISPLAY', false ); define( 'WP_DEBUG_LOG', '$W/php.log' );
define( 'WP_HTTP_BLOCK_EXTERNAL', true ); define( 'DISABLE_WP_CRON', true ); define( 'AUTOMATIC_UPDATER_DISABLED', true );
P
PHP_CLI_SERVER_WORKERS=6 php -S "127.0.0.1:$PORT" -t "$SITE" >"$W/server.log" 2>&1 & SRV=$!; trap 'pkill -P $SRV; kill $SRV' EXIT

fresh
check '4.x itself' pages
w eval-file "$HERE/check.php" save "$W/before.json"

new_free; check 'Free updated, Pro still 4.x: pages' pages paused; check 'Free updated, Pro still 4.x: data' compare "$W/before.json"
new_pro; w plugin activate wp-user-frontend-pro; check 'Both updated: pages' pages; check 'Both updated: data' compare "$W/before.json"
w option patch insert wpuf_general admin_ui classic; check 'Both updated, classic design: pages' pages; w option patch delete wpuf_general admin_ui
old; w plugin activate wp-user-frontend-pro; check 'Rolled back to 4.x: pages' pages; check 'Rolled back to 4.x: data' compare "$W/before.json"
fresh
w eval-file "$HERE/check.php" save "$W/before.json"
new_pro; check 'Pro updated first, Free still 4.x: pages' pages paused
new_free; w plugin activate wp-user-frontend-pro; check 'Then Free: pages' pages; check 'Then Free: data' compare "$W/before.json"
echo "== PHP errors"; grep -hE 'PHP (Fatal|Warning|Parse)' "$W/php.log" | sed -E 's/^\[[^]]*\] //' | sort | uniq -c | sort -rn | cut -c1-260 | head -15
exit $FAILED
