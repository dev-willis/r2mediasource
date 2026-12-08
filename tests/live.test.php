<?php
/**
 * Checks against a real Cloudflare R2 bucket, through an R2 media source
 * configured in the manager of the dev site. By default read-only: list,
 * HEAD and GET requests only.
 *
 * With --write it also creates a folder named r2ms-live-<random> at the
 * source root, uploads, edits, renames, moves and deletes inside it, checks
 * the stored headers through the public URL (or, for a private bucket, a
 * presigned URL), tries the PHP API and direct uploads with presigned
 * URLs, and deletes the folder again. Nothing outside that folder
 * is touched.
 *
 * Give the source its token in its access_key_id and secret_access_key
 * properties, or keep it out of the database in
 * core/config/r2mediasource.config.php (gitignored), keyed by the media
 * source ID:
 *
 *     <?php return [2 => ['access_key_id' => '…', 'secret_access_key' => '…']];
 *
 * Usage (inside DDEV): php tests/live.test.php <media source id> [folder] [--write]
 */

use MODX\Revolution\modUser;
use MODX\Revolution\modX;
use MODX\Revolution\Sources\modMediaSource;
use R2MediaSource\Sources\R2MediaSource;

$args = array_values(array_filter(array_slice($argv, 1), static fn ($a) => $a !== '--write'));
$write = in_array('--write', $argv, true);
if (PHP_SAPI !== 'cli' || $args === []) {
    exit("Usage: php tests/live.test.php <media source id> [folder] [--write]\n");
}
$sourceId = (int)$args[0];
$folder = $args[1] ?? '';

$root = dirname(__DIR__) . '/';
require_once $root . 'core/config/config.inc.php';
require_once MODX_CORE_PATH . 'vendor/autoload.php';

$_SESSION = [];
$modx = new modX();
$modx->initialize('mgr');
$modx->getService('error', 'error.modError');
$modx->setLogTarget('ECHO');
$admin = $modx->getObject(modUser::class, ['username' => 'admin']);
$admin->addSessionContext('mgr');
$modx->user = $admin;
$modx->lexicon->load('file');

$fail = 0;
$ok = static function (bool $cond, string $msg) use (&$fail): void {
    echo ($cond ? 'PASS ' : 'FAIL ') . $msg . "\n";
    if (!$cond) {
        $fail++;
    }
};

/**
 * A URL to fetch: a cache-busting query on public URLs; presigned URLs are
 * used as they are (any extra query parameter breaks the signature).
 */
$noCache = static fn (string $url): string => str_contains($url, 'X-Amz-Signature=') ? $url : $url . (str_contains($url, '?') ? '&' : '?') . 'r2ms=' . bin2hex(random_bytes(4));
/**
 * Status line and headers of a URL, by a one-byte ranged GET: a HEAD would not
 * match a presigned GET's signature. Header names lower-case.
 */
$headers = static function (string $url) use ($noCache): array {
    $ctx = stream_context_create(['http' => ['method' => 'GET', 'timeout' => 15, 'ignore_errors' => true, 'header' => "Range: bytes=0-0\r\nCache-Control: no-cache\r\n"]]);
    @file_get_contents($noCache($url), false, $ctx);
    $out = ['status' => $http_response_header[0] ?? 'no response'];
    foreach (array_slice($http_response_header ?? [], 1) as $line) {
        [$k, $v] = array_map('trim', explode(':', $line, 2)) + [1 => ''];
        $out[strtolower($k)] = $v;
    }

    return $out;
};
$found = static fn (array $h): bool => (bool)preg_match('# 20[06]#', $h['status']);

// Count requests by wrapping the SDK's default HTTP handler.
$requests = [];
$default = \Aws\default_http_handler();
$counting = static function ($request, array $options) use ($default, &$requests) {
    $requests[] = $request->getMethod() . ' ' . $request->getUri()->getPath() . ($request->getUri()->getQuery() !== '' ? '?…' : '');
    if ($request->hasHeader('x-amz-acl') || str_contains($request->getUri()->getQuery(), 'acl')) {
        throw new LogicException('ACL request attempted');
    }

    return $default($request, $options);
};

