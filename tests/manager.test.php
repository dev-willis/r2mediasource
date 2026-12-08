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
use MODX\Revolution\Processors\Source\Duplicate as DuplicateSource;
use MODX\Revolution\Processors\Source\GetList as SourceList;
use MODX\Revolution\Processors\Source\Update as UpdateSource;
use MODX\Revolution\Processors\Source\Type\GetList as GetSourceTypes;
use MODX\Revolution\Sources\modMediaSource;
use R2MediaSource\Client\CredentialResolver;
use R2MediaSource\Client\Credentials;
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
$ok(isset($props['account_id'], $props['bucket'], $props['public_url']), 'property sheet has R2 properties');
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

// 8. A token in the media source's own properties, through the processors and
//    the edit page the manager uses. The secret is stored, but never sent back
//    to the browser: the edit page shows a mask, the source list and copies of
//    the source have no secret at all.
require_once MODX_MANAGER_PATH . 'controllers/default/source/update.class.php';
$source->setProperties(['public_url' => 'https://media.example.com'], true);
$source->save();
$modx->setOption(CredentialResolver::SETTING_ACCESS_KEY_ID, 'FAKE-KEY-ID');
$modx->setOption(CredentialResolver::SETTING_SECRET_ACCESS_KEY, $secret);
$srcSecret = 'SOURCE-SECRET-' . bin2hex(random_bytes(8));
$newSecret = 'NEW-SOURCE-SECRET-' . bin2hex(random_bytes(8));

/** The edit page's data, as the controller builds it. */
$editPage = static function (int $sid) use ($modx): array {
    $controller = new SourceUpdateManagerController($modx, ['controller' => 'source/update']);
    $controller->setProperties(['id' => (string)$sid]);
    $controller->process(['id' => (string)$sid]);

    return $controller->sourceArray;
};
/** Saves the edit page's property grid, with some values changed, through Source/Update. */
$saveFromEditPage = static function (int $sid, array $values) use ($modx, $editPage): bool {
    $page = $editPage($sid);
    $rows = [];
    // As the grid's encode() sends them: its store fields, plus menu and permissions.
    foreach ($page['properties'] as $row) {
        $record = array_combine(['name', 'desc', 'xtype', 'options', 'value', 'lexicon', 'overridden', 'desc_trans'], array_slice($row, 0, 8));
        if (array_key_exists($record['name'], $values)) {
            $record['value'] = $values[$record['name']];
        }
        $rows[] = $record + ['menu' => null, 'permissions' => null];
    }
    $modx->error->reset();   // each manager request starts with a clean error state
    $response = $modx->runProcessor(UpdateSource::class, ['id' => $sid, 'name' => $page['name'], 'properties' => json_encode($rows)]);
    if ($response->isError()) {
        echo '  Source/Update: ' . $response->getMessage() . "\n";
    }

    return !$response->isError();
};
$reload = static function (int $sid) use ($modx): R2MediaSource {
    /** @var R2MediaSource $s */
    $s = $modx->getObject(modMediaSource::class, $sid);
    $s->initialize();

    return $s;
};
$token = static fn (R2MediaSource $s): ?Credentials => (new ReflectionProperty(R2MediaSource::class, 'credentials'))->getValue($s);
$stored = static fn (R2MediaSource $s) => $s->get('properties')['secret_access_key']['value'] ?? null;

$ok(isset($props['access_key_id'], $props['secret_access_key']) && $props['secret_access_key']['value'] === '', 'property sheet has empty token fields');
$ok(!str_starts_with($props['secret_access_key']['desc_trans'] ?? 'r2mediasource.', 'r2mediasource.'), 'token field descriptions translated');

$ok($saveFromEditPage($id, ['access_key_id' => 'SOURCE-KEY-ID', 'secret_access_key' => $srcSecret]), 'token saved through the edit page and Source/Update');
$s = $reload($id);
$ok($s->initialize() === true && $token($s)?->accessKeyId === 'SOURCE-KEY-ID' && $token($s)->secretAccessKey() === $srcSecret && $token($s)->origin === Credentials::SOURCE_PROPERTIES, 'source token used ahead of the system settings');
$ok($stored($s) === $srcSecret, 'secret stored with the source');

