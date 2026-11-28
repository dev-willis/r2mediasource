<?php
/**
 * Read-only browsing against an in-process fake of R2's S3 API (tests/lib/FakeR2.php),
 * through the media source methods the manager's processors call. Checks
 * results, escaping, the exact requests made, and that nothing is ever written.
 *
 * Usage (inside DDEV): php tests/browse.test.php
 */

use League\Flysystem\FilesystemException;
use MODX\Revolution\modUser;
use MODX\Revolution\modX;
use MODX\Revolution\Sources\modMediaSource;
use R2MediaSource\Client\CredentialResolver;
use R2MediaSource\Client\Credentials;
use R2MediaSource\Sources\R2MediaSource;
use R2MediaSource\Tests\FakeR2;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__) . '/';
require_once $root . 'core/config/config.inc.php';
require_once MODX_CORE_PATH . 'vendor/autoload.php';
require_once __DIR__ . '/lib/FakeR2.php';

$_SESSION = [];
$modx = new modX();
$modx->initialize('mgr');
$modx->getService('error', 'error.modError');
$modx->setLogTarget(['target' => 'FILE', 'options' => ['filename' => 'error.log']]);
$admin = $modx->getObject(modUser::class, ['username' => 'admin']);
$admin->addSessionContext('mgr');
$modx->user = $admin;
$modx->lexicon->load('file');

$logFile = MODX_CORE_PATH . 'cache/logs/error.log';
$logStart = is_file($logFile) ? filesize($logFile) : 0;

$fail = 0;
$ok = static function (bool $cond, string $msg) use (&$fail): void {
    echo ($cond ? 'PASS ' : 'FAIL ') . $msg . "\n";
    if (!$cond) {
        $fail++;
    }
};

$account = str_repeat('0123456789abcdef', 2);
$secret = 'FAKE-SECRET-' . bin2hex(random_bytes(8));
$fake = (new FakeR2("{$account}.r2.cloudflarestorage.com", 'test-bucket'))
    ->put('site/.DS_Store')
    ->put('site/index.html', '<h1>hi</h1>', 'text/html')
    ->put('site/notes/a&b.txt', 'hello & goodbye', 'text/plain')
    ->put('site/notes/huge.mp4', '', 'video/mp4', 20 * 1024 * 1024)
    ->put('site/photos/', '')                                   // folder marker object
    ->put('site/photos/b.jpg', 'jpg', 'image/jpeg', 2048, 1767312000)
    ->put('site/photos/a.PNG', 'png', 'image/png', 1024)
    ->put('site/photos/my file #1.jpg', 'jpg', 'image/jpeg')
    ->put("site/photos/x');alert(1);('.jpg", 'evil')            // breaks out of core's onclick JS
    ->put('site/photos/<img src=x onerror=alert(1)>.png', 'evil')
    ->put('site/Zebra/z.txt', 'z', 'text/plain')
    ->put('siteX/neighbour.txt', 'not ours')                    // shares the prefix's first letters
    ->put('other/secret.txt', 'not ours')
    ->failUnder('site/forbidden/', 403)
    ->put('site/forbidden/x.txt');

$source = $modx->newObject(R2MediaSource::class);
$source->set('name', 'R2 browse test ' . bin2hex(random_bytes(3)));
$source->set('class_key', R2MediaSource::class);
$source->setProperties([
    'account_id' => $account,
    'bucket' => 'test-bucket',
    'prefix' => 'site',
    'public_url' => 'https://media.example.com',
], true);
// In memory only: the site's real settings are not touched.
$modx->setOption(CredentialResolver::SETTING_ACCESS_KEY_ID, 'FAKEKEYID');
$modx->setOption(CredentialResolver::SETTING_SECRET_ACCESS_KEY, $secret);
$source->save();
$sourceId = (int)$source->get('id');
register_shutdown_function(static function () use ($modx, $sourceId): void {
    $modx->getObject(modMediaSource::class, $sourceId)?->remove();
});

/** A fresh instance, the way a processor gets one. */
$fresh = static function () use ($modx, $sourceId, $fake): R2MediaSource {
    /** @var R2MediaSource $s */
    $s = $modx->getObject(modMediaSource::class, $sourceId);
    $s->setHttpHandler($fake);
    $s->initialize();
    $fake->reset();

    return $s;
};

