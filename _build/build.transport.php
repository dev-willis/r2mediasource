<?php
/**
 * Builds the R2MediaSource transport package.
 *
 * Usage: php _build/build.transport.php
 * Output: <MODX core>/packages/r2mediasource-<version>-<release>.transport.zip,
 *         copied to _packages/
 */

use MODX\Revolution\modCategory;
use MODX\Revolution\modNamespace;
use MODX\Revolution\modSnippet;
use MODX\Revolution\modSystemSetting;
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
const PKG_VERSION = '1.2.0';
const PKG_RELEASE = 'pl';

$root = dirname(__DIR__) . '/';
$sources = [
    'root' => $root,
    'build' => $root . '_build/',
    'validators' => $root . '_build/validators/',
    'resolvers' => $root . '_build/resolvers/',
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
 * would run on every request) nor the files are installed. ABORT_INSTALL_ON_
 * VEHICLE_FAIL stops the later vehicles (the settings) from installing too.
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
    xPDOTransport::ABORT_INSTALL_ON_VEHICLE_FAIL => true,
]);
$vehicle->validate('php', [
    'source' => $sources['validators'] . 'validate.requirements.php',
]);
// On every vehicle: see the validator.
$uninstallCheck = ['source' => $sources['validators'] . 'validate.uninstall.php'];
$vehicle->validate('php', $uninstallCheck);
$vehicle->resolve('file', [
    'source' => $sources['source_core'],
    'target' => "return MODX_CORE_PATH . 'components/';",
]);
// Uninstalled last, so it runs after every other vehicle is removed.
$vehicle->resolve('php', [
    'source' => $sources['resolvers'] . 'resolve.uninstall.php',
]);
$builder->putVehicle($vehicle);
$modx->log(modX::LOG_LEVEL_INFO, 'Packaged namespace, validator, core files and uninstall resolver.');

/*
 * System settings (the API token). Installed empty; UPDATE_OBJECT false keeps
 * the values entered on the site when the package is upgraded or reinstalled.
 * Uninstalling removes them, token included.
 */
foreach (require $sources['build'] . 'data/settings.php' as $key => $def) {
    /** @var modSystemSetting $setting */
    $setting = $modx->newObject(modSystemSetting::class);
    $setting->fromArray([
        'key' => $key,
        'value' => '',
        'xtype' => $def['xtype'],
        'namespace' => PKG_NAME_LOWER,
        'area' => $def['area'],
    ], '', true, true);
    $settingVehicle = $builder->createVehicle($setting, [
        xPDOTransport::UNIQUE_KEY => 'key',
        xPDOTransport::PRESERVE_KEYS => true,
        xPDOTransport::UPDATE_OBJECT => false,
    ]);
    $settingVehicle->validate('php', $uninstallCheck);
    $builder->putVehicle($settingVehicle);
}
$modx->log(modX::LOG_LEVEL_INFO, 'Packaged system settings.');

/*
 * Snippets r2Url and r2List, in category "R2MediaSource". Updated on upgrade
 * (their code is a one-line call into the package's classes), removed on
 * uninstall.
 */
/** @var modCategory $category */
$category = $modx->newObject(modCategory::class);
$category->set('category', PKG_NAME);
$snippets = [];
foreach (require $sources['build'] . 'data/snippets.php' as $name => $def) {
    /** @var modSnippet $snippet */
    $snippet = $modx->newObject(modSnippet::class);
    $snippet->fromArray(['name' => $name, 'description' => $def['description']], '', true, true);
    $snippet->setContent(file_get_contents($sources['source_core'] . '/' . $def['file']));
    $snippets[] = $snippet;
}
$category->addMany($snippets, 'Snippets');
$categoryVehicle = $builder->createVehicle($category, [
    xPDOTransport::UNIQUE_KEY => 'category',
    xPDOTransport::PRESERVE_KEYS => false,
    xPDOTransport::UPDATE_OBJECT => true,
    xPDOTransport::RELATED_OBJECTS => true,
    xPDOTransport::RELATED_OBJECT_ATTRIBUTES => [
        'Snippets' => [
            xPDOTransport::UNIQUE_KEY => 'name',
            xPDOTransport::PRESERVE_KEYS => false,
            xPDOTransport::UPDATE_OBJECT => true,
        ],
    ],
]);
$categoryVehicle->validate('php', $uninstallCheck);
$builder->putVehicle($categoryVehicle);
$modx->log(modX::LOG_LEVEL_INFO, 'Packaged ' . count($snippets) . ' snippets.');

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
