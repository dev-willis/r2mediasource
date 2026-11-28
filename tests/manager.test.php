<?php
/**
 * Integration checks against the local DDEV MODX site, through the same
 * processors the manager calls. Creates temporary media sources and removes
 * them again.
 *
 * Usage (inside DDEV): php tests/manager.test.php
 */

use MODX\Revolution\modSystemSetting;
use MODX\Revolution\modUser;
use MODX\Revolution\modX;
use MODX\Revolution\Processors\Browser\Directory\GetList as BrowseDirectory;
use MODX\Revolution\Processors\Browser\Directory\GetFiles as BrowseFiles;
use MODX\Revolution\Processors\Source\Create as CreateSource;
use MODX\Revolution\Processors\Source\Type\GetList as GetSourceTypes;
use MODX\Revolution\Sources\modMediaSource;
use R2MediaSource\Client\CredentialResolver;
use R2MediaSource\Sources\R2MediaSource;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__) . '/';
require_once $root . 'core/config/config.inc.php';
require_once MODX_CORE_PATH . 'vendor/autoload.php';

$_SESSION = [];
$modx = new modX();
$modx->initialize('mgr');
$modx->getService('error', 'error.modError');
$modx->setLogTarget(['target' => 'FILE', 'options' => ['filename' => 'error.log']]);

$admin = $modx->getObject(modUser::class, ['username' => 'admin']);
$admin->addSessionContext('mgr');
$modx->user = $admin;

$logFile = MODX_CORE_PATH . 'cache/logs/error.log';
$logStart = is_file($logFile) ? filesize($logFile) : 0;

$fail = 0;
$ok = static function (bool $cond, string $msg) use (&$fail): void {
    echo ($cond ? 'PASS ' : 'FAIL ') . $msg . "\n";
    if (!$cond) {
        $fail++;
    }
};
$created = [];
// Remove temporary sources even if a check throws.
register_shutdown_function(static function () use ($modx, &$created): void {
    foreach ($created as $sid) {
        if ($sid && ($s = $modx->getObject(modMediaSource::class, $sid))) {
            $s->remove();
        }
    }
});

// 1. The manager's type list offers the source, with its translated name.
$types = json_decode($modx->runProcessor(GetSourceTypes::class)->getResponse(), true);
$ours = array_values(array_filter($types['results'] ?? [], static fn ($t) => $t['class'] === R2MediaSource::class));
$ok(count($ours) === 1, 'type list contains R2MediaSource');
$ok(($ours[0]['name'] ?? '') === 'Cloudflare R2', 'type name is translated: ' . ($ours[0]['name'] ?? '-'));

// 2. Creating one through the manager processor works and loads our class.
$response = $modx->runProcessor(CreateSource::class, [
    'name' => 'R2 test ' . bin2hex(random_bytes(3)),
    'class_key' => R2MediaSource::class,
]);
$ok(!$response->isError(), 'Source/Create succeeds' . ($response->isError() ? ': ' . $response->getMessage() : ''));
$id = (int)($response->getObject()['id'] ?? 0);
$created[] = $id;
$source = $modx->getObject(modMediaSource::class, $id);
$ok($source instanceof R2MediaSource, 'stored row loads as R2MediaSource (' . ($source ? get_class($source) : 'null') . ')');

// 3. Its property sheet (what the Update page shows) has our properties, translated.
$props = $source->getProperties();
$ok(isset($props['account_id'], $props['bucket'], $props['public_url']) && !isset($props['secret_access_key']), 'property sheet has R2 properties, but no token');
foreach ([CredentialResolver::SETTING_ACCESS_KEY_ID, CredentialResolver::SETTING_SECRET_ACCESS_KEY] as $key) {
    $setting = $modx->getObject(modSystemSetting::class, $key);
    $ok($setting && $setting->get('namespace') === 'r2mediasource' && $setting->get('xtype') === 'text-password', "setting {$key} exists in the r2mediasource namespace as a password field");
}
$ok(!str_starts_with($props['bucket']['desc_trans'] ?? 'r2mediasource.', 'r2mediasource.'), 'property descriptions translated');
$jurisdictionNames = array_column($props['jurisdiction']['options'] ?? [], 'name');
$ok($jurisdictionNames === ['Default', 'European Union (EU)', 'FedRAMP'], 'jurisdiction options translated');

// 4. Unconfigured: initialize fails cleanly and the log names fields, not values.
$ok($source->initialize() === false, 'unconfigured source refuses to initialize');
$ok(isset($source->getErrors()['account_id'], $source->getErrors()['bucket']), 'errors keyed by field');

// 5. Configured (with a recognisable fake secret): initializes without any
//    network request (the client is built lazily).
$secret = 'FAKE-SECRET-' . bin2hex(random_bytes(8));
$source->setProperties([
    'account_id' => str_repeat('0123456789abcdef', 2),
    'bucket' => 'test-bucket',
    'public_url' => 'https://media.example.com',
], true);
// In memory only: the site's real settings are not touched.
$modx->setOption(CredentialResolver::SETTING_ACCESS_KEY_ID, 'FAKE-KEY-ID');
$modx->setOption(CredentialResolver::SETTING_SECRET_ACCESS_KEY, $secret);
$source->save();
$source = $modx->getObject(modMediaSource::class, $id);
$ok($source->initialize() === true && !$source->hasErrors(), 'configured source initializes');
$ok($source->getConfig()?->publicUrl === 'https://media.example.com/', 'config built from stored properties');

// 6. Through the manager's processors, a source that cannot reach its bucket
//    (unusable token here, so no network request is made) is refused
//    outright: no fatal, and no fallback to another source's files.
$ok($source->get('class_key') === R2MediaSource::class, 'stored class_key is R2MediaSource');
$modx->setOption(CredentialResolver::SETTING_SECRET_ACCESS_KEY, 'not usable');
foreach ([BrowseDirectory::class => ['id' => '/'], BrowseFiles::class => ['dir' => '/']] as $processor => $args) {
    $response = $modx->runProcessor($processor, $args + ['source' => $id]);
    $short = substr(strrchr($processor, '\\'), 1);
    $ok($response->isError() && !str_contains(json_encode($response->getResponse()), 'index.php'), "Browser/Directory/{$short} refused without listing anything");
}

// 7. Bad settings: log mentions the field, never the value.
$modx->setOption(CredentialResolver::SETTING_SECRET_ACCESS_KEY, $secret);
$source->setProperties(['public_url' => 'http://' . $secret . '.example.com'], true);
$source->save();
$source = $modx->getObject(modMediaSource::class, $id);
$source->initialize();


$log = is_file($logFile) ? (string)file_get_contents($logFile, false, null, $logStart) : '';
$ok(str_contains($log, 'is misconfigured: public_url'), 'misconfiguration logged with field name');
$ok(!str_contains($log, $secret), 'secret never written to the error log');
$ok(!preg_match('/Undefined|Deprecated|PHP Warning|Notice/i', $log), 'no PHP warnings or deprecations logged');
if ($log !== '') {
    echo "--- new error.log entries ---\n" . $log . "-----------------------------\n";
}

echo $fail ? "\n{$fail} FAILED\n" : "\nALL PASSED\n";
exit($fail ? 1 : 0);