// --- URLs: no client, no requests ------------------------------------------------
$s = $fresh();
$ok($s->getObjectUrl('photos/my file #1.jpg') === 'https://media.example.com/site/photos/my%20file%20%231.jpg', 'object URL percent-encodes each segment');
$ok($s->prepareOutputUrl('/photos/b.jpg') === 'https://media.example.com/site/photos/b.jpg', 'TV output URL from stored value');
$ok($s->prepareOutputUrl('../../etc/passwd') === '', 'TV output of a traversal value is empty, not passed through');
$ok($s->prepareOutputUrl('https://cdn.example.org/x.jpg') === 'https://cdn.example.org/x.jpg', 'absolute TV values kept');
$ok($s->getBaseUrl() === 'https://media.example.com/site/', 'base URL includes prefix');
$ok($fake->requests === [], 'initialize and URL building make no requests');

// --- Tree --------------------------------------------------------------------------
$s = $fresh();
$tree = $s->getContainerList('/');
$texts = array_column($tree, 'text');
$ok($texts === ['forbidden', 'notes', 'photos', 'Zebra', 'index.html'], 'root tree: folders then files, case-insensitive, skipFiles hidden: ' . json_encode($texts));
// 6 entries at the root (5 shown + .DS_Store) in pages of 2.
$ok($fake->log() === ['LIST site/', 'LIST site/', 'LIST site/'], 'root tree = 3 paged ListObjectsV2 calls, no HEAD: ' . json_encode($fake->log()));
$ok(!str_contains(json_encode($tree), 'siteX') && !str_contains(json_encode($tree), 'secret'), 'nothing outside the prefix is listed');
$index = array_values(array_filter($tree, static fn ($n) => $n['text'] === 'index.html'))[0] ?? [];
$ok(($index['urlExternal'] ?? '') === 'https://media.example.com/site/index.html', 'file node has public URL');
$menuHandlers = array_column($index['menu']['items'] ?? [], 'handler');
$ok($menuHandlers === ['this.copyRelativePath', 'this.openFile', 'this.downloadFile'], 'file menu offers read actions only: ' . json_encode($menuHandlers));
$ok(array_column($tree[0]['menu']['items'], 'handler') === ['this.refreshActiveNode', 'this.copyRelativePath'], 'folder menu offers read actions only');

$s = $fresh();
$level = $modx->setLogLevel(modX::LOG_LEVEL_WARN);
$tree = $s->getContainerList('photos/');
$modx->setLogLevel($level);
$names = array_column($tree, 'path');
$ok($names === ['photos/a.PNG', 'photos/b.jpg', 'photos/my file #1.jpg'], 'photos: marker object skipped, unsafe names hidden: ' . json_encode($names));
$ok(str_contains($tree[0]['qtip'] ?? '', 'src="https://media.example.com/site/photos/a.PNG"'), 'image tooltip uses public URL');
$s = $fresh();
$notes = $s->getContainerList('notes');
$ok(($notes[0]['text'] ?? '') === 'a&amp;b.txt', 'tree text is HTML-escaped: ' . ($notes[0]['text'] ?? '-'));

// --- Grid --------------------------------------------------------------------------
$s = $fresh();
$grid = $s->getObjectsInContainer('photos');
$b = array_values(array_filter($grid, static fn ($r) => $r['name'] === 'b.jpg'))[0] ?? [];
$ok(count($grid) === 3 && ($b['size'] ?? 0) === 2048 && ($b['lastmod'] ?? 0) === 1767312000, 'grid rows carry size and date from the listing');
$ok(($b['thumb'] ?? '') === 'https://media.example.com/site/photos/b.jpg' && ($b['url'] ?? '') === 'photos/b.jpg', 'grid thumb is public URL, url is the relative path');
$ok($fake->count('HEAD') === 0 && $fake->count('LIST') === 3, 'grid: listing pages only, no HEAD per file: ' . json_encode($fake->log()));
$ok($s->getFilesystem()->fileExists('photos/b.jpg') && $fake->count('HEAD') === 0, 'fileExists after a listing needs no request');

// --- Listing limit: exactly at the limit is complete; one more is truncated ------------
// Files plus one folder: MAX-1 files = exactly MAX entries; MAX files = one too many.
foreach ([R2MediaSource::MAX_LIST_ENTRIES - 1 => false, R2MediaSource::MAX_LIST_ENTRIES => true] as $n => $expectTruncated) {
    $big = new FakeR2("{$account}.r2.cloudflarestorage.com", 'test-bucket', 1000);
    for ($i = 0; $i < $n; $i++) {
        $big->put(sprintf('site/big/f%05d.txt', $i));
    }
    $big->put('site/big/zzz-after-limit/x.txt'); // a folder sorting after every file
    $s = $modx->getObject(modMediaSource::class, $sourceId);
    $s->setHttpHandler($big);
    $s->initialize();
    $level = $modx->setLogLevel(modX::LOG_LEVEL_WARN);
    $before = is_file($logFile) ? filesize($logFile) : 0;
    $rows = $s->getContainerList('big');
    $modx->setLogLevel($level);
    clearstatcache();
    $warned = str_contains((string)file_get_contents($logFile, false, null, $before), 'only the first');
    $pages = $big->count('LIST');
    $ok($expectTruncated
        ? (count($rows) === R2MediaSource::MAX_LIST_ENTRIES && $warned && $pages === 6)
        : (count($rows) === $n + 1 && !$warned && $pages === 5),
        "{$n} files + 1 folder: " . count($rows) . " shown, {$pages} pages, " . ($warned ? 'truncation logged' : 'not truncated'));
}

