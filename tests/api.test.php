<?php
/**
 * The PHP API (R2MediaSource\Api) and the r2Url/r2List snippets, against the
 * in-process fake of R2 (tests/lib/FakeR2.php): a public and a private source
 * on one fake bucket, the safety rules on every write, exception reasons,
 * signed URLs, and the snippets through $modx->runSnippet().
 *
 * Needs the snippets on the dev site: php _build/dev.install.php
 *
 * Usage (inside DDEV): php tests/api.test.php
 */

use MODX\Revolution\modChunk;
use MODX\Revolution\modUser;
use MODX\Revolution\modX;
use MODX\Revolution\Sources\modMediaSource;
use Psr\Http\Message\RequestInterface;
use R2MediaSource\Api\FileInfo;
use R2MediaSource\Api\FolderInfo;
use R2MediaSource\Api\R2;
use R2MediaSource\Api\R2Exception;
use R2MediaSource\Client\CredentialResolver;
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
// The front end: snippets run there, and signed manager URLs must not.
$modx->initialize('web');
$modx->getService('error', 'error.modError');
$modx->setLogTarget(['target' => 'FILE', 'options' => ['filename' => 'error.log']]);

$logFile = MODX_CORE_PATH . 'cache/logs/error.log';
$logStart = is_file($logFile) ? filesize($logFile) : 0;
$newLog = static fn (): string => is_file($logFile) ? (string)file_get_contents($logFile, false, null, $logStart) : '';

$fail = 0;
$ok = static function (bool $cond, string $msg) use (&$fail): void {
    echo ($cond ? 'PASS ' : 'FAIL ') . $msg . "\n";
    if (!$cond) {
        $fail++;
    }
};
/** The reason of the R2Exception $fn throws, or 'none'. */
$reason = static function (callable $fn): string {
    try {
        $fn();
    } catch (R2Exception $e) {
        return $e->reason;
    }

    return 'none';
};

$account = str_repeat('0123456789abcdef', 2);
$secret = 'FAKE-SECRET-' . bin2hex(random_bytes(8));
$fake = (new FakeR2("{$account}.r2.cloudflarestorage.com", 'test-bucket', 1000))
    ->put('site/docs/', '')
    ->put('site/docs/b report.pdf', '%PDF-1.4 b', 'application/pdf', null, 1767300000)
    ->put('site/docs/a&b.txt', 'hello', 'text/plain', null, 1767200000)
    ->put('site/docs/.DS_Store', 'junk')
    ->put('site/docs/big.zip', '', 'application/zip', 20 * 1024 * 1024, 1767400000)
    ->put('site/docs/sub/c.txt', 'c', 'text/plain')
    ->put("site/docs/x'onerror.txt", 'unsafe name')            // written by another tool
    ->put('site/photo.jpg', "\xFF\xD8\xFF\xE0jpeg", 'image/jpeg')
    ->put('vault/secret.pdf', '%PDF private', 'application/pdf');

$modx->setOption(CredentialResolver::SETTING_ACCESS_KEY_ID, 'FAKEKEYID');
$modx->setOption(CredentialResolver::SETTING_SECRET_ACCESS_KEY, $secret);
$modx->setOption('upload_files', 'txt,pdf,jpg,png,html,svg,zip,bin');
R2MediaSource::setDefaultHttpHandler($fake);   // R2::source() loads sources by id

