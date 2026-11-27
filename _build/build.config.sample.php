<?php
/**
 * Copy to build.config.php and point MODX_CORE_PATH at a MODX 3 installation's
 * core directory. The build and dev-install scripts use that installation.
 * (All other MODX_* constants come from that site's config.inc.php.)
 */
define('MODX_CORE_PATH', '/var/www/modx/core/');
define('MODX_CONFIG_KEY', 'config');
