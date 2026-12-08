<?php

namespace R2MediaSource\Client;

use Aws\Signature\S3SignatureV4;

/**
 * Presigns a request with every header it carries signed.
 *
 * The SDK's presigner leaves Content-Type, Content-Length and If-None-Match
 * out of the signature on purpose (they are on its header blacklist and
 * presign deny list), so a presigned PUT made with it lets the uploader send
 * any type, size or overwrite. Direct uploads need those fixed: the caller
 * builds a request holding exactly the headers to sign, and the uploader
 * must send each of them unchanged or R2 answers 403 SignatureDoesNotMatch.
 *
 * @internal
 */
final class UploadSigner extends S3SignatureV4
{
    public function __construct(string $region)
    {
        parent::__construct('s3', $region);
    }

    protected function getHeaderBlacklist()
    {
        return [];
    }

    protected function getPresignHeaderDenyList()
    {
        return [];
    }
}