$created = [];
$makeSource = static function (string $name, array $props) use ($modx, $account, &$created): int {
    $s = $modx->newObject(R2MediaSource::class);
    $s->set('name', $name);
    $s->set('class_key', R2MediaSource::class);
    $s->setProperties($props + ['account_id' => $account, 'bucket' => 'test-bucket']);
    $s->save();
    $created[] = (int)$s->get('id');

    return (int)$s->get('id');
};
$tag = bin2hex(random_bytes(3));
$publicId = $makeSource("API public {$tag}", ['prefix' => 'site', 'public_url' => 'https://media.example.com', 'listing_cache_ttl' => 0, 'max_rename_objects' => 3, 'multipart_threshold' => 5]);
$privateName = "API private {$tag}";
$privateId = $makeSource($privateName, ['prefix' => 'vault', 'bucket_access' => 'private', 'public_url' => '', 'listing_cache_ttl' => 0]);
$brokenId = $makeSource("API broken {$tag}", ['prefix' => 'site', 'public_url' => 'http://insecure.example.com']);
$chunkName = 'r2ApiTestRow' . $tag;
$chunk = $modx->newObject(modChunk::class);
$chunk->fromArray(['name' => $chunkName]);
$chunk->setContent('<a href="[[+url]]">[[+name]]</a>|[[+size_formatted]]|[[+ext]]|[[+idx]]');
$chunk->save();
$tmpFiles = [];
register_shutdown_function(static function () use ($modx, &$created, $chunk, &$tmpFiles): void {
    foreach ($created as $id) {
        $modx->getObject(modMediaSource::class, $id)?->remove();
    }
    $chunk->remove();
    foreach ($tmpFiles as $f) {
        @unlink($f);
    }
});
$setSource = static function (int $id, array $props) use ($modx): void {
    $s = $modx->getObject(modMediaSource::class, $id);
    $current = array_map(static fn ($p) => is_array($p) ? ($p['value'] ?? '') : $p, $s->getProperties());
    $current['secret_access_key'] = '';
    $s->setProperties(array_merge($current, $props));
    $s->save();
};

// --- Getting a source ----------------------------------------------------------------
$fake->reset();
$files = R2::source($modx, $publicId);
$ok($files->id() === $publicId && !$files->isPrivate() && $files->allowsSnippets() && $fake->requests === [], 'R2::source() by id: no requests');
$ok(R2::source($modx, "API public {$tag}")->id() === $publicId && R2::source($modx, (string)$publicId)->id() === $publicId, 'by name, and by id as a string');
$ok($reason(static fn () => R2::source($modx, 999999)) === R2Exception::NOT_R2_SOURCE && $reason(static fn () => R2::source($modx, 1)) === R2Exception::NOT_R2_SOURCE, 'missing or non-R2 source: not_r2_source');
$ok($reason(static fn () => R2::source($modx, $brokenId)) === R2Exception::CONFIG, 'misconfigured source: config');

// --- URLs ------------------------------------------------------------------------------
$ok($files->url('docs/b report.pdf') === 'https://media.example.com/site/docs/b%20report.pdf', 'url(): public URL, encoded');
$ok($reason(static fn () => $files->url('../vault/secret.pdf')) === R2Exception::INVALID_PATH && $reason(static fn () => $files->url('')) === R2Exception::INVALID_PATH, 'url(): traversal and empty paths refused');
$signed = $files->signedUrl('docs/b report.pdf', 600);
parse_str((string)parse_url($signed, PHP_URL_QUERY), $q);
$start = DateTimeImmutable::createFromFormat('Ymd\THis\Z', $q['X-Amz-Date'] ?? '', new DateTimeZone('UTC'))?->getTimestamp() ?? 0;
$ok(str_starts_with($signed, "https://{$account}.r2.cloudflarestorage.com/test-bucket/site/docs/b%20report.pdf?") && isset($q['X-Amz-Signature']), 'signedUrl(): presigned on the API endpoint, public sources too');
$ok((int)($q['X-Amz-Expires'] ?? 0) === 900 && $start + 900 - time() >= 600 && $files->signedUrl('docs/b report.pdf', 600) === $signed, 'valid at least the asked 600 s, same URL within the window');
$ok(!isset($q['response-content-disposition']) && !isset($q['response-content-type']), 'no response overrides unless asked');
$dl = $files->signedUrl('docs/b report.pdf', 600, download: "Report \"2026\" é.pdf");
parse_str((string)parse_url($dl, PHP_URL_QUERY), $q2);
$ok(($q2['response-content-disposition'] ?? '') === 'attachment; filename="Report _2026_ _.pdf"; filename*=UTF-8\'\'Report%20%222026%22%20%C3%A9.pdf', 'download: attachment with a safe ASCII name and the UTF-8 name: ' . ($q2['response-content-disposition'] ?? '-'));
$ok(str_starts_with($q2['response-content-disposition'] ?? '', 'attachment') && $files->signedUrl('x.html', 60, download: '../../evil.html') !== '' && str_contains(urldecode($files->signedUrl('x.html', 60, download: "a\r\nb.html")), 'filename="ab.html"'), 'download names: path parts and control characters dropped, never inline');
parse_str((string)parse_url($files->signedUrl('a.txt', 604800), PHP_URL_QUERY), $q7);
$ok(($q7['X-Amz-Expires'] ?? '') === '604800', '7 days: signed from now (R2\'s limit leaves no room for a window)');
$ok($reason(static fn () => $files->signedUrl('a.txt', 0)) === R2Exception::INVALID_ARGUMENT && $reason(static fn () => $files->signedUrl('a.txt', 604801)) === R2Exception::INVALID_ARGUMENT, 'signedUrl(): lifetime outside 1 s..7 days refused');
$ok($fake->requests === [], 'URLs and signing made no requests');

