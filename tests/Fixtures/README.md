# Fixtures

## `manifest.json`

The contract this package was built against — the environment-independent half of
`GET /external/v1/manifest`: the API version, and which providers have which
playbooks.

It is **not** used by this package's own tests. It is read by a test in the Bridge
repository, `tests/Feature/External/V1/SdkContractTest.php`, which fetches the live
manifest and diffs it against this file. That direction is deliberate: the
breaking change originates in Bridge, so the failure belongs in the Bridge pull
request that makes it, not in a consuming application weeks later.

When that test fails you have two honest options and no third:

- **Bridge gained or lost something the SDK should know about** — regenerate this
  file (the failure prints the command), and check whether anything in `src/`
  needs to follow.
- **A provider was renamed or removed** — that is a breaking change for anyone
  already calling it. Bump the SDK accordingly and say so in the changelog.

Only `api_version` and `playbooks` are pinned. `providers` and `limits` come from
a database and from settings, so they legitimately differ between environments and
are checked for shape rather than content.

## `http/*.json`

Real responses from Bridge's `/external/v1` endpoints, written by Bridge's own feature
tests rather than by hand — the direction matters. A hand-written fixture starts accurate
and rots silently, so a response shape can change in Bridge while this package's tests
keep passing against a shape nothing serves any more.

`tests/Unit/RecordedResponseTest.php` replays them through the real parsers. Values that
vary per recording — hashes, timestamps, faker names — are not asserted; what is asserted
is that the parsers read the keys that are really there.

Regenerate from the Bridge repository:

```bash
BRIDGE_RECORD_FIXTURES=1 php artisan test --testsuite=Feature
```

The recorder is `tests/Support/FixtureRecorder.php` there, and it is a no-op without that
variable — a suite that rewrites committed files on every run makes every unrelated
change look like a contract change.

**Nothing here may contain a credential.** `runs-show-complete.json` once did, because
`BookingResource` returns the run's whole configuration and that carries the provider
password; the versioned endpoint answers with `RunResource` instead for exactly this
reason. Two tests guard it, one on each side. If a recording ever picks a secret up, the
fix is the endpoint, not the fixture.
