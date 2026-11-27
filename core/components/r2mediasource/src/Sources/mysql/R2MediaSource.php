<?php
namespace R2MediaSource\Sources\mysql;

use xPDO\xPDO;

class R2MediaSource extends \R2MediaSource\Sources\R2MediaSource
{

    public static $metaMap = array (
        'package' => 'R2MediaSource\\Sources',
        'version' => '3.0',
        'extends' => 'MODX\\Revolution\\Sources\\modMediaSource',
        'tableMeta' => 
        array (
            'engine' => 'InnoDB',
        ),
        'fields' => 
        array (
        ),
        'fieldMeta' => 
        array (
        ),
    );

}
