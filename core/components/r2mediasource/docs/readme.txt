--------------------
R2MediaSource
--------------------
Version: 1.2.0-pl
Requires: MODX 3.0+, PHP 8.1+ (sodium, fileinfo, mbstring, curl)

Adds Cloudflare R2 as a media source type: public buckets served from a
custom domain, and private buckets managed in the manager only.

Browse, preview, view, download, upload, create folders and text files,
edit, rename, move and delete, with cached folder listings, optional resized
previews and multipart uploads. Each media source can use its own bucket and
API token.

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

Properties
  account_id          Cloudflare account ID (32 hex characters, on the R2
                      overview page).
  access_key_id,      This source's own R2 API token (see "API token").
  secret_access_key
  jurisdiction        Default, EU or FedRAMP: the jurisdiction the bucket
                      was created in. It selects the API endpoint.
  bucket              Bucket name.
  bucket_access       Public (default) or Private (see "Private buckets").
  prefix              Optional folder inside the bucket to use as this
                      source's root; users cannot leave it.
  public_url          https URL the bucket is served from (a custom domain).
  image_transform     Resized manager previews (see below). Default off.
  signed_url_ttl      Private buckets: seconds the manager's links stay
                      valid, 60-604800. Default 3600.
  private_thumb_max_mb  Private buckets: largest image (MB) shown as a
                      thumbnail; bigger ones show an icon. Default 2.
  listing_cache_ttl   Seconds to cache folder listings, 0-3600. Default 60.
  upload_max_mb       Largest upload in MB for this source, decimals
                      allowed (0.5 = 512 KB). Empty (default): the
                      upload_maxsize system setting. It replaces that
                      setting for this source, higher or lower. Manager
                      uploads can still not exceed upload_maxsize (the
                      upload dialog checks it in the browser), so a higher
                      value only helps PHP API and direct uploads.
  multipart_threshold Upload size in MB above which uploads go in parts.
                      Default 50, minimum 5.
  max_rename_objects  Largest folder that can be renamed, moved or deleted.
                      Default 1000.
  attachment_extensions  Extensions served as downloads rather than shown
                      in the browser. Default html,htm,xhtml,shtml,xml,
                      svg,svgz,js,mjs.
  snippet_access      Private buckets: let the snippets link to files.
                      Default off.
  The usual allowedFileTypes, imageExtensions, skipFiles and skipExtensions
  work as on a file media source.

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

Private buckets
  Set bucket_access to Private and leave public_url empty for a bucket with
  no public access (no custom domain, r2.dev turned off).
    - The manager shows, previews and opens files through presigned links
      on the R2 API domain that expire after signed_url_ttl seconds. Links
      are reused for half that time so the browser can cache thumbnails.
      Signing needs no request to R2.
    - Thumbnails load the original file (resized previews need a public
      URL), so images over private_thumb_max_mb show an icon.
    - Nothing is published: image and file TVs output nothing for a
      private source (a warning is logged), and media source URLs used by
      other extras are empty outside the manager.
    - Choosing a private file in a rich-text editor inserts its plain path,
      not a link that would stop working after an hour.

