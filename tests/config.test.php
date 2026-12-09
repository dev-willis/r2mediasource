<?php
/**
 * Database-free checks: class map registration, property definitions, lexicon
 * coverage, SourceConfig validation and the API token lookup order.
 *
 * Usage (inside DDEV): php tests/config.test.php
 */
error_reporting(E_ALL);
set_error_handler(function ($no, $str, $file, $line) { throw new ErrorException($str, 0, $no, $file, $line); });
$repo = dirname(__DIR__) . '/'; $core = $repo . 'core/';
require $core . 'vendor/autoload.php';
$fail = 0;

$ok = function (bool $c, string $m) use (&$fail) { echo ($c ? 'PASS ' : 'FAIL ') . $m . "\n"; if (!$c) $fail++; };

$xpdo = new xPDO\xPDO('mysql:host=localhost;dbname=x;charset=utf8mb4', '', '');
$xpdo->addPackage('MODX\\Revolution', $core . 'src/', null, 'MODX\\');
$xpdo->addPackage('MODX\\Revolution\\Sources', $core . 'src/', null, 'MODX\\');
$modx = $xpdo; $namespace = ['path' => $repo . 'core/components/r2mediasource/'];
require $namespace['path'] . 'bootstrap.php';

$cls = R2MediaSource\Sources\R2MediaSource::class;
$desc = $xpdo->getDescendants(MODX\Revolution\Sources\modMediaSource::class);
$ok(in_array($cls, $desc, true), 'class is a modMediaSource descendant (type list)');
$ok(in_array(MODX\Revolution\Sources\modS3MediaSource::class, $desc, true), 'core types still listed');
$obj = $xpdo->newObject($cls);
$ok($obj instanceof $cls, 'newObject() builds it via class_key');
$ok($obj instanceof R2MediaSource\Sources\mysql\R2MediaSource, 'platform map class used');
$props = $obj->getDefaultProperties();
foreach ($props as $k => $p) { if ($p['name'] !== $k || !isset($p['type'], $p['lexicon'])) $ok(false, "property $k shape"); }
$ok(($props['access_key_id']['value'] ?? null) === '' && ($props['secret_access_key']['value'] ?? null) === '', 'token properties exist, empty by default (system settings used then)');
$settings = require $repo . '_build/data/settings.php';
$ok(array_keys($settings) === [R2MediaSource\Client\CredentialResolver::SETTING_ACCESS_KEY_ID, R2MediaSource\Client\CredentialResolver::SETTING_SECRET_ACCESS_KEY], 'packaged settings match the keys the resolver reads');
$ok(array_unique(array_column($settings, 'xtype')) === ['text-password'], 'token settings are password fields');

// Lexicon: every key referenced exists
$_lang = []; include $namespace['path'] . 'lexicon/en/source.inc.php';
$refs = [];
foreach ($props as $p) { if ($p['lexicon'] === 'r2mediasource:source') $refs[] = $p['desc']; foreach ((array)($p['options'] ?: []) as $o) $refs[] = $o['name']; }
foreach (glob($repo . 'core/components/r2mediasource/src/{,*/}*.php', GLOB_BRACE) as $f) { preg_match_all("/'(r2mediasource\.[a-z_.]*[a-z_])'/", file_get_contents($f), $m); $refs = array_merge($refs, $m[1]); }
$missing = array_diff(array_unique($refs), array_keys($_lang), array_keys($settings)); // setting keys are not lexicon keys
$ok(!$missing, 'all lexicon keys defined' . ($missing ? ': ' . implode(',', $missing) : ''));
$_lang = []; include $namespace['path'] . 'lexicon/en/setting.inc.php';
$need = [];
foreach ($settings as $key => $def) { array_push($need, "setting_{$key}", "setting_{$key}_desc", "area_{$def['area']}"); }
$missing = array_diff(array_unique($need), array_keys($_lang));
$ok(!$missing, 'setting names, descriptions and area translated' . ($missing ? ': ' . implode(',', $missing) : ''));