// --- Reading -----------------------------------------------------------------------
$s = $fresh();
$data = $s->getObjectContents('notes/a&b.txt');
$ok(($data['content'] ?? '') === 'hello & goodbye' && ($data['mime'] ?? '') === 'text/plain' && ($data['size'] ?? 0) === 15, 'file contents and metadata');
$ok($fake->log() === ['HEAD notes/a&b.txt', 'GET notes/a&b.txt'] || $fake->log() === ['HEAD site/notes/a&b.txt', 'GET site/notes/a&b.txt'], 'read = one HEAD + one GET: ' . json_encode($fake->log()));

$s = $fresh();
$data = $s->getObjectContents('notes/huge.mp4');
$ok($data === [] && isset($s->getErrors()['file']) && $fake->count('GET') === 0, 'files over the read limit are refused before downloading');

$s = $fresh();
$meta = $s->getMetaData('photos/b.jpg');
$ok(($meta['size'] ?? 0) === 2048 && ($meta['mimetype'] ?? '') === 'image/jpeg' && $fake->count('HEAD') === 1, 'metadata = one HEAD');

$s = $fresh();
$ok($s->getObjectContents('notes/missing.txt') === [] && ($s->getErrors()['file'] ?? '') === $modx->lexicon('file_err_nf'), 'missing file reports not found');

// --- Malformed paths: refused before any request -----------------------------------
foreach (['../other', 'photos/../../other', "photos\\..\\x", "photos/\0x", "photos/\u{202E}gnp.js"] as $bad) {
    $s = $fresh();
    $r1 = $s->getContainerList($bad);
    $r2 = $s->getObjectContents($bad . '/secret.txt');
    $ok($r1 === [] && $r2 === [] && $s->hasErrors() && $fake->requests === [], 'refused without requests: ' . json_encode($bad));
}

// --- Errors ------------------------------------------------------------------------
$s = $fresh();
$ok($s->getContainerList('forbidden') === [] && isset($s->getErrors()['path']), 'R2 error becomes a manager error');

// --- Writes are refused everywhere ---------------------------------------------------
$s = $fresh();
$refused = [
    $s->createContainer('new', '/'),
    $s->removeContainer('photos'),
    $s->renameContainer('photos', 'pics'),
    $s->createObject('/', 'x.txt', 'x'),
    $s->updateObject('index.html', 'x'),
    $s->removeObject('index.html'),
    $s->renameObject('index.html', 'y.html'),
    $s->moveObject('index.html', 'photos/'),
    $s->uploadObjectsToContainer('/', [['name' => 'x.txt', 'tmp_name' => __FILE__, 'error' => 0]]),
    $s->setVisibility('index.html', 'private'),
];
$ok(array_unique($refused, SORT_REGULAR) === [false], 'all media source write operations refused');
$thrown = 0;
foreach ([
    static fn ($fs) => $fs->write('x.txt', 'x'),
    static fn ($fs) => $fs->delete('index.html'),
    static fn ($fs) => $fs->createDirectory('new'),
    static fn ($fs) => $fs->deleteDirectory('photos'),
    static fn ($fs) => $fs->move('index.html', 'y.html'),
    static fn ($fs) => $fs->copy('index.html', 'y.html'),
    static fn ($fs) => $fs->setVisibility('index.html', 'private'),
] as $op) {
    try {
        $op($s->getFilesystem());
    } catch (FilesystemException) {
        $thrown++;
    }
}
$ok($thrown === 7 && $fake->requests === [], 'Flysystem writes (used directly by core processors) refused, no requests');
$ok($s->getFilesystem()->visibility('index.html') === 'public' && $fake->requests === [], 'visibility answered without an ACL request');