/** @var R2MediaSource|null $source */
$source = $modx->getObject(modMediaSource::class, $sourceId);
if (!$source instanceof R2MediaSource) {
    exit("Media source {$sourceId} is not a Cloudflare R2 media source.\n");
}
$source->setHttpHandler($counting);
$ok($source->initialize(), 'initializes: ' . json_encode($source->getErrors()));
$ok($requests === [], 'initialize makes no requests');
$private = (bool)$source->getConfig()?->private;
echo $private ? "Private bucket: links are presigned.\n" : '';

$t = microtime(true);
$tree = $source->getContainerList($folder);
$ms = (int)((microtime(true) - $t) * 1000);
$ok(!$source->hasErrors(), "lists \"{$folder}/\" ({$ms} ms, " . count($tree) . ' entries): ' . json_encode($source->getErrors()));
$lists = count(array_filter($requests, static fn ($r) => str_starts_with($r, 'GET ')));
$ok(count($requests) === $lists, 'listing used only list requests: ' . json_encode($requests));

$files = array_values(array_filter($tree, static fn ($n) => $n['type'] === 'file'));
foreach (array_slice($tree, 0, 15) as $n) {
    echo '      ' . ($n['type'] === 'dir' ? '[dir] ' : '      ') . html_entity_decode($n['text']) . ($n['type'] === 'file' ? '  ' . $n['urlExternal'] : '') . "\n";
}

$requests = [];
$grid = $source->getObjectsInContainer($folder);
$ok(!$source->hasErrors() && count(array_filter($requests, static fn ($r) => str_starts_with($r, 'HEAD '))) === 0, 'grid: ' . count($grid) . ' files with sizes and dates, no HEAD requests');

$small = array_values(array_filter($grid, static fn ($r) => $r['size'] > 0 && $r['size'] < 1024 * 1024))[0] ?? null;
if ($small) {
    $requests = [];
    $data = $source->getObjectContents($small['id']);
    $ok(isset($data['content']) && strlen($data['content']) === $small['size'], "reads {$small['id']} ({$small['size']} bytes, {$data['mime']}) in " . count($requests) . ' requests');

    $url = (string)$source->getObjectUrl($small['id']);
    $h = $headers($url);
    $shown = $private ? strtok($url, '?') . '?…signed' : $url;
    $ok($found($h), ($private ? 'presigned' : 'public') . " URL serves it: {$shown} -> {$h['status']}");
} else {
    echo "SKIP no file under 1 MB in \"{$folder}/\" to read\n";
}

