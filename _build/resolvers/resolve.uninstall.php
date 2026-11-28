<?php
/**
 * On uninstall, removes the r2mediasource settings (the API token) and the
 * namespace, unless another version of the package is still installed.
 *
 * Needed because uninstalling restores objects that existed before the
 * package was installed: after a reinstall or upgrade those are the package's
 * own settings, so the token would otherwise stay in the database after the
 * package is gone. Runs last (vehicles uninstall in reverse order).
 *
 * @var xPDO\Transport\xPDOTransport $transport
 * @var xPDO\xPDOObject $object
 * @var array $options
 */

use MODX\Revolution\modNamespace;
use MODX\Revolution\modSystemSetting;
use MODX\Revolution\Transport\modTransportPackage;
use xPDO\Transport\xPDOTransport;

if (($options[xPDOTransport::PACKAGE_ACTION] ?? null) !== xPDOTransport::ACTION_UNINSTALL) {
    return true;
}
$modx = $object->xpdo;

$others = $modx->getCount(modTransportPackage::class, [
    'package_name' => 'r2mediasource',
    'signature:!=' => $transport->signature,
    'installed:!=' => null,
]);
if ($others > 0) {
    return true;
}

$modx->removeCollection(modSystemSetting::class, ['namespace' => 'r2mediasource']);
$modx->getObject(modNamespace::class, 'r2mediasource')?->remove();
$modx->cacheManager->refresh(['system_settings' => []]);

return true;
