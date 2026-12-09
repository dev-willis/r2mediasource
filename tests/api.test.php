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
$modx->setOption('upload_files', 'txt,pdf,jpg,png,html,svg,zip,bin,mp4');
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

// --- Direct uploads -----------------------------------------------------------------
$fake->checkSignatures('FAKEKEYID', $secret);
$modx->setOption('upload_maxsize', 16 * 1024 * 1024);
$get = $files->signedUrl('docs/a&b.txt', 60);
$ok($fake->send('GET', $get)->getStatusCode() === 200 && FakeR2::code($fake->send('GET', str_replace('X-Amz-Expires=', 'X-Amz-Expires=1', $get))) === 'SignatureDoesNotMatch', 'the fake checks presigned signatures (sanity)');

$setSource($publicId, ['listing_cache_ttl' => 120]);
$files = R2::source($modx, $publicId);
$files->list('direct');                                    // cached, before any upload
$fake->reset();
$up = $files->signedUploadUrl('direct/page.html');
parse_str((string)parse_url($up['url'], PHP_URL_QUERY), $q);
$ok($up['method'] === 'PUT' && $up['headers'] === ['Content-Type' => 'text/html', 'Content-Disposition' => 'attachment'] && $fake->requests === [], 'signedUploadUrl(): the headers to send; no request');
$ok(str_starts_with($up['url'], "https://{$account}.r2.cloudflarestorage.com/test-bucket/site/direct/page.html?") && ($q['X-Amz-SignedHeaders'] ?? '') === 'content-disposition;content-type;host' && ($q['X-Amz-Expires'] ?? '') === '900', 'Content-Type and disposition signed; 15 minutes by default');
$r = $fake->send('PUT', $up['url'], ['Content-Type' => 'text/plain'] + $up['headers'], '<p>x');
$ok($r->getStatusCode() === 403 && FakeR2::code($r) === 'SignatureDoesNotMatch', 'a changed Content-Type is refused');
$r = $fake->send('PUT', $up['url'], ['Content-Type' => 'text/html'], '<p>x');
$ok($r->getStatusCode() === 403, 'leaving out the disposition is refused');
$r = $fake->send('PUT', $up['url'], $up['headers'], '<p>x');
$o = $fake->object('site/direct/page.html');
$ok($r->getStatusCode() === 200 && ($o['type'] ?? '') === 'text/html' && ($o['disposition'] ?? '') === 'attachment', 'uploaded with the signed headers, stored with them');
$ok(R2::source($modx, $publicId)->list('direct') === [], 'a single PUT bypasses the listing cache (documented)');
$ok($files->verify('direct/page.html') === true && count(R2::source($modx, $publicId)->list('direct')) === 1, 'verify() empties it');

$up = $files->signedUploadUrl('direct/page.html', overwrite: false);
$ok(($up['headers']['If-None-Match'] ?? '') === '*', 'overwrite: false signs If-None-Match');
$ok($fake->send('PUT', $up['url'], array_diff_key($up['headers'], ['If-None-Match' => 1]), '<p>y')->getStatusCode() === 403, 'leaving out If-None-Match is refused');
$r = $fake->send('PUT', $up['url'], $up['headers'], '<p>y');
$ok($r->getStatusCode() === 412 && $fake->object('site/direct/page.html')['body'] === '<p>x', 'an existing file is not overwritten (412)');
$up = $files->signedUploadUrl('direct/s.txt', size: 5);
$ok($fake->send('PUT', $up['url'], $up['headers'], 'hello!')->getStatusCode() === 403 && $fake->send('PUT', $up['url'], $up['headers'], 'hello')->getStatusCode() === 200, '$size: R2 takes exactly that many bytes');
$ok($reason(static fn () => $files->signedUploadUrl('direct/b.bin', size: 17 * 1024 * 1024)) === R2Exception::TOO_LARGE
    && $reason(static fn () => $files->signedUploadUrl('direct/b.bin', size: -1)) === R2Exception::INVALID_ARGUMENT
    && $reason(static fn () => $files->signedUploadUrl('direct/b.bin', 0)) === R2Exception::INVALID_ARGUMENT
    && $reason(static fn () => $files->signedUploadUrl('direct/b.bin', 604801)) === R2Exception::INVALID_ARGUMENT, 'size over upload_maxsize, negative size, lifetimes outside 1 s..7 days refused');
