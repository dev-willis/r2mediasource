# R2MediaSource for MODX 3

A MODX 3 extra that adds **Cloudflare R2** as a media source type: public
buckets served from a custom domain, and private buckets that are managed in
the manager only (presigned links that expire).

Requires MODX 3.0+ and PHP 8.1+ with the sodium, fileinfo, mbstring and curl
extensions. It uses the AWS SDK and Flysystem that ship with MODX
core, so the package contains no `vendor/` directory.

> **Status: 1.0.0-pl.** Browsing, previews, viewing, downloading, uploads,
> folders, editing, renaming, moving and deleting, with a folder listing
> cache, optional resized previews (Cloudflare Image Transformations) and
> multipart uploads and copies. **1.1 in progress:** private buckets (done,
> M7), then a PHP API and snippets (M8).

## Why not the core S3 media source?

R2 speaks the S3 API, and core's `modS3MediaSource` accepts a custom endpoint,
but it is a poor fit:

- It reads and writes object ACLs, which R2 does not implement, once per file
  in every listing and on every upload.
- It checks that the bucket exists on every initialize: an extra request on
  every manager request that touches the source.
- Listings make separate metadata requests per file, although the listing
  already returned size and date.
- Uploads load the whole file into memory.

`R2MediaSource` extends `modMediaSource` directly and uses its own Flysystem
adapter (`src/Flysystem/R2Adapter.php`), because core processors call the
Flysystem API directly as well as the media source methods.

| | Requests |
|---|---|
| Page that outputs R2 image/file TVs | none (no S3 client is even built) |
| Open a folder (tree or grid) | 1 `ListObjectsV2` per 1000 entries; none if listed within `listing_cache_ttl` (default 60 s) and nothing was written to the bucket since |
| Manager thumbnails and previews | none to R2; with `image_transform`, the browser loads resized copies from `/cdn-cgi/image/` |
| Private bucket: links in the manager | none: presigned locally; the browser then GETs the file from the R2 API domain |
| View or download a file | 1 `HEAD` + 1 `GET` |
| Upload or create a file | 1 `HEAD` (exists check) + 1 `PUT` |
| Upload over `multipart_threshold` (default 50 MB), *p* parts | 1 `HEAD` + `CreateMultipartUpload` + *p* `UploadPart` (3 in parallel) + `CompleteMultipartUpload`; on failure `AbortMultipartUpload` |
| Create a folder | 1 `ListObjectsV2` (exists check) + 1 `PUT` of the marker |
| Rename or move a file | `HEAD`s + 1 `CopyObject` + 1 `DeleteObject` |
| … over 5 GiB | `HEAD`s + `CreateMultipartUpload` + 1 `UploadPartCopy` per 512 MiB + `CompleteMultipartUpload` + 1 `DeleteObject` |
| Rename, move or delete a folder of *n* objects | ⌈*n*/1000⌉ `ListObjectsV2` + *n* `CopyObject` (8 in parallel; files over 5 GiB in parts, one after another) + ⌈*n*/1000⌉ `DeleteObjects` |
| Any write | also empties the bucket's cached listings (no request) |
| Any ACL call | never |

## Layout

```
_build/
  build.config.sample.php   copy to build.config.php, point at a MODX 3 core
  build.transport.php       builds the transport package into _packages/
  dev.install.php           wires this repo into a local MODX site
  schema.generate.php       regenerates the class map from the schema
  data/settings.php         the namespace's system settings (API token)
  validators/ resolvers/    install-time requirement checks, uninstall refusal
                            while R2 sources exist, uninstall cleanup
core/components/r2mediasource/
  bootstrap.php             autoloader + class map, runs on every request
  schema/                   registers R2MediaSource as a modMediaSource type
  src/Config/               validated, immutable source configuration
  src/Client/               API token lookup, S3 client factory
  src/Flysystem/            R2 adapter (no ACLs, listing-based metadata)
  src/Sources/              the media source class and its xPDO map
  src/Support/              path checks, error descriptions, listing cache,
                            content check, signing windows
  lexicon/ docs/
```

## Development

The repository includes a DDEV project (PHP 8.1, the lowest supported version).
`scripts/setup-local.sh` downloads MODX, lays it out around the component
(MODX `core/` outside the web root, public files in `www/`, both gitignored),
installs it and wires the component in. The admin login is saved to
`.dev-login.txt` (gitignored).

```sh
scripts/setup-local.sh                          # once: https://r2mediasource.ddev.site/manager/
ddev exec php _build/dev.install.php            # re-wire the namespace -> this repo
ddev exec php _build/build.transport.php        # package -> _packages/
ddev exec php _build/schema.generate.php        # after editing the schema
```

### Tests

```sh
ddev exec php tests/config.test.php     # no database: class map, properties, validation
ddev exec php tests/manager.test.php    # dev site: manager processors, error log
ddev exec php tests/browse.test.php     # browsing against an in-process fake R2 (tests/lib/FakeR2.php)
ddev exec php tests/write.test.php      # uploads, folders, renames, moves (also between two buckets), deletes against the fake
```