if ($write) {
    $fresh = static function () use ($modx, $sourceId, $counting): R2MediaSource {
        $s = $modx->getObject(modMediaSource::class, $sourceId);
        $s->setHttpHandler($counting);
        $s->initialize();

        return $s;
    };
    $dir = 'r2ms-live-' . bin2hex(random_bytes(4));
    $tmp = tempnam(sys_get_temp_dir(), 'r2ms');
    file_put_contents($tmp, str_repeat('R2 live upload test. ', 200));
    echo "\n--- writes, in {$dir}/ ---\n";

    $s = $fresh();
    $ok($s->createContainer($dir, '/'), "create folder {$dir}: " . json_encode($s->getErrors()));
    $s = $fresh();
    $ok($s->createContainer('sub', $dir), 'create subfolder: ' . json_encode($s->getErrors()));
    $s = $fresh();
    $ok($s->uploadObjectsToContainer($dir, [['name' => 'upload.txt', 'tmp_name' => $tmp, 'error' => 0, 'type' => 'text/html']]), 'upload (streamed PutObject): ' . json_encode($s->getErrors()));
    $s = $fresh();
    $ok($s->createObject($dir, 'page.html', '<p>hi</p>') !== false, 'create html file: ' . json_encode($s->getErrors()));
    $s = $fresh();
    $ok($s->updateObject("{$dir}/page.html", '<p>updated</p>') !== false, 'update file: ' . json_encode($s->getErrors()));
    $s = $fresh();
    $ok(($s->getObjectContents("{$dir}/page.html")['content'] ?? '') === '<p>updated</p>', 'read back the update');

    // Multipart: 12 MiB with a 5 MB threshold (in memory only; the source is not saved).
    $bigTmp = tempnam(sys_get_temp_dir(), 'r2ms');
    file_put_contents($bigTmp, str_repeat('0123456789abcdef', 12 * 1024 * 1024 / 16));
    $modx->setOption('upload_maxsize', 64 * 1024 * 1024);
    $s = $modx->getObject(modMediaSource::class, $sourceId);
    $s->setProperties(['multipart_threshold' => 5], true);
    $s->setHttpHandler($counting);
    $s->initialize();
    $requests = [];
    $ok($s->uploadObjectsToContainer($dir, [['name' => 'big.html', 'tmp_name' => $bigTmp, 'error' => 0, 'type' => 'image/png']]), 'multipart upload of 12 MiB: ' . json_encode($s->getErrors()));
    $posts = count(array_filter($requests, static fn ($r) => str_starts_with($r, 'POST ')));
    $puts = count(array_filter($requests, static fn ($r) => str_starts_with($r, 'PUT ')));
    $ok($posts === 2 && $puts === 2, "multipart: start + 2 parts + complete ({$posts} POST, {$puts} PUT)");
    // Compared by download: a Cloudflare zone may leave Content-Length out of HEAD responses.
    $got = @file_get_contents($noCache((string)$s->getObjectUrl("{$dir}/big.html")), false, stream_context_create(['http' => ['timeout' => 60, 'header' => "Accept-Encoding: identity\r\n"]]));
    $ok(is_string($got) && strlen($got) === filesize($bigTmp) && md5($got) === md5_file($bigTmp), 'public URL: multipart object complete and identical: ' . (is_string($got) ? strlen($got) : '-') . ' bytes');
    $h = $headers((string)$s->getObjectUrl("{$dir}/big.html"));
    $ok(str_starts_with($h['content-type'] ?? '', 'text/html') && str_starts_with($h['content-disposition'] ?? '', 'attachment'), 'multipart object has the file name\'s headers: ' . json_encode([$h['content-type'] ?? null, $h['content-disposition'] ?? null]));
    @unlink($bigTmp);
    $s = $fresh();
    $ok($s->removeObject("{$dir}/big.html"), 'delete the multipart object: ' . json_encode($s->getErrors()));

    $h = $headers((string)$s->getObjectUrl("{$dir}/upload.txt"));
    $ok($found($h) && str_starts_with($h['content-type'] ?? '', 'text/plain'), 'public URL: upload stored as text/plain, not the browser\'s type: ' . ($h['content-type'] ?? '-'));
    $h = $headers((string)$s->getObjectUrl("{$dir}/page.html"));
    $ok(str_starts_with($h['content-disposition'] ?? '', 'attachment'), 'public URL: html served as attachment: ' . ($h['content-disposition'] ?? '-'));

    // Resized previews through Cloudflare Image Transformations (only when the source has image_transform on).
    $s = $fresh();
    $config = $s->getConfig();
    if ($config && $config->imageTransform) {
        $img = imagecreatetruecolor(400, 300);
        imagefilledrectangle($img, 0, 0, 399, 299, imagecolorallocate($img, 30, 120, 200));
        $pngTmp = tempnam(sys_get_temp_dir(), 'r2ms');
        imagepng($img, $pngTmp);
        $ok($s->uploadObjectsToContainer($dir, [['name' => 'pic.png', 'tmp_name' => $pngTmp, 'error' => 0, 'type' => 'image/png']]), 'upload a 400x300 PNG: ' . json_encode($s->getErrors()));
        @unlink($pngTmp);
        $s = $fresh();
        $grid = $s->getObjectsInContainer($dir);
        $pic = array_values(array_filter($grid, static fn ($r) => $r['name'] === 'pic.png'))[0] ?? [];
        $thumb = (string)($pic['thumb'] ?? '');
        $ok(str_contains($thumb, '/cdn-cgi/image/'), 'grid thumbnail is a transform URL: ' . $thumb);
        $body = @file_get_contents($thumb, false, stream_context_create(['http' => ['timeout' => 20, 'ignore_errors' => true]]));
        $status = $http_response_header[0] ?? 'no response';
        $resized = '';
        foreach ($http_response_header ?? [] as $line) {
            if (stripos($line, 'cf-resized:') === 0) { $resized = trim(substr($line, 11)); }
        }
        $size = is_string($body) ? @getimagesizefromstring($body) : false;
        $ok(str_contains($status, ' 200') && $size !== false, "thumbnail served: {$status}, " . ($size ? "{$size[0]}x{$size[1]} {$size['mime']}" : 'not an image') . ", cf-resized: {$resized}");
        $ok($size !== false && $size[0] <= (int)$modx->getOption('filemanager_thumb_width', null, 100) && $size[1] <= (int)$modx->getOption('filemanager_thumb_height', null, 80) && !str_contains($resized, 'err'), 'thumbnail resized by Cloudflare, not the 400x300 original');
        $s = $fresh();
        $ok($s->removeObject("{$dir}/pic.png"), 'delete the PNG: ' . json_encode($s->getErrors()));
    } elseif ($private) {
        // Private bucket: thumbnails are presigned URLs of the original.
        $img = imagecreatetruecolor(400, 300);
        $pngTmp = tempnam(sys_get_temp_dir(), 'r2ms');
        imagepng($img, $pngTmp);
        $ok($s->uploadObjectsToContainer($dir, [['name' => 'pic.png', 'tmp_name' => $pngTmp, 'error' => 0, 'type' => 'image/png']]), 'upload a PNG to the private bucket: ' . json_encode($s->getErrors()));
        @unlink($pngTmp);
        $s = $fresh();
        $grid = $s->getObjectsInContainer($dir);
        $pic = array_values(array_filter($grid, static fn ($r) => $r['name'] === 'pic.png'))[0] ?? [];
        $thumb = (string)($pic['thumb'] ?? '');
        $ok(str_contains($thumb, 'X-Amz-Signature=') && ($pic['fullRelativeUrl'] ?? '') === "{$dir}/pic.png", 'grid thumbnail is presigned; editors get the plain path');
        $body = @file_get_contents($thumb, false, stream_context_create(['http' => ['timeout' => 20, 'ignore_errors' => true]]));
        $status = $http_response_header[0] ?? 'no response';
        $cache = '';
        foreach ($http_response_header ?? [] as $line) {
            if (stripos($line, 'cache-control:') === 0) { $cache = trim(substr($line, 14)); }
        }
        $size = is_string($body) ? @getimagesizefromstring($body) : false;
        $ok(str_contains($status, ' 200') && $size !== false && $size[0] === 400, "presigned thumbnail served: {$status}, " . ($size ? "{$size[0]}x{$size[1]}" : 'not an image'));
        $ok(str_starts_with($cache, 'private, max-age='), "browser may cache it (signed Cache-Control): {$cache}");
        $tampered = preg_replace('/X-Amz-Expires=\d+/', 'X-Amz-Expires=604800', $thumb);
        $ok(!$found($headers($tampered)), 'a URL with a changed expiry is refused (signature)');
        $r2 = (new ReflectionMethod($s, 'r2'))->invoke($s);
        $expired = $r2->presignedGetUrl("{$dir}/pic.png", time() - 120, 60);
        $h = $headers($expired);
        $ok(str_contains($h['status'], ' 403'), 'an expired URL is refused: ' . $h['status']);
        $plain = str_replace(strstr($thumb, '?'), '', $thumb);
        $ok(!$found($headers($plain)), 'the object cannot be fetched without a signature');
        $ok($s->prepareOutputUrl("{$dir}/pic.png") === '', 'front-end TV output of a private file is empty');
        $s = $fresh();
        $ok($s->removeObject("{$dir}/pic.png"), 'delete the PNG: ' . json_encode($s->getErrors()));
    } else {
        echo "SKIP image_transform is off for this source\n";
    }

    // The PHP API on the real bucket (no test HTTP handler: the SDK's own).
    $api = \R2MediaSource\Api\R2::source($modx, $sourceId);
    $api->write("{$dir}/api/note.txt", 'written by the API');
    $info = $api->info("{$dir}/api/note.txt");
    $ok($info->size === 18 && str_starts_with($info->mimeType, 'text/plain'), 'API: write and info: ' . $info->size . ' bytes, ' . $info->mimeType);
    $ok(array_map(static fn ($e) => $e->name(), $api->list("{$dir}/api")) === ['note.txt'], 'API: list');
    $link = $api->signedUrl("{$dir}/api/note.txt", 120, download: 'Nötiz.txt');
    $body = @file_get_contents($link, false, stream_context_create(['http' => ['timeout' => 15, 'ignore_errors' => true]]));
    $disposition = '';
    foreach ($http_response_header ?? [] as $line) {
        if (stripos($line, 'content-disposition:') === 0) { $disposition = trim(substr($line, 20)); }
    }
    $ok($body === 'written by the API' && str_contains($disposition, "filename*=UTF-8''N%C3%B6tiz.txt"), 'API: signed download link works on R2: ' . $disposition);
    $ok($api->read("{$dir}/api/note.txt") === 'written by the API', 'API: read');
    $api->delete("{$dir}/api/note.txt");
    $ok(!$api->exists("{$dir}/api/note.txt"), 'API: delete');
    try {
        $api->write("{$dir}/api/x.php", '<?php');
        $ok(false, 'API refuses a .php file');
    } catch (\R2MediaSource\Api\R2Exception $e) {
        $ok($e->reason === 'not_allowed', 'API refuses a .php file: ' . $e->reason);
    }

    // Direct uploads with presigned URLs, sent the way a browser would.
    $modx->setOption('upload_maxsize', max((int)$modx->getOption('upload_maxsize'), 64 * 1024 * 1024));
    $client = new \GuzzleHttp\Client(['http_errors' => false, 'timeout' => 120]);
    $put = static function (array $up, string $body, array $headers = null) use ($client): string {
        $r = $client->request('PUT', $up['url'], ['headers' => $headers ?? $up['headers'], 'body' => $body]);
        preg_match('#<Code>([^<]+)#', (string)$r->getBody(), $m);

        return implode(' ', array_filter([(string)$r->getStatusCode(), $m[1] ?? '', $r->getHeaderLine('ETag')], 'strlen'));
    };
    $up = $api->signedUploadUrl("{$dir}/direct/page.html", 300, overwrite: false, size: strlen("<p>direct!"));
    $ok($put($up, '<p>direct</p>', ['Content-Type' => 'text/plain'] + $up['headers']) === '403 SignatureDoesNotMatch', 'direct PUT: a changed Content-Type is refused by R2');
    $ok(str_starts_with($put($up, '<p>direct'), '403'), 'direct PUT: a body of another size than signed is refused');
    $ok(str_starts_with($put($up, '<p>direct!'), '200'), 'direct PUT with the signed headers and size');
    $ok($put($up, '<p>direct!') === '412 PreconditionFailed', 'direct PUT with overwrite: false on an existing file: 412');
    $info = $api->info("{$dir}/direct/page.html");
    $h = $headers($api->signedUrl("{$dir}/direct/page.html", 120));
    $ok($api->verify("{$dir}/direct/page.html") && str_starts_with($info->mimeType, 'text/html') && ($h['content-disposition'] ?? '') === 'attachment', 'stored with the signed type and disposition; verify() true: ' . json_encode([$info->mimeType, $h['content-disposition'] ?? null]));

    $id = $api->startUpload("{$dir}/direct/big.txt");
    $part = 5 * 1024 * 1024;
    $bodies = [1 => str_repeat('1', $part), 2 => str_repeat('2', $part), 3 => 'last part'];
    $parts = [];
    foreach ($bodies as $n => $body) {
        $res = $put($api->signedPartUrl("{$dir}/direct/big.txt", $id, $n, 300), $body);
        $parts[] = ['partNumber' => $n, 'etag' => (string)substr($res, 4)];
        $ok(str_starts_with($res, '200 "'), "presigned part {$n} uploaded: {$res}");
    }
    $api->completeUpload("{$dir}/direct/big.txt", $id, array_reverse($parts));
    $ok($api->info("{$dir}/direct/big.txt")->size === 2 * $part + 9 && $api->verify("{$dir}/direct/big.txt"), '3-part direct upload completed: ' . (2 * $part + 9) . ' bytes');
    $id = $api->startUpload("{$dir}/direct/raced.txt", overwrite: false);
    $res = $put($api->signedPartUrl("{$dir}/direct/raced.txt", $id, 1, 300), 'mine');
    $api->write("{$dir}/direct/raced.txt", 'theirs');
    try {
        $api->completeUpload("{$dir}/direct/raced.txt", $id, [['partNumber' => 1, 'etag' => (string)substr($res, 4)]], overwrite: false);
        $ok(false, 'completeUpload(overwrite: false) over a file created meanwhile');
    } catch (\R2MediaSource\Api\R2Exception $e) {
        $ok($e->reason === 'exists' && $api->read("{$dir}/direct/raced.txt") === 'theirs', 'completeUpload(overwrite: false) over a file created meanwhile: exists, file kept');
    }

    try {
        $api->signedUploadUrl("{$dir}/direct/shell.php");
        $ok(false, 'direct upload of a .php file refused');
    } catch (\R2MediaSource\Api\R2Exception $e) {
        $ok($e->reason === 'not_allowed', 'direct upload of a .php file refused before signing: ' . $e->reason);
    }
    $up = $api->signedUploadUrl("{$dir}/direct/fake.jpg", 300);
    $put($up, '<html><script>alert(1)</script></html>');
    try {
        $api->verify("{$dir}/direct/fake.jpg");
        $ok(false, 'verify() of HTML uploaded as .jpg');
    } catch (\R2MediaSource\Api\R2Exception $e) {
        $ok($e->reason === 'content_mismatch' && !$api->exists("{$dir}/direct/fake.jpg"), 'verify() of HTML uploaded as .jpg: content_mismatch, deleted');
    }
    $late = $api->signedUploadUrl("{$dir}/direct/late.txt", 1);
    sleep(3);
    $ok($put($late, 'late') === '403 ExpiredRequest' && !$api->exists("{$dir}/direct/late.txt"), 'an expired upload URL is refused: 403 ExpiredRequest');
    $api->deleteFolder("{$dir}/direct");
    $ok(!$api->exists("{$dir}/direct/big.txt"), 'API: deleteFolder() of the direct uploads');

    $s = $fresh();
    $ok($s->renameObject("{$dir}/page.html", 'page.txt'), 'rename with new extension (CopyObject REPLACE): ' . json_encode($s->getErrors()));
    $h = $headers((string)$s->getObjectUrl("{$dir}/page.txt"));
    $ok(str_starts_with($h['content-type'] ?? '', 'text/plain') && !isset($h['content-disposition']), 'renamed object has the new name\'s headers: ' . json_encode([$h['content-type'] ?? null, $h['content-disposition'] ?? null]));
    $s = $fresh();
    $ok($s->moveObject("{$dir}/upload.txt", "{$dir}/sub/"), 'move file into subfolder: ' . json_encode($s->getErrors()));
    $s = $fresh();
    $ok($s->renameContainer("{$dir}/sub", 'moved'), 'rename folder (parallel CopyObject + DeleteObjects): ' . json_encode($s->getErrors()));
    $s = $fresh();
    $names = array_map(static fn ($n) => html_entity_decode($n['text']), $s->getContainerList($dir));
    $ok($names === ['moved', 'page.txt'], 'folder contents after the changes: ' . json_encode($names));
    $s = $fresh();
    $ok($s->removeObject("{$dir}/page.txt"), 'delete file: ' . json_encode($s->getErrors()));

    $requests = [];
    $s = $fresh();
    $ok($s->removeContainer($dir), 'delete the test folder with everything in it (DeleteObjects): ' . json_encode($s->getErrors()));
    $s = $fresh();
    $ok($s->getFilesystem()->listContents($dir, true)->toArray() === [], 'test folder is gone');
    @unlink($tmp);
}

echo $fail ? "\n{$fail} FAILED\n" : "\nALL PASSED\n";
exit($fail ? 1 : 0);
