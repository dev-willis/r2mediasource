# r2mediasource: notes for Claude

MODX 3 extra that adds Cloudflare R2 as a media source. Security and
efficiency are explicit priorities. README.md covers the architecture, the
request-cost table, how to run the tests and the security notes. Read it
before changing behaviour.

**Session state and next steps are in `HANDOFF.md`. Read it first.**

## Decisions already made (don't re-litigate)

- v1 supports public buckets on a custom domain only. Private buckets and
  presigned URLs come in a later release.
- Minimums are MODX 3.0 and PHP 8.1.
- `R2MediaSource` extends `modMediaSource` directly, not
  `modS3MediaSource`. It uses its own Flysystem adapter
  (`src/Flysystem/R2Adapter.php`) on the AWS SDK and Flysystem that ship
  with MODX core, so there's no vendor/ dir.
- No ACL requests, no bucket-exists check on initialize, and no per-file
  HEAD requests in listings.
- The API token lives in system settings `r2mediasource.access_key_id` and
  `r2mediasource.secret_access_key` (text-password, area
  `r2mediasource.credentials`). Overrides are
  `core/config/r2mediasource.config.php` (by source id), then the
  `R2_ACCESS_KEY_ID`/`R2_SECRET_ACCESS_KEY` env vars, then settings. The
  user accepted that manager users can read the token, because core
  exposes settings via `MODx.config`. Don't add encryption.
- Content-Type comes from the file extension, never the browser. HTML, SVG,
  XML and JS files are stored with `Content-Disposition: attachment`
  (configurable with `attachment_extensions`).
- Folder ops are copy-then-delete with rollback, limited by the
  `max_rename_objects` property (default 1000).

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
