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
 *   php tests/package.test.php <site core path> refuse-uninstall
 *   php tests/package.test.php <site core path> reinstall
 *   php tests/package.test.php <site core path> uninstall
 *   php tests/package.test.php <site core path> uninstalled
 *
 * Upgrade from the previous release (a site with it installed and a source
 * configured), then uninstall as above:
 *
 *   php tests/package.test.php <site core path> install-previous
 *   php tests/package.test.php <site core path> upgrade
 *   php tests/package.test.php <site core path> upgraded
 */

use MODX\Revolution\modCategory;
use MODX\Revolution\modNamespace;
use MODX\Revolution\modSnippet;
use MODX\Revolution\Sources\modMediaSource;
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
$signature = 'r2mediasource-1.2.0-pl';
$previous = 'r2mediasource-1.1.0-pl';
$sourceClass = 'R2MediaSource\\Sources\\R2MediaSource';
$sourceProps = [
    'account_id' => str_repeat('ab', 16),
    'bucket' => 'pkg-bucket',
    'public_url' => 'https://media.example.com',
    'prefix' => 'site',
];
$install = static function (string $sig) use ($modx, $repo, $ok): void {
    copy($repo . "_packages/{$sig}.transport.zip", MODX_CORE_PATH . "packages/{$sig}.transport.zip");
    $r = $modx->runProcessor(ScanLocal::class);
    $ok(!$r->isError(), "Package Management finds {$sig}");
    $modx->error->reset();
    $r = $modx->runProcessor(Install::class, ['signature' => $sig]);
    $ok(!$r->isError(), "{$sig} installs" . ($r->isError() ? ': ' . $r->getMessage() : ''));
};
/** The package's snippets: name => category name. */
$snippets = static function () use ($modx): array {
    $out = [];
    foreach (['r2Url', 'r2List'] as $name) {
        $snippet = $modx->getObject(modSnippet::class, ['name' => $name]);
        if ($snippet) {
            $out[$name] = $modx->getObject(modCategory::class, $snippet->get('category'))?->get('category');
        }
    }

    return $out;
};
/** Loads a source the way core does, from a fresh object. */
$loadSource = static fn (string $name) => $modx->getObject(modMediaSource::class, ['name' => $name]);
$componentDir = MODX_CORE_PATH . 'components/r2mediasource/';
$typeListed = static function () use ($modx): bool {
    $types = json_decode($modx->runProcessor(GetSourceTypes::class)->getResponse(), true);
    return in_array('R2MediaSource\\Sources\\R2MediaSource', array_column($types['results'] ?? [], 'class'), true);
};

