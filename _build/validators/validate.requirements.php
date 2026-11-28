<?php
/**
 * Refuses to install on a site that cannot run R2MediaSource, before any file
 * is copied. The S3 client and Flysystem come from MODX core's own
 * vendor directory, so they are checked for rather than shipped.
 *
 * @var \xPDO\Transport\xPDOTransport $transport
 * @var array $options
 */

use xPDO\Transport\xPDOTransport;

if (!$transport->xpdo) {
    return false;
}

/** @var \MODX\Revolution\modX $modx */
$modx = $transport->xpdo;

$action = $options[xPDOTransport::PACKAGE_ACTION] ?? null;
if ($action === xPDOTransport::ACTION_UNINSTALL) {
    return true;
}

$problems = [];

if (PHP_VERSION_ID < 80100) {
    $problems[] = 'PHP 8.1 or later is required (this site runs ' . PHP_VERSION . ').';
}

$version = $modx->getVersionData();
if ((int)($version['version'] ?? 0) < 3) {
    $problems[] = 'MODX 3.0 or later is required (this site runs ' . ($version['full_version'] ?? 'unknown') . ').';
}

foreach ([
    \Aws\S3\S3Client::class => 'the AWS SDK for PHP (aws/aws-sdk-php)',
    \League\Flysystem\Filesystem::class => 'Flysystem (league/flysystem)',
    \League\MimeTypeDetection\ExtensionMimeTypeDetector::class => 'MIME type detection (league/mime-type-detection)',
] as $class => $label) {
    if (!class_exists($class)) {
        $problems[] = "MODX core does not include {$label}.";
    }
}

foreach (['sodium', 'fileinfo', 'mbstring', 'curl'] as $extension) {
    if (!extension_loaded($extension)) {
        $problems[] = "The PHP {$extension} extension is required.";
    }
}

foreach ($problems as $problem) {
    $modx->log(\MODX\Revolution\modX::LOG_LEVEL_ERROR, '[r2mediasource] ' . $problem);
}

return $problems === [];
