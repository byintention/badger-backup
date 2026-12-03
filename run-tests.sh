#!/bin/bash

# Runs the BadgerBackup PHPUnit suite against the Local site that contains this plugin.
# Database name, user, and password come from that site's wp-config.php.
# Local's MySQL socket is resolved from ~/.config/Local/sites.json.

set -euo pipefail

# Local's PHP needs its own shared libraries. Keep them off the general
# environment so curl and the system PHP keep using the OS libraries.
unset LD_LIBRARY_PATH

INSTALL_ONLY=false
if [[ "${1:-}" == "--install-only" ]]; then
	INSTALL_ONLY=true
fi

PLUGIN_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$PLUGIN_DIR"

SITE_PUBLIC="$(cd "$PLUGIN_DIR/../../.." && pwd)"
SITE_ROOT="$(cd "$SITE_PUBLIC/../.." && pwd)"
WP_CONFIG="$SITE_PUBLIC/wp-config.php"

if [[ ! -f "$WP_CONFIG" ]]; then
	echo "Could not find wp-config.php at $WP_CONFIG"
	exit 1
fi

echo "Setting up BadgerBackup tests for ${SITE_ROOT}..."

read_define() {
	grep -E "define\(\s*'${1}'" "$WP_CONFIG" | head -1 | cut -d "'" -f 4
}

DB_NAME="$(read_define DB_NAME)"
DB_USER="$(read_define DB_USER)"
DB_PASS="$(read_define DB_PASSWORD)"
DB_HOST="$(read_define DB_HOST)"

LOCAL_SITES_JSON="${HOME}/.config/Local/sites.json"
LOCAL_SOCKET=""
MYSQL_BIN_DIR=""
LOCAL_PHP=""
LOCAL_PHP_INI=""
LOCAL_LIB_PATH=""

if [[ -f "$LOCAL_SITES_JSON" ]]; then
	eval "$(php -r '
		$sites = json_decode( (string) file_get_contents( $argv[1] ), true );
		$root  = rtrim( $argv[2], "/" );
		if ( ! is_array( $sites ) ) {
			fwrite( STDERR, "Could not read Local sites.json\n" );
			exit( 1 );
		}
		foreach ( $sites as $id => $site ) {
			$path = isset( $site["path"] ) ? rtrim( $site["path"], "/" ) : "";
			if ( $path !== $root ) {
				continue;
			}
			$home    = getenv( "HOME" );
			$socket  = $home . "/.config/Local/run/{$id}/mysql/mysqld.sock";
			$version = $site["services"]["mysql"]["version"] ?? "";
			$bin     = "";
			if ( $version !== "" ) {
				$matches = glob( $home . "/.config/Local/lightning-services/mysql-" . $version . "*/bin/linux/bin" );
				foreach ( $matches as $dir ) {
					if ( is_executable( $dir . "/mysql" ) ) {
						$bin = $dir;
						break;
					}
				}
			}
			$php_version = $site["services"]["php"]["version"] ?? ( $site["phpVersion"] ?? "" );
			$php_bin     = "";
			$php_libs    = "";
			if ( $php_version !== "" ) {
				$php_matches = glob( $home . "/.config/Local/lightning-services/php-" . $php_version . "*/bin/linux/bin/php" );
				foreach ( $php_matches as $candidate ) {
					if ( is_executable( $candidate ) ) {
						$php_bin  = $candidate;
						$lib_root = dirname( $candidate, 2 );
						$php_libs = $lib_root . "/shared-libs:" . $lib_root . "/lib";
						break;
					}
				}
			}
			$php_ini = $home . "/.config/Local/run/{$id}/conf/php/php.ini";
			echo "LOCAL_SOCKET=" . escapeshellarg( $socket ) . "\n";
			echo "MYSQL_BIN_DIR=" . escapeshellarg( $bin ) . "\n";
			echo "LOCAL_PHP=" . escapeshellarg( $php_bin ) . "\n";
			echo "LOCAL_PHP_INI=" . escapeshellarg( $php_ini ) . "\n";
			echo "LOCAL_LIB_PATH=" . escapeshellarg( $php_libs ) . "\n";
			exit( 0 );
		}
		fwrite( STDERR, "No Local site registered at {$root}\n" );
		exit( 1 );
	' "$LOCAL_SITES_JSON" "$SITE_ROOT")"

	if [[ -S "$LOCAL_SOCKET" && "$DB_HOST" != *:* ]]; then
		DB_HOST="localhost:${LOCAL_SOCKET}"
	fi
	if [[ -n "$MYSQL_BIN_DIR" ]]; then
		export PATH="${MYSQL_BIN_DIR}:${PATH}"
	fi
fi

if ! command -v mysql >/dev/null || ! command -v mysqladmin >/dev/null; then
	echo "mysql client not found. Start the Local site, or install a MySQL client on PATH."
	exit 1
fi

TEST_DB_NAME="${DB_NAME}_test"
echo "Creating test database: $TEST_DB_NAME"

MYSQL_ARGS=(--user="$DB_USER" --password="$DB_PASS")
HOST_PART="${DB_HOST%%:*}"
SOCK_OR_PORT="${DB_HOST#*:}"
if [[ "$SOCK_OR_PORT" == "$DB_HOST" ]]; then
	MYSQL_ARGS+=(--host="$HOST_PART" --protocol=tcp)
