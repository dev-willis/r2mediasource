<?php
/**
 * Builds the R2MediaSource transport package.
 *
 * Usage: php _build/build.transport.php
 * Output: <MODX core>/packages/r2mediasource-<version>-<release>.transport.zip,
 *         copied to _packages/
 */

use MODX\Revolution\modNamespace;
use MODX\Revolution\modX;
use MODX\Revolution\Transport\modPackageBuilder;
use xPDO\Transport\xPDOTransport;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Run this script from the command line.\n");
}

$tstart = microtime(true);
set_time_limit(0);

const PKG_NAME = 'R2MediaSource';
const PKG_NAME_LOWER = 'r2mediasource';
const PKG_VERSION = '0.1.0';
const PKG_RELEASE = 'dev';

$root = dirname(__DIR__) . '/';
$sources = [
    'root' => $root,
    'build' => $root . '_build/',
    'validators' => $root . '_build/validators/',
    'source_core' => $root . 'core/components/' . PKG_NAME_LOWER,
    'docs' => $root . 'core/components/' . PKG_NAME_LOWER . '/docs/',
];

if (!is_file($sources['build'] . 'build.config.php')) {
    exit("Missing _build/build.config.php (copy build.config.sample.php).\n");
}
require_once $sources['build'] . 'build.config.php';
require_once MODX_CORE_PATH . 'vendor/autoload.php';

$modx = new modX();
$modx->initialize('mgr');
$modx->setLogLevel(modX::LOG_LEVEL_INFO);
$modx->setLogTarget('ECHO');
echo "<pre>\n";

$builder = new modPackageBuilder($modx);
$builder->createPackage(PKG_NAME_LOWER, PKG_VERSION, PKG_RELEASE);

/*
 * One vehicle carries the namespace, the requirements validator and the files.
 * Validators run before the vehicle installs, and resolvers only after it
 * installed, so on an unsupported site neither the namespace (whose bootstrap
 * would run on every request) nor the files are installed.
 */
/** @var modNamespace $namespace */
$namespace = $modx->newObject(modNamespace::class);
$namespace->fromArray([
    'name' => PKG_NAME_LOWER,
    'path' => '{core_path}components/' . PKG_NAME_LOWER . '/',
    'assets_path' => '',
], '', true, true);
$builder->registerNamespace($namespace, false, false);

$vehicle = $builder->createVehicle($namespace, [
    xPDOTransport::UNIQUE_KEY => 'name',
    xPDOTransport::PRESERVE_KEYS => true,
    xPDOTransport::UPDATE_OBJECT => true,
    xPDOTransport::RESOLVE_FILES => true,
    xPDOTransport::RESOLVE_PHP => true,
]);
$vehicle->validate('php', [
    'source' => $sources['validators'] . 'validate.requirements.php',
]);
$vehicle->resolve('file', [
    'source' => $sources['source_core'],
    'target' => "return MODX_CORE_PATH . 'components/';",
]);
$builder->putVehicle($vehicle);
$modx->log(modX::LOG_LEVEL_INFO, 'Packaged namespace, validator and core files.');

$builder->setPackageAttributes([
    'license' => file_get_contents($sources['docs'] . 'license.txt'),
    'readme' => file_get_contents($sources['docs'] . 'readme.txt'),
    'changelog' => file_get_contents($sources['docs'] . 'changelog.txt'),
    // Checked by the package manager before anything is installed.
    'requires' => [
        'php' => '>=8.1',
        'modx' => '>=3.0',
    ],
]);

$modx->log(modX::LOG_LEVEL_INFO, 'Zipping up package...');
$builder->pack();

/* Copy the finished zip into the repo so it can be uploaded via the Package Manager */
$zipName = PKG_NAME_LOWER . '-' . PKG_VERSION . '-' . PKG_RELEASE . '.transport.zip';
$builtZip = MODX_CORE_PATH . 'packages/' . $zipName;
$outDir = $sources['root'] . '_packages/';
if (is_file($builtZip)) {
    if (!is_dir($outDir)) {
        mkdir($outDir, 0755, true);
    }
    copy($builtZip, $outDir . $zipName);
    $modx->log(modX::LOG_LEVEL_INFO, 'Package copied to ' . $outDir . $zipName);
}

$totalTime = sprintf('%2.4f s', microtime(true) - $tstart);
$modx->log(modX::LOG_LEVEL_INFO, "Package built in {$totalTime}.");
echo "</pre>\n";