`tests/live.test.php <source id> [folder] [--write]` runs checks against a real
bucket through a media source configured on the dev site: read-only by
default; `--write` also uploads, renames, moves and deletes inside a new
`r2ms-live-<random>/` folder and removes it afterwards. Give the source its
token in its own properties, or in `core/config/r2mediasource.config.php`
(gitignored) to keep it out of the database.

`tests/package.test.php` installs and uninstalls the built package through
Package Management. Run it only against a disposable MODX site, never the dev
site, whose `core/components/r2mediasource` is this repository:

```sh
for phase in install installed refuse-uninstall reinstall uninstall uninstalled; do
  ddev exec php tests/package.test.php /var/www/html/.pkgtest/core $phase
done
```

To test an upgrade from the previous release (build it first from its tag or
commit: `_packages/` is gitignored, and the test expects
`_packages/r2mediasource-0.4.0-dev.transport.zip`):

```sh
for phase in install-previous upgrade upgraded uninstall uninstalled; do
  ddev exec php tests/package.test.php /var/www/html/.pkgtest/core $phase
done
```

(`.pkgtest/` is gitignored; it holds a second MODX install using the `pkgtest`
database.)

## Security notes

- Create the R2 API token with **Object Read & Write** on **this bucket only**.
- Media source settings are validated before use: the account ID, bucket name,
  prefix (no `.`/`..` segments, backslashes or control characters) and public
  URL (https only, no credentials, query string or fragment).
- Configuration errors are logged with field names only, never values. R2
  errors are logged as operation, code, HTTP status and request ID.
- Paths are checked before any request (`src/Support/PathGuard.php`); the
  configured prefix cannot be escaped.
- Names that core manager templates cannot display safely are hidden: core
  puts file names into HTML and into single-quoted JavaScript (`onclick`)
  with incomplete escaping, and R2 keys can be written by other tools.
- The API token is read from `core/config/r2mediasource.config.php` (by media
  source ID), then the media source's own `access_key_id` and
  `secret_access_key` properties, then the `R2_ACCESS_KEY_ID`/
  `R2_SECRET_ACCESS_KEY` environment variables, then the
  `r2mediasource.access_key_id` and `r2mediasource.secret_access_key` system
  settings. The key ID and secret always come from the same place; a source
  with only one of the two properties filled in is refused rather than falling
  back. The config file and the properties give each source its own token;
  the config file and environment keep it out of the database.
- **A source's secret is never sent back to the browser.** Core sends a
  source's properties to the edit page, and its whole row (properties
  included) to every user with `source_view` through the media source list.
  `R2MediaSource` shows a stored secret as `********` on the edit page, blanks
  it in the list and when a source is duplicated (the copy needs the secret
  entered again), and keeps the stored secret when `********` is saved back.
  It is stored in plain text in the source's row and in MODX's cache, like
  the settings.
- **Settings are not secret in MODX, by design here.** Core sends every
  system setting to every logged-in manager user's browser (`MODx.config`),
  and `[[++key]]` prints any setting on the front end. Manager users can read
  a token kept in the settings; it is stored in plain text. Limit each token
  to the buckets that use it so it grants nothing beyond them, or give each
  source its own token in its properties or the config file.
- The settings are kept on upgrade and removed on uninstall (an uninstall
  resolver also removes them when core would restore them after a reinstall).
- Uninstall is refused while R2 media sources exist, so no source row (and
  no token in its properties) is left behind for a type that no longer
  loads. The check is on every vehicle: xPDO carries on after one vehicle
  refuses, so a single check would leave a half-removed package.
- Content-Type comes from the file name, never from the browser, and
  HTML, SVG, XML and JavaScript are stored as attachments
  (`attachment_extensions`), so a file uploaded to the bucket cannot run
  script on the public domain when opened directly.
- New names must be displayable by the manager and have an allowed
  extension. Files whose names a web server could execute are never moved
  out of R2 into another media source.
- Folder operations are capped (`max_rename_objects`) and never leave a
  folder half moved.
- Uploads must be files PHP received in the request (`is_uploaded_file`).
- Uploaded, created and edited files with an image extension must start with
  that image type's signature (`src/Support/ContentCheck.php`), so HTML or
  script named `.jpg` is refused. Other extensions are not checked; adding
  `X-Content-Type-Options: nosniff` with a Cloudflare Transform Rule on the
  custom domain is recommended in readme.txt.
- SVG image TVs get no preview: core's `System/PhpThumb` would download the
  SVG and echo it from the manager's own domain.
- The listing cache holds only names, sizes and dates, keyed by a hash of
  endpoint, bucket, a per-bucket generation token and folder; any write
  through an R2 source replaces the token.
- `image_transform` URLs are built from integers and the encoded object path
  only; no input reaches the option string.
- **Private buckets** publish nothing: TV output is empty and
  `getObjectUrl()` returns false outside the `mgr` context, so other extras
  cannot hand out links by accident. Manager links are presigned GETs on the
  R2 API domain, valid for `signed_url_ttl`; the URL fields editors insert
  (`fullRelativeUrl`, `urlAbsolute`) are plain paths, never expiring links.
  Signed response overrides are limited to `Cache-Control`.

## License

GPL v2 or later. See `core/components/r2mediasource/docs/license.txt`.
