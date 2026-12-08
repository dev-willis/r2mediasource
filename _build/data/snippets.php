<?php
/**
 * Snippets installed by the package (and by dev.install.php). The code of
 * each is a one-line call into R2MediaSource\Snippets.
 */
return [
    'r2Url' => [
        'file' => 'elements/snippets/r2url.snippet.php',
        'description' => 'URL of a file in a Cloudflare R2 media source (presigned for private sources with snippet_access).',
    ],
    'r2List' => [
        'file' => 'elements/snippets/r2list.snippet.php',
        'description' => 'Lists the files of a folder in a Cloudflare R2 media source.',
    ],
];
