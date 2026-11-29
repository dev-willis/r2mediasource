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

## Environment problems found 2026-11-29

- **The DDEV database is empty.** Docker lost the db volume, so the dev
  site's MODX tables are gone and so is the `pkgtest` database.
  `config.test.php` still passes (it needs no database). `manager.test.php`,
  `browse.test.php` and `write.test.php` fail at startup because there is
  no `admin` user.
- **Restore first:** re-run `scripts/setup-local.sh`. It reinstalls MODX
  around the repo and writes a new admin login to `.dev-login.txt`. Then
  run `ddev exec php _build/dev.install.php`. Recreate the `.pkgtest`
  install and its `pkgtest` database before running `package.test.php`.
  Ask the user before re-running setup.
- **Last full results:** 20/19/48/78 checks, all passing, on 2026-11-27,
  before the volume loss. The code has not changed since.
- **No git remote is configured,** so commits are local only. Ask the user
  for the remote URL before pushing.

## Open items, in order

0. Restore the dev database (see above) and re-run all test suites.
1. **Live test on real R2** (needs the user's bucket):
   1. The user creates a test bucket and a token scoped to it.
   2. They add an R2 media source on the dev site.
   3. They put the token in the settings or in
      `core/config/r2mediasource.config.php`.
   4. Then run `ddev exec php tests/live.test.php <id> --write`.

   Unverified on real R2:
   - whether R2 accepts the checksum header the AWS SDK adds to
     DeleteObjects
   - whether R2 reads the CopySource encoding (`bucket/` + rawurlencoded
     segments) as the fake does
   - streamed PutObject
   - the public-URL headers (Content-Type, attachment)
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
