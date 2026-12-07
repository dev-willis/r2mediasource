<?php
/**
 * Refuses to uninstall while Cloudflare R2 media sources exist.
 *
 * Without the package their rows would stay in the database (with any API
 * token in their properties), core would log "Could not load class" on every
 * media source list, and TVs using them would quietly fall back to another
 * source. The site owner deletes them, or changes their type, first.
 *
 * Attached to every vehicle: xPDO uninstalls vehicles one by one and carries
 * on after a refusal, so a check on one vehicle alone would leave a partly
 * uninstalled package. With every vehicle refusing, nothing is removed and the
 * package stays installed.
 *
 * Does not refuse when a newer version is installed (removing an old version's
 * record after an upgrade): the newer version's code still runs the sources.
 *
 * @var xPDO\Transport\xPDOTransport $transport
 * @var array $options
 */

use MODX\Revolution\modX;
use MODX\Revolution\Sources\modMediaSource;
use MODX\Revolution\Transport\modTransportPackage;
use xPDO\Transport\xPDOTransport;

if (($options[xPDOTransport::PACKAGE_ACTION] ?? null) !== xPDOTransport::ACTION_UNINSTALL || !$transport->xpdo) {
    return true;
}
$modx = $transport->xpdo;

$self = $modx->getObject(modTransportPackage::class, ['signature' => $transport->signature]);
$installed = $self?->get('installed');
if ($installed && $modx->getCount(modTransportPackage::class, [
    'package_name' => 'r2mediasource',
    'signature:!=' => $transport->signature,
    'installed:>' => $installed,
]) > 0) {
    return true;
}

// Plain rows: no need to instantiate the source classes.
$query = $modx->newQuery(modMediaSource::class, ['class_key' => 'R2MediaSource\\Sources\\R2MediaSource']);
$query->select(['id', 'name']);
$query->sortby('id');
$sources = $query->prepare() && $query->stmt->execute() ? $query->stmt->fetchAll(PDO::FETCH_ASSOC) : null;
if ($sources === null) {
    $modx->log(modX::LOG_LEVEL_ERROR, '[r2mediasource] Could not check for R2 media sources; not uninstalling.');

    return false;
}
if ($sources === []) {
    return true;
}

// Once per uninstall, not once per vehicle.
$flag = 'r2mediasource_uninstall_refused_' . $transport->signature;
if (empty($GLOBALS[$flag])) {
    $GLOBALS[$flag] = true;
    $names = implode(', ', array_map(static fn (array $s) => '"' . $s['name'] . '" (ID ' . $s['id'] . ')', $sources));
    $modx->log(modX::LOG_LEVEL_ERROR, '[r2mediasource] Not uninstalled: these Cloudflare R2 media sources still exist: '
        . $names . '. Delete them, or change their type, under Media > Media Sources, then uninstall again. Nothing was removed.');
}

return false;
