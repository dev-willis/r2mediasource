<?php
/**
 * Writes against an in-process fake of R2's S3 API (tests/lib/FakeR2.php),
 * through the media source methods the manager's processors call: folders,
 * files, uploads, renames, moves (also to a local file source), deletes,
 * folder limits, rollback, a second R2 source on its own bucket (moves
 * between buckets, a token per source), and the exact requests made.
 *
 * Usage (inside DDEV): php tests/write.test.php
 */

use League\Flysystem\FilesystemException;
use MODX\Revolution\modManagerLog;
use MODX\Revolution\modUser;
use MODX\Revolution\modX;
use MODX\Revolution\Sources\modFileMediaSource;
use MODX\Revolution\Sources\modMediaSource;
use Psr\Http\Message\RequestInterface;
use R2MediaSource\Client\CredentialResolver;
use R2MediaSource\Client\Credentials;
use R2MediaSource\Flysystem\R2Adapter;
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
$modx->lexicon->load('file', 'source');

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
$fake = (new FakeR2("{$account}.r2.cloudflarestorage.com", 'test-bucket', 1000))
    ->put('site/photos/', '')
    ->put('site/photos/a.jpg', 'A', 'image/jpeg')
    ->put('site/photos/b.png', 'B', 'image/png')
    ->put('site/photos/sub/c.gif', 'C', 'image/gif')
    ->put('site/docs/readme.txt', 'read me', 'text/plain')
    ->put('site/evil.php', '<?php echo 1;', 'text/plain')     // written by another tool
    ->put('siteX/keep.txt', 'not ours');

$modx->setOption(CredentialResolver::SETTING_ACCESS_KEY_ID, 'FAKEKEYID');
$modx->setOption(CredentialResolver::SETTING_SECRET_ACCESS_KEY, $secret);
$modx->setOption('upload_maxsize', 1048576);
$modx->setOption('upload_file_exists', true);
$modx->setOption('upload_translit', false);

$source = $modx->newObject(R2MediaSource::class);
$source->set('name', 'R2 write test ' . bin2hex(random_bytes(3)));
$source->set('class_key', R2MediaSource::class);
$source->setProperties([
    'account_id' => $account,
    'bucket' => 'test-bucket',
    'prefix' => 'site',
    'public_url' => 'https://media.example.com',
    'listing_cache_ttl' => 0, // request counts below; the cache has its own checks
], true);
$source->save();
$sourceId = (int)$source->get('id');

// A local file source, for moves out of R2.
$localDir = sys_get_temp_dir() . '/r2ms-local-' . bin2hex(random_bytes(4)) . '/';
mkdir($localDir);
$local = $modx->newObject(modFileMediaSource::class);
$local->set('name', 'R2 write test local ' . bin2hex(random_bytes(3)));
$local->set('class_key', modFileMediaSource::class);
$local->setProperties(['basePath' => $localDir, 'basePathRelative' => false, 'baseUrl' => 'local/', 'baseUrlRelative' => true], true);
$local->save();
$localId = (int)$local->get('id');