$page = $editPage($id);
$pageValues = array_column($page['properties'], 4, 0);
$ok(($pageValues['secret_access_key'] ?? null) === R2MediaSource::SECRET_MASK && ($pageValues['access_key_id'] ?? null) === 'SOURCE-KEY-ID', 'edit page shows the key ID, and the secret only as ' . R2MediaSource::SECRET_MASK);
$ok(!str_contains(json_encode($page), $srcSecret), 'secret not in the edit page data');
$modx->error->reset();
$list = $modx->runProcessor(SourceList::class, ['limit' => 0])->getResponse();
$ok(str_contains($list, 'SOURCE-KEY-ID') && !str_contains($list, $srcSecret), 'secret not in the media source list (source_view)');
$ok(!in_array($srcSecret, $s->getPropertyList(), true), 'secret not in getPropertyList (used by core and other extras)');

$ok($saveFromEditPage($id, []) && $stored($reload($id)) === $srcSecret, 'saving the edit page unchanged keeps the stored secret');
$ok($saveFromEditPage($id, ['max_rename_objects' => '500']) && $stored($reload($id)) === $srcSecret, 'saving after other changes keeps it too');
$ok($saveFromEditPage($id, ['secret_access_key' => $newSecret]) && $token($reload($id))?->secretAccessKey() === $newSecret, 'typing a new secret replaces it');

$ok($saveFromEditPage($id, ['secret_access_key' => '']), 'secret cleared');
$s = $reload($id);
$ok($s->initialize() === false && isset($s->getErrors()['secret_access_key']) && $stored($s) === null, 'key ID without a secret: refused, error on the secret field');

$ok($saveFromEditPage($id, ['access_key_id' => '']), 'key ID cleared too');
$s = $reload($id);
$ok($s->initialize() === true && $token($s)?->origin === Credentials::SOURCE_SETTINGS && $token($s)->accessKeyId === 'FAKE-KEY-ID', 'no source token: the system settings are used');

$ok($saveFromEditPage($id, ['secret_access_key' => $srcSecret]), 'secret without a key ID saved');
$s = $reload($id);
$ok($s->initialize() === false && isset($s->getErrors()['access_key_id']), 'secret without a key ID: refused, never falls back to the settings');

$ok($saveFromEditPage($id, ['access_key_id' => 'SOURCE-KEY-ID', 'secret_access_key' => $srcSecret]), 'full source token saved again');
$modx->error->reset();
$response = $modx->runProcessor(DuplicateSource::class, ['id' => $id, 'name' => 'R2 test copy ' . bin2hex(random_bytes(3))]);
$copyId = (int)($response->getObject()['id'] ?? 0);
$created[] = $copyId;
$copy = $copyId ? $reload($copyId) : null;
$ok($copy !== null && ($copy->getPropertyList()['access_key_id'] ?? '') === 'SOURCE-KEY-ID' && in_array($stored($copy), [null, ''], true), 'Source/Duplicate copies the key ID but not the secret' . ($response->isError() ? ': ' . $response->getMessage() : ''));
$ok($copy !== null && $copy->initialize() === false && isset($copy->getErrors()['secret_access_key']), 'the copy asks for the secret instead of using another token');
$ok($stored($reload($id)) === $srcSecret, 'original keeps its secret');

// 9. Switching a source to a private bucket on the edit page: public_url
//    emptied, bucket_access private, through the same processor.
$ok($saveFromEditPage($id, ['bucket_access' => 'private', 'public_url' => '']), 'switched to private through the edit page');
$s = $reload($id);
$ok($s->initialize() === true && $s->getConfig()?->private === true && $s->getConfig()->publicUrl === '', 'source is private, the emptied public URL stays empty' . json_encode($s->getErrors()));
$ok(str_contains((string)$s->getObjectUrl('a.jpg'), 'X-Amz-Signature='), 'manager request gets a signed URL');
$ok(($props9 = $s->getProperties()) && ($props9['bucket_access']['value'] ?? '') === 'private' && !str_starts_with($props9['bucket_access']['desc_trans'] ?? 'r2mediasource.', 'r2mediasource.'), 'bucket_access shown with a translated description');
$ok($saveFromEditPage($id, ['bucket_access' => 'public', 'public_url' => 'https://media.example.com']) && $reload($id)->getConfig()?->private === false, 'switched back to public');

$log = is_file($logFile) ? (string)file_get_contents($logFile, false, null, $logStart) : '';
$ok(str_contains($log, 'is misconfigured: public_url'), 'misconfiguration logged with field name');
$ok(!str_contains($log, $secret) && !str_contains($log, $srcSecret) && !str_contains($log, $newSecret), 'secrets never written to the error log');
$ok(!preg_match('/Undefined|Deprecated|PHP Warning|Notice/i', $log), 'no PHP warnings or deprecations logged');
if ($log !== '') {
    echo "--- new error.log entries ---\n" . $log . "-----------------------------\n";
}

echo $fail ? "\n{$fail} FAILED\n" : "\nALL PASSED\n";
exit($fail ? 1 : 0);
