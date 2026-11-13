#!/usr/bin/env bash
# Development test runner for Tech Webers MCP Builder for Divi 5. Not shipped in the release zip.
#
# Runs against DISPOSABLE local WordPress installs only. Steps whose prerequisites are missing are skipped
# and reported as SKIPPED; nothing is reported as passed unless it ran.
#
#   TWDB_WP_LOAD=/path/to/wp/wp-load.php        single-site install with the plugin active (required)
#   TWDB_BASE_URL=http://localhost:8899           same install served over HTTP (browser OAuth tests)
#   TWDB_WPMS_PATH=/path/to/multisite/wp          multisite install for tests/dev/multisite-test.php
#   TWDB_WPMS_URL=http://localhost:8898           its network URL
#   WP_CLI="php /path/to/wp-cli.phar --allow-root"
#   PHPCS=/path/to/vendor/bin/phpcs              PHPCS with WordPress Coding Standards
#   TWDB_PHP_MATRIX="7.4 8.0 8.1 8.2 8.4"         run the security suite in php:<v>-cli Docker images
#   TWDB_NOMB_INI_DIR=/path/conf.d-without-mbstring  PHP_INI_SCAN_DIR with every extension except mbstring
#                                                (where mbstring is a shared module); runs the tests without it
set -u
cd "$(dirname "$0")/.."
PLUGIN="$(pwd)"
status=0
summary=()
run() { local name="$1"; shift; echo; echo "=== $name ==="; if "$@"; then summary+=("PASS     $name"); else summary+=("FAIL     $name"); status=1; fi; }
skip() { summary+=("SKIPPED  $1 ($2)"); }

run "PHP syntax (php -l)" bash -c 'for f in $(find . -name "*.php" -not -path "./vendor/*"); do php -l "$f" >/dev/null || { echo "syntax error: $f"; exit 1; }; done'

run "UTF-8 text unit tests (standalone)" php tests/unit/text-test.php
run "UTF-8 text unit tests without mbstring" bash -c 'php -d disable_functions=mb_strcut,mb_substr,mb_strlen,mb_check_encoding tests/unit/text-test.php 2>&1 | grep -v "has been disabled"; exit ${PIPESTATUS[0]}'
if [ -n "${TWDB_NOMB_INI_DIR:-}" ]; then
  run "UTF-8 text unit tests, mbstring extension not loaded" env PHP_INI_SCAN_DIR="$TWDB_NOMB_INI_DIR" php tests/unit/text-test.php
fi

if [ -n "${TWDB_WP_LOAD:-}" ]; then
  run "Security suite (PHP $(php -r 'echo PHP_VERSION;'))" php -d error_reporting=-1 tests/security/run-security-tests.php
  if [ -n "${TWDB_NOMB_INI_DIR:-}" ]; then
    run "Security suite, mbstring extension not loaded" env PHP_INI_SCAN_DIR="$TWDB_NOMB_INI_DIR" php -d error_reporting=-1 tests/security/run-security-tests.php
  else
    skip "Security suite without the mbstring extension" "TWDB_NOMB_INI_DIR not set"
  fi
  run "Divi WooCommerce modules (markup, policy, tools)" php -d error_reporting=-1 tests/dev/woocommerce-test.php
  run "No-mbstring paths" bash -c 'php -d disable_functions=mb_strcut,mb_substr,mb_strlen,mb_check_encoding tests/dev/no-mbstring-test.php 2>&1 | grep -v "has been disabled"; exit ${PIPESTATUS[0]}'
  if [ "$(id -u)" = "0" ]; then
    run "SSRF / DNS rebinding (cURL transport)" php tests/dev/ssrf-transport-test.php
    run "SSRF / DNS rebinding (streams transport)" bash -c 'php -d disable_functions=curl_init,curl_exec,curl_multi_init,curl_version tests/dev/ssrf-transport-test.php 2>&1 | grep -v "has been disabled"; exit ${PIPESTATUS[0]}'
    run "SSRF with an HTTP proxy configured" env TWDB_TEST_PROXY=1 php tests/dev/ssrf-transport-test.php
  else
    skip "SSRF / DNS rebinding tests" "need root to edit /etc/hosts"
  fi
else
  skip "WordPress tests" "TWDB_WP_LOAD not set"
fi

if [ -n "${TWDB_WPMS_PATH:-}" ] && [ -n "${WP_CLI:-}" ]; then
  run "Multisite" bash -c "cd '$TWDB_WPMS_PATH' && $WP_CLI --url='${TWDB_WPMS_URL:-}' eval-file '$PLUGIN/tests/dev/multisite-test.php'"
else
  skip "Multisite" "TWDB_WPMS_PATH / WP_CLI not set"
fi

if [ -n "${TWDB_PHP_MATRIX:-}" ] && command -v docker >/dev/null && [ -n "${TWDB_WP_LOAD:-}" ]; then
  WPROOT="$(dirname "$TWDB_WP_LOAD")"
  for v in $TWDB_PHP_MATRIX; do
    run "Unit tests on PHP $v (Docker)" docker run --rm -v "$PLUGIN:$PLUGIN" -w "$PLUGIN" php:$v-cli php tests/unit/text-test.php
    run "Security suite on PHP $v (Docker)" docker run --rm --network host -v "$WPROOT/..:$WPROOT/.." -v "$PLUGIN:$PLUGIN" -w "$PLUGIN" -e TWDB_WP_LOAD -e TWDB_BASE_URL php:$v-cli php -d error_reporting=-1 tests/security/run-security-tests.php
  done
else
  skip "PHP version matrix" "TWDB_PHP_MATRIX or Docker not available"
fi

if [ -n "${PHPCS:-}" ]; then
  run "PHPCS (WordPress-Extra + PHPCompatibilityWP 7.4+)" "$PHPCS" --standard=phpcs.xml.dist -n .
else
  skip "PHPCS" "PHPCS not set"
fi

if [ -n "${WP_CLI:-}" ] && [ -n "${TWDB_WP_LOAD:-}" ]; then
  run "WordPress Plugin Check" bash -c "cd '$(dirname "$TWDB_WP_LOAD")' && { $WP_CLI plugin is-installed plugin-check || { echo 'Plugin Check is not installed in this test site'; exit 1; }; } && $WP_CLI plugin activate plugin-check >/dev/null && $WP_CLI plugin check tw-divi-builder --exclude-directories=tests --exclude-files=phpcs.xml.dist,.distignore"
else
  skip "Plugin Check" "WP_CLI not set"
fi

echo; echo "=== Summary ==="; printf '%s\n' "${summary[@]}"
exit $status
