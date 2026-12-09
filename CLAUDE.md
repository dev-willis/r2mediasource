# r2mediasource: notes for Claude

MODX 3 extra that adds Cloudflare R2 as a media source. Security and
efficiency are explicit priorities. README.md covers the architecture, the
request-cost table, how to run the tests and the security notes. Read it
before changing behaviour.

**Session state and next steps are in `HANDOFF.md`. Read it first.**

## Decisions already made (don't re-litigate)

- Public buckets are served from a custom domain. Private buckets
  (`bucket_access` = private, since 1.1) are **manager-only**: presigned
  GETs in the manager, nothing published (TV output empty, `getObjectUrl()`
  false outside `mgr`, editors get plain paths). Front-end use only on
  purpose, through the PHP API or snippets (M8), and snippets only for
  sources with `snippet_access` on. Design: `design/M7.md`.
- Minimums are MODX 3.0 and PHP 8.1.
- `R2MediaSource` extends `modMediaSource` directly, not
  `modS3MediaSource`. It uses its own Flysystem adapter
  (`src/Flysystem/R2Adapter.php`) on the AWS SDK and Flysystem that ship
  with MODX core, so there's no vendor/ dir.
- No ACL requests, no bucket-exists check on initialize, and no per-file
  HEAD requests in listings.
- The API token is looked up in this order (first place with a value
  wins; key ID and secret always come from the same place):
  `core/config/r2mediasource.config.php` (by source id), the media
  source's own `access_key_id`/`secret_access_key` properties (added
  2026-12-06 so each source can have its own bucket token from the
  manager), the `R2_ACCESS_KEY_ID`/`R2_SECRET_ACCESS_KEY` env vars, then
  the system settings `r2mediasource.access_key_id`/`secret_access_key`
  (text-password, area `r2mediasource.credentials`). Only one of the two
  source properties filled in is an error, never a fallback.
- A source's secret never goes back to the browser: `getProperties()`
  shows `********`, `toArray()` (source list, duplicate) blanks it, and
  `setProperties()` keeps the stored secret when `********` comes back.
  The user accepted that tokens are stored in plain text and that manager
  users can read the settings token (core exposes settings via
  `MODx.config`). Don't add encryption.
- Content-Type comes from the file extension, never the browser. HTML, SVG,
  XML and JS files are stored with `Content-Disposition: attachment`
  (configurable with `attachment_extensions`).
- Folder ops are copy-then-delete with rollback, limited by the
  `max_rename_objects` property (default 1000).
- Uninstall is refused while R2 media sources exist (decided 2026-12-07);
  the check (`_build/validators/validate.uninstall.php`) sits on every
  vehicle. Don't delete sources on uninstall.
- 1.0.0-pl is published as a GitHub release and on the MODX extras
  repository (David submits to extras.modx.com).
- The PHP API (`src/Api/`) is public and semver from 1.1.0; everything else
  is `@internal`. It checks no user permissions (trusted code) but always
  applies the manager's write rules. `signedUrl(download:)` only ever sets
  `attachment`. Snippet logic lives in `src/Snippets/`; the snippet bodies
  are one-line calls. Snippets on private sources need `snippet_access`.
- Direct uploads (M9, `design/M9.md`, approved 2026-12-08): presigned PUTs
  sign Content-Type, disposition, `If-None-Match` and the size with our own
  `Client/UploadSigner` (the SDK's presigner drops those headers; checked
  live). `overwrite: false` is enforced by R2 (`If-None-Match: *`, on
  completion for multipart). `verify()` deletes files that fail the image
  check or exceed `upload_maxsize`. ETags come from the client (CORS
  `ExposeHeaders: ETag`), not ListParts.
- Per-source upload limit (2026-12-09): `upload_max_mb` **replaces**
  `upload_maxsize` for its source, higher or lower (David's choice over
  "stricter only"); `R2MediaSource::maxUploadBytes()` is the one place it is
  computed. API `write()`/`upload()` check it only when it is set (no limit
  in 1.1). Core's upload dialog still caps manager uploads at
  `upload_maxsize` in the browser.

## Working rules

- Commit only when the user asks. Git author is djw. End commit messages
  with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
  Milestones are committed one each ("Milestone N: …").
- Run everything inside DDEV: `ddev exec php …`. `ddev exec php -r` mangles
  `$`, so write scratch scripts to a file instead.
- Never run a package uninstall against the dev site, because its
  `core/components/r2mediasource` is this repo. Use the disposable
  `.pkgtest/` install (db `pkgtest`).
- After editing lexicon files, clear `core/cache/lexicon_topics/` or the
  new keys show raw.
- Keep the README request table, readme.txt and changelog.txt in step with
  behaviour changes.