// --- Reading -------------------------------------------------------------------------
$fake->reset();
$ok($files->exists('docs/a&b.txt') && !$files->exists('docs/missing.txt') && $fake->count('HEAD') === 2, 'exists(): one HEAD each');
$info = $files->info('docs/b report.pdf');
$ok($info instanceof FileInfo && $info->size === 10 && $info->lastModified === 1767300000 && $info->mimeType === 'application/pdf' && $info->name() === 'b report.pdf' && $info->extension === 'pdf', 'info(): size, date, stored type, name');
$ok($reason(static fn () => $files->info('docs/missing.txt')) === R2Exception::NOT_FOUND, 'info() of a missing file: not_found');
$list = $files->list('docs');
$names = array_map(static fn ($e) => ($e instanceof FolderInfo ? 'D:' : '') . $e->name(), $list);
$ok($names === ['.DS_Store', 'a&b.txt', 'b report.pdf', 'big.zip', 'D:sub'], 'list(): files and folders by path, unsafe names left out: ' . json_encode($names));
$ok($list[1] instanceof FileInfo && $list[1]->size === 5 && $list[1]->mimeType === 'text/plain' && $list[4]->isFile() === false, 'list() entries carry size and a type from the extension');
$deep = array_map(static fn ($e) => $e->path, $files->list('docs', recursive: true));
$ok(in_array('docs/sub/c.txt', $deep, true) && count($files->list('docs', recursive: true, limit: 2)) === 2, 'recursive listing and limit');
$ok(array_map(static fn ($e) => $e->path, $files->list()) === ['docs', 'photo.jpg'] && $reason(static fn () => $files->list('../vault')) === R2Exception::INVALID_PATH, 'root listing; cannot list outside the prefix');
$ok($files->read('docs/a&b.txt') === 'hello', 'read()');
$ok($reason(static fn () => $files->read('docs/big.zip')) === R2Exception::TOO_LARGE && $reason(static fn () => $files->read('docs/none.txt')) === R2Exception::NOT_FOUND, 'read(): over 16 MB too_large; missing not_found');
$stream = $files->readStream('docs/a&b.txt');
$ok(is_resource($stream) && stream_get_contents($stream) === 'hello', 'readStream()');