$got = $gotStart = [];
foreach ($refused as $path => $expect) {
    $got[$path] = $reason(static fn () => $files->signedUploadUrl($path));
    $gotStart[$path] = $reason(static fn () => $files->startUpload($path));
}
$ok($got === $refused && $gotStart === $refused, 'signedUploadUrl() and startUpload() refuse what write() refuses: ' . json_encode($got));
$late = $files->signedUploadUrl('direct/late.txt', 1);
sleep(2);
$r = $fake->send('PUT', $late['url'], $late['headers'], 'late');
$ok($r->getStatusCode() === 403 && FakeR2::code($r) === 'ExpiredRequest' && $fake->object('site/direct/late.txt') === null, 'an expired upload URL is refused');

// Multipart
$fake->reset();
$id = $files->startUpload('direct/video.mp4');
$p5 = 5 * 1024 * 1024;
$bodies = [1 => str_repeat('a', $p5), 2 => str_repeat('b', $p5), 3 => 'end'];
$parts = [];
foreach ([3, 1, 2] as $n) {
    $u = $files->signedPartUrl('direct/video.mp4', $id, $n);
    $r = $fake->send('PUT', $u['url'], $u['headers'], $bodies[$n]);
    $parts[] = ['partNumber' => $n, 'etag' => $r->getHeaderLine('ETag')];
}
$ok($fake->count('MPU-INIT') === 1 && $fake->count('PART') === 3 && $u['headers'] === [] && $u['method'] === 'PUT', 'startUpload(): one request; parts go straight to R2');
$files->completeUpload('direct/video.mp4', $id, $parts);
$o = $fake->object('site/direct/video.mp4');
$ok(($o['size'] ?? 0) === 2 * $p5 + 3 && ($o['type'] ?? '') === 'video/mp4' && $fake->openUploads() === 0, '3-part upload completed (parts given in any order), type from the name');
$ok(in_array('direct/video.mp4', array_map(static fn ($e) => $e->path, R2::source($modx, $publicId)->list('direct')), true), 'completeUpload() empties the listing cache');
$ok($reason(static fn () => $files->startUpload('direct/video.mp4', overwrite: false)) === R2Exception::EXISTS, 'startUpload(overwrite: false) on an existing file: exists');

$id = $files->startUpload('direct/race.bin', overwrite: false);
$u = $files->signedPartUrl('direct/race.bin', $id, 1);
$r = $fake->send('PUT', $u['url'], [], 'tiny');
$fake->put('site/direct/race.bin', 'someone else');
$ok($reason(static fn () => $files->completeUpload('direct/race.bin', $id, [['partNumber' => 1, 'etag' => $r->getHeaderLine('ETag')]], overwrite: false)) === R2Exception::EXISTS
    && $fake->object('site/direct/race.bin')['body'] === 'someone else' && $fake->openUploads() === 0, 'completeUpload(overwrite: false): a file created meanwhile is kept, the upload aborted');