use R2MediaSource\Config\{SourceConfig as C, InvalidConfigException as E, Jurisdiction as J};
$good = $good0 = ['account_id' => str_repeat('a1', 16), 'bucket' => 'my-bucket', 'public_url' => 'https://Media.Example.com', 'prefix' => '/site//uploads'];
$c = C::fromProperties($good);
$ok($c->publicUrl === 'https://media.example.com/', 'public url normalized: ' . $c->publicUrl);
$ok($c->prefix === 'site/uploads/', 'prefix normalized: ' . $c->prefix);
$ok($c->endpoint() === 'https://' . str_repeat('a1', 16) . '.r2.cloudflarestorage.com', 'default endpoint');
$ok(C::fromProperties(['jurisdiction' => 'eu'] + $good)->endpoint() === 'https://' . str_repeat('a1', 16) . '.eu.r2.cloudflarestorage.com', 'eu endpoint');
$ok($c->multipartThresholdBytes === 50 * 1048576 && $c->listingCacheTtl === 60, 'numeric defaults');
$ok(C::fromProperties(['image_transform' => 'false'] + $good)->imageTransform === false, "'false' string is false");
$ok(C::fromProperties($good + ['attachment_extensions' => ' .HTML, svg,,bad ext,js'])->attachmentExtensions === ['html', 'svg', 'js'], 'extension list cleaned');
$ok(C::fromProperties(['public_url' => 'https://cdn.example.com/a/b'] + $good)->publicUrl === 'https://cdn.example.com/a/b/', 'url with path');

$bad = [
  'account_id' => ['', 'xyz', str_repeat('g', 32), str_repeat('a', 33)],
  'bucket' => ['ab', 'My-Bucket', '-abc', 'abc-', 'a_b_c', str_repeat('a', 64)],
  'prefix' => ['../x', 'a/../b', 'a/./b', 'a\\b', "a\0b", "a\nb", 'a /b', 'a/ b', str_repeat('a', 513), "\xff\xfe"],
  'public_url' => ['', 'http://media.example.com', 'https://', 'https://user:pw@media.example.com', 'https://media.example.com/?x=1',
                   'https://media.example.com/#f', 'javascript:alert(1)', '//media.example.com', 'https://media.example.com/a/../b',
                   "https://media.example.com/\nx", 'https://localhost/', 'https://exa mple.com/', 'https://media.example.com\\@evil.com/'],
  'jurisdiction' => ['us', ''],
  'listing_cache_ttl' => ['-1', '3601', '1.5', 'abc'],
  'multipart_threshold' => ['4', '0', 'x'],
  'max_rename_objects' => ['0', '-5'],
];
foreach ($bad as $field => $values) foreach ($values as $v) {
  try { C::fromProperties([$field => $v] + $good); $ok(false, "rejects $field=" . json_encode($v)); }
  catch (E $e) { if (!isset($e->errors[$field]) || count($e->errors) !== 1) $ok(false, "error keyed to $field for " . json_encode($v)); }
}
$ok(true, 'bad inputs rejected (' . array_sum(array_map('count', $bad)) . ' cases)');
try { C::fromProperties(['secret_access_key' => 'SuperSecret']); } catch (E $e) { $ok(!str_contains($e->getMessage(), 'SuperSecret'), 'exception message carries no values'); }
$t = C::fromProperties(['account_id' => ' ' . str_repeat('AB', 16) . "\n", 'bucket' => " my-bucket \n", 'prefix' => ' a/b '] + $good);
$ok($t->accountId === str_repeat('ab', 16) && $t->bucket === 'my-bucket' && $t->prefix === 'a/b/', 'outer whitespace trimmed, account id lower-cased');
// Token lookup order: config file (by source ID), source properties, environment, settings.
// A place with either value is used even if incomplete: never half from one place, half from another.
use R2MediaSource\Client\CredentialResolver as R;
use R2MediaSource\Client\Credentials as T;
$cfg = sys_get_temp_dir() . '/r2ms-cfgtest-' . bin2hex(random_bytes(4)) . '.php';
file_put_contents($cfg, "<?php return [7 => ['access_key_id' => 'FILE-KEY', 'secret_access_key' => 'FILE-SECRET']];");
$env = ['R2_ACCESS_KEY_ID' => 'ENV-KEY', 'R2_SECRET_ACCESS_KEY' => 'ENV-SECRET'];
$settings = static fn (string $k) => ['r2mediasource.access_key_id' => 'SET-KEY', 'r2mediasource.secret_access_key' => 'SET-SECRET'][$k] ?? '';
$props = ['access_key_id' => 'PROP-KEY', 'secret_access_key' => 'PROP-SECRET'];
$withEnv = new R($cfg, static fn (string $n) => $env[$n] ?? false);
$noEnv = new R($cfg, static fn () => false);
$from = static fn (?T $t) => $t ? $t->accessKeyId . '@' . $t->origin : 'none';
$ok($from($withEnv->resolve(7, $settings, $props)) === 'FILE-KEY@' . T::SOURCE_CONFIG_FILE, 'config file entry first');
$ok($from($withEnv->resolve(8, $settings, $props)) === 'PROP-KEY@' . T::SOURCE_PROPERTIES, 'then the source properties');
$ok($from($withEnv->resolve(8, $settings, [])) === 'ENV-KEY@' . T::SOURCE_ENVIRONMENT, 'then the environment');
$ok($from($noEnv->resolve(8, $settings, ['access_key_id' => ' ', 'secret_access_key' => ''])) === 'SET-KEY@' . T::SOURCE_SETTINGS, 'then the settings (blank properties count as empty)');
$ok($withEnv->resolve(8, $settings, ['access_key_id' => 'PROP-KEY']) === null, 'properties with only a key ID: no token, no fallback');
$ok($withEnv->resolve(8, $settings, ['access_key_id' => 'PROP-KEY', 'secret_access_key' => "bad secret\n"]) === null, 'unusable property values: no token, no fallback');
$ok($noEnv->resolve(8, $settings, ['access_key_id' => " PROP-KEY\n", 'secret_access_key' => ' PROP-SECRET '])?->secretAccessKey() === 'PROP-SECRET', 'pasted property values trimmed');
unlink($cfg);
// Content check signatures (R2MediaSource\Support\ContentCheck).
use R2MediaSource\Support\ContentCheck as CC;
$avif = pack('N', 28) . 'ftypavif' . "\0\0\0\0" . 'avifmif1miaf';
$avifCompat = pack('N', 32) . 'ftypmif1' . "\0\0\0\0" . 'mif1avifmiafMA1B';
$heic = pack('N', 24) . 'ftypheic' . "\0\0\0\0" . 'mif1heic';
$good = ['jpg' => "\xFF\xD8\xFF\xE0", 'jpeg' => "\xFF\xD8\xFF\xDB", 'png' => "\x89PNG\r\n\x1A\n", 'gif' => 'GIF87a', 'webp' => "RIFF\x10\0\0\0WEBPVP8 ",
    'avif' => $avif, 'bmp' => 'BM....', 'ico' => "\0\0\1\0\1\0", 'tif' => "II*\0", 'tiff' => "MM\0*"];
