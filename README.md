# R2MediaSource for MODX 3

A MODX 3 extra that adds **Cloudflare R2** as a media source type, for public
buckets served from a custom domain. Private buckets (presigned URLs) are
planned for a later release.

Requires MODX 3.0+ and PHP 8.1+ with the sodium, fileinfo, mbstring and curl
extensions. It uses the AWS SDK and Flysystem S3 adapter that ship with MODX
core, so the package contains no `vendor/` directory.

> **Status: 0.1.0-dev.** The media source type can be created and configured.
> Browsing, uploads and file operations are not implemented yet.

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

`R2MediaSource` extends `modMediaSource` directly and avoids all of these.

## Layout

```
_build/
  build.config.sample.php   copy to build.config.php, point at a MODX 3 core
  build.transport.php       builds the transport package into _packages/
  dev.install.php           wires this repo into a local MODX site
  schema.generate.php       regenerates the class map from the schema
  validators/               install-time requirement checks
core/components/r2mediasource/
  bootstrap.php             autoloader + class map, runs on every request
  schema/                   registers R2MediaSource as a modMediaSource type
  src/Config/               validated, immutable source configuration
  src/Sources/              the media source class and its xPDO map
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
```

`tests/package.test.php` installs and uninstalls the built package through
Package Management. Run it only against a disposable MODX site, never the dev
site, whose `core/components/r2mediasource` is this repository:

```sh
for phase in install installed uninstall uninstalled; do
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
- Configuration errors are logged with field names only, never values.
- Planned: credentials encrypted at rest and never returned to the manager;
  risky file types served as attachments; server-side MIME detection.

## License

GPL v2 or later. See `core/components/r2mediasource/docs/license.txt`.
