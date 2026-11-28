<?php
/**
 * System settings of the r2mediasource namespace, shared by build.transport.php
 * and dev.install.php. Values are installed empty and kept on upgrade.
 */

return [
    'r2mediasource.access_key_id' => ['xtype' => 'text-password', 'area' => 'r2mediasource.credentials'],
    'r2mediasource.secret_access_key' => ['xtype' => 'text-password', 'area' => 'r2mediasource.credentials'],
];
