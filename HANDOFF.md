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
| 6 | Build, docs, tests polish, release 1.0.0-pl | committed ("Milestone 6: …"), tagged `v1.0.0-pl`, GitHub release |

## Environment

- **The DDEV database is intact.** If it looks empty, run `ddev describe`
  and start DDEV before assuming data loss (DDEV being stopped was the cause
  once before).
- **Last full results (2026-12-07):** 35/41/61/140 checks
  (config/manager/browse/write), all passing; package test passing in both
  scenarios; `live.test.php 81 r2ms-test
  --write` passing, including a 12 MiB multipart upload and a resized
  thumbnail from Cloudflare Image Transformations.
- **Remote:** public GitHub repo https://github.com/dev-willis/r2mediasource (public since 2026-12-07)
- **Live test source:** media source 81 "r2 test" (bucket
  `r2mediasource-test`, prefix `r2ms-test`, public URL
  `https://media.ravenflight.media` with Image Transformations on, since
  2026-12-06; token in the source's own properties).

## Open items, in order

1. **MODX extras repository:** David submits
   `_packages/r2mediasource-1.0.0-pl.transport.zip` (also attached to the
   GitHub release `v1.0.0-pl`) at extras.modx.com.
2. **Moves between two real buckets** (T-044): needs a second bucket and
   token. Covered against the fake only.
3. **Copies over 5 GiB** are tested against the fake only (a live test would
   need a > 5 GiB object).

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
