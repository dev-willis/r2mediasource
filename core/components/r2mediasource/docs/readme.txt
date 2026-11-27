--------------------
R2MediaSource
--------------------
Version: 0.1.0-dev
Requires: MODX 3.0+, PHP 8.1+ (sodium, fileinfo, mbstring, curl)

Adds Cloudflare R2 as a media source type for public buckets served from a
custom domain.

This is a development build: the media source type can be created and
configured, but buckets cannot be browsed yet.

Setup
  1. In the Cloudflare dashboard, connect a custom domain to the bucket
     (R2 > bucket > Settings > Public access). r2.dev URLs are rate-limited
     and not meant for production.
  2. Create an R2 API token with "Object Read & Write" permission, limited to
     this bucket only. Note the Access Key ID and Secret Access Key.
  3. In MODX, go to Media > Media Sources > Create, choose "Cloudflare R2" and
     fill in the account ID, bucket, public URL and the token's keys.

Uses the AWS SDK and Flysystem S3 adapter bundled with MODX core; it does not
ship its own copies.