elif [[ "$SOCK_OR_PORT" =~ ^[0-9]+$ ]]; then
	MYSQL_ARGS+=(--host="$HOST_PART" --port="$SOCK_OR_PORT" --protocol=tcp)
else
	MYSQL_ARGS+=(--socket="$SOCK_OR_PORT")
fi

mysql "${MYSQL_ARGS[@]}" -e "DROP DATABASE IF EXISTS \`$TEST_DB_NAME\`;"
mysql "${MYSQL_ARGS[@]}" -e "CREATE DATABASE \`$TEST_DB_NAME\`;"

# Composer already provides the WordPress test library (wp-phpunit). Copy it
# into the directory install-wp-tests.sh expects so Subversion is not required.
# Keep these directories separate from other plugins that share /tmp.
WP_TESTS_DIR="${TMPDIR:-/tmp}/badgerbackup-wordpress-tests-lib"
WP_CORE_DIR="${TMPDIR:-/tmp}/badgerbackup-wordpress"
export WP_TESTS_DIR WP_CORE_DIR

if [[ ! -d "$WP_TESTS_DIR/includes" || ! -d "$WP_TESTS_DIR/data" ]]; then
	if [[ ! -d "$PLUGIN_DIR/vendor/wp-phpunit/wp-phpunit/includes" ]]; then
		echo "WordPress test library missing. Run composer install in the plugin directory."
		exit 1
	fi
	mkdir -p "$WP_TESTS_DIR"
	rm -rf "$WP_TESTS_DIR/includes" "$WP_TESTS_DIR/data" "$WP_TESTS_DIR/wp-tests-config.php"
	cp -a "$PLUGIN_DIR/vendor/wp-phpunit/wp-phpunit/includes" "$WP_TESTS_DIR/includes"
	cp -a "$PLUGIN_DIR/vendor/wp-phpunit/wp-phpunit/data" "$WP_TESTS_DIR/data"
fi

WP_PHPUNIT_VERSION="$(php -r '
	$lock = json_decode((string) file_get_contents("composer.lock"), true);
	foreach ($lock["packages-dev"] ?? [] as $package) {
		if (($package["name"] ?? "") === "wp-phpunit/wp-phpunit") {
			echo $package["version"];
			exit(0);
		}
	}
	fwrite(STDERR, "wp-phpunit version missing from composer.lock\n");
	exit(1);
')"

echo "Installing WordPress ${WP_PHPUNIT_VERSION} test suite..."
./bin/install-wp-tests.sh "$TEST_DB_NAME" "$DB_USER" "$DB_PASS" "$DB_HOST" "$WP_PHPUNIT_VERSION" true

# The test bootstrap shells out to WP_PHP_BINARY to install WordPress.
# Point that at this site's PHP so the subprocess has mysqli.
if [[ -n "$LOCAL_PHP" && -f "$WP_TESTS_DIR/wp-tests-config.php" ]]; then
	PHP_BINARY_CMD="$LOCAL_PHP"
	if [[ -f "$LOCAL_PHP_INI" ]]; then
		PHP_BINARY_CMD+=" -c $LOCAL_PHP_INI"
	fi
	WP_TESTS_CONFIG="$WP_TESTS_DIR/wp-tests-config.php" \
		BADGERBACKUP_PHP_BINARY="$PHP_BINARY_CMD" \
		php -r '
		$file    = getenv( "WP_TESTS_CONFIG" );
		$bin     = getenv( "BADGERBACKUP_PHP_BINARY" );
		$q       = chr( 39 );
		$replace = "define( {$q}WP_PHP_BINARY{$q}, " . var_export( $bin, true ) . " );";
		$src     = file_get_contents( $file );
		$updated = preg_replace( "/define\\( {$q}WP_PHP_BINARY{$q}, .* \\);/", $replace, $src, 1, $count );
		if ( $updated === null || $count !== 1 ) {
			fwrite( STDERR, "Could not find WP_PHP_BINARY in wp-tests-config.php\n" );
			exit( 1 );
		}
		file_put_contents( $file, $updated );
	'
fi

if [[ "$INSTALL_ONLY" == true ]]; then
	echo "Test suite installed. Database left in place: $TEST_DB_NAME"
	exit 0
fi

if [[ -x "$PLUGIN_DIR/vendor/bin/phpunit" ]]; then
	PHPUNIT="$PLUGIN_DIR/vendor/bin/phpunit"
elif command -v phpunit >/dev/null; then
	PHPUNIT="$(command -v phpunit)"
else
	echo "PHPUnit not found. Run composer install in the plugin directory."
	exit 1
fi

# System PHP on this machine has no mysqli. Local's PHP for the site does.
# Pass its library path only to that process.
run_phpunit() {
	if [[ -n "$LOCAL_PHP" && -x "$LOCAL_PHP" ]]; then
		local args=()
		if [[ -f "$LOCAL_PHP_INI" ]]; then
			args+=(-c "$LOCAL_PHP_INI")
		fi
		LD_LIBRARY_PATH="$LOCAL_LIB_PATH" XDEBUG_MODE=off "$LOCAL_PHP" "${args[@]}" "$PHPUNIT"
		return
	fi
	php "$PHPUNIT"
}

cleanup() {
	echo "Cleaning up test database..."
	mysql "${MYSQL_ARGS[@]}" -e "DROP DATABASE IF EXISTS \`$TEST_DB_NAME\`;" || true
}
trap cleanup EXIT

echo "Running tests..."
set +e
run_phpunit
status=$?
set -e
exit "$status"