// --- Writing: the manager's rules ----------------------------------------------------
$fake->reset();
$files->write('new/page.html', '<p>hi</p>');
$o = $fake->object('site/new/page.html');
$ok($o !== null && $o['type'] === 'text/html' && $o['disposition'] === 'attachment', 'write(): type from the name, HTML stored as attachment');
$ok($reason(static fn () => $files->write('new/page.html', 'again', overwrite: false)) === R2Exception::EXISTS && $fake->object('site/new/page.html')['body'] === '<p>hi</p>', 'overwrite: false keeps an existing file');
$files->write('new/page.html', '<p>2</p>');
$ok($fake->object('site/new/page.html')['body'] === '<p>2</p>', 'overwrites by default');
$fake->reset();
$refused = [
    'shell.php' => R2Exception::NOT_ALLOWED,
    'x.php.jpg' => R2Exception::NOT_ALLOWED,
    '.htaccess' => R2Exception::NOT_ALLOWED,
    'run.exe' => R2Exception::NOT_ALLOWED,
    '../escape.txt' => R2Exception::INVALID_PATH,
    'a/<b>.txt' => R2Exception::INVALID_PATH,
    "a/x'y.txt" => R2Exception::INVALID_PATH,
    ' lead.txt' => R2Exception::INVALID_PATH,
];
$got = [];
foreach ($refused as $path => $expect) {
    $got[$path] = $reason(static fn () => $files->write($path, 'x'));
}
$ok($got === $refused, 'writes refused: executables, disallowed extensions, traversal, unsafe names: ' . json_encode($got));
$ok($reason(static fn () => $files->write('fake.jpg', '<html><script>')) === R2Exception::CONTENT_MISMATCH && $fake->requests === [], 'image extension with other content: content_mismatch, before any request');
$mem = fopen('php://temp', 'w+b');
fwrite($mem, "\x89PNG\r\n\x1A\nrest");
rewind($mem);
$files->write('img/s.png', $mem);
$ok(($fake->object('site/img/s.png')['body'] ?? '') === "\x89PNG\r\n\x1A\nrest" && is_resource($mem), 'write() from a stream: checked, sent whole, caller\'s stream left open');
$bad = fopen('php://temp', 'w+b');
fwrite($bad, 'not a png');
rewind($bad);
$ok($reason(static fn () => $files->write('img/t.png', $bad)) === R2Exception::CONTENT_MISMATCH, 'streams get the content check too');

$big = tempnam(sys_get_temp_dir(), 'r2api');
$tmpFiles[] = $big;
file_put_contents($big, str_repeat('0123456789abcdef', 12 * 1024 * 1024 / 16));
$fake->reset();
$files->upload($big, 'up/big.bin');
$ok(($fake->object('site/up/big.bin')['size'] ?? 0) === 12 * 1024 * 1024 && $fake->count('PART') === 2 && $fake->count('PUT') === 0, 'upload(): streamed, multipart above the threshold');
$ok($reason(static fn () => $files->upload('/nonexistent/file.txt', 'x.txt')) === R2Exception::INVALID_ARGUMENT, 'upload() of a missing local file: invalid_argument');

// --- Move, copy, folders --------------------------------------------------------------
$files->move('new/page.html', 'new/page.txt');
$ok($fake->object('site/new/page.html') === null && ($fake->object('site/new/page.txt')['type'] ?? '') === 'text/plain' && array_key_exists('disposition', $fake->object('site/new/page.txt') ?? []) && $fake->object('site/new/page.txt')['disposition'] === null, 'move() to another extension: headers follow the new name');
$files->copy('new/page.txt', 'new/copy.txt');
$ok(($fake->object('site/new/copy.txt')['body'] ?? '') === '<p>2</p>' && $fake->object('site/new/page.txt') !== null, 'copy()');
$ok($reason(static fn () => $files->copy('new/page.txt', 'new/copy.txt')) === R2Exception::EXISTS
    && $reason(static fn () => $files->move('new/none.txt', 'new/x.txt')) === R2Exception::NOT_FOUND
    && $reason(static fn () => $files->move('new/page.txt', 'new/page.php')) === R2Exception::NOT_ALLOWED
    && $reason(static fn () => $files->copy('new/page.txt', 'new/page.txt')) === R2Exception::INVALID_ARGUMENT, 'move/copy: exists, not_found, not_allowed, same file');
