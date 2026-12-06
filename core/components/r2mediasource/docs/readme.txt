--------------------
R2MediaSource
--------------------
Version: 0.3.0-dev
Requires: MODX 3.0+, PHP 8.1+ (sodium, fileinfo, mbstring, curl)

Adds Cloudflare R2 as a media source type for public buckets served from a
custom domain.

This is a development build: browse, preview, view, download, upload,
create folders and text files, edit, rename, move and delete.

Setup
  1. In the Cloudflare dashboard, connect a custom domain to the bucket
     (R2 > bucket > Settings > Public access). r2.dev URLs are rate-limited
     and not meant for production.
  2. Create an R2 API token with "Object Read & Write" permission, limited to
     this bucket only. Note the Access Key ID and Secret Access Key.
  3. In MODX, go to Media > Media Sources > Create, choose "Cloudflare R2" and
     fill in the account ID, bucket and public URL.
  4. Enter the token's keys in the media source's access_key_id and
     secret_access_key properties, or in System Settings, namespace
     "r2mediasource", to share one token between all R2 media sources (or
     in the config file, see below).

API token
  The token is read from the first of these that has one:
    1. core/config/r2mediasource.config.php, keyed by media source ID:
         <?php return [2 => ['access_key_id' => '...', 'secret_access_key' => '...']];
    2. the media source's own access_key_id and secret_access_key properties
    3. the R2_ACCESS_KEY_ID and R2_SECRET_ACCESS_KEY environment variables
    4. the system settings r2mediasource.access_key_id and
       r2mediasource.secret_access_key (a context setting with the same key
       overrides them for that context)
  The key ID and secret always come from the same place: a media source with
  only one of the two properties filled in shows an error instead of using
  another token. The environment and settings are shared by all R2 media
  sources; the properties and the config file give a source its own token.

  A secret saved in the properties shows as ******** and is never sent back
  to the browser. Leave ******** to keep it, type a new one to replace it,
  or clear it to remove it. Duplicating a media source does not copy it.

  Note: MODX does not keep settings secret. Every logged-in manager user can
  read them, and [[++setting]] tags print them on the front end. Create each
  token with access to the buckets that use it only.

Folders
  R2 has no real folders. A folder is an empty "name/" marker object plus
  everything whose key starts with "name/". Renaming, moving or deleting a
  folder therefore changes every file in it, one request per file (run in
  parallel). Folders with more files than the max_rename_objects property
  (default 1000) are refused before anything changes.

Limits
  - Folders show at most 5000 entries.
  - Files over 5 GB cannot be renamed or moved, and uploads are limited to
    5 GB (and to the upload_maxsize system setting).
  - Files over 16 MB cannot be viewed or downloaded through the manager;
    open them from their public URL instead.
  - Names containing ' " < > ` \ or control characters are not listed.

Uses the AWS SDK and Flysystem bundled with MODX core; it does not
ship its own copies.