$id = $files->startUpload('direct/bad.bin');
$u = $files->signedPartUrl('direct/bad.bin', $id, 1);
$fake->send('PUT', $u['url'], [], 'x');
$fake->reset();
$bad = [
    'empty list' => [],
    'duplicate' => [['partNumber' => 1, 'etag' => '"p1"'], ['partNumber' => 1, 'etag' => '"p1"']],
    'part 0' => [['partNumber' => 0, 'etag' => '"p1"']],
    'no etag' => [['partNumber' => 1]],
    'string number' => [['partNumber' => '1', 'etag' => '"p1"']],
];
$gotBad = array_map(static fn ($p) => $reason(static fn () => $files->completeUpload('direct/bad.bin', $id, $p)), $bad);
$ok(array_unique(array_values($gotBad)) === [R2Exception::INVALID_ARGUMENT] && $fake->requests === [], 'malformed part lists refused before any request');
$ok($reason(static fn () => $files->completeUpload('direct/bad.bin', $id, [['partNumber' => 1, 'etag' => '"wrong"']])) === R2Exception::INVALID_ARGUMENT
    && str_contains($newLog(), 'R2 answered InvalidPart'), 'R2 refusing the parts: invalid_argument, logged');
$ok($reason(static fn () => $files->signedPartUrl('direct/bad.bin', $id, 0)) === R2Exception::INVALID_ARGUMENT
    && $reason(static fn () => $files->signedPartUrl('direct/bad.bin', $id, 10001)) === R2Exception::INVALID_ARGUMENT
    && $reason(static fn () => $files->signedPartUrl('direct/bad.bin', 'a b', 1)) === R2Exception::INVALID_ARGUMENT
    && $reason(static fn () => $files->signedPartUrl('direct/bad.php', $id, 1)) === R2Exception::NOT_ALLOWED, 'part numbers 1..10000, upload IDs and paths checked');
$u = $files->signedPartUrl('direct/other.bin', $id, 1);
$ok($fake->send('PUT', $u['url'], [], 'x')->getStatusCode() === 404, 'an upload ID only works for its own file (R2: NoSuchUpload)');
$files->abortUpload('direct/bad.bin', $id);
$files->abortUpload('direct/bad.bin', $id);
$ok($fake->openUploads() === 0, 'abortUpload(), twice: not an error');

// verify()
$up = $files->signedUploadUrl('direct/fake.jpg');
$fake->send('PUT', $up['url'], $up['headers'], '<html><script>alert(1)</script></html>');
$fake->reset();
$ok($reason(static fn () => $files->verify('direct/fake.jpg')) === R2Exception::CONTENT_MISMATCH && $fake->object('site/direct/fake.jpg') === null, 'verify(): HTML under .jpg is deleted, content_mismatch');
$ok($fake->count('GET') === 1 && $fake->requests[0]->getHeaderLine('Range') === 'bytes=0-63' && str_contains($newLog(), 'deleted "direct/fake.jpg"'), 'one ranged GET of 64 bytes; the deletion is logged');
$up = $files->signedUploadUrl('direct/ok.png');
$fake->send('PUT', $up['url'], $up['headers'], "\x89PNG\r\n\x1A\n" . str_repeat("\0", 100));
$fake->reset();
$ok($files->verify('direct/ok.png') === true && $fake->object('site/direct/ok.png') !== null, 'a real PNG passes');
$fake->reset();
$ok($files->verify('direct/s.txt') === true && $fake->count('HEAD') === 1 && count($fake->requests) === 1, 'other types: one HEAD');
$ok($files->verify('direct/none.jpg') === false && $files->verify('direct/none.txt') === false, 'no file (yet): false');
$fake->put('site/direct/empty.jpg', '', 'image/jpeg');
$ok($reason(static fn () => $files->verify('direct/empty.jpg')) === R2Exception::CONTENT_MISMATCH && $fake->object('site/direct/empty.jpg') === null, 'an empty .jpg fails too');
$fake->put('site/direct/huge.zip', '', 'application/zip', 20 * 1024 * 1024);
$ok($reason(static fn () => $files->verify('direct/huge.zip')) === R2Exception::TOO_LARGE && $fake->object('site/direct/huge.zip') === null, 'over upload_maxsize: deleted, too_large');
$ok($reason(static fn () => $files->verify('direct/x.php')) === R2Exception::NOT_ALLOWED, 'verify() checks the path rules too');
$setSource($publicId, ['listing_cache_ttl' => 0]);
$files = R2::source($modx, $publicId);