$files->createFolder('made/deep');
$ok($fake->object('site/made/deep/') !== null && $reason(static fn () => $files->createFolder('bad/<x>')) === R2Exception::INVALID_PATH, 'createFolder(): nested; unsafe names refused');
$files->delete('new/copy.txt');
$files->delete('new/copy.txt');
$ok($fake->object('site/new/copy.txt') === null, 'delete(), twice: not an error');
$files->deleteFolder('made');
$ok($fake->keys('site/made/') === [], 'deleteFolder()');
$ok($reason(static fn () => $files->deleteFolder('docs')) === R2Exception::TOO_LARGE && $fake->object('site/docs/a&b.txt') !== null, 'deleteFolder() over max_rename_objects: too_large, nothing deleted');
$ok($reason(static fn () => $files->deleteFolder('')) === R2Exception::INVALID_PATH, 'the root cannot be deleted');

// --- Failures ------------------------------------------------------------------------
$fake->failWhen(static fn (RequestInterface $r) => $r->getMethod() === 'GET' && str_contains($r->getUri()->getPath(), 'a%26b') ? 500 : null);
$ok($reason(static fn () => $files->read('docs/a&b.txt')) === R2Exception::REQUEST_FAILED, 'R2 failure: request_failed');
$fake->failWhen(null);
$ok(str_contains($newLog(), '[r2mediasource] API: could not read "docs/a&b.txt"') && !str_contains($newLog(), $secret), 'failure logged with the path, never the secret');

// --- Listing cache: API writes invalidate it --------------------------------------
$setSource($publicId, ['listing_cache_ttl' => 120]);
$cached = R2::source($modx, $publicId);
$cached->list('cache');
$cached->write('cache/n.txt', 'n');
$ok(in_array('cache/n.txt', array_map(static fn ($e) => $e->path, R2::source($modx, $publicId)->list('cache')), true), 'a write through the API makes the next listing current');
$fake->reset();
R2::source($modx, $publicId)->list('cache');
$ok($fake->count('LIST') === 0, 'and repeated listings come from the cache');
$setSource($publicId, ['listing_cache_ttl' => 0]);

// --- Private source -----------------------------------------------------------------
$private = R2::source($modx, $privateId);
$ok($private->isPrivate() && !$private->allowsSnippets(), 'private source: snippets not allowed by default');
$ok($reason(static fn () => $private->url('secret.pdf')) === R2Exception::NOT_PUBLIC, 'url() on a private source: not_public');
$ok(str_contains($private->signedUrl('secret.pdf', 300), '/test-bucket/vault/secret.pdf?') && $private->read('secret.pdf') === '%PDF private', 'signedUrl() and reads work: the API is for code that means it');
$ok($modx->getObject(modMediaSource::class, $privateId)->getObjectUrl('secret.pdf') === false, 'the media source itself still gives no URL on the front end');

