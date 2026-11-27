<?php
/**
 * R2MediaSource bootstrap.
 *
 * MODX 3 includes this file on every request for each registered namespace.
 * Keep it cheap: register the autoloader and the class map only. Nothing here
 * touches the network or reads credentials.
 *
 * @var \MODX\Revolution\modX $modx
 * @var array $namespace
 */

\MODX\Revolution\modX::getLoader()->addPsr4('R2MediaSource\\', $namespace['path'] . 'src/');

// Adds R2MediaSource to the modMediaSource class map so it is offered as a
// media source type and can be loaded by class_key.
$modx->addPackage('R2MediaSource\\Sources', $namespace['path'] . 'src/', null, 'R2MediaSource\\');