// --- Every request was a well-formed, signed, ACL-free read -------------------------
$s = $fresh();
$s->getContainerList('');
$s->getObjectContents('index.html');
$all = $fake->requests;
$okRequests = $all !== [];
foreach ($all as $r) {
    $auth = $r->getHeaderLine('Authorization');
    $okRequests = $okRequests
        && in_array($r->getMethod(), ['GET', 'HEAD'], true)
        && $r->getUri()->getHost() === "{$account}.r2.cloudflarestorage.com"
        && str_starts_with($r->getUri()->getPath(), '/test-bucket')
        && str_contains($auth, 'AWS4-HMAC-SHA256 Credential=FAKEKEYID/') && str_contains($auth, '/auto/s3/aws4_request')
        && !str_contains($r->getUri()->getQuery(), 'acl')
        && !$r->hasHeader('x-amz-acl')
        && !str_contains((string)$r->getUri(), $secret);
}
$ok($okRequests, 'requests: GET/HEAD only, path-style on the account endpoint, SigV4 region "auto", no ACL');

// --- Credentials ---------------------------------------------------------------------
$modx->setOption(CredentialResolver::SETTING_SECRET_ACCESS_KEY, 'has a space');
$s = $modx->getObject(modMediaSource::class, $sourceId);
$s->setHttpHandler($fake);
$fake->reset();
$ok($s->initialize() === false && isset($s->getErrors()['credentials']), 'unusable secret: initialize fails with a credentials error');
$ok($s->getObjectUrl('photos/b.jpg') === 'https://media.example.com/site/photos/b.jpg' && $fake->requests === [], 'URLs still work without credentials (front end)');

$tmp = sys_get_temp_dir() . '/r2ms-' . bin2hex(random_bytes(4)) . '.php';
file_put_contents($tmp, '<?php return [' . $sourceId . " => ['access_key_id' => 'FILEKEY', 'secret_access_key' => 'FILESECRET']];");
$env = static fn (array $vars) => static fn (string $n) => $vars[$n] ?? false;
$settings = static fn (array $vars) => static fn (string $key) => $vars[$key] ?? '';
$props = $settings([CredentialResolver::SETTING_ACCESS_KEY_ID => 'SETKEY', CredentialResolver::SETTING_SECRET_ACCESS_KEY => 'SETSECRET']);
$both = $env(['R2_ACCESS_KEY_ID' => 'ENVKEY', 'R2_SECRET_ACCESS_KEY' => 'ENVSECRET']);
$ok((new CredentialResolver($tmp, $both))->resolve($sourceId, $props)?->accessKeyId === 'FILEKEY', 'config file entry wins');
$ok((new CredentialResolver($tmp, $both))->resolve($sourceId + 1, $props)?->accessKeyId === 'ENVKEY', 'then environment');
$ok((new CredentialResolver('/nonexistent', $env(['R2_ACCESS_KEY_ID' => 'ENVKEY'])))->resolve(1, $props)?->accessKeyId === 'SETKEY', 'half-set environment ignored, then settings (never mixed)');
$ok((new CredentialResolver('/nonexistent', $env([])))->resolve(1, $settings([CredentialResolver::SETTING_ACCESS_KEY_ID => 'K', CredentialResolver::SETTING_SECRET_ACCESS_KEY => "bad secret\n"])) === null, 'secrets with spaces are rejected');
$ok((new CredentialResolver('/nonexistent', $env([])))->resolve(1, $settings([])) === null, 'empty settings: no token');
$creds = new Credentials('K', 'TOPSECRET', 'test');
$ok(!str_contains(print_r($creds, true), 'TOPSECRET') && !str_contains(var_export((array)$creds, true) === '' ? '' : print_r($creds, true), 'TOPSECRET'), 'secret hidden from print_r/var_dump');
unlink($tmp);

// --- Log ----------------------------------------------------------------------------
$log = is_file($logFile) ? (string)file_get_contents($logFile, false, null, $logStart) : '';
$ok(str_contains($log, 'hid 2 item(s) in "photos/"'), 'unsafe names counted in the log');
$ok(str_contains($log, 'could not list "forbidden": ListObjectsV2, AccessDenied, HTTP 403, request fake-403'), 'R2 errors logged as code, status and request ID');
$ok(!str_contains($log, $secret) && !str_contains($log, 'alert(1)') && !str_contains($log, 'r2.cloudflarestorage.com'), 'log has no secret, no untrusted names, no request URLs');
$ok(!preg_match('/Undefined|Deprecated|Warning: |Notice/i', $log), 'no PHP warnings or deprecations');
if ($log !== '') {
    echo "--- new error.log entries ---\n{$log}-----------------------------\n";
}

echo $fail ? "\n{$fail} FAILED\n" : "\nALL PASSED\n";
exit($fail ? 1 : 0);
