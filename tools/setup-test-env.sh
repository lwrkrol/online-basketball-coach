#!/bin/bash
# Testsite voor Online Basketball Coach in een (Claude-)Linux-sandbox: MariaDB, PHP en WordPress op
# http://127.0.0.1:8081 met de plugin actief en de centrale bank gevuld. Taal: OBC_LANG=nl_NL (standaard) of en_US.
# Inloggen gaat via de eigen loginpagina van de plugin; tools/login-cookies.sh maakt cookies voor Playwright.
# Gebruik: tools/setup-test-env.sh      Daarna: tools/browser.sh tools/examples/screenshot.py
set -e
REPO="$(cd "$(dirname "$0")/.." && pwd)"
WORK="${OBC_WORK:-$HOME/obc-env}"
LANG_SITE="${OBC_LANG:-nl_NL}"
mkdir -p "$WORK"
if ! command -v mariadbd >/dev/null || ! php -m | grep -qi mysqli; then
	apt-get update -qq >/dev/null
	apt-get install -y -qq mariadb-server php-mysql php-mbstring php-xml php-gd php-curl php-zip >/dev/null
fi
mkdir -p /run/mysqld && chown mysql:mysql /run/mysqld 2>/dev/null || true
pgrep mariadbd >/dev/null || (setsid nohup mysqld_safe --user=mysql >/tmp/mysqld.log 2>&1 < /dev/null &)
for i in $(seq 1 30); do mysql -uroot -e "select 1" >/dev/null 2>&1 && break; sleep 1; done
mysql -uroot -e "CREATE DATABASE IF NOT EXISTS wpobc; CREATE USER IF NOT EXISTS 'wp'@'localhost' IDENTIFIED BY 'wp'; GRANT ALL ON wpobc.* TO 'wp'@'localhost'; FLUSH PRIVILEGES;"
[ -d "$WORK/wpobc" ] || git clone -q --depth 1 --branch 6.7.1 https://github.com/WordPress/WordPress "$WORK/wpobc"
cat > "$WORK/wpobc/wp-config.php" <<'PHP'
<?php
define( 'DB_NAME', 'wpobc' ); define( 'DB_USER', 'wp' ); define( 'DB_PASSWORD', 'wp' ); define( 'DB_HOST', 'localhost' );
define( 'DB_CHARSET', 'utf8mb4' ); define( 'DB_COLLATE', '' );
define( 'AUTH_KEY', 'a1' ); define( 'SECURE_AUTH_KEY', 'a2' ); define( 'LOGGED_IN_KEY', 'a3' ); define( 'NONCE_KEY', 'a4' );
define( 'AUTH_SALT', 'b1' ); define( 'SECURE_AUTH_SALT', 'b2' ); define( 'LOGGED_IN_SALT', 'b3' ); define( 'NONCE_SALT', 'b4' );
$table_prefix = 'wp_';
define( 'WP_DEBUG', false );
define( 'WP_HOME', 'http://127.0.0.1:8081' ); define( 'WP_SITEURL', 'http://127.0.0.1:8081' );
if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . '/' );
require_once ABSPATH . 'wp-settings.php';
PHP
ln -sfn "$REPO" "$WORK/wpobc/wp-content/plugins/online-basketball-coach"
ln -sfn "$REPO" "$WORK/wpobc/online-basketball-coach"   # plugins_url() volgt de symlink; zo kloppen de asset-URL's
# Taal zonder taalpakket: de locale via een mu-plugin (de inhoud van OBC is Nederlands, met een Engelse laag).
mkdir -p "$WORK/wpobc/wp-content/mu-plugins"
echo "<?php add_filter( 'locale', fn() => '$LANG_SITE' );" > "$WORK/wpobc/wp-content/mu-plugins/locale.php"
cat > "$WORK/setup.php" <<PHP
<?php
define( 'WP_INSTALLING', true );
require '$WORK/wpobc/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
if ( ! is_blog_installed() ) { wp_install( 'OBC Test', 'admin', 'admin@example.org', true, '', 'admin' ); }
PHP
cat > "$WORK/activate.php" <<PHP
<?php
require '$WORK/wpobc/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
\$r = activate_plugin( 'online-basketball-coach/online-basketball-coach.php' ); if ( is_wp_error( \$r ) ) { echo \$r->get_error_message(), "\n"; }
\OBC\Infrastructure\Migrations\Migrator::maybe_migrate();
wp_set_current_user( 1 );
\OBC\Domain\Core\ClubService::central_id( true );
foreach ( get_pages() as \$p ) { if ( str_contains( \$p->post_content, 'online_basketball_coach' ) ) { echo 'App-pagina: http://127.0.0.1:8081/?page_id=', \$p->ID, "\n"; } }
PHP
cat > "$WORK/cookies.php" <<PHP
<?php
require '$WORK/wpobc/wp-load.php';
\$u = get_user_by( 'login', \$argv[1] ?? 'admin' );
\$exp = time() + 86400;
echo json_encode( [ [ 'name' => LOGGED_IN_COOKIE, 'value' => wp_generate_auth_cookie( \$u->ID, \$exp, 'logged_in' ) ], [ 'name' => AUTH_COOKIE, 'value' => wp_generate_auth_cookie( \$u->ID, \$exp, 'auth' ) ] ] );
PHP
export HTTP_HOST=127.0.0.1:8081
php "$WORK/setup.php" 2>&1 | grep -v sendmail || true
php "$WORK/activate.php" 2>&1 | grep -v sendmail || true
echo "Klaar. Browser: tools/browser.sh tools/examples/screenshot.py   (admin / admin, via cookies)"