// --- Per-source upload limit (upload_max_mb) -------------------------------------
$ok($files->write('limit/free.txt', str_repeat('x', 2000)) === null, 'without upload_max_mb, write() has no size limit (as in 1.1)');
$setSource($publicId, ['upload_max_mb' => '0.001']);              // 1049 bytes
$lim = R2::source($modx, $publicId);
$fake->reset();
$stream = fopen('php://temp', 'w+b');
fwrite($stream, str_repeat('s', 2000));
rewind($stream);
$local = tempnam(sys_get_temp_dir(), 'r2lim');
$tmpFiles[] = $local;
file_put_contents($local, str_repeat('u', 2000));
$ok($reason(static fn () => $lim->write('limit/a.txt', str_repeat('x', 1050))) === R2Exception::TOO_LARGE
    && $reason(static fn () => $lim->write('limit/b.txt', $stream)) === R2Exception::TOO_LARGE
    && $reason(static fn () => $lim->upload($local, 'limit/c.txt')) === R2Exception::TOO_LARGE
    && $fake->count('PUT') === 0, 'upload_max_mb set: write() (string, stream) and upload() over it refused before any request');
$lim->write('limit/d.txt', str_repeat('x', 1049));
$ok($fake->object('site/limit/d.txt') !== null, 'a file exactly at the limit is written');
$ok($reason(static fn () => $lim->signedUploadUrl('limit/e.txt', size: 1050)) === R2Exception::TOO_LARGE && isset($lim->signedUploadUrl('limit/e.txt', size: 1049)['url']), 'signedUploadUrl(size:) checks it');
$fake->put('site/limit/f.txt', str_repeat('f', 1050), 'text/plain');
$ok($reason(static fn () => $lim->verify('limit/f.txt')) === R2Exception::TOO_LARGE && $fake->object('site/limit/f.txt') === null, 'verify() deletes a direct upload over it');
$setSource($publicId, ['upload_max_mb' => '32']);               // site's upload_maxsize is 16 MB here
$lim = R2::source($modx, $publicId);
$fake->put('site/limit/big.zip', '', 'application/zip', 20 * 1024 * 1024);
$ok(isset($lim->signedUploadUrl('limit/g.zip', size: 20 * 1024 * 1024)['url']) && $lim->verify('limit/big.zip') === true, 'upload_max_mb above upload_maxsize replaces it for this source: 20 MB accepted');
$ok($reason(static fn () => $files->signedUploadUrl('limit/g.zip', size: 20 * 1024 * 1024)) === R2Exception::TOO_LARGE, '(an object made before the change keeps the limit it had)');
$setSource($publicId, ['upload_max_mb' => '']);
$files = R2::source($modx, $publicId);
$ok($reason(static fn () => $files->signedUploadUrl('limit/g.zip', size: 20 * 1024 * 1024)) === R2Exception::TOO_LARGE, 'emptied again: the site\'s upload_maxsize applies');

// --- Private source -----------------------------------------------------------------
$private = R2::source($modx, $privateId);
$ok($private->isPrivate() && !$private->allowsSnippets(), 'private source: snippets not allowed by default');
$ok($reason(static fn () => $private->url('secret.pdf')) === R2Exception::NOT_PUBLIC, 'url() on a private source: not_public');
$ok(str_contains($private->signedUrl('secret.pdf', 300), '/test-bucket/vault/secret.pdf?') && $private->read('secret.pdf') === '%PDF private', 'signedUrl() and reads work: the API is for code that means it');
$pu = $private->signedUploadUrl('in/new.pdf');
$ok($fake->send('PUT', $pu['url'], $pu['headers'], '%PDF new')->getStatusCode() === 200 && $private->verify('in/new.pdf'), 'direct uploads work on private sources');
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