switch ($phase) {
    case 'install':
        $ok(!is_dir($componentDir), 'component not present before install');
        $install($signature);
        break;

    case 'install-previous':
        $ok(!is_dir($componentDir), 'component not present before install');
        $install($previous);
        break;

    case 'upgrade':
        // Set up on the previous release (this process loaded its classes): a
        // configured source and a token in the settings.
        $source = $modx->newObject($sourceClass);
        $ok($source !== null, 'previous release: source class loads');
        $source->set('name', 'pkgtest upgrade source');
        $source->set('class_key', $sourceClass);
        $source->setProperties($sourceProps + ['max_rename_objects' => 250]);
        $ok($source->save(), 'previous release: source saved');
        $setting = $modx->getObject(modSystemSetting::class, 'r2mediasource.access_key_id');
        $setting->set('value', 'KEPT-ON-UPGRADE');
        $setting->save();
        $secret = $modx->getObject(modSystemSetting::class, 'r2mediasource.secret_access_key');
        $secret->set('value', 'SECRET-KEPT');
        $secret->save();

        $install($signature);
        $ok(is_file($componentDir . 'src/Support/ContentCheck.php') && is_file($componentDir . 'src/Support/ListingCache.php'), 'new files installed by the upgrade');
        $ok(str_contains((string)file_get_contents($componentDir . 'docs/readme.txt'), 'Version: 1.2.0-pl'), 'docs replaced');
        $ok($snippets() === ['r2Url' => 'R2MediaSource', 'r2List' => 'R2MediaSource'], 'snippets added by the upgrade');
        $ok($modx->getObject(modSystemSetting::class, 'r2mediasource.access_key_id')?->get('value') === 'KEPT-ON-UPGRADE'
            && $modx->getObject(modSystemSetting::class, 'r2mediasource.secret_access_key')?->get('value') === 'SECRET-KEPT', 'token in the settings kept');
        $previousPackage = $modx->getObject(modTransportPackage::class, ['signature' => $previous]);
        $ok($previousPackage !== null, 'previous release still listed as an older version (core keeps it)');
        break;

    case 'upgraded':
        // A fresh process: the new release's classes.
        $source = $loadSource('pkgtest upgrade source');
        $ok($source instanceof $sourceClass, 'source survives the upgrade, same type');
        $props = $source?->getProperties() ?? [];
        $ok(($props['bucket']['value'] ?? null) === 'pkg-bucket' && (int)($props['max_rename_objects']['value'] ?? 0) === 250, 'its settings kept');
        $ok(array_key_exists('access_key_id', $props) && ($props['access_key_id']['value'] ?? null) === '', 'properties added since the previous release show up, empty');
        $ok($source?->initialize() === true, 'initializes on the upgraded code with the settings token: ' . json_encode($source?->getErrors()));
        $ok($source?->getObjectUrl('a b.jpg') === 'https://media.example.com/site/a%20b.jpg', 'builds URLs');
        $source?->remove();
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
        // The packaged code works on a clean site.
        $source = $modx->newObject($sourceClass);
        $source->set('name', 'pkgtest source');
        $source->set('class_key', $sourceClass);
        $source->setProperties($sourceProps + ['access_key_id' => 'PKGKEY', 'secret_access_key' => 'PKGSECRET']);
        $ok($source->save(), 'an R2 media source can be created');
        $source = $loadSource('pkgtest source');
        $ok($source instanceof $sourceClass && $source->initialize() === true, 'it initializes with a token in its properties: ' . json_encode($source?->getErrors()));
        $ok($source->getObjectUrl('x.png') === 'https://media.example.com/site/x.png', 'it builds public URLs without any request');
        $ok($snippets() === ['r2Url' => 'R2MediaSource', 'r2List' => 'R2MediaSource'], 'snippets r2Url and r2List installed in category R2MediaSource');
        $ok($modx->runSnippet('r2Url', ['source' => (string)$source->get('id'), 'path' => 'a b.pdf']) === 'https://media.example.com/site/a%20b.pdf', 'r2Url runs on the installed code');
        $ok(\R2MediaSource\Api\R2::source($modx, (int)$source->get('id'))->url('x.png') === 'https://media.example.com/site/x.png', 'PHP API available');
        $ok(($source->getProperties()['secret_access_key']['value'] ?? null) === '********', 'its secret is masked for the edit page');
        $modx->lexicon->load('r2mediasource:source');
        $text = $modx->lexicon('r2mediasource.err_content_mismatch', ['name' => 'a.jpg', 'ext' => 'jpg']);
        $ok($text !== 'r2mediasource.err_content_mismatch' && str_contains($text, 'a.jpg'), 'lexicon installed and loads');
        $source->remove();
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

    case 'refuse-uninstall':
        // An R2 source exists: uninstall must refuse and change nothing.
        $source = $modx->newObject($sourceClass);
        $source->set('name', 'pkgtest blocks uninstall');
        $source->set('class_key', $sourceClass);
        $source->setProperties($sourceProps);
        $source->save();
        $setting = $modx->getObject(modSystemSetting::class, 'r2mediasource.access_key_id');
        $setting->set('value', 'STILL-HERE');
        $setting->save();
        $logFile = 'r2ms-pkgtest-' . bin2hex(random_bytes(4)) . '.log';
        $modx->setLogTarget(['target' => 'FILE', 'options' => ['filename' => $logFile, 'filepath' => sys_get_temp_dir() . '/']]);
        $modx->error->reset();
        $r = $modx->runProcessor(Remove::class, ['signature' => $signature]);
        $modx->setLogTarget('ECHO');
        $logText = (string)@file_get_contents(sys_get_temp_dir() . '/' . $logFile);
        @unlink(sys_get_temp_dir() . '/' . $logFile);
        $ok($r->isError(), 'uninstall refused while an R2 media source exists');
        $ok(substr_count($logText, 'Not uninstalled') === 1 && str_contains($logText, '"pkgtest blocks uninstall" (ID ' . $source->get('id') . ')'), 'the refusal names the source, once: ' . trim(strtok($logText, "\n")));
        $package = $modx->getObject(modTransportPackage::class, ['signature' => $signature]);
        $ok($package !== null && $package->get('installed') !== null, 'package still installed');
        $ok(is_file($componentDir . 'bootstrap.php') && $modx->getObject(modNamespace::class, 'r2mediasource') !== null, 'files and namespace untouched');
        $ok($modx->getObject(modSystemSetting::class, 'r2mediasource.access_key_id')?->get('value') === 'STILL-HERE'
            && $modx->getObject(modSystemSetting::class, 'r2mediasource.secret_access_key') !== null, 'settings untouched');
        $ok($loadSource('pkgtest blocks uninstall') instanceof $sourceClass, 'source untouched and still works');
        $ok(count($snippets()) === 2, 'snippets untouched');
        $loadSource('pkgtest blocks uninstall')?->remove();
        break;

    case 'uninstall':
        // Every version, newest first. After an upgrade core keeps the older
        // version's record; only removing that one too cleans up the namespace
        // and settings, since the uninstall resolver keeps them while another
        // version is listed as installed.
        $packages = $modx->getCollection(modTransportPackage::class, ['package_name' => 'r2mediasource']);
        usort($packages, static fn ($a, $b) => version_compare($b->get('version_major') . '.' . $b->get('version_minor') . '.' . $b->get('version_patch'), $a->get('version_major') . '.' . $a->get('version_minor') . '.' . $a->get('version_patch')));
        $ok($packages !== [], 'package listed before uninstall');
        foreach ($packages as $package) {
            $modx->error->reset();
            $r = $modx->runProcessor(Remove::class, ['signature' => $package->get('signature')]);
            $ok(!$r->isError(), "{$package->get('signature')} uninstalls and is removed" . ($r->isError() ? ': ' . $r->getMessage() : ''));
        }
        break;

    case 'uninstalled':
        $ok(!$modx->getObject(modNamespace::class, 'r2mediasource'), 'namespace removed');
        $ok(!is_dir($componentDir), 'component files removed');
        $ok($modx->getCount(modTransportPackage::class, ['package_name' => 'r2mediasource']) === 0, 'package records removed');
        $ok(!$typeListed(), 'type no longer listed');
        $ok($modx->getCount(modSystemSetting::class, ['namespace' => 'r2mediasource']) === 0, 'settings (and any token) removed');
        $ok($snippets() === [] && !$modx->getObject(modCategory::class, ['category' => 'R2MediaSource']), 'snippets and their category removed');
        break;

    default:
        exit("Unknown phase {$phase}\n");
}

echo $fail ? "{$fail} FAILED\n" : "ok\n";
exit($fail ? 1 : 0);