$tmpFiles = [];
register_shutdown_function(static function () use ($modx, $sourceId, $localId, $localDir, &$tmpFiles): void {
    $modx->getObject(modMediaSource::class, $sourceId)?->remove();
    $modx->getObject(modMediaSource::class, $localId)?->remove();
    foreach ($tmpFiles as $f) {
        @unlink($f);
    }
    foreach (glob($localDir . '*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($localDir);
});

/** A fresh instance, the way a processor gets one. */
$fresh = static function (array $props = []) use ($modx, $sourceId, $fake): R2MediaSource {
    /** @var R2MediaSource $s */
    $s = $modx->getObject(modMediaSource::class, $sourceId);
    if ($props) {
        $s->setProperties($props, true);
    }
    $s->setHttpHandler($fake);
    $s->initialize();
    $fake->reset();
    $fake->failWhen(null);

    return $s;
};
$errors = static fn (modMediaSource $s): string => json_encode($s->getErrors());
$upload = static function (string $name, string $body, string $clientType = 'text/html') use (&$tmpFiles): array {
    $tmp = tempnam(sys_get_temp_dir(), 'r2up');
    file_put_contents($tmp, $body);
    $tmpFiles[] = $tmp;

    return ['name' => $name, 'type' => $clientType, 'tmp_name' => $tmp, 'error' => 0, 'size' => strlen($body)];
};
$logCount = static fn (string $action) => $modx->getCount(modManagerLog::class, ['action' => $action]);

// --- Folders -------------------------------------------------------------------------
$s = $fresh();
$before = $logCount('directory_create');
$ok($s->createContainer('new', '/') === true, 'create folder' . $errors($s));
$ok($fake->object('site/new/') !== null && $fake->log() === ['LIST site/new/', 'PUT site/new/'], 'folder = one existence check + one marker PUT: ' . json_encode($fake->log()));
$ok($logCount('directory_create') === $before + 1, 'folder creation is in the manager log');

$s = $fresh();
$ok($s->createContainer('photos', '') === false && str_contains($errors($s), $modx->lexicon('file_folder_err_ae')) && $fake->count('PUT') === 0, 'existing folder refused');

$s = $fresh();
$ok($s->createContainer('a/b', 'docs') === true && $fake->object('site/docs/a/b/') !== null, 'nested folders in one go');

foreach (['..', '.', '', '  ', "x'y", 'x"y', '<b>', 'a\\b', "x\ty", 'x`y'] as $bad) {
    $s = $fresh();
    $ok($s->createContainer($bad, '/') === false && $s->hasErrors() && $fake->requests === [], 'bad folder name refused without requests: ' . json_encode($bad));
}
$s = $fresh();
$ok($s->createContainer('x', '../other') === false && $fake->requests === [], 'parent outside the source refused');

// --- Files ---------------------------------------------------------------------------
$s = $fresh();
$ok($s->createObject('docs', 'note.txt', 'hello') === 'docs%2Fnote.txt', 'create file returns its encoded path' . $errors($s));
$note = $fake->object('site/docs/note.txt');
$ok($note['body'] === 'hello' && $note['type'] === 'text/plain' && $note['disposition'] === null, 'stored with Content-Type from the name, no disposition');
$ok($fake->log() === ['HEAD site/docs/note.txt', 'PUT site/docs/note.txt'], 'create = HEAD (exists check) + PUT: ' . json_encode($fake->log()));

$s = $fresh();
$ok($s->createObject('docs', 'page.html', '<script>x</script>') !== false, 'create html file');
$page = $fake->object('site/docs/page.html');
$ok($page['type'] === 'text/html' && $page['disposition'] === 'attachment', 'html stored as attachment (attachment_extensions)');

$s = $fresh();
$ok($s->createObject('docs', 'note.txt', 'again') === false && $fake->object('site/docs/note.txt')['body'] === 'hello', 'existing file not overwritten (upload_file_exists)');

foreach (['x.php', 'x.phtml', 'noext'] as $bad) {
    $s = $fresh();
    $ok($s->createObject('docs', $bad, 'x') === false && $fake->requests === [], "extension not in upload_files refused: {$bad}");
}
$s = $fresh();
$ok($s->createObject('docs', 'sub/x.txt', 'x') === false && $fake->requests === [], 'file name with a slash refused');

$s = $fresh();
$ok($s->updateObject('docs/note.txt', 'bye') === 'docs%2Fnote.txt' && $fake->object('site/docs/note.txt')['body'] === 'bye', 'update file');
$s = $fresh();
$ok($s->updateObject('docs/missing.txt', 'x') === false && $fake->count('PUT') === 0 && str_contains($errors($s), $modx->lexicon('file_err_nf')), 'update of a missing file refused');

// --- Rename --------------------------------------------------------------------------
$s = $fresh();
$ok($s->renameObject('docs/note.txt', 'renamed.txt') === true, 'rename file' . $errors($s));
$ok($fake->object('site/docs/note.txt') === null && $fake->object('site/docs/renamed.txt')['body'] === 'bye', 'renamed: new key, old key gone');
$copy = array_values(array_filter($fake->requests, static fn (RequestInterface $r) => $r->hasHeader('x-amz-copy-source')))[0];
$ok(!$copy->hasHeader('x-amz-metadata-directive'), 'same extension: stored headers copied unchanged');

$s = $fresh();
$ok($s->renameObject('docs/renamed.txt', 'renamed.svg') === true, 'rename to another extension');
$svg = $fake->object('site/docs/renamed.svg');
$ok($svg['type'] === 'image/svg+xml' && $svg['disposition'] === 'attachment', 'new extension: Content-Type and disposition set for the new name');

$s = $fresh();
$ok($s->renameObject('docs/renamed.svg', 'page.html') === false && $fake->count('COPY') === 0, 'rename onto an existing file refused');
$s = $fresh();
$ok($s->renameObject('docs/renamed.svg', 'x.php') === false && $fake->requests === [], 'rename to a refused extension');
$s = $fresh();
$ok($s->renameObject('docs/renamed.svg', '../../x.svg') === false && $fake->requests === [], 'rename out of the folder refused');

// --- Uploads -------------------------------------------------------------------------
$s = $fresh();
$before = $logCount('file_upload');
$jpeg = "\xFF\xD8\xFF\xE0JPEGDATA";
$ok($s->uploadObjectsToContainer('photos', [$upload('up.jpg', $jpeg, 'text/html')]) === true, 'upload' . $errors($s));
$up = $fake->object('site/photos/up.jpg');
$ok($up['body'] === $jpeg && $up['type'] === 'image/jpeg', 'uploaded; Content-Type from the name, not the browser');
$ok($logCount('file_upload') === $before + 1, 'upload is in the manager log');

$s = $fresh();
$ok($s->uploadObjectsToContainer('photos', [$upload('up.jpg', "\xFF\xD8\xFF\xE0OTHER")]) === false && $fake->object('site/photos/up.jpg')['body'] === $jpeg, 'upload does not overwrite');

$s = $fresh();
$r = $s->uploadObjectsToContainer('/', [$upload('shell.php', '<?php'), $upload('ok.txt', 'fine'), $upload("x'.txt", 'x')]);
$ok($r === false && $fake->object('site/shell.php') === null && $fake->object("site/x'.txt") === null && $fake->object('site/ok.txt') !== null, 'bad files in a batch are refused, good ones uploaded');

$modx->setOption('upload_maxsize', 4);
$s = $fresh();
$ok($s->uploadObjectsToContainer('/', [$upload('big.txt', 'too big')]) === false && $fake->count('PUT') === 0, 'upload_maxsize enforced');
$modx->setOption('upload_maxsize', 1048576);
$limitedSource = static function () use ($modx, $s, $fake): R2MediaSource {
    $l = $modx->newObject(R2MediaSource::class);
    $l->fromArray($s->toArray('', true), '', true);
    $l->setProperties(['upload_max_mb' => '0.00001'] + array_map(static fn ($p) => is_array($p) ? ($p['value'] ?? '') : $p, $s->getProperties()));
    $l->setHttpHandler($fake);
    $l->initialize();

    return $l;
};
$fake->reset();
$limited = $limitedSource();
$ok($limited->uploadObjectsToContainer('/', [$upload('eleven.txt', 'eleven char')]) === false && $fake->count('PUT') === 0 && str_contains($errors($limited), '10'), 'upload_max_mb below upload_maxsize: enforced (10 bytes)' . $errors($limited));
$limited = $limitedSource();
$ok($limited->uploadObjectsToContainer('/', [$upload('ten.txt', 'ten chars!')]) === true, 'upload_max_mb: a file at the limit is accepted' . $errors($limited));
$modx->setOption('upload_maxsize', 4);
$limited = $limitedSource();
$ok($limited->uploadObjectsToContainer('/', [$upload('nine.txt', 'nine char')]) === true, 'upload_max_mb above upload_maxsize: it replaces the site setting for this source' . $errors($limited));
$modx->setOption('upload_maxsize', 1048576);

$s = $fresh();
$ok($s->uploadObjectsToContainer('../escape', [$upload('x.txt', 'x')]) === false && $fake->requests === [], 'upload outside the source refused');

$modx->setOption('upload_translit', true);
$s = $fresh();
$s->uploadObjectsToContainer('docs', [$upload('Mein Bild.TXT', 'x')]);
$ok($fake->keys('site/docs/mein') !== [] || $fake->keys('site/docs/Mein') !== [], 'upload_translit applied: ' . json_encode($fake->keys('site/docs/')));
$modx->setOption('upload_translit', false);

// --- Move files ----------------------------------------------------------------------
$s = $fresh();
$ok($s->moveObject('ok.txt', 'docs/') === true && $fake->object('site/docs/ok.txt') !== null && $fake->object('site/ok.txt') === null, 'drag a file onto a folder' . $errors($s));
$s = $fresh();
$ok($s->moveObject('docs/ok.txt', 'photos/a.jpg', 'above') === true && $fake->object('site/photos/ok.txt') !== null, 'drop next to a file: moved into that file\'s folder');
$s = $fresh();
$ok($s->moveObject('photos/ok.txt', 'photos/') === true && $fake->requests === [], 'drop on its own folder: nothing to do');

// --- Folder rename and move ----------------------------------------------------------
$photos = $fake->keys('site/photos/');
$s = $fresh();
$ok($s->renameContainer('photos', 'pics') === true, 'rename folder' . $errors($s));
$moved = $fake->keys('site/pics/');
$ok($fake->keys('site/photos/') === [] && count($moved) === count($photos) && in_array('site/pics/', $moved, true) && in_array('site/pics/sub/c.gif', $moved, true), 'every object, marker and subfolders included, moved');
$ok($fake->object('site/pics/b.png')['type'] === 'image/png', 'stored headers kept');
$ok($fake->count('COPY') === count($photos) && $fake->count('DELETEMANY') === 1, 'one COPY per object, one batched delete');

$s = $fresh();
$ok($s->renameContainer('pics', 'docs') === false && $fake->count('COPY') === 0, 'rename onto an existing folder refused');

$s = $fresh();
$ok($s->moveObject('pics/', 'docs/') === true && $fake->object('site/docs/pics/a.jpg') !== null && $fake->keys('site/pics/') === [], 'drag a folder into another' . $errors($s));
$s = $fresh();
$ok($s->moveObject('docs/', 'docs/pics/') === false && $fake->count('COPY') === 0 && str_contains($errors($s), $modx->lexicon('r2mediasource.err_into_itself')), 'folder into itself refused');

// Limit: refused before anything changes.
$s = $fresh(['max_rename_objects' => 3]);
$ok($s->renameContainer('docs', 'documents') === false && $fake->count('COPY') === 0 && str_contains($errors($s), '3'), 'folder over max_rename_objects: rename refused, nothing copied');
$s = $fresh(['max_rename_objects' => 3]);
$ok($s->removeContainer('docs') === false && $fake->count('DELETEMANY') === 0 && $fake->keys('site/docs/') !== [], 'folder over max_rename_objects: delete refused, nothing deleted');

// Rollback: one copy fails -> copies removed, original untouched.
$docs = $fake->keys('site/docs/');
$s = $fresh();
$fake->failWhen(static fn (RequestInterface $r, string $key) => $r->hasHeader('x-amz-copy-source') && str_ends_with($key, 'readme.txt') ? 500 : null);
$ok($s->renameContainer('docs', 'documents') === false, 'a failed copy fails the rename');
$ok($fake->keys('site/docs/') === $docs && $fake->keys('site/documents/') === [], 'rolled back: original intact, no partial copy left');
$fake->failWhen(null);

// Copies succeed, deleting the originals fails -> both exist, user told.
$s = $fresh();
$fake->failWhen(static fn (RequestInterface $r) => $r->getMethod() === 'POST' ? 500 : null);
$ok($s->renameContainer('docs', 'documents') === false && str_contains($errors($s), $modx->lexicon('r2mediasource.err_partially_moved')), 'failed delete after copying is reported as such');
$ok($fake->keys('site/docs/') === $docs && count($fake->keys('site/documents/')) === count($docs), 'nothing lost: both copies exist');
$fake->failWhen(null);

// --- Delete --------------------------------------------------------------------------
$s = $fresh();
$ok($s->removeObject('docs/page.html') === true && $fake->object('site/docs/page.html') === null, 'delete file');
$s = $fresh();
$ok($s->removeObject('docs/page.html') === false && $fake->count('DELETE') === 0, 'delete of a missing file reports not found');
$s = $fresh();
$ok($s->removeContainer('documents') === true && $fake->keys('site/documents/') === [] && $fake->keys('siteX/') === ['siteX/keep.txt'], 'delete folder with everything in it, nothing outside');
foreach (['/', '', '..', 'docs/../..'] as $bad) {
    $s = $fresh();
    $ok($s->removeContainer($bad) === false && $fake->count('DELETEMANY') === 0, 'root or outside folder never deleted: ' . json_encode($bad));
}

$many = new FakeR2("{$account}.r2.cloudflarestorage.com", 'test-bucket', 1000);
for ($i = 0; $i < 2100; $i++) {
    $many->put(sprintf('site/bulk/f%04d.txt', $i));
}
$s = $modx->getObject(modMediaSource::class, $sourceId);
$s->setProperties(['max_rename_objects' => 5000], true);
$s->setHttpHandler($many);
$s->initialize();
$ok($s->removeContainer('bulk') === true && $many->keys('site/bulk/') === [] && $many->count('DELETEMANY') === 3, '2100 objects deleted in 3 batches of at most 1000');

// --- Move to another media source ----------------------------------------------------
$s = $fresh();
$ok($s->moveObject('evil.php', '/', 'append', $localId) === false && !is_file($localDir . 'evil.php') && $fake->object('site/evil.php') !== null, 'PHP file from the bucket never moved into a local source');
$s = $fresh();
$ok($s->moveObject('docs/readme.txt', '/', 'append', $localId) === true, 'move a file to a local source' . $errors($s));
$ok(is_file($localDir . 'readme.txt') && file_get_contents($localDir . 'readme.txt') === 'read me' && $fake->object('site/docs/readme.txt') === null, 'file arrived locally, removed from R2');
$s = $fresh();
$ok($s->moveObject('docs/', '/', 'append', $localId) === false && $fake->count('COPY') === 0, 'folders are not moved between sources');
$s = $fresh();
$ok($s->moveObject('docs/renamed.svg', '/', 'append', 99999) === false && str_contains($errors($s), $modx->lexicon('permission_denied')), 'unknown destination source refused (no fallback to the default source)');

// --- Two R2 sources, two buckets -------------------------------------------------------
// A second source on its own bucket, without a prefix. Core loads the destination
// of a move by ID, so both fakes sit behind a default handler that routes by bucket.
$otherFake = (new FakeR2("{$account}.r2.cloudflarestorage.com", 'other-bucket', 1000))
    ->put('b-only.txt', 'only in B', 'text/plain')
    ->put('docs/', '');
$router = static fn (RequestInterface $r, array $o = []) => (preg_match('#^/other-bucket(/|$)#', $r->getUri()->getPath()) ? $otherFake : $fake)($r, $o);
R2MediaSource::setDefaultHttpHandler($router);

$other = $modx->newObject(R2MediaSource::class);
$other->set('name', 'R2 write test other ' . bin2hex(random_bytes(3)));
$other->set('class_key', R2MediaSource::class);
$other->setProperties([
    'account_id' => $account,
    'bucket' => 'other-bucket',
    'prefix' => '',
    'public_url' => 'https://other.example.com',
    'listing_cache_ttl' => 0,
], true);
$other->save();
$otherId = (int)$other->get('id');
register_shutdown_function(static fn () => $modx->getObject(modMediaSource::class, $otherId)?->remove());

$freshOther = static function () use ($modx, $otherId, $otherFake): R2MediaSource {
    /** @var R2MediaSource $s */
    $s = $modx->getObject(modMediaSource::class, $otherId);
    $s->initialize();
    $otherFake->reset();
    $otherFake->failWhen(null);

    return $s;
};
/** Fresh instances of both sources, with both request logs cleared. */
$both = static function () use ($fresh, $freshOther, $otherFake): array {
    $b = $freshOther();
    $a = $fresh();
    $otherFake->reset();

    return [$a, $b];
};

[$a, $b] = $both();
$ok($a->createObject('', 'same.txt', 'from A') !== false && $otherFake->requests === [], 'source A writes to its own bucket only' . $errors($a));
$ok($b->createObject('', 'same.txt', 'from B') !== false, 'source B writes the same name to its bucket' . $errors($b));
$ok($fake->object('site/same.txt')['body'] === 'from A' && $otherFake->object('same.txt')['body'] === 'from B' && $fake->object('same.txt') === null, 'same path, separate objects: A under its prefix, B at its bucket root');
$hosts = array_unique(array_map(static fn (RequestInterface $r) => $r->getUri()->getHost() . '|' . explode('/', ltrim($r->getUri()->getPath(), '/'))[0], $otherFake->requests));
$ok($otherFake->requests !== [] && $hosts === ["{$account}.r2.cloudflarestorage.com|other-bucket"], 'source B requests go to the account endpoint, path-style, its own bucket: ' . json_encode(array_values($hosts)));

[$a, $b] = $both();
$ok($a->getObjectUrl('same.txt') === 'https://media.example.com/site/same.txt' && $b->getObjectUrl('same.txt') === 'https://other.example.com/same.txt', 'each source builds URLs from its own public URL and prefix');
$treeB = array_column($b->getContainerList('/'), 'text');
$ok($treeB === ['docs', 'b-only.txt', 'same.txt'] && $fake->requests === [], 'source B lists only its own bucket: ' . json_encode($treeB));

// Moves between the two R2 sources.
[$a, $b] = $both();
$a->createObject('', 'to-b.html', '<p>moving</p>');
[$a, $b] = $both();
$ok($a->moveObject('to-b.html', '/', 'append', $otherId) === true, 'move a file from A to B' . $errors($a));
$moved = $otherFake->object('to-b.html');
$ok($moved !== null && $moved['body'] === '<p>moving</p>' && $fake->object('site/to-b.html') === null, 'file arrived in bucket B and left bucket A');
$ok($moved['type'] === 'text/html' && $moved['disposition'] === 'attachment', 'destination stored it with Content-Type from the name, as attachment');
$ok($fake->count('COPY') === 0 && $otherFake->count('COPY') === 0, 'no server-side copy across buckets (the token may not reach both)');

[$a, $b] = $both();
$ok($b->moveObject('b-only.txt', 'docs/', 'append', $sourceId) === true && $fake->object('site/docs/b-only.txt')['body'] === 'only in B' && $otherFake->object('b-only.txt') === null, 'move a file from B into a folder of A' . $errors($b));

[$a, $b] = $both();
$ok($b->moveObject('same.txt', '/', 'append', $sourceId) === false && $fake->object('site/same.txt')['body'] === 'from A' && $otherFake->object('same.txt')['body'] === 'from B', 'move onto an existing file in the other bucket refused, both kept');

[$a, $b] = $both();
$otherFake->failWhen(static fn (RequestInterface $r) => $r->getMethod() === 'PUT' ? 500 : null);
$ok($a->moveObject('same.txt', 'docs/', 'append', $otherId) === false && $fake->object('site/same.txt')['body'] === 'from A' && $otherFake->object('docs/same.txt') === null, 'failed write to the other bucket: nothing moved, original kept');
$otherFake->failWhen(null);

[$a, $b] = $both();
$ok($a->moveObject('docs/', '/', 'append', $otherId) === false && $otherFake->requests === [] && $fake->keys('site/docs/') !== [], 'folders are not moved between R2 sources');

// Each source can have its own token in the config file; one without an entry uses the settings.
$cfgFile = sys_get_temp_dir() . '/r2ms-cfg-' . bin2hex(random_bytes(4)) . '.php';
file_put_contents($cfgFile, '<?php return ' . var_export([
    $sourceId => ['access_key_id' => 'KEY-FOR-A', 'secret_access_key' => 'SECRET-A'],
    $otherId => ['access_key_id' => 'KEY-FOR-B', 'secret_access_key' => 'SECRET-B'],
], true) . ';');
$tmpFiles[] = $cfgFile;
$resolver = new CredentialResolver($cfgFile, static fn () => false);
$setting = static fn (string $k) => $modx->getOption($k);
$credA = $resolver->resolve($sourceId, $setting);
$credB = $resolver->resolve($otherId, $setting);
$credC = $resolver->resolve($localId, $setting);
$ok($credA?->accessKeyId === 'KEY-FOR-A' && $credB?->accessKeyId === 'KEY-FOR-B' && $credB->secretAccessKey() === 'SECRET-B', 'config file: each source gets its own token');
$ok($credA->fingerprint() !== $credB->fingerprint() && $credA->origin === Credentials::SOURCE_CONFIG_FILE, 'separate tokens are told apart');
$ok($credC?->accessKeyId === 'FAKEKEYID' && $credC->origin === Credentials::SOURCE_SETTINGS, 'a source without a config entry falls back to the settings');

R2MediaSource::setDefaultHttpHandler(null);

// --- Listing cache -----------------------------------------------------------------------
$cached = static fn (array $more = []) => $fresh(['listing_cache_ttl' => 120] + $more); // not the default: see browse.test.php
$names = static fn (array $rows) => array_column($rows, 'name');
$s = $cached();
$ok($s->createContainer('cachetest', '/') === true, 'cache: a write first, so nothing cached by an earlier test run can be read');
$fake->put('site/cachetest/a.txt', 'a', 'text/plain')->put('site/cachetest/b.png', "\x89PNG\r\n\x1A\nB", 'image/png');

$s = $cached();
$first = $s->getObjectsInContainer('cachetest');
$ok($fake->count('LIST') > 0 && $names($first) === ['a.txt', 'b.png'], 'first listing asks R2');
$s = $cached();
$again = $s->getObjectsInContainer('cachetest');
$tree = $s->getContainerList('cachetest');
$ok($fake->requests === [] && $again === $first && array_column($tree, 'text') === ['a.txt', 'b.png'], 'grid and tree again within the TTL: no requests, same rows');
$ok($s->getFilesystem()->fileSize('cachetest/a.txt') === 1 && $fake->requests === [], 'sizes from a cached listing need no HEAD');

$fake->put('site/cachetest/outside.txt', 'written by another tool');
$s = $cached();
$ok(!in_array('outside.txt', $names($s->getObjectsInContainer('cachetest')), true) && $fake->requests === [], 'a change by another tool is not seen until the TTL ends (documented)');
$s = $fresh(['listing_cache_ttl' => 0]);
$ok(in_array('outside.txt', $names($s->getObjectsInContainer('cachetest')), true) && $fake->count('LIST') > 0, 'listing_cache_ttl 0: always asks R2');
$s = $cached(['allowedFileTypes' => 'txt']);
$ok($names($s->getObjectsInContainer('cachetest')) === ['a.txt'] && $fake->requests === [], 'filters still apply to a cached listing');

$writes = [
    'new folder' => static fn (R2MediaSource $s) => $s->createContainer('sub', 'cachetest'),
    'new file' => static fn (R2MediaSource $s) => $s->createObject('cachetest', 'n.txt', 'x') !== false,
    'upload' => static fn (R2MediaSource $s) => $s->uploadObjectsToContainer('cachetest', [$upload('up.txt', 'u')]),
    'edit' => static fn (R2MediaSource $s) => $s->updateObject('cachetest/n.txt', 'longer') !== false,
    'rename file' => static fn (R2MediaSource $s) => $s->renameObject('cachetest/n.txt', 'm.txt'),
    'move file' => static fn (R2MediaSource $s) => $s->moveObject('cachetest/m.txt', 'cachetest/sub/'),
    'delete file' => static fn (R2MediaSource $s) => $s->removeObject('cachetest/up.txt'),
    'rename folder' => static fn (R2MediaSource $s) => $s->renameContainer('cachetest/sub', 'sub2'),
    'delete folder' => static fn (R2MediaSource $s) => $s->removeContainer('cachetest/sub2'),
];
foreach ($writes as $what => $write) {
    $s = $cached();
    $before = array_merge($names($s->getObjectsInContainer('cachetest')), array_column($s->getContainerList('cachetest'), 'text'));
    $s = $cached();
    $done = $write($s);
    $s = $cached();
    $after = array_merge($names($s->getObjectsInContainer('cachetest')), array_column($s->getContainerList('cachetest'), 'text'));
    $ok($done === true && $fake->count('LIST') > 0, "{$what}: the next listing asks R2 again" . $errors($s));
}
$ok(array_column($cached()->getContainerList('cachetest'), 'text') === ['a.txt', 'b.png', 'outside.txt'], 'listing after all the writes is current');

$s = $cached();
$s->getObjectsInContainer('cachetest');
$neighbour = $fresh(['prefix' => 'siteX']);
$neighbour->createObject('', 'from-neighbour.txt', 'x');
$s = $cached();
$s->getObjectsInContainer('cachetest');
$ok($fake->count('LIST') > 0, 'a write through another source on the same bucket (other prefix) invalidates too');
$s = $cached(['prefix' => 'siteX']);
$rows = $names($s->getObjectsInContainer(''));
$ok(in_array('from-neighbour.txt', $rows, true) && !in_array('a.txt', $rows, true) && $fake->count('LIST') > 0, 'another prefix never reads this prefix\'s cached listing');

$s = $cached();
$s->getObjectsInContainer('cachetest');
$modx->getCacheManager()->refresh(['default' => []]);
$s = $cached();
$s->getObjectsInContainer('cachetest');
$ok($fake->count('LIST') > 0, 'Clear Cache empties cached listings');

// --- Multipart uploads ---------------------------------------------------------------------
$mib = 1024 * 1024;
$bigBody = str_repeat('0123456789abcdef', 12 * $mib / 16);   // 12 MiB
$modx->setOption('upload_maxsize', 64 * $mib);
$s = $fresh(['multipart_threshold' => 5]);
$ok($s->uploadObjectsToContainer('', [$upload('big.html', $bigBody)]) === true, 'upload above multipart_threshold' . $errors($s));
$big = $fake->object('site/big.html');
$ok($big !== null && $big['size'] === strlen($bigBody) && $big['body'] === $bigBody, 'multipart: object complete and byte-identical');
$ok($big['type'] === 'text/html' && $big['disposition'] === 'attachment', 'multipart: Content-Type and attachment from the file name, set when the upload starts');
$log = $fake->log();
$ok(in_array('MPU-INIT site/big.html', $log, true) && $fake->count('PART') === 2 && in_array('MPU-DONE site/big.html', $log, true) && $fake->count('PUT') === 0, 'multipart: start, 2 equal 8 MiB-based parts, complete; no single PUT: ' . json_encode($log));
$ok($fake->openUploads() === 0, 'multipart: no upload left open');

$s = $fresh(['multipart_threshold' => 40]);
$s->uploadObjectsToContainer('', [$upload('below.html', $bigBody)]);
$ok($fake->count('PUT') === 1 && $fake->count('PART') === 0, 'below the threshold: one PutObject');

$s = $fresh(['multipart_threshold' => 5]);
$fake->failWhen(static fn (RequestInterface $r) => str_contains($r->getUri()->getQuery(), 'partNumber=2') ? 403 : null);
$ok($s->uploadObjectsToContainer('', [$upload('fails.zip', $bigBody)]) === false && $fake->object('site/fails.zip') === null, 'a part that fails fails the upload, no object');
$ok($fake->count('MPU-ABORT') === 1 && $fake->openUploads() === 0, 'failed multipart upload is aborted: no parts left behind');
$fake->failWhen(null);
$modx->setOption('upload_maxsize', 1048576);

$ok(R2Adapter::partSize(12 * $mib, R2Adapter::MIN_UPLOAD_PART_BYTES) === 8 * $mib
    && R2Adapter::partSize(200 * 1024 * $mib, R2Adapter::MIN_UPLOAD_PART_BYTES) === 21 * $mib
    && R2Adapter::partSize(R2Adapter::MAX_OBJECT_BYTES, R2Adapter::COPY_PART_BYTES) * R2Adapter::MAX_PARTS >= R2Adapter::MAX_OBJECT_BYTES
    && R2Adapter::partSize(R2Adapter::MAX_OBJECT_BYTES, R2Adapter::COPY_PART_BYTES) <= R2Adapter::MAX_SINGLE_PART_BYTES, 'part sizes: whole MiB, within 10,000 parts, never over 5 GiB');

// --- Copies over 5 GiB (UploadPartCopy) ------------------------------------------------------
$gib = 1024 * $mib;
$fake->put('site/huge/my big.mp4', 'MOVIE', 'video/mp4', 6 * $gib)->put('site/huge/small.txt', 's', 'text/plain');
$s = $fresh();
$ok($s->renameObject('huge/my big.mp4', 'my big 2.mp4') === true, 'rename a 6 GiB file' . $errors($s));
$moved = $fake->object('site/huge/my big 2.mp4');
$ok($moved !== null && $moved['size'] === 6 * $gib && $moved['type'] === 'video/mp4' && $fake->object('site/huge/my big.mp4') === null, 'moved: full size, stored Content-Type kept, original gone');
$partCopies = array_values(array_filter($fake->requests, static fn (RequestInterface $r) => $r->hasHeader('x-amz-copy-source-range')));
$ok(count($partCopies) === 12 && $fake->count('COPY') === 0, '12 UploadPartCopy parts of 512 MiB, no CopyObject');
$ok(array_filter($partCopies, static fn (RequestInterface $r) => $r->hasHeader('x-amz-copy-source-if-match')) === [], 'no conditional copy headers (R2 does not support them on UploadPartCopy)');
$ok($partCopies[0]->getHeaderLine('x-amz-copy-source') === '/test-bucket/site/huge/my%20big.mp4', 'copy source encoded like CopyObject\'s (%20, not +): ' . $partCopies[0]->getHeaderLine('x-amz-copy-source'));

$s = $fresh();
$ok($s->renameObject('huge/my big 2.mp4', 'my big 2.mpeg') === true && ($fake->object('site/huge/my big 2.mpeg')['type'] ?? '') === 'video/mpeg', 'large rename to another extension: Content-Type set for the new name');

$s = $fresh();
$ok($s->renameContainer('huge', 'huge2') === true && $fake->keys('site/huge/') === [] && ($fake->object('site/huge2/my big 2.mpeg')['size'] ?? 0) === 6 * $gib && $fake->object('site/huge2/small.txt') !== null, 'folder rename with a 6 GiB file: everything moved' . $errors($s));
$ok($fake->count('COPY') === 1 && count(array_filter($fake->requests, static fn (RequestInterface $r) => $r->hasHeader('x-amz-copy-source-range'))) === 12, 'small file by CopyObject, large one in parts');

$s = $fresh();
$fake->failWhen(static fn (RequestInterface $r) => $r->hasHeader('x-amz-copy-source-range') && str_contains($r->getUri()->getQuery(), 'partNumber=3') ? 403 : null);
$ok($s->renameContainer('huge2', 'huge3') === false && $fake->keys('site/huge3/') === [] && count($fake->keys('site/huge2/')) === 2, 'a failed large copy rolls the folder rename back: nothing moved, nothing left over');
$ok($fake->openUploads() === 0, 'failed multipart copy aborted');
$fake->failWhen(null);

// --- Content check -------------------------------------------------------------------------
$s = $fresh();
$ok($s->uploadObjectsToContainer('', [$upload('fake.jpg', '<html><script>alert(1)</script>')]) === false && $fake->object('site/fake.jpg') === null && $fake->requests === [], 'HTML named .jpg refused, without requests');
$ok(str_contains($errors($s), 'fake.jpg'), 'the error names the file');
$s = $fresh();
$ok($s->uploadObjectsToContainer('', [$upload('png.jpg', "\x89PNG\r\n\x1A\nxxxx")]) === false && $fake->object('site/png.jpg') === null, 'a PNG named .jpg refused');
$s = $fresh();
$ok($s->uploadObjectsToContainer('', [$upload('real.gif', 'GIF89a....')]) === true && $fake->object('site/real.gif') !== null, 'a real GIF accepted');
$s = $fresh();
$ok($s->createObject('', 'made.png', 'not a png') === false && $fake->requests === [], 'creating an image file with other content refused');
$s = $fresh();
$ok($s->uploadObjectsToContainer('', [$upload('page.txt', '<html>text files are not checked</html>')]) === true, 'other extensions are not checked');

// --- Flysystem directly (core's MountManager and processors use it) -----------------------
$s = $fresh();
$thrown = 0;
foreach ([
    static fn ($fs) => $fs->write("x'.txt", 'x'),
    static fn ($fs) => $fs->createDirectory('<b>'),
    static fn ($fs) => $fs->deleteDirectory(''),
    static fn ($fs) => $fs->write('../x.txt', 'x'),
    static fn ($fs) => $fs->write(str_repeat('a', 1020) . '.txt', 'x'),
] as $op) {
    try {
        $op($s->getFilesystem());
    } catch (FilesystemException) {
        $thrown++;
    }
}
$ok($thrown === 5 && $fake->requests === [], 'adapter refuses unsafe names, the root, traversal and over-long keys, without requests');

// --- Every write request was signed and ACL-free -------------------------------------------
$s = $fresh();
$s->createObject('', 'last.txt', 'x');
$s->renameObject('last.txt', 'last.html');
$s->removeObject('last.html');
$okRequests = $fake->requests !== [];
foreach ($fake->requests as $r) {
    $okRequests = $okRequests
        && str_contains($r->getHeaderLine('Authorization'), '/auto/s3/aws4_request')
        && !$r->hasHeader('x-amz-acl') && !str_contains($r->getUri()->getQuery(), 'acl')
        && $r->getUri()->getHost() === "{$account}.r2.cloudflarestorage.com";
}
$ok($okRequests, 'write requests: SigV4 region "auto", account endpoint, never an ACL');

// --- Log -----------------------------------------------------------------------------
$log = is_file($logFile) ? (string)file_get_contents($logFile, false, null, $logStart) : '';
$ok(str_contains($log, 'CopyObject, InternalError, HTTP 500') && str_contains($log, 'DeleteObjects, InternalError, HTTP 500'), 'R2 failures logged with operation and status');
$ok(!str_contains($log, $secret) && !str_contains($log, 'r2.cloudflarestorage.com'), 'log has no secret and no request URLs');
$ok(!preg_match('/Undefined|Deprecated|Warning: |Notice/i', $log), 'no PHP warnings or deprecations');
if ($log !== '') {
    echo "--- new error.log entries ---\n{$log}-----------------------------\n";
}

echo $fail ? "\n{$fail} FAILED\n" : "\nALL PASSED\n";
exit($fail ? 1 : 0);
