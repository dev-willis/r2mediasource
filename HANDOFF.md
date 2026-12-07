# Handoff: where things stand (2026-12-06)

## Milestones

| # | Scope | State |
|---|---|---|
| 1 | Skeleton: register the media source type | committed `e47ab48` |
| 2 | R2 client, token settings, read-only browsing | committed `2ae8147` |
| 3 | Writes: upload, folders, edit, rename, move (incl. cross-source), delete | committed `1536bbb` |
| – | Per-source API tokens, two-bucket tests, first live test | committed `b1e4e12` |
| 4 | Content-type policy | done: headers in M3, the content check in M5 |
| 5 | Listing cache, image transforms, multipart uploads and copies, content check | committed ("Milestone 5: …"); design in `design/M5.md` |
| 6 | Build, docs, tests polish, release | not started |

## Environment

- **The DDEV database is intact.** If it looks empty, run `ddev describe`
  and start DDEV before assuming data loss (DDEV being stopped was the cause
  once before).
- **Last full results (2026-12-06):** 35/41/61/140 checks
  (config/manager/browse/write), all passing; `live.test.php 81 r2ms-test
  --write` passing, including a 12 MiB multipart upload and a resized
  thumbnail from Cloudflare Image Transformations.
- **Remote:** private GitHub repo https://github.com/dev-willis/r2mediasource
- **Live test source:** media source 81 "r2 test" (bucket
  `r2mediasource-test`, prefix `r2ms-test`, public URL
  `https://media.ravenflight.media` with Image Transformations on, since
  2026-12-06; token in the source's own properties).

## Open items, in order

1. **Transforms: passed live 2026-12-06.** `live.test.php --write` uploads
   a 400x300 PNG and fetches its grid thumbnail from `/cdn-cgi/image/`:
   100x75, `cf-resized: internal=ok`. Still worth a look in the manager in a
   browser. Note: on the custom domain, HEAD responses for HTML leave out
   Content-Length, so the live test compares the multipart object by
   download.
2. **Moves between two real buckets** (T-044): needs a second bucket and
   token. Covered against the fake only.
3. **Copies over 5 GiB** are tested against the fake only (a live test would
   need a > 5 GiB object).
4. **M6** (T-043): build the package, re-run `tests/package.test.php` in
   `.pkgtest/` (not run since M3), docs and release polish.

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
