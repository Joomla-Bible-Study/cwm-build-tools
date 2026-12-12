# Releasing an extension

`cwm-release` runs the whole pipeline for a CWM extension. Everything it does
is driven by `cwm-build.config.json` — the `build`, `ars`, `github`,
`changelog`, `announcement`, and `versionTracking` blocks.

## The one-liner

```bash
# 1. Move CHANGELOG.md "## [Unreleased]" content under a new version heading.
# 2. Then:
composer cwm-release
```

`cwm-release` chains, in order:

1. **Bump** — rewrite `<version>` in every manifest in `manifests`, and sync
   `versions.json` / `package.json` per the profile (`cwm-bump`).
2. **Substitute tokens** — replace `__DEPLOY_VERSION__` placeholders across the
   configured `substituteTokens.paths`.
3. **Build** — produce the installable zip (`cwm-build` / `cwm-package`),
   running the `preBuild` hook (e.g. `npm run build`) and the optional
   [`verifyAssets`](javascript-and-joomladialog.md#72-buildverifyassets-fail-loudly-if-an-asset-didnt-build)
   check first.
4. **Token gate** — unzip the built artifact and refuse to go further if any
   `__DEPLOY_VERSION__` survived step 2. See below.
5. **ARS publish** — push the artifact to Akeeba Release System using the `ars`
   block (token from 1Password).
6. **Finish** — update `versions.json` and push the release commit/tag to
   `github.releaseBranch`.

## The release gate

If the project's `composer.json` defines a `test:release` script, `cwm-release`
runs it as a pre-flight gate and stops before touching anything if it fails.
This is opt-in by presence — a project with no `test:release` script is released
exactly as before. Pass `--skip-tests` to release anyway; `--dry-run` still runs
the gate for real, since it verifies rather than writes.

The gate runs **before the version bump**, so it verifies the commit about to be
released rather than the commit that results from bumping it. That ordering is
deliberate and worth keeping, but it has a consequence: at the moment the gate
runs, nothing on disk names the version about to ship.

`cwm-release` therefore hands the gate that version in the environment:

```bash
CWM_RELEASE_VERSION=1.2.3 composer test:release
```

It is set for that one command, not exported — the bump, the build and every
later step see the environment they always did.

!!! warning "Don't resolve the version under test from `versions.json`"
    Neither field names the release in progress while the gate is running.
    `active_development.version` is written by `cwm-bump`, which has not run
    yet, so it holds the *previous* bump's value. `current.version` is written
    by step 8, after publishing, and only for a stable release, so it holds the
    *previous stable* one.

    An upgrade phase that reads either as "the build under test" and compares it
    against a baseline resolved the same way finds them equal, concludes there
    is nothing to upgrade to, and reports itself not-applicable. The gate then
    passes. A CWMLivingWord 5.7.0 release went out that way with the upgrade
    path — the one every existing site takes, and where install-scriptfile
    postflight repairs live — never exercised, on a release whose headline fix
    was exactly such a repair (#101).

    Read `CWM_RELEASE_VERSION` for the target, and resolve the baseline from
    published artifacts — the newest stable GitHub release older than the target
    — rather than from a file the pipeline has not updated yet.

The variable's presence is itself the signal, because `test:release` runs in two
situations and the right answer differs between them:

| `CWM_RELEASE_VERSION` | Situation | The build under test is |
|---|---|---|
| set | a release is in progress; the bump has not run | the variable |
| unset | nightly, PR or manual run; no release in flight | `active_development.version` |

Outside a release that file is correct — `cwm-bump` wrote it and nothing is
mid-flight — so the fallback is not a workaround, it is the other half of the
contract. Read the variable when it is set and fall back when it is not:

```bash
TARGET="${CWM_RELEASE_VERSION:-$(jq -r .active_development.version versions.json)}"
```

A gate phase that genuinely has nothing to do should still say so loudly enough
to be read as a finding. "Not applicable" printed next to a passing gate is
indistinguishable from "covered", which is what made the above quiet.

### The other end: which release to upgrade *from*

An upgrade phase also needs a "before" state, and `cwm-baseline` resolves and
fetches it:

```bash
composer cwm-baseline            # newest release older than the version under test
composer cwm-baseline -- --print # just say which, download nothing
```

It reads `CWM_RELEASE_VERSION` when a release is in flight, so the baseline is
chosen relative to the version being shipped rather than the stale manifest.
Stable releases are preferred; a pre-release is only chosen when no stable one
qualifies. `baseline.minimum` excludes early releases that cannot install.

It downloads the **released artifact**, not a rebuild of an old tree — the
released zip carries the old `install.sql`, without the newer migrations, so
installing the new build over it genuinely exercises the `ADD COLUMN` /
`CREATE TABLE` update SQL.

A file already in the output directory under the baseline's name is reused
only when its sha256 matches the release asset's digest. Otherwise it is
replaced with the release's own file, and the run says which. The name alone
proves nothing: a gate that runs before the bump builds the new code under the
last release's version, and an upgrade test that trusted the name installed
the new build over itself, and passed (#218).

!!! note "Exit 3 means *not applicable*, and the caller decides"
    A project's first release has nothing to upgrade from, and neither does one
    whose every candidate sits below `baseline.minimum`. That is not a failure.
    It exits **3** rather than 0 or 1 so the caller can tell it apart from both:
    treating it as fatal blocks the first release of every new project, and
    treating it as success reports an upgrade test that never ran. #101 is the
    story of that distinction being made silently, in the wrong place.

## The token gate

Step 2 substitutes across `substituteTokens.paths`. That list is hand-maintained
and validated against nothing, so whether a release ships the literal placeholder
depends on someone having remembered every directory that ships. Three releases
proved it does not hold: the installer blind spot (#75), a `paths` entry that
covered one of three sub-extensions (CWMScriptureLinks#27), and a vendored copy
of these tools older than #75's fix (CWMScriptureLinks#29).

So the gate does not read configuration. It reads the artifact:

```bash
php vendor/cwm/build-tools/scripts/verify-artifact-tokens.php -f build/dist/pkg_thing-1.2.3.zip
```

- **Recurses into nested zips.** `pkg_proclaim.zip` → `packages/pkg_cwmscripture.zip`
  → `lib_cwmscripture.zip` is three levels; findings are reported as
  `outer.zip!inner.zip!path/file.php:12`.
- **Ignores `substituteTokens.extensions`** — that defaults to `['php']`, which
  is exactly why a token in a manifest or a JS file goes unnoticed. Binary
  entries are skipped by content, not by extension.
- **Placed between build and push**, so a failure costs a re-run rather than a
  cleanup: nothing is committed, tagged, released or published yet.
- **Reports every occurrence**, not the first.
- Under `--dry-run` it reports without failing — no build ran, so the artifact on
  disk is usually the previous release.
- Projects with no `substituteTokens` block are skipped, and told so.

If it fires, the usual causes are a shipped directory missing from `paths`
(remember paths resolve from the **repo root**, so a sub-extension's own `src/`
is not covered by a bare `src/` entry) or a vendored `cwm/build-tools` older than
the fix for the file in question — `composer.lock` is not evidence the installed
tree is current.

Always check `--help` for the current flags and any dry-run option:

```bash
composer cwm-release -- --help
```

## After the release: is it reachable?

Everything above runs **before** publish, so none of it can see what the update
stream serves afterwards. That failure is silent by construction — valid XML, a
clean release, and some population of sites is simply never offered the update.
Null ARS environments mis-shipped three Proclaim releases exactly that way.

`cwm-release` therefore ends with a post-flight check:

```
[post-flight] Verifying the published update stream...
=== update stream check — 1.3.0 ===
  package: pkg_example
  entries at 1.3.0: 1
    #1   pkg_example    package/site   php_minimum=8.1   targetplatform=5\.[0-9]+
  OK: the released version is served and usable.
```

It asserts an `<update>` entry exists at the released version and carries
`php_minimum` and `targetplatform`. The stream URL comes from the package
manifest's `<updateservers>`, so a manifest pointing at the wrong stream is
caught by the same check.

It also asserts that at least one entry is for the package as sites install
it: element `pkg_` plus the manifest's `<packagename>`, type `package`, client
`site` (or `0`), and no folder. Joomla offers an update only to the extension an
entry names, comparing the text exactly as served, so a feed for another
extension, a package entry without `<client>`, or an element with a stray space
is offered to nobody. One entry, not all: a feed may also serve a legacy entry,
as Proclaim's does. A project whose `manifests.package` isn't a package manifest
gets a notice instead.

`cwm-ars-publish` makes the matching check **before** publishing, because a
stream is likeliest to be wrong at its first release, before there is a feed to
read. It reads the ARS update stream and stops before the first write when its
element, type (`packages`), client (0), folder or published state doesn't match
the package. It also reads the ARS category and stops when the category is
unpublished: a stream leaves out every release in an unpublished category. A
category marked unsupported only warns, since the stream doesn't filter on it.
A stream or category it can't read is a warning, not a refusal.

When the check after publishing finds no entry, look at what ARS needs before
it serves an item: the item, its release, its category and the stream all
published, and the item on this stream.

!!! note "It reports; it never fails the release"
    Nothing it finds can be undone by exiting non-zero at that point — the tag
    is pushed, the GitHub release is out, ARS has the item. A red pipeline would
    imply the release did not happen, and would teach people to ignore the one
    check that runs after it did. Re-run it by hand once ARS has caught up:

    ```bash
    composer exec -- cwm-verify-update-stream 1.3.0
    ```

Project-specific assertions — a legacy component entry, a required sort order —
stay in the project. `UpdateStreamVerifier::entriesFor()` returns the parsed
entries in document order with their positions, so a project asserts on top
rather than forking the fetcher.

## Security releases

CWM's ARS fork gives each release a security severity: none, low, medium, high
or critical. Above none, the update stream emits `<security>N</security>`, and
Joomla 6.2 and later flag the update as a security release in Extensions:
Update and on the Home Dashboard.

```bash
composer cwm-release -- X.Y.Z --security high
```

- **Set it with `--security`.** Without it a new release is None. Pre-flight
  warns when the hand-written notes have a "Security" or "Security fixes"
  section but no level was given.
- **Re-releasing keeps the level.** Re-running `cwm-ars-publish` for a version
  that exists, to correct its notes for example, sends back the level the
  release has. Pass `-s` to change it; `-s none` takes it off.
- **`ARS_SECURITY` is for one-off `cwm-ars-publish` runs.** `cwm-release`
  ignores it, with a warning, so a value left exported can't flag a later
  release. `cwm-ars-publish` prints the level it uses and where it came from.
- **The level is read back after publishing.** An ARS without the fork drops
  the field without a word, so a level ARS didn't store is reported.

## Tag-only releases

Some versions carry nothing worth offering on their own: dependency bumps,
CI changes, rewritten changelog entries. A consumer still needs a tag to pin,
because pins land on tags. For those:

```bash
composer cwm-release -- X.Y.Z --tag-only --dry-run   # read the plan first
composer cwm-release -- X.Y.Z --tag-only
```

- **What still runs:** the pre-flight and the release gate, then steps 1-4:
  bump, `__DEPLOY_VERSION__` substitution, the build and its
  [token gate](#the-token-gate), and the release commit.
- **Step 6 tags the release commit** with an annotated tag and pushes it, never
  with `--force`. The tag is signed when git has `tag.gpgSign` set.
- **Nothing is published:** no GitHub release, no ARS item, no
  `versions.json` update (`current` tracks published releases), no
  announcement, and no post-flight stream check.
- **Pre-flight refuses** before anything changes when:
    - the changelog has no entry for the version. There is no GitHub release
      to generate one from, so write it by hand and commit it first;
    - the tag already exists, locally or on origin.
- **Commit everything first.** The clean-tree check also covers a submodule
  pin that should move with the release, such as a package's bundled library.

!!! warning "Don't cut these by hand"
    Bumping with `cwm-bump`, committing and tagging skips step 2 and the token
    gate. `cwm-bump` deliberately leaves placeholders alone, because it also
    opens release cycles. lib_cwmscripture v1.1.23 and v1.1.24 shipped tags
    with a literal `@since __DEPLOY_VERSION__` that way.

## Releasing through pull requests (`--pr`)

For a release branch that a ruleset protects. A plain run pushes its release
commits straight to the branch. Where a ruleset requires pull requests, that
push either fails or, for one of the ruleset's bypass actors, goes through by
bypassing the rule, and nothing tells you it did. So a plain run now stops before
step 1 when the branch it would push to requires a pull request, and points
here.

```bash
composer cwm-release -- X.Y.Z --pr --dry-run   # read the plan first
composer cwm-release -- X.Y.Z --pr
```

Or set it once in `cwm-build.config.json`, so every run releases this way:

```json
"release": { "viaPullRequest": true }
```

What changes:

1. **Steps 1-3 run on `chore/release-vX.Y.Z`.** The bump, the substitution and
   the build become the release commit, and a pull request is opened. A
   project with `github.developmentBranch` sends it there, otherwise to the
   release branch.
2. **The run waits for every check to pass, then squash-merges.**
   - **The checks decide, not `mergeStateStatus`.** With no required checks,
     GitHub reports a pull request as mergeable while its CI is still
     running.
   - **A new pull request gets a grace period.** It reports no checks at
     first, so it isn't treated as checkless straight away.
   - **It has to stay green.** "Ready" must hold on two polls in a row, and
     no GitHub Actions run for the commit may still be going. A job held back
     by `needs:` isn't reported until it is queued, so the checks can read all
     green before the rest of a workflow has started.
   - **A brief BLOCKED is waited out.** Required checks that haven't
     registered yet leave a new pull request BLOCKED with everything else
     green, so BLOCKED stops the run only once it has outlasted the grace
     period.
   - **The merge is pinned with `--match-head-commit`** to the commit whose
     checks passed.
3. **The merged commit is rebuilt and must reproduce.** The build runs again,
   without the bump, and may not change a tracked file. The bump stamps
   today's date, so bumping again after a merge past midnight UTC would change
   the commit.
4. **A project with a development branch has its release branch
   fast-forwarded** to the merged commit.
   - **The branch needs the right rule:** one that lets admins update it, such
     as a ruleset with rule type `update`. A `pull_request` rule won't do,
     because a pull request can't fast-forward.
   - **Pre-flight checks this before anything is merged.** It also checks that
     the fast-forward is possible at all.
5. **Steps 5-7 tag and publish that exact commit.** `gh release create`
   gets its SHA as `--target`, so a branch that moved on meanwhile doesn't
   matter.
6. **Step 8's `versions.json` update goes through a pull request of its own.**
   It records a release that is already public. If it doesn't merge, the run
   ends by naming it as owed instead of undoing anything.

**One pull request holds the whole release.** Two files may stay uncommitted
when the run starts: the changelog and this version's notes file
(`release.notesFile`). The release commit carries them, and anything else
uncommitted stops the run. The notes file is named after the version, so with
`--pr` the version must be given as an argument.

**The changelog entry is required, written by hand.** Step 6 normally
generates it from the published release, then commits it and moves the tag
onto that commit. With `--pr` the entry has to be in the release commit, and
pre-flight refuses a version that has none. The generator skips a version that
is already there.

**Interruptions:**
- **A failed run publishes nothing.** If the checks fail or the wait times
  out, nothing has been tagged or published, and the pull request stays open.
- **Running again picks up where it stopped.** It waits on the open pull
  request rather than opening another. If the pull request was merged by
  hand meanwhile, it finds the release commit in place and carries on.
- **Only a pull request this checkout opened is resumed.** A resumed pull
  request gets merged and published, and a pull request is outside input. One
  opened from a fork can carry the same branch name.
  - **The record:** when the run opens its pull request, it records the number
    and head in `.git/cwm-release/<tag>`. Resuming needs that record, the same
    repository, the expected base and an unchanged head.
  - **Anything else stops the run.** Review the pull request, merge or close it
    by hand, then run again.
- **A change merged during the wait is reported.** The merged commit includes
  it, and the run lists it, since the release gate ran before it arrived.

**These checks run before the `test:release` gate,** since they only read. A
refusal costs seconds rather than a full acceptance run. The same holds for a
plain run that stops because a branch requires pull requests.

**`--tag-only` works too.** The release commit goes in by pull request, and the
merged commit is tagged.

The wait can be tuned through the environment:

| Variable | Default | Meaning |
|---|---|---|
| `CWM_PR_POLL_SECONDS` | 20 | Seconds between looks at the pull request |
| `CWM_PR_GRACE_SECONDS` | 90 | How long a new pull request may report no checks |
| `CWM_PR_TIMEOUT_SECONDS` | 5400 | When to give up waiting |

## Step-by-step (when you don't want the full pipeline)

| Step | Command |
|---|---|
| Bump versions only | `composer cwm-bump -- -v X.Y.Z` |
| Build the zip | `composer cwm-build` |
| Install into local Joomla to smoke-test | `composer cwm-install-zip` |
| Publish to ARS | `composer cwm-ars-publish` |
| Generate the Joomla changelog XML | `composer cwm-changelog` |
| Post the announcement article | `composer cwm-article` |

!!! tip "Don't hand-edit manifest versions"
    `cwm-bump` touches **every** manifest listed in `manifests`. Editing one by
    hand drifts the others — let the bumper do it.

## Before you release

- **CHANGELOG.** Move the `## [Unreleased]` section's content under a new
  `## [X.Y.Z] - YYYY-MM-DD` heading. `cwm-release` / `cwm-changelog` read this.
- **The Joomla changelog entry, with the notes.** When you write release notes
  (`release.notesFile`), write the version's entry in `changelog.file` by hand
  in the same PR.
  - Step 6 only generates an entry when the file has none. From notes, that
    keeps their bullets but not their paragraphs or categories.
  - `cwm-release` warns in pre-flight when the notes exist but the entry
    does not.
  - The entry is what Joomla's Changelog buttons show. Extensions → Manage
    reads it through the manifest's `<changelogurl>`. Extensions → Update
    reads it through the ARS release's `changelog_url`, which
    `cwm-ars-publish` sets from `changelog.url`.
  - Write each `<item>` in plain ASCII. Joomla starts a new bullet at every
    entity and every non-ASCII character, so `&#x27;`, an em dash or an `é`
    breaks an item into pieces. Raw `'`, `"` and `>` are fine; write ` - `
    for a dash, `->` for an arrow and "and" for `&`.
- **Clean dev links.** `composer cwm-link-check` should be green; the build
  walks the working tree, so stale symlinks or unbuilt assets ship.
- **Lint.** `composer lint-deprecations` for J6/7 readiness if you're touching
  JS.

## Versioning conventions

- **Consumer extensions** follow their own semver line; the version in the
  manifest is the source of truth (`cwm-bump` propagates it).
- **cwm-build-tools itself** is semver and stable as of `v1.0.0`. Pin a major
  (`^1.5`); fixes and new pipeline steps arrive as patches/minors via
  `composer update`. Breaking schema/CLI changes are reserved for the next
  major and documented under `### Changed (breaking)` in the
  [changelog](https://github.com/Joomla-Bible-Study/cwm-build-tools/blob/main/CHANGELOG.md).

### Suffixes: what may be published, and what may not

| Suffix | Publishable | ARS maturity | What it means |
|---|---|---|---|
| *(none)* | yes | `stable` | Offered to every site that checks for an update |
| `-alpha…`, `-beta…`, `-rc…` | yes | `alpha` / `beta` / `rc` | Hidden from sites that have not opted into pre-release updates |
| anything else | yes | `alpha` | Unrecognised, so treated as least mature |
| `-dev` | **no** | — | Refused by `cwm-release` *and* `cwm-ars-publish` |

**`-alpha` is the channel for an edge build you want held back from the
public.** ARS accepts it, Joomla hides it from sites that have not opted in,
and the release is still a real, downloadable, tagged artifact.

**`-dev` is not a channel.** It marks the cycle currently in flight —
`active_development: 10.5.11-dev` in `versions.json`, which `cwm-bump` clears
to the plain version on the way out (see
[the `activeDevelopment` block](configuration.md#versiontrackingactivedevelopment--reopening-the-cycle-after-a-release)).
Publishing a `v10.5.11-dev` tag would make one string mean two things at once —
"unreleased work in progress" and "shipped edge build" — so both entry points
refuse it, and `cwm_validate_release_version` is the single place that says so.

Maturity is the distribution gate, not a label, which is why an unrecognised
suffix reads as `alpha` rather than falling through to `stable`. It used to
fall through: a `-dev` build was marked pre-release on GitHub and published to
ARS as a normal update, offered to every site, with nothing in the run
reporting a problem (#155).

## Where downloads are served from

By default the ARS item **links to the GitHub release asset**. That's fine for
a public repository, but it has two consequences:

- **Private repository:** GitHub serves its assets to nobody without
  credentials, so every site's update download is a 404.
- **No ARS gating:** a link sends the site straight to GitHub, so the
  category's access level and any Download ID handling never run. A
  commercial package can't be kept behind its licence that way.

With `ars.hosting: "ars"`, `cwm-ars-publish` copies the zip into the ARS
category's repository directory over ssh and publishes a **file** item. ARS
then serves the download and applies the category's access level, so a site
needs a valid Download ID to update.

```json
"ars": {
  "hosting": "ars",
  "uploadTarget": "me@example.com:example.com/arsfiles"
}
```

- `uploadTarget` is an scp destination, `user@host:path`, pointing at the
  directory the category's *Directory* setting names. The upload uses your ssh
  agent.
- **Never replaces published bytes:** the same bytes already there count as
  success (a re-run), but a *different* file under the same name is refused,
  because its checksums may already be in the update feed. The upload lands
  under a temporary name, is moved into place, and is hashed on the server.
- **Switching modes:** an existing link item for the same zip is updated in
  place when a release moves to hosted mode.
- **Access level:** give the category an access level anonymous visitors
  don't have (e.g. Registered). Otherwise the hosted file is as public as the
  GitHub link was.
- **Direct URLs:** keep the repository directory from being served directly,
  for example with an `.htaccess` containing `Require all denied`. ARS reads
  the file from disk, so this doesn't affect downloads through ARS.
- **Checking the digest:** the update feed's download URL now needs a
  Download ID, so a feed-vs-asset digest check has to be given the file
  (`--file`), or a key.

## Distribution

CWM internal tooling ships **only** via Composer (`require-dev`) — never via
ARS. ARS is for end-user extensions. The built extension zip is what reaches
end users; `cwm-build-tools` is a dev dependency and is excluded from the
shipped package.
