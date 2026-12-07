<?php
/**
 * Installs the built transport package into a separate, disposable MODX site
 * through the Package Management processors, then uninstalls it.
 *
 * Never point this at the dev site: there core/components/r2mediasource is this
 * repository, and uninstalling would delete it.
 *
 * Each phase needs a fresh PHP process, because namespace bootstraps only run
 * when MODX initializes:
 *
 *   php tests/package.test.php <site core path> install
 *   php tests/package.test.php <site core path> installed
 *   php tests/package.test.php <site core path> reinstall
 *   php tests/package.test.php <site core path> uninstall
 *   php tests/package.test.php <site core path> uninstalled
 */

use MODX\Revolution\modNamespace;
use MODX\Revolution\modSystemSetting;
use MODX\Revolution\modUser;
use MODX\Revolution\modX;
use MODX\Revolution\Processors\Source\Type\GetList as GetSourceTypes;
use MODX\Revolution\Processors\Workspace\Packages\Install;
use MODX\Revolution\Processors\Workspace\Packages\Remove;
use MODX\Revolution\Processors\Workspace\Packages\ScanLocal;
use MODX\Revolution\Transport\modTransportPackage;

if (PHP_SAPI !== 'cli' || $argc !== 3) {
    exit("Usage: php tests/package.test.php <site core path> install|installed|reinstall|uninstall|uninstalled\n");
}
[, $corePath, $phase] = $argv;
$corePath = rtrim($corePath, '/') . '/';
$repo = dirname(__DIR__) . '/';
if (realpath($corePath) === realpath($repo . 'core')) {
    exit("Refusing to run against the dev site: uninstall would delete the repository's component.\n");
}

require_once $corePath . 'config/config.inc.php';
require_once MODX_CORE_PATH . 'vendor/autoload.php';

$_SESSION = [];
$modx = new modX();
$modx->initialize('mgr');
$modx->getService('error', 'error.modError');
$admin = $modx->getObject(modUser::class, ['username' => 'admin']);
$admin->addSessionContext('mgr');
$modx->user = $admin;

$fail = 0;
$ok = static function (bool $cond, string $msg) use (&$fail): void {
    echo ($cond ? 'PASS ' : 'FAIL ') . $msg . "\n";
    if (!$cond) {
        $fail++;
    }
};
$signature = 'r2mediasource-0.4.0-dev';
$componentDir = MODX_CORE_PATH . 'components/r2mediasource/';
$typeListed = static function () use ($modx): bool {
    $types = json_decode($modx->runProcessor(GetSourceTypes::class)->getResponse(), true);
    return in_array('R2MediaSource\\Sources\\R2MediaSource', array_column($types['results'] ?? [], 'class'), true);
};

switch ($phase) {
    case 'install':
        $ok(!is_dir($componentDir), 'component not present before install');
        copy($repo . "_packages/{$signature}.transport.zip", MODX_CORE_PATH . "packages/{$signature}.transport.zip");
        $r = $modx->runProcessor(ScanLocal::class);
        $ok(!$r->isError(), 'Package Management finds the package');
        $r = $modx->runProcessor(Install::class, ['signature' => $signature]);
        $ok(!$r->isError(), 'package installs' . ($r->isError() ? ': ' . $r->getMessage() : ''));
        break;

    case 'installed':
        $ns = $modx->getObject(modNamespace::class, 'r2mediasource');
        $ok($ns && $ns->get('path') === '{core_path}components/r2mediasource/', 'namespace registered with portable path');
        $ok(is_file($componentDir . 'bootstrap.php') && is_file($componentDir . 'src/Sources/R2MediaSource.php'), 'component files installed');
        $ok(!is_dir($componentDir . '_build') && !is_dir($componentDir . 'tests'), 'no build or test files shipped');
        $ok($typeListed(), 'type listed after install (bootstrap ran)');
        $settings = $modx->getCollection(modSystemSetting::class, ['namespace' => 'r2mediasource']);
        $ok(count($settings) === 2, 'two r2mediasource settings installed');
        foreach ($settings as $setting) {
            $ok($setting->get('value') === '' && $setting->get('xtype') === 'text-password', "{$setting->get('key')} installed empty, as a password field");
        }
        break;

    case 'reinstall':
        // A token entered on the site must survive reinstalling or upgrading.
        $setting = $modx->getObject(modSystemSetting::class, 'r2mediasource.access_key_id');
        $setting->set('value', 'KEPT-ON-UPGRADE');
        $setting->save();
        $r = $modx->runProcessor(Install::class, ['signature' => $signature]);
        $ok(!$r->isError(), 'package reinstalls');
        $value = $modx->getObject(modSystemSetting::class, 'r2mediasource.access_key_id')?->get('value');
        $ok($value === 'KEPT-ON-UPGRADE', 'setting value kept on reinstall');
        break;

    case 'uninstall':
        $r = $modx->runProcessor(Remove::class, ['signature' => $signature]);
        $ok(!$r->isError(), 'package uninstalls and is removed' . ($r->isError() ? ': ' . $r->getMessage() : ''));
        break;

    case 'uninstalled':
        $ok(!$modx->getObject(modNamespace::class, 'r2mediasource'), 'namespace removed');
        $ok(!is_dir($componentDir), 'component files removed');
        $ok(!$modx->getObject(modTransportPackage::class, ['signature' => $signature]), 'package record removed');
        $ok(!$typeListed(), 'type no longer listed');
        $ok($modx->getCount(modSystemSetting::class, ['namespace' => 'r2mediasource']) === 0, 'settings (and any token) removed');
        break;

    default:
        exit("Unknown phase {$phase}\n");
}

echo $fail ? "{$fail} FAILED\n" : "ok\n";
exit($fail ? 1 : 0);