// --- Snippets -----------------------------------------------------------------------
$snippet = static function (string $name, array $props) use ($modx): string {
    return (string)$modx->runSnippet($name, $props);
};
$ok($snippet('r2Url', ['source' => $publicId, 'path' => 'docs/b report.pdf']) === 'https://media.example.com/site/docs/b%20report.pdf', 'r2Url: public URL');
$ok($snippet('r2Url', ['source' => $publicId, 'path' => '../vault/secret.pdf']) === '' && $snippet('r2Url', ['source' => '999999', 'path' => 'a.pdf']) === '' && $snippet('r2Url', ['path' => 'a.pdf']) === '', 'r2Url: traversal, unknown source, missing &source give nothing');
$ok($snippet('r2Url', ['source' => $privateName, 'path' => 'secret.pdf']) === '' && str_contains($newLog(), 'is private and does not allow snippets'), 'r2Url on a private source without snippet_access: nothing, logged');
$setSource($privateId, ['snippet_access' => true]);
$url = $snippet('r2Url', ['source' => $privateName, 'path' => 'secret.pdf', 'expires' => '120', 'download' => 'S.pdf']);
parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
$ok(str_contains($url, '/vault/secret.pdf?') && (int)($q['X-Amz-Expires'] ?? 0) >= 120 && str_starts_with($q['response-content-disposition'] ?? '', 'attachment; filename="S.pdf"'), 'r2Url with snippet_access: presigned, &expires and &download applied');
$def = $snippet('r2Url', ['source' => $privateId, 'path' => 'secret.pdf']);
parse_str((string)parse_url($def, PHP_URL_QUERY), $q);
$ok((int)($q['X-Amz-Expires'] ?? 0) >= 3600, 'r2Url default lifetime: the source\'s signed_url_ttl');

$html = $snippet('r2List', ['source' => $publicId, 'folder' => 'docs']);
$ok($html === '<ul class="r2-list"><li><a href="https://media.example.com/site/docs/a%26b.txt">a&amp;b.txt</a></li><li><a href="https://media.example.com/site/docs/b%20report.pdf">b report.pdf</a></li><li><a href="https://media.example.com/site/docs/big.zip">big.zip</a></li></ul>', 'r2List default: escaped links, no folders, skipFiles (.DS_Store) and unsafe names hidden: ' . $html);
$rows = $snippet('r2List', ['source' => $publicId, 'folder' => '/docs/', 'tpl' => $chunkName, 'sortby' => 'size', 'sortdir' => 'desc', 'outputSeparator' => '#']);
$ok($rows === '<a href="https://media.example.com/site/docs/big.zip">big.zip</a>|20 MB|zip|1#<a href="https://media.example.com/site/docs/b%20report.pdf">b report.pdf</a>|10 B|pdf|2#<a href="https://media.example.com/site/docs/a%26b.txt">a&amp;b.txt</a>|5 B|txt|3', 'r2List with &tpl, sorted by size desc: ' . $rows);
$ok($snippet('r2List', ['source' => $publicId, 'folder' => 'docs', 'tpl' => $chunkName, 'extensions' => 'PDF, .zip', 'sortby' => 'modified', 'limit' => 1, 'offset' => 1]) === '<a href="https://media.example.com/site/docs/big.zip">big.zip</a>|20 MB|zip|1', 'r2List &extensions, &sortby=modified, &limit, &offset');
$ok($snippet('r2List', ['source' => $publicId, 'folder' => 'docs', 'toPlaceholder' => 'r2files']) === '' && str_contains((string)$modx->getPlaceholder('r2files'), 'big.zip'), 'r2List &toPlaceholder');
$ok($snippet('r2List', ['source' => $publicId, 'folder' => '../vault']) === '' && $snippet('r2List', ['source' => $publicId, 'folder' => 'empty']) === '', 'r2List outside the prefix or of an empty folder: nothing');
$priv = $snippet('r2List', ['source' => $privateId]);
$ok(str_contains($priv, '/vault/secret.pdf?X-Amz-') && str_contains($priv, '>secret.pdf</a>'), 'r2List on a private source with snippet_access: presigned links');
$setSource($privateId, ['snippet_access' => false]);
$ok($snippet('r2List', ['source' => $privateId]) === '', 'r2List on a private source without snippet_access: nothing');

$log = $newLog();
$ok(!str_contains($log, $secret), 'no secret in the error log');
$ok(!preg_match('/Undefined|Deprecated|PHP Warning|Notice/i', $log), 'no PHP warnings or deprecations logged');

R2MediaSource::setDefaultHttpHandler(null);
echo $fail ? "\n{$fail} FAILED\n" : "\nALL PASSED\n";
exit($fail ? 1 : 0);
