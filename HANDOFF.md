# Handoff: where things stand (2026-12-07)

## Milestones

| # | Scope | State |
|---|---|---|
| 1 | Skeleton: register the media source type | committed `e47ab48` |
| 2 | R2 client, token settings, read-only browsing | committed `2ae8147` |
| 3 | Writes: upload, folders, edit, rename, move (incl. cross-source), delete | committed `1536bbb` |
| – | Per-source API tokens, two-bucket tests, first live test | committed `b1e4e12` |
| 4 | Content-type policy | done: headers in M3, the content check in M5 |
| 5 | Listing cache, image transforms, multipart uploads and copies, content check | committed `bb4e49b`; design in `design/M5.md` |
| 6 | Build, docs, tests polish, release 1.0.0-pl | committed `f559d8c`, tagged `v1.0.0-pl`, GitHub release |
| 7 | Private buckets (manager-only, presigned URLs) | committed `138112e`; private live test not yet run |
| 8 | PHP API and snippets | committed ("Milestone 8"), tested on the fake, package and public source 81 |
| 9 | Direct uploads (presigned PUT and multipart) in the API | committed ("Milestone 9"), released in `v1.1.0-pl`; design `design/M9.md` |
| – | Per-source upload limit `upload_max_mb` | committed, released in `v1.2.0-pl` (2026-12-09) |

## Environment

- **The DDEV database is intact.** If it looks empty, run `ddev describe`
  and start DDEV before assuming data loss (DDEV being stopped was the cause
  once before).
- **Last full results (2026-12-09):** 50/46/82/143/105 checks
  (config/manager/browse/write/api), all passing; package test passing in
  both scenarios (1.1.0-pl); `live.test.php 81 r2ms-test
  --write` passing, including a 12 MiB multipart upload and a resized
  thumbnail from Cloudflare Image Transformations.
- **Remote:** public GitHub repo https://github.com/dev-willis/r2mediasource (public since 2026-12-07)
- **Live test source:** none at the moment. Media source 81 "r2 test" used
  bucket `r2mediasource-test` (public URL `https://media.ravenflight.media`,
  Image Transformations on); David deleted that bucket on 2026-12-09 and
  media.ravenflight.media now belongs to ravengallery's Worker. Source 81
  still exists but points at nothing. A new live public test needs a new
  public bucket with its own custom domain (not media.ravenflight.media).

## Open items, in order

1. **Private live test (M7):** David turns public access off on a second
   bucket and creates a media source for it (bucket_access Private, empty
   public_url, its own token). Then run `live.test.php <id> --write`. M7
   and M8 were committed and pushed before this test at David's request
   (2026-12-07); fix anything it finds in a follow-up commit.
2. **1.1.0-pl and 1.2.0-pl are released** (GitHub releases) before the
   private live run, at David's request. If that run finds anything, fix
   it in a 1.2.1-pl.
3. **Temporary manager user `tempuser`** (id 3), created for David to set
   up the private source: delete it when he says he's done.
4. **MODX extras repository:** David submits the 1.0.0-pl zip (and 1.1.0-pl, 1.2.0-pl).
5. **Moves between two real buckets** (T-044): the second bucket can serve
   here too.
6. **Copies over 5 GiB** are tested against the fake only.

## Per-source upload limit (2026-12-09)

- `upload_max_mb` (textfield, MB with decimals, empty = site setting)
  replaces `upload_maxsize` for the source; computed only in
  `R2MediaSource::maxUploadBytes()`. Used by manager uploads, the API's
  direct uploads, and `write()`/`upload()` when set.
- Found: core's `MultiUploadDialog` rejects files over `MODx.config.upload_maxsize`
  in the browser, so manager uploads can't go above the site setting.
- Test gotcha: a source object keeps its errors for the whole request, so
  `uploadObjectsToContainer()` returns false after an earlier failure on
  the same object. write.test builds a fresh source for each upload.

## Milestone 9 (2026-12-08)

- `Files::signedUploadUrl()`, `startUpload()`, `signedPartUrl()`,
  `completeUpload()`, `abortUpload()`, `verify()`; adapter methods
  `presignedPutUrl()`, `startMultipart()`, `presignedPartUrl()`,
  `completeMultipart()`, `abortMultipart()`, `inspectUpload()`.
- **The SDK's presigner does not sign Content-Type, Content-Length or
  If-None-Match** (deny list + header blacklist; found with a live probe).
  `Client/UploadSigner` signs every header on the request it's given, and
  `presignedPutUrl()` builds that request with only our headers.
- FakeR2 now checks presigned requests: expiry always, the signature after
  `checkSignatures()` (recomputed with UploadSigner from the signed
  headers), plus `If-None-Match` (412), part ETags on completion and ranged
  GETs. `FakeR2::send()` plays the browser.
