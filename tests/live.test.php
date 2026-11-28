<?php
/**
 * Read-only checks against a real Cloudflare R2 bucket, through an R2 media
 * source configured in the manager of the dev site. Makes only list, HEAD and
 * GET requests; never writes.
 *
 * Keep the token out of the database and this repository's tracked files:
 * put it in core/config/r2mediasource.config.php (gitignored), keyed by the
 * media source ID:
 *
 *     <?php return [2 => ['access_key_id' => '…', 'secret_access_key' => '…']];
 *
 * Usage (inside DDEV): php tests/live.test.php <media source id> [folder]
 */

use MODX\Revolution\modUser;
use MODX\Revolution\modX;
use MODX\Revolution\Sources\modMediaSource;
use R2MediaSource\Sources\R2MediaSource;

if (PHP_SAPI !== 'cli' || $argc < 2) {
    exit("Usage: php tests/live.test.php <media source id> [folder]\n");
}
$sourceId = (int)$argv[1];
$folder = $argv[2] ?? '';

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

    $url = $source->getObjectUrl($small['id']);
    $ctx = stream_context_create(['http' => ['method' => 'HEAD', 'timeout' => 10, 'ignore_errors' => true]]);
    @file_get_contents($url, false, $ctx);
    $status = $http_response_header[0] ?? 'no response';
    $ok(str_contains($status, ' 200'), "public URL serves it: {$url} -> {$status}");
} else {
    echo "SKIP no file under 1 MB in \"{$folder}/\" to read\n";
}

echo $fail ? "\n{$fail} FAILED\n" : "\nALL PASSED\n";
exit($fail ? 1 : 0);