$allGood = true;
foreach ($good as $ext => $head) { $allGood = $allGood && CC::applies($ext) && CC::matches($ext, $head) && CC::matches(strtoupper($ext), $head); }
$ok($allGood, 'every checked image type accepts its own signature, any case');
$ok(CC::matches('avif', $avifCompat) && !CC::matches('avif', $heic), 'AVIF: brand found among compatible brands; HEIC is not AVIF');
$bad = ['jpg' => '<html>', 'png' => "\xFF\xD8\xFF", 'gif' => 'GIF90a', 'webp' => "RIFF\0\0\0\0WAVE", 'avif' => '', 'bmp' => 'MB', 'ico' => "\0\0\2\0", 'tiff' => 'II+'];
$noneBad = true;
foreach ($bad as $ext => $head) { $noneBad = $noneBad && !CC::matches($ext, $head); }
$ok($noneBad, 'other content under an image extension refused');
$ok(!CC::applies('svg') && !CC::applies('txt') && CC::matches('txt', '<html>'), 'SVG and non-image extensions are not checked');

// Image transformations need a Cloudflare zone, not r2.dev.
try { C::fromProperties(['image_transform' => '1', 'public_url' => 'https://pub-abc.r2.dev/'] + $good0); $ok(false, 'image_transform with r2.dev refused'); }
catch (E $e) { $ok(array_keys($e->errors) === ['image_transform'], 'image_transform with r2.dev refused, error on that field only'); }
$ok(C::fromProperties(['image_transform' => '0', 'public_url' => 'https://pub-abc.r2.dev/'] + $good0)->publicUrl === 'https://pub-abc.r2.dev/', 'r2.dev is fine without transformations');
$ok(C::isR2DevUrl('https://PUB-1.R2.DEV/x') && !C::isR2DevUrl('https://r2.dev.example.com/') && !C::isR2DevUrl('https://notr2.dev.example.com/'), 'r2.dev detection: host suffix only, any case');
$t = C::fromProperties(['image_transform' => '1', 'public_url' => 'https://img.example.com/media/', 'prefix' => 'a b/'] + $good0);
$ok($t->transformUrl('c/d#e.jpg', 120, 0) === 'https://img.example.com/cdn-cgi/image/width=120,height=1,fit=scale-down,format=auto/media/a%20b/c/d%23e.jpg', 'transformUrl: path and prefix encoded, sizes at least 1');
// Private buckets.
$priv = ['bucket_access' => 'private', 'public_url' => ''] + $good0;
$pc = C::fromProperties($priv);
$ok($pc->private && $pc->publicUrl === '' && $pc->signedUrlTtl === 3600 && $pc->privateThumbMaxBytes === 2 * 1024 * 1024, 'private source: no public URL needed; defaults 3600 s and 2 MB');
$ok(!C::fromProperties($good0)->private && C::fromProperties(['bucket_access' => ' PUBLIC '] + $good0)->publicUrl === 'https://media.example.com/', 'public is the default; value trimmed, any case');
$errorsFor = static function (array $p): array { try { C::fromProperties($p); return []; } catch (E $e) { return array_keys($e->errors); } };
$ok($errorsFor(['bucket_access' => 'secret'] + $good0) === ['bucket_access'], 'unknown bucket_access refused');
$ok($errorsFor(['bucket_access' => 'private'] + $good0) === ['public_url'], 'private with a public URL refused (it would look public)');
$ok($errorsFor(['image_transform' => '1'] + $priv) === ['image_transform'], 'private with image_transform refused');
$ok($errorsFor(['signed_url_ttl' => '59'] + $priv) === ['signed_url_ttl'] && $errorsFor(['signed_url_ttl' => '604801'] + $priv) === ['signed_url_ttl'] && $errorsFor(['signed_url_ttl' => 'x'] + $priv) === ['signed_url_ttl'], 'signed_url_ttl outside 60..604800 refused');
$ok(C::fromProperties(['signed_url_ttl' => '604800', 'private_thumb_max_mb' => '0'] + $priv)->privateThumbMaxBytes === 0, '7 days and 0 MB accepted');
$ok($errorsFor(['private_thumb_max_mb' => '-1'] + $priv) === ['private_thumb_max_mb'] && $errorsFor(['private_thumb_max_mb' => '1025'] + $priv) === ['private_thumb_max_mb'], 'private_thumb_max_mb outside 0..1024 refused');
$ok(C::fromProperties($good0)->uploadMaxBytes === null && C::fromProperties(['upload_max_mb' => ' '] + $good0)->uploadMaxBytes === null, 'upload_max_mb empty: the site setting applies');
$ok(C::fromProperties(['upload_max_mb' => '0.5'] + $good0)->uploadMaxBytes === 524288 && C::fromProperties(['upload_max_mb' => ' 200 '] + $good0)->uploadMaxBytes === 200 * 1024 * 1024
    && C::fromProperties(['upload_max_mb' => '5237760'] + $good0)->uploadMaxBytes === C::MAX_OBJECT_BYTES, 'upload_max_mb: decimals, trimmed, up to R2\'s largest object');