- `verify()` logs deletions at error level (the dev site logs only errors).
- `live.test.php` sends direct uploads with Guzzle; parts are 5 MiB (R2's
  minimum), so the run uploads about 10 MB more.

## Milestone 8 (2026-12-07)

- `R2MediaSource\Api`: `R2::source()`, `Files`, `FileInfo`, `FolderInfo`,
  `R2Exception` (stable `reason`). Write rules come from the source class
  (`apiWriteRefusal()` and friends, `@internal`), so the API and the
  manager can't drift apart.
- Snippets `r2Url`/`r2List`: logic in `src/Snippets/`, bodies in
  `elements/snippets/` are one-line calls; `_build/data/snippets.php` lists
  them for the build and for `dev.install.php` (run it to get them on the
  dev site; `api.test.php` needs them).
- Packaging: a category vehicle with the snippets (and the uninstall check).
  After a reinstall or upgrade core treats them as pre-existing and keeps
  them on uninstall, so the uninstall resolver removes them, and the
  category if nothing else is in it.
- `api.test.php` runs in the `web` context (where snippets run).
- `tests/package.test.php` upgrades from the previous release's zip in
  `_packages/` (now 1.1.0-pl).

## Milestone 7 (2026-12-07)

- `bucket_access`, `signed_url_ttl`, `private_thumb_max_mb` properties.
- Manager URLs for private sources are presigned GETs signed at the start of
  a half-TTL window (`Support/SigningWindow`), with a signed
  `response-cache-control: private, max-age=<TTL/2>`: the same URL for every
  request in the window, so browsers cache thumbnails.
- Live probe (2026-12-07): R2 honours signed `response-*` overrides; expired
  URLs give 403 ExpiredRequest.
- Test gotchas: core's `setProperties(..., true)` merge ignores values equal
  to the default (an emptied `public_url` stays), so browse.test's private
  checks save the full property list. `$modx->switchContext()` reloads the
  settings and drops in-memory `setOption()` values (the test token).
- live.test.php now checks headers with a one-byte ranged GET (a HEAD does
  not match a presigned GET's signature) and adds its cache-buster only to
  unsigned URLs.

## Milestone 6 (2026-12-07)

- Uninstall is refused while R2 media sources exist
  (`_build/validators/validate.uninstall.php`, on every vehicle). Found by
  probing: leftover source rows log "Could not load class" on every source
  list, browse as the Filesystem source, and keep their token.
- `package.test.php` gained: a working source and the lexicon on a clean
  install, `refuse-uninstall`, and an upgrade from 0.4.0-dev
  (`install-previous`, `upgrade`, `upgraded`). `uninstall` removes every
  version newest first: after an upgrade core keeps the older version's
  record, and the namespace and settings only go once that is removed too.
  Both scenarios pass on `.pkgtest/`.
- readme.txt lists every property (it had no `jurisdiction`) and explains
  upgrading and uninstalling.
- Transforms passed live on media.ravenflight.media (source 81).

## Test gotchas

- core's `modError` keeps a failure from earlier calls in the same PHP
  process, and the next processor returns it. Call `$modx->error->reset()`
  before running a processor in a test script.
- `setProperties($props, true)` (core) drops values equal to the default,
  and if nothing is left it empties every property. In tests, change a
  property to a non-default value, or pass another non-default one with it.
- The listing cache lives in the MODX file cache and survives between test
  runs. Tests that count requests set `listing_cache_ttl` to 0; the cache
  tests start with a write so nothing from an earlier run can be read.
- The live test prints harmless `session_regenerate_id()` warnings from
  `addSessionContext()` in the CLI.

## Known limitations (documented)

- 5000-entry listing cap
- 16 MB read limit for the manager editor
- writes by other tools show after `listing_cache_ttl` or Clear Cache
- content check covers image extensions only, at upload, create and edit
- SVG image TVs have no preview
- setVisibility is refused (R2 has no per-object ACLs)

## Gotchas learned

- **Exposed settings:** core sends all settings to manager browsers
  (`System/ConfigJs`), and `[[++key]]` prints any setting.
- **Default source fallback:** `modMediaSource::getDefaultSource` falls
  back to the default source for unknown ids. Always check the id
  (cross-source moves do).
- **Batch callback keys:** `CommandPool` callbacks get sequential indexes,
  not your array keys. Map them through `array_values()`.
- **Preserved objects on uninstall:** uninstall restores "preserved"
  objects, which after a reinstall are our own namespace and settings.
  `_build/resolvers/resolve.uninstall.php` removes them unless another
  r2mediasource package is still installed.
- **Vehicle failures:** `xPDOTransport` keeps going after a failed vehicle
  unless ABORT_INSTALL_ON_VEHICLE_FAIL is set. The namespace vehicle sets
  it.
- **CLI probes:** loading manager controllers in the CLI needs
  `$_SESSION = []` and `$modx->getService('error', 'error.modError')`.
