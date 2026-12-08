<?php
/**
 * On uninstall, removes the r2mediasource settings (the API token), the
 * namespace, and the r2Url/r2List snippets with their category, unless
 * another version of the package is still installed.
 *
 * Needed because uninstalling restores objects that existed before the
 * package was installed: after a reinstall or upgrade those are the package's
 * own settings, so the token would otherwise stay in the database after the
 * package is gone, and the snippets too. Runs last (vehicles uninstall in
 * reverse order). The category stays if the site put other elements in it.
 *
 * @var xPDO\Transport\xPDOTransport $transport
 * @var xPDO\xPDOObject $object
 * @var array $options
 */

use MODX\Revolution\modCategory;
use MODX\Revolution\modChunk;
use MODX\Revolution\modNamespace;
use MODX\Revolution\modPlugin;
use MODX\Revolution\modSnippet;
use MODX\Revolution\modTemplate;
use MODX\Revolution\modTemplateVar;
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
$category = $modx->getObject(modCategory::class, ['category' => 'R2MediaSource']);
if ($category) {
    $id = $category->get('id');
    $modx->removeCollection(modSnippet::class, ['name:IN' => ['r2Url', 'r2List'], 'category' => $id]);
    $left = 0;
    foreach ([modSnippet::class, modChunk::class, modPlugin::class, modTemplate::class, modTemplateVar::class, modCategory::class] as $class) {
        $left += $modx->getCount($class, $class === modCategory::class ? ['parent' => $id] : ['category' => $id]);
    }
    if ($left === 0) {
        $category->remove();
    }
}
$modx->getObject(modNamespace::class, 'r2mediasource')?->remove();
$modx->cacheManager->refresh(['system_settings' => []]);

return true;
