# Handoff: where things stand (2026-11-29)

## Milestones

| # | Scope | State |
|---|---|---|
| 1 | Skeleton: register the media source type | committed `e47ab48` |
| 2 | R2 client, token settings, read-only browsing | committed `2ae8147` |
| 3 | Writes: upload, folders, edit, rename, move (incl. cross-source), delete | committed ("Milestone 3: …"), tested against the fake only |
| 4 | Content-type policy | mostly pulled into M3; the remaining piece (checking that contents match the extension) is proposed to fold into M5 |
| 5 | Listing cache, image transforms/previews, multipart uploads | not started |
| 6 | Build, docs, tests polish, release | not started |

## Environment

- **The DDEV database is intact** (checked 2026-12-05: `db` and `pkgtest`
  both present, `admin` user exists). The 2026-11-29 note that the volume
  was lost was wrong: DDEV had just been stopped. If the database looks
  empty, check `ddev describe` and start DDEV before assuming data loss.
- **Last full results:** 27/41/48/95 checks (config/manager/browse/write), all passing, on 2026-12-06
- **No git remote is configured,** so commits are local only. Ask the user
  for the remote URL before pushing.

## Uncommitted work (2026-12-06)

- `write.test.php`: a second R2 source on its own fake bucket (moves between
  buckets, token per source). Needed `R2MediaSource::setDefaultHttpHandler()`
  (tests only), because core loads a move's destination source by ID.
- Each media source can have its own token in its properties (the user's
  request). Secret masked on the edit page, blanked in `toArray()`, kept when
  `********` is saved back. Tests in `manager.test.php` (through the real
  edit controller and Source/Update, GetList, Duplicate) and
  `config.test.php` (lookup order). Docs updated. `package.test.php` not
  re-run.
- Test gotcha: core's `modError` keeps a failure from earlier calls in the
  same PHP process, and the next processor returns it. Call
  `$modx->error->reset()` before running a processor in a test script.

## Open items, in order

1. **Live test on real R2: passed 2026-12-06** (`live.test.php 81` and
   `--write`), with media source 81 "r2 test" (prefix `r2ms-test`, r2.dev
   public URL, token in the source's own properties). This confirmed that R2
   accepts the SDK's DeleteObjects checksum header, our CopySource
   encoding, streamed PutObject, and the public-URL Content-Type and
   attachment headers. Not covered: moves between two real buckets (needs
   a second bucket and token). The live test prints harmless
   `session_regenerate_id()` warnings from `addSessionContext()` in the CLI.
2. **Click through the manager** in a browser. Writes have only been tested
   via the source methods.
3. **M5 design.** Write a short design doc first, covering:
   - listing cache and invalidation after writes
   - multipart uploads above 5 GiB, and cleaning up aborted uploads
   - how image previews and transforms reach the public domain

   The user asked about the `google/elephant-goldfish-model` (EGM) plugin.
   The recommendation was to try it on the M5 design doc before
   implementing. It is not installed. If wanted, the user runs
   `claude plugin marketplace add google/elephant-goldfish-model`, then
   `claude plugin install egm@egm`, then starts a new session.
4. M6: build, docs and release polish. An EGM drift report of the README
   against the code might help here.

## Known limitations (documented)

- 5000-entry listing cap
- 16 MB read limit for the manager editor
- 5 GB limit on single-request upload and copy (multipart is M5)
- no listing cache yet
- no content sniffing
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