Snippets
  r2Url: the URL of one file.
    [[r2Url? &source=`3` &path=`docs/report.pdf`]]
    [[!r2Url? &source=`Private files` &path=`docs/report.pdf` &expires=`600` &download=`Report.pdf`]]
    &source   media source ID or name
    &path     file path in the source
    &expires  private sources: seconds the link is valid (default: the
              source's signed_url_ttl)
    &download private sources: the browser saves the file under this name

  r2List: the files of a folder.
    [[r2List? &source=`3` &folder=`downloads` &tpl=`fileRow` &sortby=`modified` &sortdir=`desc`]]
    &folder ('' for the root), &tpl (chunk; without it a <ul> of links),
    &extensions (e.g. `pdf,zip`), &sortby (name, modified, size), &sortdir
    (asc, desc), &limit (0: all), &offset, &expires, &outputSeparator,
    &toPlaceholder.
    Chunk placeholders (HTML-escaped): [[+name]], [[+path]], [[+url]],
    [[+size]], [[+size_formatted]], [[+modified]] (Unix time), [[+ext]],
    [[+idx]]. Folders, skipFiles/skipExtensions and unsafe names are left
    out. Listings use the listing cache.

  Public sources give public URLs. Private sources give links that expire,
  and only if the source's snippet_access property is on: anyone who can
  edit a resource can place a snippet tag. Call snippets on private sources
  uncached ([[!r2Url]], [[!r2List]]), or a cached page keeps links that
  have expired. Problems give empty output and a line in the error log.

PHP API
  Snippets, plugins and other extras can use R2MediaSource\Api\R2:
    $files = \R2MediaSource\Api\R2::source($modx, 3);
    $url = $files->signedUrl('docs/report.pdf', 600);
  It lists, reads, writes, uploads, moves, copies and deletes with the same
  safety rules as the manager (but no user permission checks). See the
  README on GitHub for the reference.

Direct uploads
  With the PHP API, your code can let a browser upload straight to R2
  (signedUploadUrl(), or startUpload()/signedPartUrl()/completeUpload() for
  big files). Your code decides who may upload. Call verify() after each
  upload: it runs the image check, enforces the upload limit
  (upload_max_mb, else upload_maxsize) and refreshes
  listings.

  Browsers need a CORS rule on the bucket (Cloudflare dashboard: R2 > the
  bucket > Settings > CORS Policy):
    [
      {
        "AllowedOrigins": ["https://www.example.com"],
        "AllowedMethods": ["PUT"],
        "AllowedHeaders": ["Content-Type", "Content-Disposition", "If-None-Match"],
        "ExposeHeaders": ["ETag"],
        "MaxAgeSeconds": 3600
      }
    ]
  - AllowedHeaders: the headers signedUploadUrl() tells the browser to send.
    If-None-Match is needed only with overwrite false.
  - ExposeHeaders ETag: multipart only; the script must read each part's
    ETag to complete the upload.
  - Add GET only if your pages also fetch() files from the bucket.
  - The JSON above is the dashboard's format. Wrangler
    (npx wrangler r2 bucket cors set <bucket> --file cors.json) uses a
    different one: see https://developers.cloudflare.com/r2/buckets/cors/
  - A new rule can take up to 30 seconds to apply. An expired upload URL
    fails without CORS headers, so browser script sees a network error
    rather than a 403.

  Incomplete multipart uploads keep their parts until completed or aborted.
  R2's default lifecycle rule aborts them 7 days after they start. To free
  space sooner, add a rule (bucket > Settings > Object lifecycle rules) that
  aborts incomplete multipart uploads after 1 day, limited to your upload
  prefix if you like.

Folders
  R2 has no real folders. A folder is an empty "name/" marker object plus
  everything whose key starts with "name/". Renaming, moving or deleting a
  folder therefore changes every file in it, one request per file (run in
  parallel). Folders with more files than the max_rename_objects property
  (default 1000) are refused before anything changes.

Folder listing cache
  Folder listings are kept in the MODX cache for listing_cache_ttl seconds
  (default 60, at most 3600; 0 turns the cache off), so opening a folder
  again, or the tree and the grid of the same folder, needs no request to R2.
  Any change made through an R2 media source empties the cache for that
  whole bucket at once. Changes made by other tools (the Cloudflare
  dashboard, rclone, scripts) show once the time runs out, or straight away
  after Site > Clear Cache. Use 0 if they must always show at once.

Resized previews (image_transform)
  By default, thumbnails and previews in the manager load the full-size
  original. With image_transform on, they are resized by Cloudflare Image
  Transformations instead (/cdn-cgi/image/ on the public URL), and TV image
  previews download an 800 px copy rather than the original. This needs:
    - a custom domain on a Cloudflare zone as the public URL (r2.dev URLs
      cannot be used: the source shows a configuration error), and
    - Images > Transformations enabled for that zone in the dashboard.
  Cloudflare counts each image at each size as one unique transformation:
  5,000 a month are free, then they are billed (see Cloudflare's pricing).
  Each image uses at most three sizes (grid, preview, tree tooltip).
  JPEG, PNG, GIF, WebP and AVIF are resized; SVG and others are shown as
  they are. SVG image TVs show no preview, because core would download the
  SVG and serve it from the manager's own domain; the TV itself works as
  usual.

Large files
  Uploads larger than multipart_threshold MB (default 50, minimum 5) are sent
  in parts, three at a time, each part retried on its own. If an upload
  fails it is cancelled, so no parts are left behind. If PHP stops in the
  middle, R2 removes the unfinished upload after 7 days (a default rule on
  every bucket: keep it, under bucket > Settings > Object lifecycle rules).
  Renaming or moving a file over 5 GB copies it in 512 MB parts.

  A file still has to get to the server first: PHP's upload_max_filesize
  and post_max_size, the web server's request size limit and, if the site
  is behind Cloudflare, Cloudflare's 100 MB request limit (Free and Pro
  plans) all apply before this extra sees the file. Very large files are
  best put in the bucket with another tool.

Content check
  Files with an image extension (jpg, jpeg, png, gif, webp, avif, bmp, ico,
  tif, tiff) must start like that kind of image when they are uploaded,
  created or edited; anything else (for example HTML named .jpg) is refused.
  Other extensions are not checked. For defence in depth, add the response
  header "X-Content-Type-Options: nosniff" to the custom domain with a
  Cloudflare Transform Rule (Rules > Transform Rules > Modify Response
  Header).

Limits
  - Folders show at most 5000 entries.
  - Uploads are limited by the source's upload_max_mb, else the
    upload_maxsize system setting (and R2's object size limit of about
    5 TB). The PHP API's write() and upload() are limited only when
    upload_max_mb is set.
  - Files written to the bucket by other tools are not checked.
  - Files over 16 MB cannot be viewed or downloaded through the manager;
    open them from their public URL instead.
  - Names containing ' " < > ` \ or control characters are not listed.

Upgrading and uninstalling
  Upgrading keeps every media source, its properties and the API token.
  Uninstalling is refused while any Cloudflare R2 media source exists (the
  error log names them), so no source is left behind pointing at a type
  that no longer exists, with its token still in the database. Delete those
  sources, or change their type, under Media > Media Sources first.
  Uninstalling removes the r2mediasource system settings (and any token in
  them). After an upgrade, Package Management also lists the older version:
  remove that one too to finish.

Uses the AWS SDK and Flysystem bundled with MODX core; it does not
ship its own copies.
