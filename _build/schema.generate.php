<?php
/**
 * Regenerates the xPDO class map in core/components/r2mediasource/src/Sources
 * from the XML schema. Run after editing the schema.
 *
 * Usage: php _build/schema.generate.php
 * Existing src/Sources/*.php classes are kept; metadata and mysql map files are rewritten.
 * No database connection is made.
 */

use xPDO\xPDO;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Run this script from the command line.\n");
}

require_once __DIR__ . '/build.config.php';
require_once MODX_CORE_PATH . 'vendor/autoload.php';

$core = dirname(__DIR__) . '/core/components/r2mediasource/';

$xpdo = new xPDO('mysql:host=localhost;dbname=r2mediasource;charset=utf8mb4', '', '');
$xpdo->setLogLevel(xPDO::LOG_LEVEL_INFO);
$xpdo->setLogTarget('ECHO');

$xpdo->getManager()->getGenerator()->parseSchema(
    $core . 'schema/r2mediasource.mysql.schema.xml',
    $core . 'src/',
    ['namespacePrefix' => 'R2MediaSource', 'update' => 1, 'regenerate' => 1]
);
