#!/usr/bin/env bash
# Local development site for testing the extra.
#
# MODX itself is not in the repository. This script downloads the MODX
# distribution, lays it out around the tracked component files (core/ outside
# the web root, public files in www/), runs the MODX CLI installer inside DDEV
# and then wires this repository's component in with _build/dev.install.php.
#
#   scripts/setup-local.sh
#   MODX_VERSION=3.2.4 scripts/setup-local.sh
#
# Refuses to run if MODX is already installed (core/config/config.inc.php exists).
set -euo pipefail

MODX_VERSION="${MODX_VERSION:-3.2.4}"
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

if [[ -f core/config/config.inc.php ]]; then
    echo "MODX is already installed here (core/config/config.inc.php exists). Nothing to do." >&2
    exit 1
fi

command -v ddev >/dev/null || { echo "ddev is required" >&2; exit 1; }

TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

echo "== Downloading MODX ${MODX_VERSION}"
curl -sSfL -o "$TMP/modx.zip" "https://modx.s3.amazonaws.com/releases/${MODX_VERSION}/modx-${MODX_VERSION}-pl.zip"
mkdir "$TMP/x"
unzip -q "$TMP/modx.zip" -d "$TMP/x"
SRC="$TMP/x/modx-${MODX_VERSION}-pl"

echo "== Laying out files (core/ outside the web root, public files in www/)"
mkdir -p core www
# cp -n: never overwrite tracked project files (core/components/r2mediasource)
cp -rn "$SRC/core/." core/
cp -rn "$SRC/connectors" "$SRC/manager" "$SRC/setup" www/
cp -n "$SRC/index.php" "$SRC/ht.access" www/
cat > www/config.core.php <<'PHP'
<?php
define('MODX_CORE_PATH', dirname(__DIR__) . '/core/');
define('MODX_CONFIG_KEY', 'config');
PHP

echo "== Starting DDEV"
ddev start
SITE_HOST="$(ddev exec printenv DDEV_HOSTNAME | tr -d '\r' | cut -d, -f1)"
SITE_URL="$(ddev exec printenv DDEV_PRIMARY_URL | tr -d '\r')"

# Generated in the container (no SIGPIPE issues under pipefail, no host tools needed).
ADMIN_PASS="$(ddev exec php -r 'echo bin2hex(random_bytes(10));' | tr -d '\r')"
cat > www/setup/config.xml <<XML
<modx>
    <database_type>mysql</database_type>
    <database_server>db</database_server>
    <database>db</database>
    <database_user>db</database_user>
    <database_password>db</database_password>
    <database_connection_charset>utf8mb4</database_connection_charset>
    <database_charset>utf8mb4</database_charset>
    <database_collation>utf8mb4_unicode_ci</database_collation>
    <table_prefix>modx_</table_prefix>
    <https_port>443</https_port>
    <http_host>${SITE_HOST}</http_host>
    <cache_disabled>0</cache_disabled>
    <inplace>1</inplace>
    <unpacked>0</unpacked>
    <language>en</language>
    <cmsadmin>admin</cmsadmin>
    <cmspassword>${ADMIN_PASS}</cmspassword>
    <cmsadminemail>admin@example.com</cmsadminemail>
    <core_path>/var/www/html/core/</core_path>
    <context_mgr_path>/var/www/html/www/manager/</context_mgr_path>
    <context_mgr_url>/manager/</context_mgr_url>
    <context_connectors_path>/var/www/html/www/connectors/</context_connectors_path>
    <context_connectors_url>/connectors/</context_connectors_url>
    <context_web_path>/var/www/html/www/</context_web_path>
    <context_web_url>/</context_web_url>
    <remove_setup_directory>1</remove_setup_directory>
</modx>
XML

echo "== Installing MODX"
ddev exec php www/setup/index.php --installmode=new --config=/var/www/html/www/setup/config.xml
rm -rf www/setup

echo "== Wiring in the r2mediasource component"
if [[ ! -f _build/build.config.php ]]; then
    sed "s#/var/www/modx/core/#/var/www/html/core/#" _build/build.config.sample.php > _build/build.config.php
fi
ddev exec php _build/dev.install.php

# Kept out of git (.gitignore) so the login is not lost with the terminal scrollback.
printf 'Manager: %s/manager/\nLogin: admin / %s\n' "$SITE_URL" "$ADMIN_PASS" > .dev-login.txt
chmod 600 .dev-login.txt

echo
echo "Done. Manager: ${SITE_URL}/manager/"
echo "Login: admin / ${ADMIN_PASS}   (also saved to .dev-login.txt)"
