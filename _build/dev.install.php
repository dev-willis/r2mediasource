<?php
/**
 * Development install: wires this repository into a local MODX 3 site
 * without building a package. Safe to run repeatedly.
 *
 *  - namespace "r2mediasource" -> this repo's core dir, so bootstrap.php
 *    registers the media source type on every request
 *  - the namespace's system settings, created empty if missing (existing
 *    values are kept)
 *  - the r2Url and r2List snippets in category "R2MediaSource" (their code is
 *    a one-line call into src/Snippets, so the repo's classes run)
 *
 * Usage: php _build/dev.install.php
 */

use MODX\Revolution\modCategory;
use MODX\Revolution\modNamespace;
use MODX\Revolution\modSnippet;
use MODX\Revolution\modSystemSetting;
use MODX\Revolution\modX;
use MODX\Revolution\Sources\modMediaSource;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Run this script from the command line.\n");
}

$root = dirname(__DIR__) . '/';
if (!is_file(__DIR__ . '/build.config.php')) {
    exit("Missing _build/build.config.php (copy build.config.sample.php).\n");
}
require_once __DIR__ . '/build.config.php';
require_once MODX_CORE_PATH . 'vendor/autoload.php';

$modx = new modX();
$modx->initialize('mgr');
$modx->setLogLevel(modX::LOG_LEVEL_INFO);
$modx->setLogTarget('ECHO');

$corePath = $root . 'core/components/r2mediasource/';

/* Namespace */
$ns = $modx->getObject(modNamespace::class, 'r2mediasource') ?: $modx->newObject(modNamespace::class);
$ns->fromArray([
    'name' => 'r2mediasource',
    'path' => $corePath,
    'assets_path' => '',
], '', true, true);
$ns->save();
$modx->log(modX::LOG_LEVEL_INFO, "Namespace path: {$corePath}");

/* System settings */
foreach (require __DIR__ . '/data/settings.php' as $key => $def) {
    $setting = $modx->getObject(modSystemSetting::class, $key);
    if (!$setting) {
        $setting = $modx->newObject(modSystemSetting::class);
        $setting->set('key', $key);
        $setting->set('value', '');
        $modx->log(modX::LOG_LEVEL_INFO, "Created setting {$key}");
    }
    $setting->fromArray(['xtype' => $def['xtype'], 'namespace' => 'r2mediasource', 'area' => $def['area']]);
    $setting->save();
}

/* Snippets */
$category = $modx->getObject(modCategory::class, ['category' => 'R2MediaSource']) ?: $modx->newObject(modCategory::class);
$category->set('category', 'R2MediaSource');
$category->save();
foreach (require __DIR__ . '/data/snippets.php' as $name => $def) {
    $snippet = $modx->getObject(modSnippet::class, ['name' => $name]) ?: $modx->newObject(modSnippet::class);
    $snippet->fromArray(['name' => $name, 'description' => $def['description'], 'category' => $category->get('id')]);
    $snippet->setContent(file_get_contents($corePath . $def['file']));
    $snippet->save();
    $modx->log(modX::LOG_LEVEL_INFO, "Snippet {$name}");
}

$modx->cacheManager->refresh();

/* Check the type is now discoverable, the way the manager's type list does it */
$namespace = ['name' => 'r2mediasource', 'path' => $corePath];
require $corePath . 'bootstrap.php';

$class = \R2MediaSource\Sources\R2MediaSource::class;
if (in_array($class, $modx->getDescendants(modMediaSource::class), true)) {
    $modx->log(modX::LOG_LEVEL_INFO, 'Media source type registered. Reload the manager: Media > Media Sources > Create offers "Cloudflare R2".');
} else {
    $modx->log(modX::LOG_LEVEL_ERROR, 'Media source type is not in the class map; check the bootstrap and metadata files.');
}