$bad = [];
foreach (['0', '0.0000001', '-1', 'abc', '1e3', '1,5', '5237761', '99999999'] as $v) {
    if ($errorsFor(['upload_max_mb' => $v] + $good0) !== ['upload_max_mb']) {
        $bad[] = $v;
    }
}
$ok($bad === [], 'upload_max_mb: zero, negative, non-numbers and more than R2 holds refused: ' . json_encode($bad));
$defaults = $xpdo->newObject($cls)->getDefaultProperties();
$ok(($defaults['upload_max_mb']['value'] ?? null) === '', 'upload_max_mb property, empty by default');
$w = R2MediaSource\Support\SigningWindow::for(1_000_000_123, 3600);
$ok($w === ['start' => 999_999_000, 'expires' => 1_000_002_600, 'maxAge' => 1800], 'signing window: start rounded down to half the TTL');
$ok(R2MediaSource\Support\SigningWindow::for(1_000_000_799, 3600)['start'] === 999_999_000 && R2MediaSource\Support\SigningWindow::for(1_000_000_800, 3600)['start'] === 1_000_000_800, 'same start within a window, next window after half the TTL');
$ok(R2MediaSource\Support\SigningWindow::for(5, 1)['expires'] === 6, 'a 1 s TTL still works');
echo $fail ? "\n$fail FAILED\n" : "\nALL PASSED\n"; exit($fail ? 1 : 0);
