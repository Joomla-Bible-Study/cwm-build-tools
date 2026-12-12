# Changelog

All notable changes to `cwm/build-tools` are documented here.

The format is loosely based on [Keep a Changelog](https://keepachangelog.com/),
and this project adheres to [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [1.54.3] - 2026-12-12

### Fixed

- **`cwm-article` and `cwm-ars-create-stream` no longer misread a match as a miss.**
  - **The problem:** three checks piped `echo "$VAR"` into `grep -q` under `set -o pipefail`: `cwm-article`'s two `[ERROR]` checks on 1Password's output, and `cwm-ars-create-stream`'s 404 check on the API's answer. `grep -q` stops reading at the first match, so `echo` can be killed by SIGPIPE while it is still writing, and the pipeline then fails although the text matched. With a 300 KB input whose first line matched, the old check returned 141. shellcheck 0.12.0 reports these lines as SC2337, so CI's shellcheck step would also fail on them once its runner updates.
  - **The fix:** each check reads a here-string, `grep -q PATTERN <<< "$VAR"`, so there is no pipe to break. What it matches is unchanged.

## [1.54.2] - 2026-12-11

### Fixed

- **`cwm-baseline` no longer trusts a file just because it has the baseline's name.**
  - **The problem:** it reported "Already present" for any existing `build/dist/<asset>-<version>.zip`. A gate that runs before the version bump labels its new build with the last released version, so the gate's own clean-install phase wrote that file first, and the upgrade phase installed the new build over itself and passed. LivingWord 5.8.2's gate log shows "Already present: build/dist/pkg_livingword-5.8.1.zip", then "install 5.8.1 over 5.8.1" (#218).
  - **The fix:** an existing file is reused only when its sha256 matches the release asset's digest, read with `gh release view <tag> --json assets`. Otherwise it is replaced with a fresh download, and the run says why. A release with no digest gets a fresh download too.
  - **Without `gh`:** an existing file is now an error rather than trusted, since it can't be checked.

## [1.54.1] - 2026-12-11

### Fixed

- **A test site from `cwm-site-create --role test` has Joomla's guided tours turned off.**
  - **The problem:** a fresh install starts the "Welcome to Joomla!" tour on the first admin visit, and the tour's script sends every admin page back to the dashboard. An end-to-end check that opens an admin form never reaches it: a Proclaim API test timed out on the account form's Save button. A long-lived site, where someone dismissed the tour once, never shows this.
  - **The fix:** once Joomla boots, the "System - Guided Tours" plugin is disabled with SQL, as Proclaim's CI already does for its throwaway site. SQL rather than `extension:disable`, which only Joomla 6.1 and later have. A failure is reported as a warning, since the site is installed and usable.
  - **Unchanged:** a dev site keeps its tours. A test site made by an earlier release still needs the plugin disabled by hand.

## [1.54.0] - 2026-12-11

### Changed

- **`cwm-site-create --role test` puts test sites in one shared folder by default.**
  - **Where:** `$CWM_SITES_DIR/<id>`, or `~/Sites-Tests/<id>` when it isn't set, whatever the project. A leading `~/` in the variable means the home folder. `--path` still wins, and a dev site still defaults to a folder beside the project.
  - **Why:** one folder for every project's test sites is one folder to keep out of backup, sync and real-time scanning. On a Mac running such agents, an install into a test site in the home folder intermittently failed in Joomla's own clean-up (`Folder::delete: Could not delete folder`), and a deleted file came back.
- **A test site mounts no source tree.**
  - **Why:** a dev site's links point into the source, so it is mounted where they resolve, and that forces the site to sit within three levels of the source. A test site holds an installed copy and links to nothing.
  - **Effect:** a test site can now live anywhere, for example in the home folder while the source is on another volume, and needs nothing from the project's disk once it is made.

## [1.53.0] - 2026-12-11

### Added

- **`cwm-install-zip` installs into a DDEV test site.**
  - **The gap:** it ran `cli/joomla.php extension:install` on the host. A DDEV site's `configuration.php` names its database `db`, a name only the container resolves, so the install failed on every site `cwm-site-create` makes. Proclaim and LivingWord gate on one shared MAMP site for that reason.
  - **Now:** a site with `.ddev/config.yaml` at its root runs the same `extension:install` inside its container through `ddev exec`. `ExtensionInstaller::uninstall()` takes the same route.
  - **A zip outside the site** is copied into a folder of its own under the site's `tmp/`, which is removed afterwards. Joomla deletes `tmp/<archive name>` when an install finishes and unpacks beside the archive. In its own folder the copy is never Joomla's to delete, and what Joomla unpacks goes when the folder does.
  - **`Dev\JoomlaCli`** builds the command, for a consuming project's own scripts as well: host PHP or `ddev exec`, and where a site path sits inside the container.
  - **Checked on a real site:** Proclaim's package installed into a `cwm-site-create --role test` site (Joomla 6.1.3, PHP 8.3) in about 5 seconds, with nothing left in `tmp/`.

### Changed

- **`cwm-site-create --role test` turns off DDEV's Mutagen sync** (`performance_mode: none`).
  - **Why:** a test site is checked from the host: the install log, the files a package installed, the files a reset removes. With Mutagen, DDEV's default on macOS, those reach the host only after a sync.
  - **A dev site** keeps DDEV's default, for speed.

## [1.52.0] - 2026-12-09

### Added

- **`build.verifyManifestEntries` and `package.verify.manifestEntries`: every file a manifest lists must be in its zip.**
  - **The gap:** Joomla's installer aborts on the first listed file or folder it can't copy. Before, nothing in the build noticed a rename, an exclude that dropped a listed file, or a file listed but never committed.
  - **The check:** the zip is re-opened after it's built, and each listed entry is resolved as Joomla 6.2's installer resolves it. A zip that fails is deleted, so a later prebuilt include can't bundle it.
  - **Where:** the build option covers `cwm-build`'s zip and a package's `self` child. The package option also covers the outer zip and its `inline` and `subBuild` children. A `prebuilt` child is reported as not checked.
  - **Tested on real zips:** it ran against every CWM release zip in `build/dist` with no false positives, and it caught a file removed from LivingWord's component zip.

## [1.51.1] - 2026-12-09

### Fixed

- **`cwm-lint-language` reports two entries on one line.**
  - **The miss:** when the line break between two `KEY="value"` entries is missing, Joomla reads the second as part of the first value. With an even number of quotes, the line passes Joomla's own debug pattern, and 1.51.0 passed it too.
  - **Where:** Proclaim's task plugin has had one in every language since 10.1. Its description reads `Offers task routines for Proclaim"PLG_TASK_PROCLAIM_ANALYTICS_TITLE="Proclaim Analytics Rollup`.
  - **Now:** the new `merged` check names the second key, ahead of the quote count, since the merge is what to fix.

## [1.51.0] - 2026-12-09

### Added

- **`cwm-lint-language`: language `.ini` files checked the way Joomla reads them.**
  - **Joomla's parse:** PHP's raw INI parser, then `\"` becomes `"` and nothing else. A parse warning drops the whole file. The lint runs that parse and Joomla's language-debug checks: quote count, the `KEY="value"` format and reserved keys.
  - **What else it flags:** `_QQ_`, which shows as typed since Joomla 4; two quotes in a row inside a value; a key set twice; and bytes that aren't UTF-8.
  - **Which files:** every `.ini` inside a `language` folder, skipping `vendor/`, `node_modules/`, `.git/`, `tests/`, `libraries/` and `dist/`, plus `lint.skip[]` and `lint.excludeDirs[]`. `lint.languagePaths[]` narrows the search.
  - **Exit 1** on findings or when it finds no language files; `--warn` reports only. Consumers add it as `composer lint:language`.
- **`run-lint-language` input for `joomla-package-ci.yml` and `joomla-library-ci.yml`.** It runs `composer lint:language`. Off by default, like `run-lint-js`, since a project needs the script first.

### Fixed

- **`cwm-sync-languages` writes a quote inside a translation as `\"`.**
  - **The cause:** a translation engine returns plain quotes, such as the closing one in Czech „Local". The sync wrote them as they came, leaving an odd count that Joomla's language debug reports.
  - **Now:** escaped, the value reads back exactly as written, so the next sync leaves it alone.
  - **Existing files:** translations already written keep their plain quotes until they're retranslated or fixed by hand. `cwm-lint-language` lists them.

## [1.50.0] - 2026-12-08

### Added

- **`vendorCheck.hold`: packages kept on their current major.** `vendor:check`
  failed forever on a major kept back on purpose, such as Proclaim's phpmd and
  pdepend on 2.x, so its weekly tracking issue could never close.
  - **Held:** a package named in `vendorCheck.hold`, with its reason, shows its
    next major as `⏸ held` and doesn't fail the check.
  - **Still counted:** an update inside the held major still fails it, so a
    hold can't hide a patch. Composer is asked with `--minor-only`; for npm,
    the range's `wanted` version decides.
  - **Never held:** bundled `vendors[]` libraries, which ship to end users, and
    security advisories.

## [1.49.1] - 2026-12-08

### Fixed

- **A symlink in a packaged directory no longer gets a corrupt entry name.**
  `PackageBuilder` named each file by the path it resolves to, cut at the
  source root's length. A link pointing above that root was written as
  `admin/.php`; `composer link` creates such a link, `admin/script.php ->
  ../script.php`. cwmconnect worked around it with `excludePaths` entries for
  `.php` and `nect.xml`, which can now go.
  - **Skipped and reported:** symlinks are skipped, and reported where their
    path would otherwise have been packaged, such as
    `SKIP symlink: admin/script.php -> ../script.php`.
  - **Why skip:** they are dev-site links to files packaged from their real
    paths. Following them would make a local build differ from CI's, and add
    a second manifest under `admin/`.
  - **Outside the root:** a file that resolves outside its source root now
    stops the build, instead of being packaged under a sliced name.

## [1.49.0] - 2026-12-08

### Added

- **The ARS category is checked before publishing.** An update stream leaves
  out every release in an unpublished category, so a release published into
  one is offered to no site. cwmconnect 2.0.0 went into a category unpublished
  when its Joomla 3 product was retired, and nothing said why its stream was
  empty.
  - **Unpublished:** `cwm-ars-publish` reads the category and stops before the
    first write, naming it.
  - **Unsupported:** a category marked unsupported only warns. The stream
    doesn't filter on it, but no category with live releases carries it.
  - **Failed reads:** a category it can't read warns, as the stream check does.
- **`cwm-ars-list categories`** shows each category's published and supported
  state.

### Changed

- **A missing entry names what to check.** When `cwm-verify-update-stream`
  finds no entry at the version, it says what ARS needs before it serves an
  item, before suggesting a re-check:
  - the item, its release, its category and the stream all published;
  - the item on this stream.

### Fixed

- **The re-check advice runs.** `cwm-release` suggested
  `composer cwm-verify-update-stream`, which no consumer defines, so it stopped
  with "Command is not defined". It now suggests
  `composer exec -- cwm-verify-update-stream`, as do the command's help and
  docs.

## [1.48.0] - 2026-12-08

### Added

- **The update stream is checked for the package it serves.** Joomla offers an
  update only to the extension an entry names, by element, type, client and
  folder. So a stream serving another extension, a package entry without
  `<client>`, or an element with a stray space published fine and was offered
  to nobody. Every check before this one passed it.
  - **After publishing:** `cwm-verify-update-stream` fails unless an entry at
    the released version is for the package as sites install it. That means
    element `pkg_` plus the manifest's `<packagename>`, type `package`, client
    `site` (or `0`) and no folder, compared exactly as served. One matching
    entry is enough, so a legacy entry beside it passes. A project whose
    `manifests.package` isn't a package manifest gets a notice instead.
  - **Before publishing:** `cwm-ars-publish` reads the ARS update stream and
    stops before the first write when its element, type, client, folder or
    published state doesn't match the package. A stream it can't read is a
    warning, not a refusal.
  - **`cwm-ars-list streams`** shows each stream's client and published state,
    and quotes an element that has surrounding whitespace.

### Fixed

- **`cwm-ars-list streams` printed `?` for every category.** It read
  `category_id`, which the API's list view doesn't return; it reads `category`.

## [1.47.0] - 2026-12-08

### Added

- **Security releases.** CWM's ARS fork gives each release a security severity,
  and Joomla 6.2 and later flag a release above None as a security release.
  The severity could only be set by hand, and re-publishing a release put it
  back to None.
  - **Setting it:** `cwm-release --security <level>`, or `cwm-ars-publish -s
    <level>` (also `ARS_SECURITY`). The level is none, low, medium, high or
    critical. An unknown level is refused before anything runs.
  - **Updates:** an update keeps the release's level unless a new one is given,
    and `none` takes it off.
  - **Read-back:** after publishing, the level is read back, with a warning
    when ARS didn't store it. An ARS without the fork won't.
  - **Pre-flight warning:** `cwm-release` warns when the notes have a security
    section but no level was given.
  - **`ARS_SECURITY`:** `cwm-release` ignores it, with a warning, so a value
    left exported can't flag a later release.

## [1.46.0] - 2026-12-08

### Added

- **`ars.timezone`: the time zone ARS reads dates in.** Set it to the Joomla
  time zone of the API token's user, as an IANA name such as
  `America/Chicago`. A fixed offset such as `-06:00`, or an abbreviation such
  as `CST`, is refused, because neither follows daylight saving.

### Fixed

- **Updating a release no longer moves its date.** ARS reads a date sent
  through its API in the token user's time zone, and these commands sent UTC,
  so every update stored the date off by that user's offset. For a user on
  US Central time that is 5 hours in summer and 6 in winter.
  - **Affected:** re-running `cwm-ars-publish` for a version that exists, and
    `cwm-ars-reorder --apply`, which added the offset again on every run.
  - **Fix:** with `ars.timezone` set, `created` and `modified` are converted to
    that zone before they're sent, so ARS stores the intended value.
  - **Without the setting:** dates still go out as UTC, which is right when the
    token user's zone is UTC. After an update, `cwm-ars-publish` warns that
    the setting is missing.
  - **Unexpected formats:** a date that isn't `Y-m-d H:i:s` is refused rather
    than sent, before anything is written.

### Changed

- **`cwm-ars-reorder --apply` requires `ars.timezone`.** Each run sends every
  release's dates back, so without the setting it would shift them all again.
  It now refuses before asking 1Password for the token. Use `"UTC"` when that
  is the token user's zone. Planning without `--apply` doesn't need the
  setting.

## [1.45.2] - 2026-12-07

### Fixed

- **A comment after a value is no longer part of it.** For a line such as
  `KEY = "Permissions"    ; review`, the sync read the whole text, comment
  and quotes included, as the value. It then translated "; review" into the
  translation, which showed `"Oprávnění" ; recenze` on screen.
  - **How values are read now:** as Joomla reads them, in PHP's raw INI mode.
    A quoted value ends at the last quote that only whitespace or a comment
    follows.
  - **Unclosed quotes:** a value with no closing quote is kept as written.
- **No more `Series` → `Theme` replacement.** The rule came over from
  Proclaim's own script. Its comment said it was removed, but it still ran on
  every translation at every sync, and put the English word "Theme" into
  German, Spanish and other languages.

## [1.45.1] - 2026-12-07

### Fixed

- **A protected term written against Japanese or Chinese text counts as
  present.** Those languages put no space before a name, as in
  "ユーザーがLivingWordの", and Python's `\w` matches their characters. So
  the word-start check called the name lost, `--report-lost-terms` listed a
  correct translation, and a sync rejected one. The start of a term is now
  judged against ASCII letters and digits only.
- **Replacement rules no longer reach protected text.** The rules run over
  every translated value on every sync. The Spanish `podcast` → `pódcast`
  rule had turned "Apple Podcasts" into "Apple pódcasts", and
  podcastindex.org into a domain that doesn't exist. A rule now skips
  protected terms, placeholders and HTML tags; list a domain as a term to
  keep it.

## [1.45.0] - 2026-12-07

### Added

- **`sync-languages` keeps product names as written.** List them under
  `languages.protectedTerms` in `cwm-build.config.json`:

  ```json
  "languages": { "protectedTerms": ["Proclaim", "CWM", "Scripture Links"] }
  ```

  Each term is masked like a placeholder before translation, and a
  translation that drops one is rejected and left in English. Machine
  translation had renamed Proclaim to "Verkündet", "Proclamar" and
  "Proklamer", in plugin titles and in the component's own name.
  - **Matching:** a term is masked only as a whole word. A translation still
    counts as naming it when the word carries an ending, such as Czech
    "Proclaimu", so a declined name is never treated as lost.
  - **The cache:** a cached translation is reused only if it still passes these
    checks. One cached before a term was protected is translated again.
- **`--report-lost-terms`** lists the translations that dropped a protected term
  their `en-GB` source names. It changes nothing and needs no API key.
- **`--only-lost-terms`** re-translates just those values, and changes nothing
  else.
  - **What stays untouched:** every other key and line, the file and folder
    layout, the replacement rules, the source cache, and `build/dist`.
  - **What gets written:** a translation that passed every check, even one
    identical to the English, such as "System - Proclaim". A fallback never
    is.
  - **When it fails:** without an API key it changes nothing and exits 1. It
    exits 2 and names each value it couldn't repair.
- **`--protected-terms=A,B`** overrides the configured terms for one run.

## [1.44.1] - 2026-12-07

### Fixed

- **`sync-languages` translates `nb-NO`.** That's the tag Joomla's Norwegian
  (Bokmål) pack installs. A key missing from a folder whose tag isn't in
  `LANG_CODE_MAP` is copied in English, so a project that moved Norwegian
  from `no-NO` to `nb-NO` would have had every new string land untranslated.
  `no-NO` stays mapped while projects still ship it, though no Joomla pack
  uses that tag and sites never load it.

## [1.44.0] - 2026-11-18

### Added

- **`cwm-release --pr` releases through pull requests,** for a release branch
  that a ruleset protects. Set `"release": {"viaPullRequest": true}` in
  `cwm-build.config.json` to make it the default.
  - **The release commit:** made on `chore/release-vX.Y.Z` and opened as a pull
    request. The run waits for every check to pass, squash-merges it pinned to
    the commit that was checked, and rebuilds the merged commit, which must
    reproduce. Steps 5-7 tag and publish that exact SHA.
  - **`versions.json`:** step 8's update follows in a pull request of its own.
  - **A development branch:** the release commit merges there, and the release
    branch is fast-forwarded to it.
  - **What it can carry:** the changelog and this version's notes may stay
    uncommitted, so one pull request holds the whole release.
  - **When it merges:** every reported check has passed, on two polls in a row,
    with no workflow run for the commit still going. A brief BLOCKED is
    waited out.
  - **Interruptions:** a stopped run resumes on its open pull request, but only
    on one this checkout opened. That pull request is recorded in `.git/`, so
    one from a fork under the same branch name is never merged unattended. A
    pull request merged by hand is picked up as already in place.
  - **Pre-flight first:** these checks run before the `test:release` gate.

### Changed

- **A plain `cwm-release` run now stops where a ruleset requires a pull
  request.** Before step 1 it reads the rules on every branch it would push
  to. A push there either failed, or for an admin bypassed the rule without
  a word. It now stops before anything is bumped and points at `--pr`.
  - CWM's own consumers hit this first: on 2026-11-18, CWMScriptureLinks 1.2.21,
    Proclaim 10.7.8 and CWMLivingWord 5.8.1 were released by hand in the shape
    `--pr` now automates.

## [1.43.1] - 2026-11-18

### Fixed

- **`cwm-link` now creates a component's `admin/<manifest>` and
  `admin/<scriptfile>` links.** Joomla's installer copies the manifest and
  the install script it declares into `administrator/components/<name>/`.
  On a dev site that folder is the repo's `admin/`. So for a component
  whose manifest sits at the repo root, as in Proclaim, Living Word, CWM
  Connect and License Portal, the site had no manifest there: the
  dashboard's version read `null`, and PHP printed a warning into the page.
  Only projects that listed the two links under `dev.internalLinks[]` had
  them, and cwmconnect was the only one that did.
  - They are derived from each component manifest in
    `manifests.extensions[]` (or a top-level component's `build.manifest`),
    into the admin folder the manifest declares.
  - An explicit `internalLinks[]` entry with the same target wins, and
    `dev.deriveLinks: false` turns derivation off.
  - A real file at either path is never replaced, because `Linker::link()`
    would delete it.
  - `cwm-sync-configs` adds the links to the managed `.gitignore` block,
    so a fresh `cwm-link` leaves nothing untracked.

- **What 1.43.0 said `sass-embedded` drops.** It never installs
  `@parcel/watcher` or `picomatch` on a platform it has a native build for.
  But its fallback for other platforms still lists `sass`, and with it
  `picomatch`, in `package-lock.json`, so `npm audit` and Dependabot report
  picomatch either way. `build-scss.js`'s comment now says so. The
  `@rollup/plugin-node-resolve` change does remove picomatch from the lock.

## [1.43.0] - 2026-11-17

### Added

- **`build-scss.js` compiles with `sass-embedded` when it is installed**, and
  falls back to `sass`. The two have the same API and produce the same output.
  sass-embedded runs the native Dart Sass and, unlike sass, does not depend on
  `@parcel/watcher`. That package is only used by `sass --watch` and brings in
  `picomatch` (GHSA-fc5q-39xc-vjpf), which has no fixed release.

### Changed

- **The Rollup template no longer requires `@rollup/plugin-node-resolve`
  (#178).** The plugin bundles npm packages that a source imports, and no CWM
  consumer's sources import one. If it is installed, it is used as before. If
  not, builds run without it, and a source that does import a package fails
  the build with the command to install the plugin. Rollup on its own would
  only warn, and leave a global the browser does not have. Uninstalling the
  plugin removes `@rollup/pluginutils` and `picomatch` from a consumer's tree.
  LivingWord, lib_cwmscripture, License Portal, cwmconnect and Proclaim build
  byte-identical output with and without it.

## [1.42.0] - 2026-11-17

### Changed

- **Requires PHP 8.4** (was 8.3). Every consumer's `config.platform.php` is
  8.4 or later now that the CWM extensions moved their floor to 8.4.
  Composer won't select a release the platform can't run, so a project still
  pinned to 8.3 keeps resolving 1.41.x until its pin moves. That includes
  Proclaim's `11.0.0-dev` until it next merges `development`.
- **The shared CI workflows default to PHP 8.4** (was 8.3), in
  `joomla-package-ci.yml` and `joomla-library-ci.yml`. cwm-build-tools no
  longer installs on 8.3. A consumer that passes `php-version` is unaffected.
  The CWM consumers pass `'8.5'`, and the examples now show that.
- **`cwm-site-create` defaults to PHP 8.4** (was 8.3). Every CWM extension's
  installer now refuses 8.3, so a default site could not install the extension
  it was created for. `--php` still overrides.

### Fixed

- **`build-scss.js` writes source maps without absolute paths (#179).** It kept
  `sources` exactly as Dart Sass returns them: absolute `file:` URLs. So every
  map carried the path of the checkout it was built in. release-system committed
  and shipped maps reading `file:///Volumes/.../component/media/css/j5.scss`,
  and the same sources built to different maps in every checkout. Sources are
  now relative to `SOURCE_DIR`, where `sourceRoot` leads. A map for an entry
  point in a subdirectory gets one more `../` on a relative `SOURCE_ROOT` per
  level of nesting. The compiled CSS does not change.

## [1.41.0] - 2026-11-17

### Added

- **`cwm-release --tag-only` cuts a release that publishes nothing (#176).**
  It is for a version with no runtime change worth offering on its own, which
  consumers pick up by pinning the tag. Steps 1-4 run as usual, so
  `__DEPLOY_VERSION__` is substituted and the artifact must pass the token
  gate. Step 6 tags the release commit and pushes the tag without `--force`.
  Nothing is published: no GitHub release, ARS item, versions.json update,
  announcement or post-flight stream check. Pre-flight refuses, before
  anything changes, when the changelog has no entry for the version or the tag
  already exists. Such releases used to be cut by hand, with `cwm-bump`,
  commits and a tag. That path never substituted placeholders or ran the gate,
  so lib_cwmscripture v1.1.23 and v1.1.24 were tagged with a literal
  `@since __DEPLOY_VERSION__`.

## [1.40.1] - 2026-11-13

### Fixed

- **Generated changelog entries show each item as one bullet in Joomla.**
  Joomla's changelog parser starts a new item at every entity and every
  non-ASCII character. `generate-changelog-entry.sh` wrote apostrophes and
  quotes as `&#x27;` and `&quot;`, so most generated items showed in pieces;
  LivingWord 5.7.0's 18 came out as 36. Items are now plain ASCII: quotes and
  `>` stay raw, dashes become ` - `, arrows `->`, curly quotes straight ones,
  and accents come off. A character with no ASCII form is kept, and the
  generator warns which item Joomla will split so it can be reworded by hand.
  `docs/releasing.md` asks the same of hand-written entries.

## [1.40.0] - 2026-11-13

### Added

- **`cwm-release` warns when hand-written notes have no changelog entry.**
  Step 6 generates a missing entry from the release body, and from notes that
  keeps their bullets but not their paragraphs or categories. Pre-flight now
  warns when `release.notesFile` has notes for the version and
  `changelog.file` has no entry for it, while there is still time to write
  one by hand. The generator skips a version that is already there.
  `docs/releasing.md` lists it under "Before you release".

### Fixed

- **Changelog entries built from hand-written notes leave out GitHub's
  pull-request list.** When notes lead the release body,
  `generate-changelog-entry.sh` stops at GitHub's generated
  `## What's Changed` list. Its "… by @someone in https://…" titles had been
  landing in the Joomla changelog; Proclaim 10.7.4's entry had 15. A release
  without notes still uses the list, since it is all there is.

- **ARS releases carry the changelog link Joomla's Update screen reads.**
  `cwm-ars-publish` sets the release's `changelog_url` from `changelog.url`.
  - Extensions → Update reads the update stream's `<changelogurl>`. When the
    field was empty, the CWM ARS fork fell back to the HTML download page,
    which Joomla could not parse, so the Changelog popup was empty
    (Proclaim 10.7.4).
  - The URL is validated before the first request. It is sent on every
    publish, because a PATCH that leaves it out resets it.
  - The old note saying Joomla reads the manifest's `<changelogurl>` instead
    was only true of Extensions → Manage.
- **Wrapped bullets no longer truncate changelog entries.**
  `generate-changelog-entry.sh` took each bullet's first line as the whole
  item, so every wrapped bullet was cut off mid-sentence. Lines that continue
  a list item are now joined, by the same rule `ReleaseNotesFormatter` uses:
  only a blank line, a new bullet or a heading ends an item.

## [1.39.0] - 2026-10-28

### Added

- **Hosted downloads: `ars.hosting: "ars"`.** `cwm-ars-publish` can copy the
  zip into the ARS category's repository (`ars.uploadTarget`, an scp
  destination) and publish a file item instead of a GitHub link. ARS then
  serves the download behind the category's access level and Download ID,
  which a private repository's GitHub assets can't offer: they 404 for every
  site. Published bytes are never replaced, re-runs are safe, the upload is
  verified on the server, and an existing link item is switched in place.
  The default stays `github`.
- **Claude Code skill: `cwm-release-troubleshooting`**, shipped in
  `templates/claude-skills/` and installed by `cwm-sync-configs` into each
  project's `.claude/skills/`. It's a runbook for a release that stopped
  halfway: how to tell what is already public, publishing from the asset
  GitHub actually serves, reading a ModSecurity block, probing ARS without
  creating anything, and the three update-feed checks. The copy is refreshed
  while it keeps its managed header; a locally rewritten copy is left alone.

### Fixed

- **ARS items were blocked by ModSecurity on hosts running the OWASP CRS.**
  `environments` went out as a JSON list, which the CRS flattens into the
  argument name `environments.environments`; rule 930120 matches `.env` there
  and blocked the request before it reached ARS. The host logged 418 and
  served a bare 500 page (DreamHost, CRS 4.7). `ArsPublisher` now sends
  environments as an object, which PHP decodes back to the same list.
- **`cwm-ars-publish` exited silently when the local zip differed from the
  GitHub asset.** Under `set -e` the comparison's non-zero return ended the
  script before the branch that hashes the served asset instead.
- **`cwm-release` step 8 popped an unrelated stash.** With no tracked changes,
  `git stash` saves nothing but exits 0, and the unconditional `git stash pop`
  then restored whatever the developer had stashed before the release. It now
  pops only a stash it made.

## [1.38.0] - 2026-10-02

### Added

- **`cwm-site-create`** (#167) — provisions a disposable Joomla site with
  DDEV, from nothing to a working, linked dev site in one command:
  the web, PHP and database stack, with the project's source tree mounted so the
  relative symlinks `cwm-link` writes resolve inside the container; Joomla,
  installed with its own headless installer in place of the web installer; and
  the project's built package (`--package auto|<zip>|none`, default `auto`: the
  newest zip matching `build.outputGlob`), installed through Joomla's installer
  with the installer's own messages. A package goes in as one unit, so a
  project needs no knowledge of its children's order, and an extension's own
  install-script warnings are shown after the install.
  The site is then recorded in `build.properties` and, for `--role dev` (the
  default), the installed copy is replaced by links to the project's source
  with `cwm-link --install <id>`, and every link is checked from inside the
  container. `--role test` keeps the installed copy. `--dry-run` prints the
  plan, `--stack-only` stops before Joomla, `--no-register` leaves
  `build.properties` alone, and `CWM_JOOMLA_PACKAGE_URL` points the download at a
  mirror or a local zip. The database port defaults to the first free one from
  33061, so several sites can run together. It will not answer DDEV's one-time
  usage-statistics question for the user: it stops and prints the command to
  run.
  Recording the site writes only a marker-delimited block plus the new id on the
  `builder.installs` line, and leaves every other line as it was.
  It writes the site's database and admin passwords into that file, so it
  refuses unless git ignores it; a generated password is also shown once. Ids
  that end in `dev` are refused, because `PropertiesReader` strips that suffix
  and the site would be reported under another name.
- **`cwm-verify` and `cwm-reset-testsite` reach a containerised site's database.**
  `configuration.php` names the database host as the site sees it (`db` for a
  DDEV site), which does not resolve on the machine the tools run on, so both
  failed with "Could not connect to db at db". `TestSite::fromInstall()` now
  replaces the **address only**, and only when the configured host does not
  resolve from this machine and `build.properties` records a `db_host` for the
  install (`cwm-site-create` records one). Credentials, database name and prefix
  still come from `configuration.php`, which stays the source of truth for what
  the running site connects with, and a host that resolves is never replaced, so
  existing setups behave as before. A failed connection to a host that does not
  resolve now says so and names the fix. `PropertiesReader` leaves
  `InstallConfig::$db['host']` out when `db_host` is not set (`dbHost()` still
  answers `localhost`), so a recorded address can be told from the default.
- **`cwm-seed`** applies or removes a project's seed data on a site. The tool owns
  no data: a project declares **layers** (PHP scripts) and **profiles** (named
  sets of layers) in a `seed` block of `cwm-build.config.json`, and `cwm-seed`
  runs them in order as `php <script> apply|remove`, telling each which site it
  is working on through `CWM_SEED_*` environment variables (action, layer,
  marker, site id, path, role, and the address the host reaches the database at).
  Layers always run in the order the project declared them; `--remove` runs them
  in reverse and carries on past a failure, while applying stops at the first.
  It only touches an install listed in `build.properties`: with no `--install`,
  every `role=test` install; a `role=dev` install only when it is named.
  `--list`, `--dry-run`, `--layer` (repeatable) and `--install` are supported.
  Seed data is not demo data: demo data is small, clean and meant for users, seed
  data is for developers and CI and is deliberately awkward.
- **`TestSite::fromSeedEnvironment()`** gives a layer script its site from that
  environment, with the same rules as `fromInstall()`: credentials from
  `configuration.php`, and only the address replaced when the configured host does
  not resolve from the host.
- **`CommandRunner::run()` takes an optional environment** that is added to the
  current one; `ProcessRunner` merges rather than replaces it.
- **`cwm-site-remove <id>`** removes a site `cwm-site-create` made: its DDEV
  project (containers and database), its folder, and its record in
  `build.properties`, in that order, so a failure part-way leaves the site still
  recorded and the command can be run again. Without `--yes` it prints the plan,
  with counts, and removes nothing. It acts only on a site this tool recorded,
  and refuses a folder that lacks the files only `cwm-site-create` writes, is a
  git repository, is the home directory, or contains the project it is run from.
  Symlinks in the folder (a linked dev site has them, pointing into the source)
  are unlinked and never followed.
- **`cwm-site-reset <id>`** puts a `role=test` site back to a known state and
  reinstalls the built package: it starts the project if it is stopped, runs
  `cwm-reset-testsite` for that site (not reimplemented), then installs the
  package again with the installer's messages. `--dry-run` previews the reset
  against the live database. A `role=dev` site is refused.
- **`cwm-link --install <id>`** links into one install only. The role rule still
  applies: naming a `role=test` install is refused, not honoured.
- **`JoomlaInstaller::install()`** takes an optional list of names that may
  already exist in the target, and tolerates empty directories, so a folder a
  tool has just prepared (a DDEV project's `.ddev`) is still a valid target.
  `cwm-joomla-install` is unchanged.

### Documentation

- **The version-suffix policy is written down** (`docs/releasing.md`), rather
  than being inferable only from `cwm_validate_release_version`'s error
  message. `-alpha` / `-beta` / `-rc` are the publishable pre-release channels;
  `-dev` is not a channel at all, because it already means "the cycle in
  flight" in `versions.json` and a publishable `v10.5.11-dev` tag would make
  one string mean both that and "shipped edge build". An edge build held back
  from the public is `-alpha` (#155).

## [1.37.0] - 2026-09-25

### Added

- **`templates/build-scss.js`** — compiles Sass entry points to compressed
  CSS via the `sass` npm package (Dart Sass). Unlike `build-css.js`, there is
  no separate unminified copy: `style: 'compressed'` is the whole build,
  since an `.scss` source is never valid CSS on its own. Skips partials
  (`_`-prefixed filenames, the Sass convention for @use/@forward-only files)
  and supports `SOURCE_DIR == OUTPUT_DIR` for a project that keeps `.scss`
  and compiled `.css` side by side rather than split across
  `build/media_source/` and `media/`.

- **`templates/minify-js.js`** — per-file, in-place Terser minification with
  no bundling and no scope change, for extensions whose JS is not written as
  rollup-bundleable `*.es6.js`/`*.es6.mjs` modules. `rollup.config.js` wraps
  each file in its own IIFE, which silently breaks a legacy pattern several
  CWM extensions still use — a top-level `var ns = {}` (or an unguarded
  assignment) that relies on becoming `window.ns` in a plain `<script>` tag
  becomes an IIFE-local variable instead, so a sibling script reading
  `window.ns` sees nothing. Also supports `SOURCE_DIR == OUTPUT_DIR`. Direct
  replacement for `akeeba/buildfiles-public`'s `build-js.mjs`.

  Both came out of restoring a working CSS/JS build for `akeeba/release-system`
  after its `buildfiles`/Phing pipeline was dropped (see the `1.36.0` entry
  below for the packaging half of that migration) — `cwm-package` zips
  whatever is committed, it never recompiled SCSS or minified JS, and nothing
  else in this repo did either; every existing consumer (`lib_cwmscripture`,
  `Proclaim`, `CWMLivingWord`) ships plain CSS and rollup-friendly JS, so
  neither gap had come up before.

## [1.36.0] - 2026-09-25

### Added

- **`package.manifestTokens`** — resolves placeholder tokens (e.g. Akeeba's
  own `##VERSION##`/`##DATE##` convention) in a package manifest before it's
  written into the assembled zip, via the new `PackageManifestSubstitution`
  (apply → build → restore, mirroring `ChildTokenSubstitution`). The
  committed manifest template keeps its tokens forever; only the built zip
  ever sees the resolved value. `Packager` now errors clearly if a build
  runs without `--version` while the manifest's own `<version>` is still a
  literal, unresolved token, instead of silently shipping it.

  Came out of getting `akeeba/release-system`'s `pkg_ars` building through
  `cwm-package` instead of `akeeba/buildfiles-public`'s Phing pipeline
  (which is missing classes its own `LinkTask.php` requires, with no
  replacement shipped). `build/templates/pkg_ars.xml` uses Akeeba's
  `##TOKEN##` convention, not `__DEPLOY_VERSION__`, so it needed a second
  substitution surface rather than reuse of the existing one as-is.

- **`TokenSubstituter` `tokens` map** — generalizes the single hardcoded
  `token` config field into an optional `tokens: {placeholder: template}`
  map, where a template is a literal, `{version}`, or `{date}`/`{date:FORMAT}`.
  Existing `token` config is unchanged and unaffected — normalized
  internally to a one-entry map, so `__DEPLOY_VERSION__` consumers see no
  behavior change. `{date}`/`{date:FORMAT}` expansion is now shared via the
  new `DateTokenExpander`, extracted from `VersionTracker::expandDevSuffix()`
  rather than duplicated.

- **`package.extraFiles`** — a `list<{from, to}>` of top-level files added to
  the assembled zip verbatim, for files that don't fit `installer` (single
  scriptfile) or `languageFiles` (INI-specific). `pkg_ars` ships
  `component/LICENSE.txt` at its package root this way.

## [1.35.0] - 2026-09-15

### Added

- **`build.verifyMediaSources[].ignore`** — names files in an `output` directory
  that are hand-maintained or vendored, and so have no source by design. Skipped
  by both the parity and freshness checks.

  Some output directories are genuinely mixed, and until now that left no good
  option. `cwmconnect`'s `media/com_cwmconnect/js` holds a vendored
  `jscolor.min.js` and two hand-written scripts — one referenced from ten PHP
  files — beside its rollup output. Parity called all three orphans, so the
  choice was to fail every build or to declare no pair at all and check nothing.

  ⚠️ It exempts the files it names and nothing else; everything else in the
  directory is still checked. A list that grows until the check is silent is
  worse than no check, because it still looks like one.

## [1.34.0] - 2026-09-15

### Added

- **`build.verifyMediaFreshness`** — fails the build when a file in a
  `verifyMediaSources` `output` directory is *older* than the source it was
  built from. `verifyMediaSources` already catches output whose source is gone;
  this catches output whose source moved on: a source is edited, the minified
  sibling is never rebuilt, and the zip ships the previous build's behaviour
  under a new version number. Nothing 404s and nothing references the wrong
  file, so there is no symptom until someone reports a bug the source tree says
  was fixed — which is what `pkg_cwmscripture` 1.2.13 did (#159).

  Reuses the existing `verifyMediaSources` pairs, and is **off by default**, so
  no existing config gains a new way to fail its next release.

  ⚠️ The check is timestamps against the **working tree**, on purpose: zip entry
  mtimes are normalised when the archive is written (#134), so a check over the
  built artifact has no evidence left. It assumes build output is generated
  rather than committed — see `docs/configuration.md`.

  This is a backstop, not the fix for #159, which is that `subBuild` skips a
  child's declared `build.command`.

## [1.33.0] - 2026-09-02

### Changed

- **A step-7 (ARS) failure no longer kills the pipeline.** Twice — Proclaim
  10.5.9 and 10.6.0 — `cwm-release` died at the ARS publish with steps 1–6
  already public, and step 8 never ran, so `versions.json` kept pointing at
  the previous release while the tag, the GitHub release and the bump commits
  all said the new one. `verify-update-stream.php` reads `current` to decide
  what to inspect, so the natural next move after the failure reported a false
  FAIL against a release that was actually correct.

  Step 7's failure is now captured. Step 8 runs regardless — it records what
  has already happened, and the repository must not lie about that. Step 9
  (the announcement) is deferred, since the download it would announce does
  not exist yet, and the post-flight stream check is skipped for the same
  reason. The run still exits non-zero, and ends by stating exactly what is
  done, what is owed, and the two `composer exec` commands that finish it —
  re-running the publish is safe, since `ars-publish` refuses version
  collisions (#161).

### Fixed

- **The artifact check can be diagnosed, and survives a transient.** The
  10.6.0 death was `Error: artifact not found` for a file that was present —
  byte-identical to the asset step 6 had just uploaded, publishable by hand
  with the same relative path moments later — and the bare `[ -f ]` said
  nothing that could distinguish the possibilities. It is now
  `cwm_require_artifact` in `lib/artifacts.sh`: one retry after a short pause,
  loud when the file appears on the second look (that message is the evidence
  the next investigation needs), and on real failure it prints the path as
  given, the directory it resolved against, and a listing of what that
  directory actually held. Root cause remains unproven; the next occurrence is
  survivable and diagnosable in the moment (#160).

## [1.32.1] - 2026-09-01

### Fixed

- **`gh` no longer leaks its terminal query into the user's prompt.** A release
  that finished cleanly ended with `11;rgb:1919/1a1a/1c1c;1R` sitting at the
  shell prompt. Not an error and not release output: it is the terminal's
  *answer* to two questions `gh` asked and never listened for. With its output
  on a TTY, gh's markdown renderer probes the background colour (OSC 11) and
  cursor position (CPR) to pick a theme, then exits — so the replies land in
  the input buffer and the shell echoes them.

  Harmless, but it is the last thing a release prints, it reads as a fault, and
  every project using this toolset saw it. `NO_COLOR` is now set per-call on
  the three `gh` invocations whose output reaches a terminal — `gh release
  create` in `release.sh`, and `gh release download` in `ars-publish.sh` and
  `baseline.sh`. The rest capture gh's output into a variable, so they are not
  a TTY and never query. Per-call rather than exported, so our own coloured
  PASS/FAIL output is unaffected (#162).

- **An unrecognised pre-release suffix no longer publishes to ARS as stable.**
  `cwm_maturity_for_version()` matched `-alpha`, `-beta` and `-rc` and fell
  through to `stable` for everything else, so `10.5.11-dev` was marked
  pre-release on GitHub and handed to ARS as a normal update.

  Maturity is not a label, it is the distribution gate: Joomla hides anything
  below stable from sites that have not opted into pre-release updates. An edge
  build cut to keep it out of public hands was therefore offered to every site
  that checked for an update, and the publish succeeded and looked correct
  (#155).

  Any hyphenated suffix now reads as `alpha`. Guessing too low costs a build
  fewer people see; guessing too high ships an edge build to everyone.

  Three components read the same version string and one disagreed:
  `cwm_is_prerelease()` tests `*-*`, `VersionTracker` tests
  `/^\d+\.\d+\.\d+-/`, and both called `-dev` a pre-release while this
  called it stable. `tests/shell/version.test.sh` now pins the invariant across
  a table of suffixes rather than the three named cases — whatever
  `cwm_is_prerelease()` calls a pre-release, this must not call stable.

  Two paths reached it. `cwm-release` refuses a `-dev` version outright via
  `cwm_validate_release_version`, so that path was already closed for `-dev` in
  particular — but not for `-edge`, `-nightly` or anything else unrecognised;
  and `ars-publish.sh` sourced `lib/version.sh` without ever calling the
  validator, so a direct `cwm-ars-publish` of a `-dev` version reached ARS as
  stable.

- **`cwm-ars-publish` now applies the same version gate `cwm-release` does.**
  It sourced `lib/version.sh` for the tag and maturity helpers but never asked
  whether the version was releasable at all, so publishing straight to ARS did
  what the pipeline refuses. The rule stays in `cwm_validate_release_version`
  rather than being repeated, so the two paths cannot drift and what counts as
  releasable remains one decision in one place. The gate runs before the
  artifact check, the config reads and every network round-trip.

## [1.32.0] - 2026-08-19

### Changed

- **`cwm-release` now reopens `active_development` after a stable release.**
  Step 8 already wrote `current`, `next.*` and `_updated`; it now also moves
  `active_development.version` to the new `next.patch`, which is the value it
  has computed at that point anyway.

  `active_development` is the pointer devs read when they hand-write an
  `@since` tag. `cwm-bump` writes the release version into it on the way out,
  so from the moment a release ships it names a version that is already
  published — and `VersionTracker` was added to close exactly this gap for
  `current`/`next.*` while leaving this field to a human. Proclaim v10.5.10
  shipped on 2026-08-19 with the pointer still on `10.5.10`, the fourth
  occurrence of the failure the class exists to prevent (#153).

  Nothing fails when it is stale, which is what makes the manual step
  unreliable: the build succeeds, the release publishes, and the tags are
  simply wrong in merged code until somebody reads them.

  A cycle already open ahead of the release — `10.6.0-dev` while `10.5.10`
  ships — is left alone, silently; pulling it back to `10.5.11` is the same
  wrong `@since` pointing the other way. A pre-release changes nothing, as
  before. A value that is not a version is reported on stderr and skipped:
  step 8 runs after the GitHub release and the ARS publish, so nothing added
  here throws.

  New `versionTracking.activeDevelopment` block, both keys optional:

  ```json
  "versionTracking": {
      "activeDevelopment": { "advanceOnRelease": true, "devSuffix": "-dev" }
  }
  ```

  `devSuffix` takes `{date}` (the release date as `Ymd`, matching how the SQL
  migration filenames are dated) and `{date:FORMAT}` for any other shape — a
  literal date in config would freeze the day the config was written. Joomla
  core keeps its date out of the version string entirely (`Version::RELDATE`
  sits beside `EXTRA_VERSION = 'rc3-dev'`), which is worth weighing before
  dating a field other things compare.

  `devSuffix` defaults to empty rather than `-dev`. Proclaim's cycles run as
  `10.5.11-dev`, but that is its convention, and `@since 10.5.11` during the
  10.5.11 cycle is already correct. Projects using the suffix set it and
  `cwm-bump` clears it at release time, so the cycle runs `10.5.11-dev` →
  `10.5.11` → released → `10.5.12-dev` unattended.

  `advanceOnRelease: false` keeps the by-hand workflow. `cwm-release` then
  warns when the pointer is left at or behind the released version instead —
  which would have caught all four occurrences.

## [1.31.0] - 2026-08-19

### Added

- **`run-schema-replay` on the reusable `joomla-library-ci.yml` too.** 1.30.0
  added it only to `joomla-package-ci.yml`, which left the one project on the
  library variant — lib_cwmscripture — unable to turn it on.

  The job is a copy rather than a nested reusable workflow: a local `uses:`
  path inside a workflow that is itself being called resolves in a way that
  cannot be verified without a consumer round-trip, and only one project uses
  the library variant.

  ⚠️ What copying costs is drift, so `tests/shell/reusable-replay-parity.test.sh`
  asserts the job and the input are byte-identical in both files and that both
  keep `default: false`. A fix applied to one and not the other fails there
  rather than in the project still carrying the bug.

## [1.30.0] - 2026-08-19

### Added

- **`run-schema-replay` input on the reusable `joomla-package-ci.yml`.** Off by
  default. Turning it on runs `composer schema-replay` against a scratch MySQL,
  so the migration files are executed on every pull request rather than only on
  a user's site during an upgrade.

  It is a **separate job**, not a step on `ci`. A service container cannot be
  declared conditionally, so putting MySQL on `ci` would start a database for
  every consumer including the ones not replaying anything; a job that does not
  run starts no services.

  Needs a `schemaReplay` block and a committed baseline in the project, which
  is why it is opt-in rather than on by default.

## [1.29.1] - 2026-08-19

### Fixed

- **`cwm-schema-replay` resolves manifest paths against the extension root, not
  the manifest's directory.** Joomla resolves `<schemapath>` and `<sql><file>`
  against `extension_root`; those are the same directory in an *installed*
  extension and often differ in a source tree, which is what let the
  conflation ship.

  Proclaim keeps `proclaim.xml` at the repository root while its
  `sql/updates/mysql` lives under `admin/`, so every relative path resolved one
  level too high and no configuration could express the layout.

  New optional `root` per target, defaulting to the manifest's own directory so
  the installed layout is unchanged:

  ```json
  "manifest": "proclaim.xml",
  "root": "admin"
  ```

  ⚠️ Found by CI, not locally — the local run passed because an untracked
  `admin/proclaim.xml` dev symlink happened to exist on the machine that wrote
  it. A pristine `git archive` export reproduces the failure, and is what the
  fix was verified against.

## [1.29.0] - 2026-08-19

### Added

- **`cwm-schema-replay`** — execute every migration file against a scratch
  schema, in the installer's order, from a committed baseline.

  Nothing else in the release gate ever *runs* these files. A fresh install
  applies `install.sql` and Joomla then stamps `#__schemas` at the newest
  version **without running a single update file** — so `test-install.sh`,
  `verify-migrations.php` and every other check that starts from a fresh site
  proves the destination schema is right while the files that get a real site
  there have never been executed. `verify-schema-check.php` is closer but only
  reads: Joomla's `ChangeSet` derives a check query per statement and compares
  it against the current schema, which is a different question from "does this
  statement apply".

  So a migration can ship with a syntax error, or referencing a table a later
  version dropped, and stay green until a user upgrades. Replaying Proclaim's
  37 migrations from a real 10.0.0 baseline runs 286 statements, 4 of them
  `/** CAN FAIL **/`; injecting either defect fails the command and names the
  file and statement.

  Statement splitting, the `CAN FAIL` marker and prefix substitution are
  **ports** of Joomla's own implementations rather than approximations, checked
  against the real classes over 397 statements and 347 prefix substitutions
  with zero differences. Both obvious shortcuts are wrong in ways that matter:
  `explode(';')` breaks on a semicolon inside a string literal, and
  `str_replace('#__', …)` rewrites prefix placeholders **inside** string
  literals, which Joomla never does.

  ⚠️ The baseline is a **site's** schema, not the extension's install SQL.
  Migrations write to core tables no extension manifest creates — Proclaim's
  touch `#__assets`, `#__schemas`, `#__action_log_config` and
  `#__action_logs_extensions`. `baseline` therefore takes a list, applied in
  order. Commit them: a baseline pulled out of git history at run time is not
  reviewable in a pull request, and it decides what "every migration passes"
  means.

  MySQL and MariaDB only, per the recorded decision not to support PostgreSQL.
  Tables are created under a prefix inside the database `CWM_TEST_MYSQL_DSN`
  names and dropped again — no database is created or dropped.

  `cwm-init` wires `composer schema-replay` into a **new** consumer. Existing
  consumers get no script alias from an upgrade, so run it as
  `vendor/bin/cwm-schema-replay` or add an alias of your own — which is why the
  command's own `--help` shows the `vendor/bin/` form.

### Fixed

- **`/site/` is gitignored.** Running `mkdocs build` locally to check a link
  left the working tree dirty.

## [1.28.1] - 2026-08-19

### Fixed

- **`vendor:check` no longer fails on updates the repository cannot make.**
  A nested Composer project that is a **git submodule** belongs to another
  repository: its `composer.json` is committed there, and its dependencies move
  when that project updates and releases.

  Proclaim's weekly report failed on six such rows — `lib_cwmscripture` and
  `scripturelinks` dev dependencies — none of which could be actioned from that
  checkout. A report full of un-actionable rows is one people stop reading.

  Those rows are still shown, as `ℹ submodule`, with a line saying why they do
  not count. Nested projects that are plain subdirectories are unaffected and
  still fail the check, because they *are* this repository's to update.

  ⚠️ **Security advisories are deliberately not scoped this way** and still fail
  for every scope. A vulnerable bundled package ships to end users whoever owns
  the manifest.

## [1.28.0] - 2026-08-18

### Added


- **Every `cwm-*` command now answers `--help`.** The last eight did not: the
  four `cwm-ars-*`, `cwm-article`, `cwm-changelog`, `cwm-release` and
  `cwm-sync-languages`.

  Three different reasons, none of them "nobody wrote the text":
  `cwm-release`'s help existed but its `bin/` wrapper checked for
  `cwm-build.config.json` first; the ARS and changelog scripts loaded config
  before parsing arguments; `cwm-ars-reorder` printed its own header with `sed`,
  whose first line was blank; and `cwm-sync-languages` passed `--help` to a
  Python script that parses `sys.argv` by hand and ignored it — exit 0, no
  output, which reads as success.

  The suite-wide test that tracked the gap now expects the list to be **empty**,
  so a new command shipping without help fails it.


- **`cwm-sync-configs --check`** — preview only, exit 1 if any managed config is
  out of date. For CI, alongside the lints.

  A managed block that has quietly fallen behind is invisible: it gets found
  when someone happens to run a sync. That is how Proclaim's `.gitignore`
  drifted unnoticed, and running `--check` across the four consumers today found
  three stale files that nothing was reporting.

  ⚠️ Only files the tool **maintains** count. `phpunit.xml` and
  `docker-compose.databases.yml` are seeded once and never updated — they are an
  offer, and a project that has not taken one up is not out of date. Advisory
  lines (a locally-owned `.editorconfig`, a customised `.php-cs-fixer.dist.php`,
  the `package.json` lint hint) describe a deliberate choice, not decay, and do
  not affect the exit code. A check that always fails is one people learn to
  ignore, which is the failure this exists to prevent rather than cause.

## [1.27.1] - 2026-08-18

### Fixed

- **`--help` now works outside a configured project, for the commands that had
  a help text all along.** `cwm-build`, `cwm-install-zip`, `cwm-link`,
  `cwm-link-check`, `cwm-package`, `cwm-verify` and `cwm-bump` checked for
  `cwm-build.config.json` in their `bin/` wrapper *before* reaching the script
  that handles `--help` — so reading what a command does required already
  having set it up, which is the wrong way round.

  `cwm-bump` also gained the help text it never had.

  A suite-wide test now asserts two things for **every** `cwm-*` binary at
  once: none writes anything when asked for `--help`, and the set that still
  lacks a help text is exactly the expected list — so fixing one without
  updating the list fails, and so does a regression that adds one.

- **`cwm-sync-configs --help` wrote to your project instead of printing help.**
  `getopt()` ignores an unrecognised flag, so `--help` fell straight through to
  the sync and rewrote `.gitignore`, `build.dist.properties`, `.editorconfig`,
  `phpunit.xml` and the rest.

  Found by running `--help` across every `cwm-*` binary in four repositories as
  a post-upgrade smoke test, and watching four working trees acquire changes
  that had to be traced back by file timestamp. Asking a command what it does
  must never be the thing that changes your tree.

  `--help` and `-h` now print a real help text and exit 0. A test asserts both
  leave the project byte-identical, and that a real run still syncs — so the
  guard cannot be satisfied by breaking the command.

## [1.27.0] - 2026-08-18

### Added

- **`templates/docker-compose.databases.yml`**, distributed by
  `cwm-sync-configs` — a MySQL 8.4 and MariaDB 11.4 pair on non-default ports,
  so schema work has a database that is *known empty*. A leftover table from
  the previous attempt turns a real failure into a pass. (#124)

  Created once and never updated: ports, and whether MariaDB is wanted at all,
  are the developer's choices. Nothing in the toolchain reads the file — it does
  nothing until someone runs `docker compose` against it.

  ⚠️ The reset is **`down -v`**, not `down`: both images declare a VOLUME for
  their data directory, so a plain `down` leaves an anonymous volume behind and
  the next `up` inherits it — the exact failure the file exists to prevent. A
  tmpfs data directory would remove the need for the flag and was tried first;
  MySQL 8 defaults `innodb_flush_method` to `O_DIRECT`, which tmpfs does not
  support, so the server does not start. A test asserts the documented reset
  keeps the flag.

  PostgreSQL is deliberately absent, per the MySQL/MariaDB-only decision.

## [1.26.0] - 2026-08-18

### Changed (breaking)

- **`cwm-setup` no longer asks for database credentials, and removes any it
  finds.** Four prompts — `db_host`, `db_user`, `db_pass`, `db_name` — captured
  values that nothing read. Every command that touches a database resolves them
  from the install's own `configuration.php`, which is what the site actually
  connects with. (#131)

  A `db_pass` in `build.properties` was therefore a password at rest that no
  code path used: it could leak and could not be missed. Re-running
  `cwm-setup` now writes the file without that block and prints a one-time
  note saying so, because silently deleting a stored credential would be worse
  than leaving it — the point is that the developer knows it is gone.

  **Existing files keep parsing.** `PropertiesReader` still reads the keys and
  `InstallConfig` still exposes the accessors, so nothing breaks on a file that
  has them; they simply are not written back. The one consumer that read them
  — `CWMLivingWord/build/seed_scenarios.php` — moved to `TestSite` first
  (CWMLivingWord#161), which also fixed it taking credentials from
  `build.properties` while reading the prefix from `configuration.php`.

### Added

- **Real-database coverage for `TestSite`'s introspection methods.**
  `hasTable()`, `hasColumn()` and `hasIndex()` read `information_schema`, which
  the in-memory SQLite the rest of the suite uses does not have — so all three
  had **no tests at all**, while Proclaim and CWMLivingWord came to depend on
  them for deciding whether a migration landed, whether a table survived an
  uninstall, and whether an index was created. `hasIndex()` shipped in v1.25.0
  verified only by hand against one live site. (#124)

  14 tests against a real server, covering what a live site could not: a
  composite index (two rows in `information_schema.statistics` for one index),
  a unique index, an index name shared by two tables, and a decoy table proving
  the check is an equality match rather than `SHOW TABLES LIKE` — the bug found
  three times in consumers, where `_` in a Joomla prefix is a wildcard.

  CI runs them against **MySQL 8.4** and **MariaDB 11.4**. Locally they skip
  unless `CWM_TEST_MYSQL_DSN` is set; **in CI they fail rather than skip**,
  because a suite that silently covers nothing reads exactly like one that
  passes.

## [1.25.0] - 2026-08-18

### Added

- **`TestSite::hasIndex()` and `ExtensionQuery::schemaVersion()`** — the last
  two primitives a migration harness needs before it can drop hand-rolled
  `mysqli`. (#102)

  `hasIndex()` answers the question no other check can: a migration that adds
  an index leaves the table and every column exactly as they were, so a harness
  verifying only those passes whether or not the index landed. Unlike
  `hasTable()`/`hasColumn()` it is **MySQL/MariaDB only** —
  `information_schema.STATISTICS` is not standard and PostgreSQL uses
  `pg_indexes` — so it returns false on Postgres and says so in its docblock,
  per the MySQL/MariaDB-only decision.

  `schemaVersion()` reads `#__schemas`: the highest schema file Joomla actually
  executed, as against `version()`, which reads `manifest_cache` — what the
  package claimed. The two disagree in exactly the case a migration harness
  exists to catch: an update that copies files but whose SQL never ran moves
  the first forward and leaves the second behind. A harness asking only
  `version()` reports that as a clean upgrade.

### Changed

- **Artifacts are now reproducible: the same source tree produces the same
  bytes.** `ZipArchive` records each entry's filesystem mtime, so a rebuild that
  changed nothing but timestamps produced a different artifact — at the *same
  size*, which is why it stayed invisible. Every entry is now written at a fixed
  timestamp through `Build\ZipEntry`. (#134)

  This is the cause behind #132. `pkg_licenseportal` 1.5.0 published a local
  artifact and a GitHub asset of identical length, 389213 bytes, with different
  hashes. It also explains the part of that report that had no explanation —
  "the differences are entirely in built media" — because a rebuild regenerates
  only `media/js/**`, so only those entries take new mtimes and the diff follows
  what was rebuilt rather than what changed.

  Worth knowing when comparing releases: **artifact bytes change with this
  release** even for unchanged sources, because timestamps that used to vary are
  now fixed. Nothing reads an artifact's mtimes — Joomla reads the manifest and
  the files — so no consumer behaviour changes.

  Adding an entry and normalising its timestamp are one operation rather than
  two calls, and a test asserts no writer in `src/Build` calls `addFile()`
  directly: the alternative rots the first time someone adds a call site, and
  the symptom is invisible until two artifacts are hashed by hand.

  #132's fix stands and is still what protects a publish — it hashes the asset
  that is actually served. This removes the cause rather than the symptom, and
  makes "was this built from this tag?" answerable by rebuilding.

### Fixed

- **`cwm-ars-publish` advertised the checksums of a local file, not of the bytes
  users download.** An ARS `type: link` item points at the GitHub release asset,
  so a site downloads *that* — not whatever sat in `build/dist` when publish
  ran. When the two diverged, Joomla fetched the asset, compared it against the
  advertised `sha512`, and refused the update, while the feed stayed valid and
  ARS reported success. It went unnoticed across two consecutive
  `pkg_licenseportal` releases. (#132)

  The local file is now only trusted once it is *shown* to be the served bytes:
  the asset's `size` and `sha256` digest come back from `gh release view`, and
  when either disagrees — or no digest is reported — the asset itself is
  downloaded and hashed. The common case still costs nothing, and the run says
  which path it took.

  If the asset cannot be downloaded to hash, publishing **stops**. Advertising
  the local checksums there would break the integrity check on every site, which
  is worse than not publishing.

  The comparison is in `lib/ars.sh` and tested against both observed failures:
  the 1.5.1 pair, which a size check alone would have caught, and the 1.5.0
  pair, which had *identical* byte counts and different content — the case that
  makes size alone insufficient.

## [1.24.0] - 2026-08-17

### Added

- **`cwm-lint-workflows` — find CI path filters that guard nothing.** A `paths:`
  entry naming a file that has moved or been deleted stops guarding anything,
  and in review it is indistinguishable from one that works: the job does not
  run, the pull request is green, and nothing reports that a check was skipped.
  That is the #101 shape, except the gate never starts. (#129)

  It happened five times across two consumer repositories before this existed.
  Proclaim's `e2e.yml` carries comments recording two of them; a third was an
  entry for `build/reset-testsite.php` that outlived the file by a day, after
  the shared command replaced it.

  **A stale `paths-ignore` is a notice, not a failure.** It fails *open* — it
  excludes nothing, so the job merely runs more often — and it is not reliably
  wrong either: excluding a gitignored directory like `.claude/**` is deliberate
  and invisible to a check that reads tracked files. Reporting those as errors
  is how a linter starts crying wolf and gets switched off. Dogfooding found
  exactly that case and the distinction was added because of it.

  Patterns are compiled to regular expressions rather than passed to `glob()`,
  which has no `**` — and `**` is most of what these filters use — then matched
  against `git ls-files`, so a pattern covering only ignored build output is
  correctly reported as covering nothing.

  It does **not** catch the expensive half: a filter too *narrow*, where the job
  that should have run did not because nobody listed the path. No static check
  can see that. `--help` says so, and names the two habits that do cover it.

## [1.23.2] - 2026-08-17

### Fixed

- **`cwm-ars-publish` could not publish from a private repository.** It verified
  the GitHub release with an unauthenticated `curl` to `api.github.com`, which
  answers 404 on a private repo whether or not the release exists — so
  publishing stopped and told the reader to create a release that was already
  there, with no flag to skip the check. (#125)

  The check was redundant as well as broken: the next two statements already
  read the same release through authenticated `gh`. One authenticated call now
  does both, so there is no second way for the check and the read to disagree,
  and `gh`'s own message is printed when it fails.

- **1Password failures reported no cause, in four commands.**
  `2>/dev/null || echo ""` discarded `op`'s stderr *and* its exit status,
  collapsing every failure into `Could not retrieve API token` — a misnamed item
  or vault, the field not being `credential`, a locked account, an
  unauthorized invocation, or `op` not signed in. (#126)

  It cost real time: a release stopped that way while the same `op item get` run
  by hand returned the credential, and the visible evidence pointed at composer
  hard enough that a bug report against composer was drafted before the cause
  turned out to be a transient 1Password authorization state — which `op`'s own
  stderr names.

  Retrieval now lives in `lib/optoken.sh`, shared by `cwm-ars-publish`,
  `cwm-ars-list`, `cwm-ars-create-stream` and `cwm-ars-reorder`. The credential
  comes back on stdout and nothing else ever does; the cause, the exit status
  and the item and vault looked up go to stderr; and the error names
  `ARS_API_TOKEN` as the bypass, which the script has always supported and no
  failure message mentioned.

  The fifth copy, in `cwm-article.sh`, captured stderr with `2>&1` — into the
  token, so any warning `op` writes on success was prepended to the credential
  and sent to an API. That is why the shared helper keeps the streams apart.

- **`cwm-baseline` reported an authentication failure as "no usable baseline".**
  Same `2>/dev/null || true` shape: a `gh` failure — auth, an unreachable
  network, a typo'd repo — produced an empty release list and **exit 3**, which
  callers are told to read as *not applicable, not a failure*. An upgrade phase
  would stand down silently on an error it could have named. That is the #101
  shape, in the tool written to fix #101; the two outcomes are now distinct, and
  `--help` says so. (#125)

- **`cwm-reset-testsite` matched table prefixes with `_` treated as a
  wildcard.** `_` is a single-character wildcard in `LIKE`, so the pattern for
  prefix `bsms_` on a site prefixed `jos_` was `jos_bsms_%` — which also matches
  `josXbsmsY…`. That list is handed to `DROP TABLE`. The hand-rolled script this
  replaced escaped the underscores; the extraction did not carry that across.

  No real site was at risk — verified against a populated test site, where the
  loose pattern matched exactly the same 27 tables and nothing else — but a
  latent over-match in a command that drops tables is not worth keeping.

  The literal part is now escaped with `!` as the `ESCAPE` character rather than
  the conventional backslash: `ESCAPE '\'` reaches MySQL as an unterminated
  string literal, and `!` needs no quoting on either MySQL or PostgreSQL.

## [1.23.1] - 2026-08-17

### Fixed

- **`cwm-verify` was fatal in 1.23.0.** `Class "CWM\BuildTools\Dev\TestSite"
  not found` on every run, from `ExtensionVerifier.php:64`.

  `scripts/` has no autoloader — each entry point requires the `src` files it
  needs by path. 1.23.0 refactored `ExtensionVerifier` onto the new `TestSite`
  and never told `scripts/verify.php`, so the class graph was complete under
  PHPUnit (which autoloads through Composer) and incomplete under the CLI. 525
  unit tests passed and the command could not start.

  CLAUDE.md warns about exactly this, and 1.18.0 shipped a fatal in
  `cwm-package` the same way, so the fix is not only the missing require:
  `tests/shell/cli-loads.test.sh` now loads each path-require CLI's declared
  class files in a fresh process and asserts every CWM class those files
  reference actually resolves. It is mutation-checked — with the require removed
  it fails — and it emits an explicit verdict, so a harness that dies cannot be
  read as a pass. Scripts that load through Composer's autoloader and guard with
  `class_exists()` are exempt, since that is a different and valid strategy.

  Only `cwm-verify` was affected; it is the one command that loads
  `ExtensionVerifier`.

## [1.23.0] - 2026-08-17

### Added

- **`cwm-verify-update-stream`, and a post-publish step in `release.sh` to run
  it from.** The pipeline had nine steps and no verification after publishing,
  so the one class of failure that only exists post-publish had nowhere to be
  caught: the release goes out, the feed stays valid, and some population of
  sites is never offered the update. Null ARS environments mis-shipped three
  Proclaim releases that way — published fine, offered to nobody. (#106)

  It asserts an `<update>` entry exists at the released version and carries
  `php_minimum` and `targetplatform`, reading the stream URL from the package
  manifest's `<updateservers>` so a manifest pointing at the wrong stream is
  caught by the same check.

  **It reports and never fails the release.** Nothing it finds can be undone by
  exiting non-zero at that point — the tag is pushed, the GitHub release is out,
  ARS has the item. A red pipeline would imply the release did not happen, and
  would teach people to ignore the one check that runs after it did.

  Project-specific assertions stay with the project. Proclaim's legacy
  `com_proclaim` entry and its required sort order encode one extension's
  migration history, so `entriesFor()` returns the parsed entries in document
  order with their positions — position being what decides a tie, since Joomla
  keeps one `$latest` per feed and replaces it only on a strictly greater
  version — and a project asserts on top rather than forking the fetcher.

  Parsing is split from fetching and tested against committed feeds, including
  wrong ones. A post-publish check only ever run against a healthy production
  stream is a check nobody knows can fail.

- **`cwm-reset-testsite` — remove an extension family from every `role = test`
  install.** Both consumers had written this and their copies had drifted 356
  differing lines apart. A repeatable install test has to begin from a known
  state: a stale `#__extensions` row makes Joomla route a fresh install to
  `update()`, so the "clean install" phase quietly becomes an upgrade, and stale
  tables mask `CREATE TABLE` / `ADD COLUMN` failures. (#102 item 3)

  **The retained set is declared and printed, every run.** What a reset leaves
  behind is the load-bearing part and the part nobody can see — a family
  expressed as `element LIKE '%scripture%'` sweeps up extensions its author
  never considered, and the copies this replaces reported only a row count.
  `retain[]` overrides a family match, is named in the output even when empty,
  and is re-checked afterwards; a retained extension that vanished exits **2**,
  because the family matched more than intended and the next run would start
  from a state nobody described.

  It covers everything the copies it replaces did, which is more than
  `#__extensions`: module instances and their `#__modules_menu` assignments (an
  extension row is not the module), update sites and their extension links (a
  stale one keeps Joomla polling for something uninstalled, and a reinstall will
  not re-add it), action-log registrations, and loose files by glob — install
  manifests being the load-bearing case, since their presence makes a fresh
  install register as an *update* and run ALTER SQL against tables that do not
  exist yet.

  Every one of those is opt-in by config: a project declaring none has its
  modules and update sites left alone rather than swept by a default.

  An `elements[]` entry may be a plain string, or `{ element, type, folder }`
  when a bare element is ambiguous — `element = 'cwmscripture'` matches a
  library and two plugins, and a pattern wide enough to catch one takes the
  others with it. `groups{}` holds optional families enabled with
  `--with <name>`, for a stack shared with another extension: taking it unasked
  breaks a site hosting both. `typeAliasPatterns[]` clears `#__content_types`
  and `#__contentitem_tag_map`, which are keyed by alias rather than by
  extension id and so survive the extension row.

  Tables are discovered from `information_schema` by prefix rather than read
  from a list, since a table added by a forgotten migration is exactly the
  residue that masks a later failure. Directory removal refuses paths that
  resolve outside the site root and unlinks symlinked directories rather than
  recursing into them.

  Only `role = test` installs are ever touched. `--dry-run` prints the plan.

- **`Dev\TestSite` reads `dbtype` and speaks both databases.** The primitive
  every consumer is about to migrate twelve files onto was MySQL-only in four
  places, silently: a `mysql:` DSN with `charset=utf8mb4`, and `SHOW TABLES` /
  `SHOW COLUMNS`, which PostgreSQL does not have. Shipping it that way would
  have replaced twelve scattered MySQL assumptions with one shared one, which is
  harder to find later, not easier.

  `driver()` and `isPostgres()` expose what the site actually runs, mapped from
  Joomla's `dbtype` (`mysqli`/`mysql` → `mysql`, `pgsql`/`postgresql` →
  `pgsql`). An unrecognised value falls back to MySQL rather than throwing —
  every CWM site is MySQL today, and refusing to connect to guard against a
  database nobody uses would break working installs — but the fallback is
  inspectable rather than assumed.

  `hasTable()` and `hasColumn()` now use `information_schema`, which both
  databases have. They filter on a schema name resolved per driver: the database
  name for MySQL, `current_schema()` for PostgreSQL, where a database holds many
  schemas and Joomla's tables are not guaranteed to be in `public`. Without that
  filter `information_schema` answers about every schema on the server, and a
  same-named table elsewhere reads as this site's.

  `ExtensionVerifier`'s last `SHOW COLUMNS` — the namespace-column probe — goes
  through `hasColumn()`, so no MySQL-only introspection remains in `src/`.

  This is the tooling groundwork only. Shipping PostgreSQL support means
  `install.*.sql`, `uninstall.*.sql`, per-driver `<schemapath>` entries and 37
  migration files per consumer, which is tracked separately.

- **`Dev\TestSite` — one implementation of "read `configuration.php`, open a
  connection, know the prefix".** That primitive was hand-rolled in twelve files
  across Proclaim and CWMLivingWord, which did not even agree on a driver — six
  used `mysqli_*` and the rest PDO — so escaping, error handling and "did the
  connection fail" differed per file. The canonical version already existed
  inside `ExtensionVerifier`, private to it. (#102)

  `ExtensionVerifier` now uses it, so there is one implementation rather than
  two: its `loadJoomlaDbConfig()` and `unescapePhpString()` are gone.

  **`configuration.php` wins over `build.properties`.** `InstallConfig` carries a
  `db` block and the obvious reading is that `TestSite` should use it. It must
  not — `configuration.php` is what the running site connects with, and when the
  two disagree the site is right. A harness resetting tables through stale
  credentials either fails confusingly or succeeds against the wrong database.

  Parsing is separate from connecting, which is what makes it coverable at all:
  `readConfig()` takes a path and returns values, tested against committed
  fixture `configuration.php` files. `db()` connects lazily, so a caller that
  only wants the prefix does not pay for a connection, and errors are exceptions
  rather than a `false` return that reads as "not installed".

- **`Dev\ExtensionQuery` — "does this site hold this extension, and what is its
  id".** Proclaim alone had three probes asking it. `folder` is matched when
  supplied and omitted from the query when it is not, which is not the same as
  matching `folder = ''`: a caller asking "is element x installed anywhere"
  wants the row whatever its group, and one naming a group wants only that
  group. `client_id` behaves the same way — a module can exist as both a site
  and an administrator extension under one element. (#102)

  `isEnabled()` is deliberately distinct from `exists()`. A disabled extension is
  installed, and conflating the two reports a failed install for a site where
  somebody switched something off.

  Covered against an in-memory database rather than by asserting on generated
  SQL, including both collisions: two plugins sharing an element in different
  groups, and a module present as both site and administrator.

- **`cwm-lint-comments` — keep issue references out of code comments.** Lifted
  from Proclaim's `build/lint-comments.php`, the only copy, for a rule its own
  header records as spanning three repositories: *"a sweep cleared it across
  three repositories once, and within a week new citations had been written."*
  A rule that regrows in all three belongs with the dependency all three share.
  (#105)

  The parsing is the part worth not writing twice. It is not a grep — block
  state carries across lines so docblock continuations are read as comment,
  quotes are tracked so a `//` inside a string is code, a `//` preceded by `:`
  is left alone so a URL is not mistaken for a comment, and CSS is scanned with
  only block comments legal. A whole-line grep would flag every hex colour and
  every number inside a string, and a tool that cries wolf gets switched off.

  `owner/repo#123` is never flagged: blame cannot lead anyone to another
  repository's tracker, so that citation earns its place — and qualifying a bare
  number is how to fix a cross-repository reference rather than delete it.

  Tests are skipped by default, deliberately. A regression test's docblock
  naming the issue it guards is the one place the number is the subject rather
  than a pointer away from it.

  The four-digit threshold is now configurable (`lint.issueDigits`, `--digits`).
  Three digits collide with CSS hex colours, and four was calibrated to a
  project whose numbering had long passed 1000 — a younger repository numbering
  in the hundreds would otherwise get no coverage at all, silently, which is the
  failure this tool exists to prevent elsewhere.

  Run against this repository it found two real cross-repository citations to
  Proclaim's tracker, written bare as if they were this project's issue numbers.
  Both are now qualified.

- **`cwm-lint-queries` — enforce `$db->createQuery()` over
  `$db->getQuery(true)`.** Lifted from Proclaim's `build/lint-queries.sh`, which
  was the only copy: `lib_cwmscripture` and CWMLivingWord hold the same
  convention with nothing checking it. (#104)

  A consistency guard rather than a correctness one — both spellings return the
  same `DatabaseQuery` and neither is deprecated in Joomla 5 or 6. It exists
  because consistency does not hold on its own. Proclaim reached 666 uses of the
  old spelling against 9 of the documented one, not by decision but because new
  code copies what it finds nearby, and that pressure is not specific to one
  project.

  The no-argument `$db->getQuery()` returns the *current* query rather than a new
  one. Different operation, never flagged.

  No new scanner: `DeprecationScanner` already takes its ruleset as a
  constructor argument, so the tree walk, the symlink guard and the exclusion
  handling are reused and only the rules are new (`Dev\QueryStyleRules`).

  Paths come from `lint.paths[]`, defaulting to the conventional Joomla roots
  **that exist** — scanning a path that is not there is not an error, but
  reporting "no findings" for a tree that was never opened is the failure a
  linter must not have, so the run names what it scanned either way.
  `lint.excludeDirs[]` covers the submodule case: a separate repository is not
  this project's standard to enforce.

- **`cwm-baseline` — resolve and fetch the released package an upgrade test
  upgrades *from*.** Both consumers had written this themselves and diverged on
  the part that matters. Proclaim read `versions.json` `current`; CWMLivingWord
  resolved it from the releases that exist, after `current` made the phase skip
  itself during the 5.7.0 release. Each implementation had something the other
  lacked — a floor below which no release installs, a `gh`-presence check, a
  not-applicable path — and neither was going to acquire the other's half. (#103)

  Resolution: the newest release strictly older than the target, at or above
  `baseline.minimum`, preferring stable and falling back to a pre-release only
  when nothing stable qualifies. The target is `CWM_RELEASE_VERSION` when a
  release is in flight (#101), `--target`, or the manifest — in that order — so
  the baseline is chosen relative to the version being shipped rather than the
  manifest the pre-bump gate has not touched yet.

  The artifact name and its directory come from `build.outputGlob`, the one
  artifact-naming key present in every project shape, with the version
  substituted for its `*`. A glob that cannot name exactly one asset is refused
  rather than guessed at: a wrong name reports "not found on the release", which
  sends the reader after the wrong problem.

  **Exit 3 is "no usable baseline"** — a first release, or every candidate below
  the floor — kept distinct from both success and failure. Treating it as fatal
  blocks the first release of every new project; treating it as success reports
  an upgrade test that never ran.

  Selection lives in `scripts/lib/baseline.sh`, free of network calls, so it is
  tested against release-list fixtures rather than by reading.


### Fixed

- **A pre-release no longer moves `current.version` or `next.*` in
  `versions.json`.** *(Behaviour change for any project that ships
  pre-releases — see the note at the end of this entry.)* `writeVersionsJsonRelease()` wrote `$version` into
  `current.version` unconditionally, but that field is documented — in its own
  default description, and in the template this package ships — as the *last
  stable release*. Releasing `10.4.0-beta1` recorded a pre-release there. (#103)

  It matters because consumers read the field as what its description says.
  Proclaim's upgrade harness takes `current.version` as the artifact users are
  on and installs it as the baseline to upgrade from, so a beta recorded there
  becomes the state of the world for the next upgrade test.

  `next.*` follows for the same reason. It is derived from the last stable
  release, and after `10.3.2-beta1` the next release is `10.3.2` itself — which
  is what `next.patch` already held, computed from `10.3.1`. Advancing it to
  `10.3.3` named a version that skipped the one being stabilised. `_updated`
  stamps when those pointers last moved, so it stays put too, and the whole
  write becomes a no-op that says why.

  A malformed version still throws rather than being waved through as "not
  stable, nothing to do" — `computeNexts()` runs first, as it did before.

  Breaking for any project that releases pre-releases and reads either field.
  Nothing else in the pipeline changes: the tag, the GitHub release and the
  changelog all still record that the pre-release happened. `versions.json` was
  never that record.

  Filed as a fix rather than a breaking change because the old behaviour
  contradicted the field's own documented contract: both its default
  description and the `versions.json` template this package ships call it the
  *last stable release*. Restoring that is what changed. But it **is** observable
  for a project that releases pre-releases and reads either field — after
  updating, cutting a beta stops advancing the stable pointers, which is the
  point.

- **`release.sh` now tells the `test:release` gate which version is about to
  ship.** The gate runs before the bump, deliberately — it verifies the commit
  being released, not the commit that results from bumping it — but that means
  nothing on disk names the target version while it runs. A project whose
  upgrade phase resolved "the build under test" from `versions.json` therefore
  read a stale pointer: `active_development.version` still holds the previous
  bump's value, and `current.version` the previous release's. Compared against a
  baseline resolved the same way, the two match, and the phase stands down. (#101)

  CWMLivingWord 5.7.0 released that way. Clean install, accessibility and API
  acceptance all ran; the upgrade path — the one every existing site takes, and
  where install-scriptfile postflight repairs live — was never exercised, on a
  release whose headline fix was exactly such a repair. The gate passed, because
  a phase reporting itself not-applicable is not a failure.

  Version resolution now happens immediately before the gate rather than after
  it, and the gate is invoked as `CWM_RELEASE_VERSION=<target> composer
  test:release`. The reorder is read-only — the argument or prompt, a manifest
  read for the prompt hint, and `cwm_validate_release_version` — so the gate's
  "nothing has been mutated yet" property is unchanged. As a side effect the two
  version strings the pipeline refuses outright, empty and `-dev`, now cost a
  second instead of a full acceptance suite. The variable is set as a command
  prefix, not exported, so no later step's environment changes.

  Consumers have to read it for this to do anything. `docs/releasing.md` covers
  the contract and why the baseline belongs in published artifacts — the newest
  stable release older than the target — rather than in a file the pipeline has
  not written yet.

## [1.22.0] - 2026-08-14

### Fixed

- **`sync-configs` now warns when a consumer's `lint:js` does not pin its ESLint
  config.** ESLint 10 resolves the nearest `eslint.config.*` per file rather
  than using only the root one, so a plain `eslint .` walks into any directory
  carrying its own config — a git submodule, or this package's own install root
  under `vendor/` — and lints those files under *that* config. The `ignores` in
  `templates/eslint.config.base.mjs` never reach them. (#90)

  Both failure modes were seen on Proclaim: a hard `ERR_MODULE_NOT_FOUND` when
  the nested config imported a base file whose Composer vendor tree was not
  installed, and, more quietly, files listed under `ignores` being linted
  anyway — the count dropped 113 → 105 once the config was pinned.

  Advisory only. `package.json` belongs to the consumer and `sync-configs` does
  not rewrite hand-authored files, so it reports the recommended invocation
  rather than applying it. The warning recognises `--no-config-lookup`, `-c` and
  `--config`, which covers every form currently in use across the consuming
  repos.

  The `ignores` block in the base config and the `run-lint-js` workflow input
  now both carry the same warning, so it is stated where someone editing either
  will read it.

## [1.21.0] - 2026-08-14

### Fixed

- **The `joomlaLinks` `manifest` key is no longer dropped during validation.**
  `LinkResolver` has read it since packages were first supported, and the class
  docblock advertises it, but `InstalledPackageReader::validateLink()`
  normalises each tuple through a `name`/`group`/`element`/`client` whitelist —
  so the key never arrived and the `?? <name>.xml` fallback always won. A
  package declaring it was ignored silently. (#97)

  This also gives `derivePackageComponent()` the declared signal it lacked: it
  had to resolve a component's media layout by probing for `media/<name>`, the
  inference #95 removed elsewhere by reading the manifest. When a tuple names
  its manifest, the declared `<media folder="">` now settles the layout and a
  stray empty `media/<name>/` cannot mislead it. `<media folder="">` resolves
  relative to the manifest's own directory, which need not be the package root.

  No installed package declares `manifest` today, so nothing changes behaviour
  until one does.

- **An explicit `dev.links[]` entry now overrides the auto-derived pair for the
  same target.** Derived pairs were emitted first and deduplication kept the
  first writer, so an explicit entry for a target auto-derivation also produced was
  discarded without a word. That left `dev.deriveLinks: false` — hand-write
  every link for the project — as the only way to correct a single wrong pair,
  and made inference bugs like #95 unworkaroundable for anyone hitting one.
  (#98)

  Explicit configuration beats inference; that is the point of it being
  explicit. The override takes the derived pair's position, so emitted order is
  unchanged.

## [1.20.0] - 2026-08-14

### Fixed

- **A component's media layout is read from its manifest instead of guessed
  from the disk.** `LinkResolver::componentMediaSource()` chose between the flat
  layout (assets under `media/`) and the namespaced one (assets under
  `media/<name>/`) by testing whether `media/<name>/` happened to exist — and
  `is_dir()` cannot tell a namespaced layout from a stray empty `media/<name>/`
  that something else left behind. This repo's own
  `project-component-namespaced-media` fixture is the shape of that mistake: a
  directory holding nothing but a `.keep`. (#95)

  Proclaim hit it. Its manifest declares the flat layout
  (`<media destination="com_proclaim" folder="media">`) and its dev symlinks
  matched, but two of its unit tests left an empty `media/com_proclaim/`
  behind — so `cwm-verify` reported a conflict on all four linked dev sites at
  once, with the sites right and the expectation wrong. `cwm-link` shares the
  resolution, so relinking in that state would have repointed every dev site's
  `media/<name>` symlink at the empty directory and taken the component's
  assets offline.

  `deriveComponent()` has the manifest parsed already, so it now reads the
  `<media folder="">` it declares, falling back to the probe when the manifest
  declares nothing usable: no `<media>` element, an empty folder (which would
  resolve to the extension root itself), an absolute path, or one containing
  `..`.

  `deriveFromTopLevel()` and `derivePackageComponent()` keep the probe — the
  former is driven by a config block naming only a type and name, the latter by
  a `joomlaLinks` tuple carrying no manifest path. Neither has a manifest to
  read, and swapping an `is_dir()` guess for a filename guess would not be an
  improvement; the docblock records the limitation instead.

### Changed

- **A component declaring a media folder that is not on disk now yields no
  media link at all**, where it previously fell back to linking `media/<name>`
  at the parent. Emitting nothing beats exposing the whole media tree because
  the declared folder has not been built yet.

## [1.19.0] - 2026-08-13

### Fixed

- **`substituteTokens` no longer writes into a submodule named directly in
  `paths`.** The 1.16.0 guard is an iterator filter, and a filter never sees
  the root it was handed — so `paths: ["libraries/lib_thing/"]` walked straight
  into that submodule and stamped it with the outer repo's version, the exact
  thing the guard exists to prevent. `libraries/` was safe only because descent
  found the submodule one level down. (#92)

  Checked on the path root rather than inside the walk, so a *file* path root
  (`pathsWithInstaller()` adds one) is unaffected. `Build\ChildTokenSubstitution`
  is also unaffected: it points at paths *inside* a submodule's own tree, which
  are not themselves submodules — a repo's own release substituting its own
  paths is always correct, and no opt-in flag was needed.

## [1.18.1] - 2026-08-13

### Fixed

- **`cwm-package` fataled on any project with a `subBuild` include.** 1.18.0
  wired `ChildTokenSubstitution` into `Packager::resolveSubBuild()` but never
  required it in `scripts/package.php`, which has no autoloader and loads every
  class by path. Result: `Class "CWM\BuildTools\Build\ChildTokenSubstitution"
  not found`, and the build stopped.

  The unit suite stayed green throughout, because it runs under Composer's
  autoloader — the one thing the CLI does not have. `tests/Cli/PackageCliTest.php`
  now runs `scripts/package.php` as a real subprocess against a project with a
  `subBuild` child, and asserts both that it exits 0 and that the child was
  actually substituted; it reproduces the fatal exactly when the requires are
  removed.

  Every other autoload-less entry point under `scripts/` was swept for the same
  shape; this was the only one.

## [1.18.0] - 2026-08-13

### Fixed

- **A `subBuild` child is substituted with its own version before it is
  packaged.** Token substitution is a *release* step — `cwm-release` runs it
  once, in the outer repo, over the outer repo's `substituteTokens.paths`. A
  `subBuild` runs the child's **build**, never its release, so the child was
  packaged carrying whatever placeholders its committed source had, every time.
  (#89)

  The outer repo could not cover for it: when the child is a git submodule,
  substituting it from the parent stamps another repo's source with the
  parent's version, which is what Proclaim 10.4.1 did to a plugin (#1704) and
  what `TokenSubstituter` has refused to do during descent since 1.16.0. So no
  configuration fixed this, and 1.17.0's artifact gate turned it from invisible
  into blocking — Proclaim could not cut a release at all, because
  `pkg_cwmscripture` contributed ten literal tags from its install script that
  nothing in Proclaim could remove.

  `Build\ChildTokenSubstitution` reads the child's own `cwm-build.config.json`
  and manifest, substitutes with the **child's** version, and restores the tree
  byte for byte. `Packager::resolveSubBuild()` runs it around the build in a
  `try/finally`, so a spawn failure, a non-zero exit or an empty `distGlob`
  cannot leave a submodule rewritten — that is the drift `release.sh` step 4's
  `git add -A` silently commits.

  - `package.installer` is folded in, because that is where the failing tokens
    actually live and it is in no project's `paths` (#75).
  - A submodule nested *inside* the child is still skipped; that placeholder
    belongs to its own release.
  - ⚠️ Substituting the child's own root — normally a submodule — is
    deliberate, and works because the submodule guard is an iterator filter
    over entries found during descent, never the walk root.
    `ChildTokenSubstitutionTest::substitutes_a_child_whose_root_is_a_submodule()`
    pins that, so hardening the guard (#92) fails a test instead of silently
    substituting nothing.

### Added

- `TokenSubstituter::filesContainingToken()` — the files the next
  `substitute()` would rewrite, so a caller can snapshot and restore them.

## [1.17.0] - 2026-08-13

### Added

- **`cwm-release` refuses to publish an artifact containing unsubstituted
  `__DEPLOY_VERSION__`.** A new gate between build and push unzips the artifact
  it is about to ship — recursing into nested zips — and stops the release if
  the placeholder survives anywhere in it. Nothing has been committed, pushed,
  tagged or published at that point, so a failure costs a re-run. (#85)

  Substitution is driven by `substituteTokens.paths`, a hand-maintained list
  that nothing validates. Three separate releases shipped the literal token
  because of it: the `package.installer` blind spot (#75), a `paths` entry that
  covered one of three sub-extensions (CWMScriptureLinks#27), and a vendored
  copy of these tools that predated #75 (CWMScriptureLinks#29). Every one is
  invisible to a check that reads configuration, so this one reads the bytes.

  Run against the published `pkg_cwmscripture-1.2.5.zip` it reports all 16
  occurrences across three files and two nesting levels in a single pass.

  - Deliberately ignores `substituteTokens.extensions`. That defaults to
    `['php']`, which is why a token in an XML manifest or a JS file ships
    unnoticed — filtering the assertion the same way would give it the blind
    spot it exists to catch. Binary entries are skipped by content, not by
    extension.
  - Under `--dry-run` it reports and never fails: no build ran, so the artifact
    on disk is usually the *previous* release, and a finding there describes
    that zip rather than the one being cut.
  - Skips projects with no `substituteTokens` block, matching
    `substitute-tokens.php` — but says so rather than exiting silently.
  - Usable on its own: `php scripts/verify-artifact-tokens.php -f <artifact>`,
    with `--warn-only` to report without a non-zero exit.

## [1.16.1] - 2026-08-13

### Fixed

- **`run-lint-js` runs after `composer install` instead of in a job of its own.**
  As shipped in 1.16.0 it could not work: projects extend the shared ESLint base
  at `vendor/cwm/build-tools/templates/eslint.config.base.mjs`, which Composer
  puts there, so ESLint in a job with no PHP setup died with
  `ERR_MODULE_NOT_FOUND` before linting a line. Both CWMLivingWord and
  lib_cwmscripture failed identically the first time they turned it on.

  The parallel job was modelled on Proclaim's `js-checks`, which stands alone
  quite happily — because it runs Jest, which needs no Composer-delivered
  config. ESLint here does, so the step belongs on the PHP job after the install
  that provides it. The cost is one `npm ci` on that job's critical path; the
  library pipeline already installs npm dependencies before its lint steps, so
  there it is free.

## [1.16.0] - 2026-08-13

### Added

- **`run-lint-js` input on both reusable CI workflows.** Neither pipeline ran
  ESLint, so `npm run lint:js` was gated nowhere across the org — CWMLivingWord
  carried 394 errors in three source files without CI noticing, found only by
  running the script by hand.

  Off by default, unlike `run-lint` and `run-lint-syntax`: a project without the
  script would fail on it, and in the package pipeline it costs an `npm ci` of
  its own. Turn it on per project once `lint:js` is clean.

  Runs as a `JS Lint` job of its own in both workflows, not as steps on the PHP
  job, following the shape Proclaim already uses for its `js-checks`. ESLint
  needs none of the PHP setup, so a parallel job keeps it off the critical path
  rather than adding an `npm ci` to it, and a JS failure reports as its own
  check instead of hiding inside the PHP job's log.

- **The moving major tag re-points itself on release.** `v1` is what every
  consumer pins the reusable workflows to, and moving it was step 6 of a hand-run
  checklist. It was moved for v1.13.2 and then missed for v1.14.0, v1.15.0 and
  v1.15.1 — three releases cut about an hour apart — so for eleven days every
  project ran the v1.13.2 pipeline while three releases' worth of fixes sat
  published and unreachable. Nothing failed; a stale tag simply keeps serving old
  code.

  `.github/workflows/major-tag.yml` now force-moves it on `release: published`,
  guarded to stable `vX.Y.Z` tags, skipping pre-releases, deriving the major from
  the released tag so cutting `v2.0.0` leaves `v1` alone. `workflow_dispatch`
  repairs a release that predates it. It lives here rather than in
  `scripts/release.sh` because this repository is released by hand.

### Fixed

- **`substituteTokens` no longer writes into git submodules.** A submodule
  checkout carries a `.git` *file* rather than a directory, so the walk's
  `ALWAYS_SKIP` list never recognised it as foreign code — and any configured path
  containing a submodule got this project's version stamped into another
  repository's source.

  Observed on Proclaim 10.4.1: its `plugins/` path contains the CWMScriptureLinks
  submodule, so the release wrote `@since 10.4.1` into a plugin whose own version
  was 1.1.5, and left that repository dirty so the wrong values could be committed
  there later by accident. CWMScriptureLinks had the same latent fault — its
  `libraries/` path contains the lib_cwmscripture submodule.

  Nested repositories are now skipped, detected by a `.git` entry rather than by
  parsing `.gitmodules`, so a plain nested clone is covered too. The project's own
  root is unaffected: only directories *inside* the walk are tested.

## [1.15.1] - 2026-08-10

### Fixed

- **`cwm-release` rejects unknown options instead of ignoring them.** A mistyped
  `--dry-runn` was filed as a positional argument and ignored, so a preview
  became a real publish — that is how pkg_cwmscripture 1.2.2 shipped, with no
  error, no warning, and output that read like a normal run. Any flag-shaped
  argument that is not recognised is now an error naming it. `--help` and `-h`
  are recognised rather than treated as a version, and a bare `--` is accepted
  and ignored. (#73)

- **The changelog entry is based on the last *stable* tag, not a release
  candidate.** `git describe` answers with the nearest tag, so cutting 1.1.10
  straight after 1.1.10-rc1 produced an entry covering rc1..1.1.10 — the version
  bump and nothing else — while the description of what actually changed sat
  under an rc no site was ever offered. An entry that comes out empty for
  legitimate reasons now warns and names the likely cause rather than passing
  silently. (#74)

- **The install script is token-substituted.** The file named by
  `package.installer` is shipped source — it is the manifest's `<scriptfile>`
  and Joomla runs it on every install — but it lives in `build/`, which no
  project lists under `substituteTokens.paths` because the rest of that
  directory is tooling that must not be rewritten. So the one file in there that
  genuinely ships was the one never substituted: pkg_proclaim-10.5.7.zip carries
  three literal `__DEPLOY_VERSION__` tags in its docblocks. (#75)

- **`package-lock.json` carries the new version.** Nothing wrote it, so it
  drifted release after release — at lib_cwmscripture v1.1.10 the manifest said
  1.1.10 and the lock said 1.1.8. The cost is not untidiness: npm rewrites the
  field on the next `npm install`, which shows up as an unexplained modification
  in a clean tree and stops the *next* release at the "working tree is not
  clean" pre-check. That is what aborted the pkg_cwmscripture 1.2.2 run. Only
  the two version fields are touched. (#76)

- **No more PHP 8.5 deprecation on every ARS request.** PHP 8.5 deprecated
  `$http_response_header` in the same release that added
  `http_get_last_response_headers()`, and `StreamTransport` is the only HTTP
  path in the toolkit, so the notice printed once per request — 42 times during
  a single `cwm-ars-reorder --apply`, interleaved with the output. The function
  is used where available, with the variable as the fallback below 8.5, since
  `composer.json` still requires ^8.3. (#80)

### Changed

- **CI runs the suite on PHP 8.5** as well as 8.3 and 8.4. The machine that cuts
  releases runs 8.5, so the version that actually publishes was the one version
  nothing verified. `StreamTransport` also gained its first tests, against a
  local `php -S` fixture server — a 4xx keeping its body, a redirect chain
  reporting the status it ended on, and an unreachable server raising rather
  than returning a status. (#81, #83)

## [1.15.0] - 2026-08-10

### Added

- **`cwm-ars-reorder` spaces out an ARS category's `ordering`, so publishing
  keeps working.** v1.14.0 made a new release land one below its category's
  minimum, which is what ARS reads as "latest". The column is unsigned, so 0 is
  the floor: a category numbered contiguously from 1 has exactly *one* publish
  of headroom before the next one stops with the no-room error.

  Contiguous-from-1 is exactly what the manual fix leaves behind — dragging a
  release to the top in the ARS backend goes through Joomla's `saveOrderAjax`,
  which renumbers 1..N with no gaps. The four CWM categories renumbered by hand
  would each have published once and then wedged, with the refusal firing
  mid-release.

  This renumbers a category newest-first in strides (100 by default): the newest
  release holds the minimum ARS looks for, the public category listing — ordered
  by the same column — runs newest to oldest, and there are `stride - 1`
  publishes of room underneath. Sorting is by `created` rather than version
  string, because version strings do not sort (10.3.10 against 10.3.2).

  It plans and writes nothing by default; `--apply` performs the renumbering and
  only touches releases whose ordering actually changes. Each write is a PATCH
  carrying the whole record, since a partial one blanks fields to their form
  defaults — which also means the API's inability to return a release's tags
  applies here, as it already did to publishing. ARS gained tags in 7.4 and CWM
  has never set any.

  The no-room error from 1.14.0 now names this command instead of describing the
  drag that recreates the problem.

## [1.14.0] - 2026-08-10

### Added

- **`cwm-release` gates on `composer test:release` when a project defines it.**
  Every release-blocking defect this tool has shipped — an uninstallable
  package, a migration missing an index, a webservices plugin 500ing on every
  request — looked structurally correct and failed only once actually
  executed. `test:release` is that execution, and it previously ran only when
  someone remembered to run it by hand. It's now a pre-flight step: present in
  a project's `composer.json`, it runs before anything is bumped, built, or
  published, and a failure stops the release. Absent, the release runs exactly
  as before — this doesn't require every CWM project to have a test harness.
  `--skip-tests` releases anyway; `--dry-run` still runs the gate for real,
  since it verifies rather than writes.

### Fixed

- **A published release now actually becomes the latest release on the download
  site.** ARS decides "latest" by the *lowest* `ordering` in a category — an
  anti-join in `ReleasesModel::getListQuery()` that never looks at version
  numbers or dates. Nothing here set that field, and ARS assigns nothing useful
  on its own: the column is `bigint unsigned NOT NULL` with no DEFAULT and
  `ReleaseTable::check()` only turns null into 0. So every release we published
  landed on 0, they all tied for the minimum, and the Latest Releases page showed
  whichever row the database happened to return last.
  christianwebministries.org served Proclaim 10.3.1 from May until August while
  10.5.7 was out, across all four of its categories. Update streams were correct
  throughout, so Joomla's updater never noticed and neither did we.

  Creating a release now places it one below the category minimum. That makes it
  the unique minimum and touches no other record — bumping the previous holder
  out of the way would mean PATCHing a live release with its whole record
  (re-running `check()` over its notes), and would also fling it to the bottom
  of the public category listing, which is ordered by this same column.

  Updating a release now sends back the ordering it already has. Omitting the key
  was not neutral: `release.xml` declares `ordering` with `default="0"` and the
  form fills defaults for absent fields, so re-publishing a version to correct
  its notes quietly dragged it to the front of its category. That is the likelier
  explanation for how everything ended up at 0 in the first place.

  Two cases refuse rather than guess: a category already pinned at 0 (the column
  is unsigned, so there is no room below it) and a category read that comes back
  a full page and may be truncated. Both say what to do. A caller-supplied
  `ordering` is still respected.

## [1.13.2] - 2026-07-30

### Fixed

- **`cwm-release` no longer dies when the version bump produces no diff.** Step 4
  ran `git commit` unconditionally; on a tree already at the target version that
  exits non-zero with "nothing to commit", and `set -e` took the whole release
  down — after the build had run, before anything was tagged, with no sign in the
  output that it was fatal.

  Not an edge case: bumping first, running the release gate against that exact
  build, and only then releasing leaves the version already bumped every time.

  Staged changes are committed exactly as before; an already-bumped tree says so
  and carries on to the tag. Dry-run output is unchanged.

## [1.13.1] - 2026-07-30

### Fixed

- **`cwm-changelog` no longer inserts entries inside the changelog's header
  comment.** Placement was `content.find('<changelogs>')`, which matches the
  first occurrence anywhere in the file — and these changelog files carry a
  header comment explaining what the root element is, so the first occurrence
  was usually inside that comment.

  Two failure modes, both silent, because the script reported success either way
  and a changelog that will not parse looks to Joomla exactly like one that is
  empty:

  - The entry is swallowed by the comment. The file still parses; the release
    simply has no changelog entry.
  - The entry's own version-banner comment lines close the enclosing comment at
    their first terminator, and the rest of the document becomes garbage. This
    is what `generate-changelog-entry.sh` emits, so it is the common case.

  Occurrences inside XML comments are now skipped. A root carrying attributes,
  and a root on the final line with no trailing newline, are handled too.

  Placement moved out of the inline heredoc into `scripts/changelog-insert.py`
  so the rule is covered by `tests/python`, alongside the existing
  sync-languages tests (Joomla-Bible-Study/CWMLivingWord#88).

## [1.13.0] - 2026-07-30

### Added

- **`versionTracking.sourceFiles` — cwm-bump rewrites version literals held in
  source.** For a hardcoded constant shipping beside the manifest
  (`public const VERSION = '1.2.3';`) that nothing in the toolchain wrote, so it
  drifted. lib_cwmscripture's `LibraryVersion::VERSION` sat a release behind its
  manifest while `satisfies()` and `needsUpgrade()` read it, telling downstream
  extensions the library was older than it was
  (Joomla-Bible-Study/lib_cwmscripture#15).

  Configured as literal lines with a `{version}` placeholder rather than regexes,
  so an author pastes the line they can see and cannot accidentally turn `$` or
  `(` into syntax. The placeholder accepts pre-release and build suffixes and is
  anchored to digits, so version-shaped text on unmatched lines — `@since` tags,
  unrelated constants — is untouched.

  A pattern that matches nothing throws instead of warning, as do a missing file,
  a missing placeholder and a malformed entry: a rewrite that silently does
  nothing is how the drift happens, so it has to stop the bump.

## [1.12.0] - 2026-07-30

### Added

- **`build.verifyMediaSources` — fail the build on output that outlived its
  source.** `verifyAssets` catches an asset the manifest references that the
  build never produced; this catches the inverse, a file in `media/` no source
  can reproduce. Configured as `{ source, output }` directory pairs, opt-in per
  project.

  lib_cwmscripture shipped `media/lib_cwmscripture/js/translations-manager.min.js`
  (plus its `.gz` and `.map`) in every release for months after the source was
  renamed to `bible-translations.es6.js`. Minified output is gitignored, so no
  checkout, branch switch or pull ever removed it, and the packager ships whatever
  is in `media/`. The published v1.1.6 zip contained 90 files where a fresh build
  of the same tag produced 87.

  Nothing referenced the stale files, so there was no error to notice — it
  surfaced only by comparing the published asset against a build from another
  checkout. The real damage is that the release artifact stops being a function of
  the source and becomes a function of the source *plus that machine's build
  history*: two developers on the same tag produce different packages, and the
  library inside `pkg_proclaim` differed from the published library of the same
  version. Re-publishing a corrected artifact then invalidates the checksums the
  update server recorded at publish time.

  Matching handles every derived form (`.min`, `.map`, `.gz`, `.es6`/`.esm`
  sources), ignores non-build files such as `joomla.asset.json` and `index.html`,
  and checks only the top level of each output dir — subdirectories are usually
  copied third-party payloads whose layout has no relationship to `media_source`.

## [1.11.0] - 2026-07-29

### Added

- **`run-lint-syntax` and `php-extensions` inputs on both reusable workflows.**
  `run-lint` gated the syntax check and PHP CS Fixer together, which assumed
  every project runs both. CWMLivingWord runs only `lint:syntax` — it has style
  debt it has not paid down — so migrating it would have newly enabled the
  fixer and failed CI on unrelated formatting. The two are now independent, and
  the setup-php extension list is configurable rather than fixed.

### Fixed

- **The build steps now pass `GITHUB_TOKEN`.** A `preBuild` hook that pulls
  prebuilt member zips from the GitHub releases API (CWMLivingWord fetches
  three scripture zips this way) was running unauthenticated: 60 requests an
  hour shared across every job on the runner's IP. That is a flaky-CI source
  rather than a hypothetical, and the workflow a project migrates *to* should
  not be worse at this than the one it migrates *from*.

## [1.10.0] - 2026-07-29

### Added

- **`cwm-release --dry-run`.** Walks all nine steps and writes nothing: no
  bump, build, commit, tag, push, GitHub release, ARS publish or announcement
  article. The read-only checks still run, so a malformed version, a stale zip
  the artifact glob would pick up, or divergence from origin all surface before
  anything is irreversible. The branch and clean-tree pre-conditions are
  reported as warnings rather than errors, since inspecting a release before
  tidying up is the normal reason to ask. Parsing and the command wrapper live
  in `scripts/lib/dryrun.sh` where the shell suite exercises them — the case
  that matters being that a described command really does not run.

- **`joomla-library-ci.yml`**, a reusable workflow for repositories that are a
  single library rather than a package. It installs npm dependencies and builds
  the media assets *after* `composer install` (the shared rollup and build-css
  templates live in `vendor/cwm/build-tools`) and *before* packaging, which is
  the ordering `lib_cwmscripture` needs and the package workflow does not
  provide.

- **`.editorconfig`, `.php-cs-fixer.base.php` and `phpunit.xml` templates**,
  with `cwm-sync-configs` handlers for the first two — the entries that had sat
  under a `Future:` heading in `sync-configs.php`. Neither handler will
  overwrite a file the consumer owns: `.editorconfig` is replaced only when it
  carries the managed-file header this tool stamps, and `.php-cs-fixer.dist.php`
  only while it is still the generated one-line wrapper. A wrapper that has
  grown a `setRules` or an `exclude` holds project decisions and is left alone.
  The shared `.editorconfig` matches the four-space PHP the CWM extensions
  already used, so adopting it is a no-op rather than a reformat.

### Changed

- **`src/Release/ArsPublisher.php` is a real implementation, and
  `ars-publish.sh` now delegates to it.** It was a stub that threw, and the
  publish logic lived in a curl pipeline that could only be exercised by
  publishing something. The create-or-update decisions — which ship a duplicate
  release when a lookup wrongly misses (#37), or PATCH over a different one
  when it wrongly hits — now run in PHP against canned responses in
  `tests/Release/ArsPublisherTest.php`. The shell keeps the work that is
  genuinely shell work: config, 1Password, `gh`, and rendering the notes. The
  two lookups it used to own are gone rather than left behind as a second
  implementation.

  Vetted against akeeba/release-system 7.5.0 (`development`; `main` is still
  the Joomla 3 layout and has no `component/api`). Three findings changed the
  code:

  - **A 403 is no longer read as "no such release".** 7.5.0 added
    `AssertApiAccess`: every list and read requires `core.manage` on com_ars,
    and create/edit are gated per-category. A token that published fine against
    7.4.x can start returning 403 after the site upgrades, and treating that as
    an empty result set would publish a duplicate. Any non-2xx read is now a
    hard error, and 401/403 says which permissions to check.
  - **`maturity` is validated before sending.** `ReleaseTable::check()` rewrites
    anything outside alpha/beta/rc/stable to `beta` silently, and Joomla then
    hides the update from sites that have not opted into pre-release updates.
  - **Release notes must be HTML.** ARS renders the field verbatim; Proclaim
    10.3.6's download page shipped with literal `##` and `**` and the changelog
    on one line. Obvious unrendered Markdown is now refused with a pointer to
    `scripts/render-notes.php`.

- **The sub-library step in `joomla-package-ci.yml` prefers
  `composer build:package`.** It only looked for `build/build-package.php`,
  which the libraries deleted when they moved packaging onto `cwm-build` — so
  the step silently did nothing and left the outer build to fail on a missing
  include. A project with neither is now an error rather than a skip.

### Fixed

- **The documented workflow reference `@v1` never resolved.** Both reusable
  workflows advertised it and no such tag existed, so any project that followed
  the README would have failed to start CI at all. `v1` is now a real moving
  tag, re-pointed at each release, which is the CI equivalent of the `^1.0`
  Composer constraint consumers already use — and re-pointing it is now step 6
  of the release flow in CLAUDE.md. Skipping that step leaves every consumer
  running the previous release's pipeline silently, so it is not optional.
  (The README's `@v1.0.0` did resolve, but to a year-old pipeline.)

## [1.9.1] - 2026-07-27

### Fixed

- **`cwm-ars-publish` refuses to publish without `ars.environments`.** (#58)

  `read_config_json` yields the literal `null` when the key is absent, and the
  ARS item payload shipped it verbatim. ARS then derives the update XML's
  requirements from an item with no environments — `php_minimum` 8.5 and a
  Joomla 6.1+/7-only `targetplatform` — so the update is invisible on
  Joomla 5 and blocked everywhere else, with every publish step reporting
  success. Proclaim 10.3.4–10.4.0 all shipped this way and were repaired by
  PATCHing the live items. `ars.environments` is now documented as required
  (a non-empty JSON array of ARS environment ids) and validated by
  `cwm_ars_validate_environments` in `scripts/lib/ars.sh` before any API
  call; the error points at a known-good item's `environments` attribute as
  the place to copy ids from, since the ARS `/environments` endpoint 404s.

## [1.9.0] - 2026-07-27

### Fixed

- **`cwm-release` now selects the build artifact by version, not by glob
  order.** (#51)

  The output glob is version-agnostic, and bash expands globs lexically, so
  releasing alongside a stale artifact picked whatever sorted first — Proclaim
  10.3.3 shipped `pkg_proclaim-10.3.2.zip` as both its GitHub asset and its ARS
  item this way, with every step reporting success. The version being released
  is already known, so the artifact is matched as `*-<version>.zip`; no match
  and ambiguous matches are loud errors rather than guesses. The selection
  lives in `scripts/lib/artifacts.sh` where the shell test suite exercises it,
  including the 10.3.3 scenario verbatim.

- **`npm outdated` results were silently discarded, so dev dependency updates
  were never reported.** `npm outdated` exits 1 when anything *is* outdated,
  and `runFile()` treated any non-zero exit as failure and returned an empty
  string. The Dev Dependencies table therefore printed `(all packages) ✓ OK`
  regardless of actual state — a false clean bill of health. Verified against
  Proclaim, which reported "OK" while carrying 11 outdated dev dependencies.

  `runFile()` gains an `allowFailure` option that recovers stdout from the
  thrown error, for the several tools that use a non-zero exit to signal
  findings rather than failure (`npm outdated`, `npm audit`, `composer audit`).

### Added

- **This repository now tests itself.** (#46, #47) `tests.yml` runs
  `composer test` (PHPUnit + the Python suite) on PHP 8.3 and 8.4 for every
  push and pull request, plus syntax checks over every PHP, shell and Python
  file. Before this, every PR merged with "no checks reported" — and the first
  CI run promptly caught a fixture that had been broken on clean checkouts
  since May.

- **Script decision logic extracted into tested classes.** (#32, #48, #49, #50)
  `Dev\LinkPlanner` (cwm-link's role filter — the v1.6.1 defect, now pinned by
  a test that fails if it is reintroduced), `Build\ManifestVersionWriter`
  (bump's manifest rewriting; first-`<version>`-only behaviour pinned), and
  `Config\ManagedBlock` / `Config\GitignorePaths` (sync-configs' `.gitignore`
  handling; idempotence verified byte-for-byte). Suite grew from 247 to 306
  PHP tests.

- **Shell behavioural tests and shellcheck.** (#52, #53) `scripts/lib/` holds
  sourceable functions the entry-point scripts call, `tests/shell/` exercises
  them, and CI runs both plus `shellcheck -S warning` across `scripts/`.

- **Spellcheck in CI.** (#54) codespell over docs, comments and templates,
  with each ignore named and justified in the workflow.


- **`vendor-check.js` now audits for security advisories.** A new *Security
  Advisories* section runs `composer audit` and `npm audit`, reporting package,
  severity, advisory ID and summary. Advisory IDs are displayed as GHSA where
  available (Composer's native `advisoryId` is a `PKSA-*`, but the GHSA in
  `sources[].remoteId` is what Dependabot and GitHub show).

  Audits run against the **lock file** (`composer audit --locked`) rather than
  the installed tree. Plain `composer audit` inspects `vendor/`, so a project
  that has not been installed reports `No packages - skipping audit` and exits
  0 — a silent false clean. The lock is also the honest record of what a
  project ships.

- **Nested Composer projects are now discovered and checked.** An extension may
  bundle its own Composer project with a committed `vendor/` tree that ships to
  end users. Those dependencies are invisible to a root-level `composer
  outdated`, so a vulnerable bundled package can ship indefinitely unnoticed.
  Auto-discovery walks the repo (skipping `vendor`, `node_modules`, `media`,
  `dist` and dotfiles) and the *PHP Dependencies* table gains a `Scope` column.

- **New optional `security` block in `cwm-build.config.json`** — `scanNested`,
  `nestedPaths[]`, `maxDepth`, `ignore[]`. All have working defaults; existing
  configs need no changes. `ignore[]` matches GHSA, PKSA or CVE identifiers.

- **New exit code 2** for "security advisories found *or* security status
  unverified", taking precedence over exit 1 ("updates available"). Exit 0
  still means clean. Callers that only test for non-zero are unaffected.

- **The security check fails closed.** A scope whose audit could not run —
  `composer` missing from `PATH`, a timeout, a broken lock — is reported as
  unverified and exits 2 rather than passing silently. Without this the section
  had the exact flaw it was written to remove: with `composer` unavailable, a
  tree carrying four known advisories reported *"All checked packages are up to
  date, with no known advisories"* and exit 0. "We found nothing" and "we did
  not look" are different answers. Scopes with no manifest to audit are skipped
  rather than failed.


## [1.8.3] - 2026-07-26

### Fixed

- **`cwm-sync-languages` no longer writes a translation that changed a
  placeholder.** (#43, #44)

  `translate_text` and `translate_batch` posted the whole string to Google
  Translate with nothing protecting the parts that must not change. Joomla
  language values carry `{placeholder}` tokens, inline HTML and `%s`-style
  specifiers, and all three were translated as ordinary words:

      en-GB  User <a href='{accountlink}'>{username}</a> updated {type} ...
      nl-NL  Gebruiker <a href='{accountlink}'>{gebruikersnaam}> heeft {type} ...

  `{username}` became `{gebruikersnaam}`, which never matches the substitution
  Joomla performs when rendering a log row, so the literal token reached the
  user. hu-HU lost a closing brace, giving the unmatchable `{username</a>`;
  cs-CZ closed anchors with `<a>`, which also survives the `str_replace('</a>')`
  Joomla uses to strip links from notification emails. Twenty-one strings across
  three languages shipped this way — all valid INI, all silently wrong, with no
  build step that would notice.

  Two defences now apply. `mask_protected`/`unmask_protected` swap the protected
  fragments for sentinels around the API call, restoring them highest-index-first
  so `ZQX1ZQX` is not mistaken for part of `ZQX10ZQX`, and tolerating the case
  changes and injected spaces engines introduce. `translation_is_safe` then
  compares placeholders and specifiers as sorted multisets and anchors by count:
  reordering for grammar passes, renaming, dropping, duplicating or unbalancing
  does not. **A rejected translation falls back to the English source** — Joomla
  already handles that per key, and an untranslated string is strictly better
  than one whose placeholders no longer resolve.

  Masking covers any `%<letter>`, not only the specifiers `sprintf` understands.
  Real files also use `%d`, `%1$d`, `%%` and `%t`, the last filled in by the
  component rather than by `sprintf`, as in `"Migrating %d of %t files..."`.

### Added

- **Python tests, run from `composer test`.** `composer test` now runs
  `test:php` (PHPUnit) and `test:python` (stdlib `unittest`, no new dependency).
  The 25 new tests are driven by corruption actually observed rather than
  invented, and the fix was additionally validated by round-tripping every real
  string in Proclaim — 29,273 across 159 language files — which is what caught a
  false rejection of legitimately empty values (`KEY=""`).

  A first foothold against #32, which notes `scripts/` has no coverage at all.

## [1.8.2] - 2026-07-26

### Fixed

- **`cwm-release` now stages only the file each step produces**, instead of
  committing whatever happens to be in the working tree. (#38, #41)

  Three of the four `git add -A` calls were paired with a `git diff --quiet`
  guard, and the two disagree: the guard inspects only tracked files while the
  action stages everything, untracked included. The question asked was "did a
  tracked file change?"; the answer acted on was "commit the entire working
  tree".

  Steps 6 and 8 run after the release is pushed, so anything left lying around —
  a scratch script, a downloaded artifact, a dumped token — was committed and
  pushed. Step 6 force-moves the tag onto its commit, so strays landed in the
  published tag. Step 8 is worse: `git stash` does not take untracked files, so
  they follow the checkout onto the development branch and are committed there.

  Each site now stages exactly what its step writes — the configured
  `changelog.file`, and the resolved `versionsJson` path, which is the only file
  `VersionTracker::updateForRelease` touches.

  The guard is now `git status --porcelain -- <path>` rather than
  `git diff --quiet -- <path>`: the latter reports no change for a file that is
  new and untracked, so a changelog created rather than edited would have been
  silently skipped.

  Step 4 keeps `git add -A`, where it is safe — the step 1 pre-check uses
  `git status --porcelain`, which covers untracked files, so the tree was empty
  of them before the run began. It now lists what it is about to add, since
  "produced by the build" is an inference spanning three steps.

## [1.8.1] - 2026-07-26

### Fixed

- **`cwm-ars-publish` now uses the query parameters ARS actually reads**, so it
  reliably finds an existing release or download item instead of publishing a
  duplicate. (#37, #39)

  Both create-vs-update lookups sent JSON:API `filter[...]` syntax. ARS reads
  bare input keys — `ReleasesController::displayList` and
  `ItemsController::displayList` map `category_id`, `search` and `release_id`
  onto their filter state. Sent as `filter[category_id]` the value arrives as a
  PHP array named `filter`, the lookup returns null, and the filter is silently
  not applied.

  That was load-bearing, because the response is also capped at 20 rows by
  default. Both lookups were matching against an arbitrary 20-row window of
  every release and item on the site, ordered by neither id, version nor date —
  on christianwebministries.org the item lookup returned 20 rows spanning 19
  different releases. A miss takes the create branch and publishes a second
  release, or a second download item, reporting success either way. The risk
  grew with every release added.

  With the bare names both queries return exactly one row. `page[limit]` is
  passed as well, because the 20-row cap is real and independent of the
  parameter bug (`list[limit]` is not honoured). The client-side exact match on
  version is kept: `search` is a LIKE, so `10.3.1` could in principle also match
  a future `10.3.10`.

  Also corrects the note in `ars-list.sh` that blamed "this ARS install" for
  ignoring the category filter. It was the parameter name, not the build.

## [1.8.0] - 2026-07-26

### Fixed

- **Release notes are now converted to HTML before they are published to ARS.**
  ARS stores a release's `notes` as an HTML fragment and echoes it into the
  public download page without any Markdown processing, but `ars-publish.sh`
  was posting the GitHub release body verbatim — and that body is Markdown. The
  published Proclaim 10.3.6 page therefore read

      ## What's Changed * fix(api): make the API switchable ... **Full
      Changelog**: https://...

  with every marker literal and the whole changelog collapsed onto one line,
  because HTML folds newlines into spaces. That fragment is the only changelog
  a site administrator following a Joomla update link ever sees.

  Conversion is handled by the new `Release\ReleaseNotesFormatter` — a small,
  dependency-free subset covering what release notes actually contain
  (headings, lists, emphasis, code spans, Markdown and bare links) rather than
  a Markdown engine, because this runs mid-release. Source text is escaped
  before any markup is added, so a GitHub release body cannot inject HTML into
  the site, and links are stashed before emphasis is applied so a URL
  containing underscores is not mangled into `<em>`. Notes are treated as
  Markdown: wrapped lines are joined, and only a blank line starts a new block
  or ends a list.

  `scripts/render-notes.php` exposes the same conversion as a filter
  (Markdown on stdin, HTML on stdout).

### Added

- **`release.notesFile` — hand-written release notes, used by both surfaces.**
  What GitHub generates is a list of pull request titles: accurate, written for
  the maintainers, and close to useless to someone deciding whether to update.
  Point `release.notesFile` at a path with a `{version}` placeholder (e.g.
  `build/release-notes-{version}.md`) and `cwm-release` will lead the release
  notes with that file, keeping the generated list beneath it, so the GitHub
  release and the ARS download page carry the same text.

- **`cwm-ars-publish -n <file>`** (or `ARS_NOTES_FILE`) publishes notes on their
  own, without a full release — which is also how an already-published release
  gets its notes corrected, since the publisher PATCHes an existing entry.

  Both are optional. With neither configured, behaviour is unchanged apart from
  the notes now being valid HTML.

## [1.7.0] - 2026-07-26

### Changed

- **`build.properties.tmpl` now ships two install examples instead of four**, one
  of each role, with a note that consumers should add as many as they need — one
  per Joomla version supported, or several of the same version. Four examples
  (two dev, two test) read as a fixed set to reproduce rather than a pattern to
  copy, and left every consumer carrying blocks for installs they do not run.
  Ids are arbitrary labels; nothing keys off the name.

- **The role documentation now leads with symlinked vs not**, because that is the
  consequential difference and it was buried in a three-line aside. `role = dev`
  is symlinked at the working repo; `role = test` is a real file-backed install
  that the release harness wipes and reinstalls. The warning against pointing a
  `role = test` install at a symlink is stated in the roles block rather than on
  one install example, and names both existing backstops (v1.6.1 `cwm-link`
  filtering, v1.6.2 reset-harness link stripping) as backstops rather than
  permission.

## [1.6.2] - 2026-07-25

### Fixed

- **`cwm-sync-configs` now guards `build.dist.properties` against leaked credentials
  and silent data loss.** That file is committed by every consumer while per-machine
  values belong in the gitignored `build.properties` — the two names differ by four
  characters, and the wrong one gets edited. Because sync overwrites the consumer's
  copy from the template, it also quietly disposed of the evidence: credentials
  vanished from the working tree while remaining in any commit that had already
  captured them.

  Three checks now run before the write, via the new
  `Config\DistPropertiesInspector`:

  - **Refuses to sync** if the cwm-build-tools template itself carries populated
    credential values — that would propagate to every consumer.
  - **Warns** when the consumer's existing file has real values in credential keys,
    naming them and pointing at `git log -p -- build.dist.properties` so the
    developer can check whether they reached history.
  - **Reports keys about to be removed** because the template lacks them. Usually
    stale hand-edits, but occasionally the consumer is ahead of the shared schema
    and silently deleting that is unhelpful. Found in practice: Proclaim's 11
    `builder.j6-test.*` keys would have been dropped without a word.

  Matching is on key name (`db_user`, `db_pass`, `db_name`, `password`, `secret`,
  `token`, `api_key`) rather than value, since local credentials rarely look
  distinctive. The template's documented `admin_pass = admin` placeholder is
  deliberately outside the pattern.

## [1.6.1] - 2026-07-25

### Fixed

- **`cwm-link` no longer symlinks `role=test` installs (data-loss hazard).**
  `scripts/link.php` selected every configured install via
  `PropertiesReader::installs()` instead of filtering to `role=dev`, so
  `composer symlink` linked test installs too. That contradicts the documented
  contract in `InstallConfig` — `role=dev` is *the* symlink target, while a
  `role=test` install is a real install target for the built zip.

  The consequence was severe. A linked test site points its extension
  directories back at the consumer's working repo, and reset/teardown harnesses
  delete those directories to get a clean slate. Because `is_dir()` returns true
  for a symlink pointing at a directory, such a harness walks *through* the link
  and empties its target — deleting repo source. This was found in Proclaim with
  12 links present on `j6-test` (caught before any harness ran; no data lost).

  `scripts/link-check.php` had the same unfiltered selection, reporting every
  expected link as `MISSING` on a deliberately file-backed test install.
  `scripts/install-zip.php` was already correct (`ROLE_TEST`), and
  `scripts/clean.php` is safe either way since `Linker::unlink()` guards on
  `is_link()` — leaving it unfiltered usefully strips stray links.

  Consumers with a recursive-delete helper should also ensure it checks
  `is_link()` on the path it is *given*, not only on that path's children.

## [1.5.1] - 2026-06-16

### Added (non-breaking, opt-in)

- **`cwm-build` asset-reference verification (`build.verifyAssets`).** When
  `build.verifyAssets: true` is set in `cwm-build.config.json`, `cwm-build`
  now fails — after the pre-build step, before zipping — if any file
  referenced by a `joomla.asset.json` (`type: script`/`style` with a local
  `uri`) is absent from the source tree. This closes the silent-skip gap from
  v1.5.0: if a `*.es6.mjs` module didn't build (JS build skipped, or an older
  toolchain that ignores the `.es6.mjs` suffix), the asset would 404 at
  runtime and any dependent JS would break for end users — now it's a loud
  build failure instead. Resolution is by basename under the manifest's media
  directory (a `uri` like `com_proclaim/foo.min.js` is served from a media
  root that doesn't mirror the repo's `media/js/` layout); CDN / absolute
  URLs are skipped; only manifests that would actually ship are checked.
  Defaults to `false`, so existing consumers are unaffected until they opt in.

## [1.5.0] - 2026-06-15

### Added (non-breaking)

- **ESM output from the shared Rollup config — unblocks first-class
  `JoomlaDialog`.** `templates/rollup.config.js` now chooses output format
  by source suffix: `*.es6.js` still emits an IIFE bundle (unchanged — every
  existing consumer keeps building exactly as before), while a new
  `*.es6.mjs` source emits an ES module (`format: 'es'`). In module builds,
  bare `joomla.*` specifiers (e.g. `import JoomlaDialog from 'joomla.dialog'`)
  are marked **external** so the import survives to the browser and Joomla's
  import-map resolves it at runtime — an IIFE bundle inlines everything and
  structurally cannot carry a live external ESM import, which is why
  consuming `JoomlaDialog` (or any Joomla JS module API) was previously
  impossible without hand-writing an unbundled module. Register the built
  file as a `type="module"` asset in `joomla.asset.json`. Extra externals
  (e.g. `vue`) can be added via the `MODULE_EXTERNALS` env var.

- **`cwm-lint-deprecations` — flags Joomla 6/7 upgrade blockers in source.**
  New CI-gating scanner (`composer lint-deprecations`) that walks the project
  tree and reports `file:line` for `bootstrap.modal` assets,
  `data-bs-toggle="modal"` markup, legacy `{handler: 'iframe'}` modal links,
  the removed `Joomla.Modal` JS API, and jQuery globals. Exits non-zero on
  any finding (or `--warn` to report without failing). `vendor/`,
  `node_modules/`, `build/`, `dist/` and `*.min.js` are skipped. `cwm-init`
  now offers to wire the `lint-deprecations` script into consumers.

### Migration

- No action required for existing builds. To adopt `JoomlaDialog`: name the
  source `<thing>.es6.mjs`, `import JoomlaDialog from 'joomla.dialog'`, and
  register the built `<thing>.js` as `"type": "module"` in
  `joomla.asset.json`. Run `composer lint-deprecations` to find remaining
  Bootstrap-modal usages to migrate.

## [1.4.1] - 2026-06-04

### Fixed

- **Component media now links from `media/<name>` when assets are
  namespaced.** The dev linker always sourced a component's media from
  `<root>/media`, which only fits the `<media folder="media">` layout
  (assets directly under `media/`, e.g. Proclaim). For the
  `<media folder="media/com_x">` layout (assets under `media/com_x/`,
  e.g. `com_cwmconnect`, `com_livingword`), `cwm-link` pointed the
  install's `media/<name>` symlink one level too high — the component
  CSS/JS 404'd and `cwm-verify` flagged the *correct* symlink as a
  conflict. The resolver now prefers `media/<name>` when that subdir
  exists and falls back to `media/` otherwise (the same `is_dir()`
  convention the module derivation already used). Targets are unchanged;
  only the source path is corrected.

## [1.4.0] - 2026-05-15

### Changed (non-breaking — both formats still parse)

- **`build.properties` switched from INI sections to flat keys.** Every
  field is now a globally unique key (e.g. `builder.j5.role`,
  `paths.cwm/sibling`) so Java-properties-aware IDEs (PhpStorm,
  IntelliJ) don't flag "duplicate property key" warnings on `role`,
  `path`, `db_host`, etc. across sections. Same content, same semantics,
  zero IDE noise.

  New canonical shape:
  ```properties
  joomla.version = 5.4.2
  builder.installs = j5, j6, j5-test

  builder.j5.role        = dev
  builder.j5.path        = /path/to/joomla5
  builder.j5.url         = https://j5-dev.local
  builder.j5.version     = 5.4.2
  builder.j5.db_host     = localhost
  builder.j5.admin_email = admin@example.com
  # ... etc

  builder.j5-test.role = test
  builder.j5-test.path = /path/to/joomla5-test

  paths.joomla-bible-study/lib-cwmscripture = /Users/you/GitHub/lib_cwmscripture
  ```

- Comment marker switched from `;` to `#` to satisfy Java-properties
  parsers too. PHP's `parse_ini_string` accepts both via
  `PropertiesReader`'s pre-strip step.

### Internal

- `PropertiesReader::fromLegacyFlat()` renamed to `fromFlat()` (with the
  old name retained as a private alias for any external caller still
  using it). The "flat" format is the canonical v1.4 shape, not legacy.
  - Extended to honor explicit `builder.installs = ...` lists.
  - Auto-discovers ids from `builder.<id>.path` keys (preferred) before
    falling back to `builder.<id>.url` (Proclaim legacy).
  - Parses `builder.<id>.role`, `builder.<id>.version`, and modern
    `admin_user/pass/email` key names alongside Proclaim's legacy
    `username/password/email`.
- `PropertiesReader::paths()` now reads flat `paths.<package>` keys
  (preferred). Still falls back to the `[paths]` INI section for any
  existing v1.2/v1.3 files.
- `PropertiesReader::write()` and `writePaths()` now emit flat keys.
- `PropertiesReader::fromSections()` retained as a reader-only path for
  backward compatibility with any developer's existing INI-style
  `build.properties` from v1.0–v1.3. Next `composer setup` rewrites
  the file in the new flat shape.

### Migration

Per consumer:
1. `composer require --dev cwm/build-tools:^1.4`
2. `composer cwm-sync-configs` refreshes `build.dist.properties` to
   the new flat-key template.
3. Developers with an existing INI `build.properties` keep working
   thanks to `fromSections()` backward-compat. Running `composer
   setup` will migrate the file to the flat shape on next save.

## [1.3.0] - 2026-05-15

### Added

- **`cwm-verify` detects and rebuilds stale `manifest_cache`.** Each row in
  `#__extensions` carries a `manifest_cache` JSON column that Joomla
  populates on install and update. When an extension's install
  scriptfile `update()` doesn't run cleanly, that column drifts away
  from the source manifest XML — visible to users as
  `mb_strtolower(null)` deprecation warnings in Joomla 6's manage view.
  - `ExtensionVerifier::parseManifestXml()` reproduces Joomla's
    `Installer::parseXMLInstallFile()` shape so cwm-verify can build
    the canonical cache JSON.
  - `ExtensionVerifier::compareManifestCache()` checks the four fields
    the manage view actually reads (`name`, `version`, `description`,
    `author`) — other fields are informational and not worth surfacing
    as drift.
  - `cwm-verify --target test` now reports `STALE: <name> manifest_cache
    — version: 'old' → 'new'` per drifted extension.
  - `cwm-verify --target test --fix` UPDATEs the row with rebuilt JSON
    directly — no extension reinstall required.
  - Applies to self extensions AND CWM dep extensions installed via
    path repositories (`expectedFromPackages()` resolves the source
    manifest from each dep's joomlaLinks tuple).
- **`cwm-sync-configs` distributes `build.dist.properties` to consumers.**
  Each consuming project gets an auto-managed copy of cwm-build-tools'
  `templates/build.properties.tmpl`, headed by a marker comment telling
  developers to edit the upstream template rather than the local file.
  Schema changes to `build.properties` (the `role` field added in
  v1.1.0, the `[paths]` block added in v1.2.0) now propagate to every
  consumer on the next `composer cwm-sync-configs` run rather than
  silently drifting.

### Migration

Per-repo:
1. `composer require --dev cwm/build-tools:^1.3`
2. `composer cwm-sync-configs` — refreshes `build.dist.properties`
   from the upstream template (committed change, review the diff).
3. Optionally `composer cwm-verify --target test --fix` against a
   live install with stale extension caches.

## [1.2.2] - 2026-05-15

### Fixed

- **`DevTargetVerifier::satisfies()` now understands Composer stability
  qualifiers.** Constraints like `@dev`, `*@dev`, and bare `*` are stability
  / wildcard expressions, not semver ranges; the previous implementation
  fell through to literal-match and reported `out of range` for every
  path-repo dep pinned with `@dev` (which is the common shape for CWM
  sibling deps). Now treats `*` / `@dev` / `*@dev` as any-version,
  strips trailing `@<stability>` qualifiers from caret/tilde constraints,
  and matches `dev-<branch>` literally against the installed version.

## [1.2.1] - 2026-05-15

### Fixed

- **`InstalledPackageReader` now honors `composer.json`'s
  `config.vendor-dir` override.** Consumers with a non-default vendor
  directory (e.g. CWMLivingWord and Proclaim both ship with
  `"vendor-dir": "libraries/vendor"`) had the cross-package machinery
  silently degrade to zero deps — `installed.json` was being looked up
  at `<project>/vendor/composer/installed.json` regardless of the
  configured location. `cwm-link` and `cwm-verify --target dev` now
  resolve `installed.json` against the actual vendor dir, so the CWM
  dependencies section appears as designed.

## [1.2.0] - 2026-05-15

### Added

- **`dev.cwmSiblings` declaration in `cwm-build.config.json`** — a project
  now declares the list of CWM sibling packages it expects to find as
  Composer path repositories:
  ```json
  {
    "dev": {
      "cwmSiblings": [
        "joomla-bible-study/lib-cwmscripture",
        "cwm/scripture-links"
      ]
    }
  }
  ```
  This is the project-level "I depend on these siblings via local
  checkouts" declaration — committed, shared across all developers.
- **`[paths]` block in `build.properties`** — per-developer mapping
  from each declared CWM sibling to its absolute path on the local
  machine:
  ```ini
  [paths]
  joomla-bible-study/lib-cwmscripture = /Users/brent/GitHub/lib_cwmscripture
  cwm/scripture-links                 = /Users/brent/GitHub/CWMScriptureLinks
  ```
  Gitignored (per-developer). Companion to the existing per-install
  configuration sections.
  - `PropertiesReader::paths(): array<string, string>` reads the block.
  - `PropertiesReader::writePaths(array $paths)` rewrites it while
    preserving every install section.
  - `PropertiesReader::write()` reciprocally preserves any existing
    `[paths]` block when re-emitting installs — neither path can
    accidentally drop the other's state.
- **`cwm-setup` CWM-siblings flow** — after the Joomla install
  configuration step, the wizard now:
  1. Reads `dev.cwmSiblings` from `cwm-build.config.json`.
  2. For each sibling, surfaces the existing `[paths]` entry,
     or auto-detects a sibling checkout at `../<name>` next to
     the project root.
  3. Prompts to confirm or change the path per sibling.
  4. Writes the resulting paths to `build.properties [paths]`.
  5. Synchronises `composer.json`'s `repositories[]` block so each
     declared sibling has a matching `{"type":"path","url":"..."}`
     entry pointing at the developer's local checkout.

  Subsequent `composer install` / `composer update` picks up the
  configured paths automatically — no hand-editing of `composer.json`.

### Changed (non-breaking)

- `PropertiesReader::fromSections()` now excludes `[paths]` from the
  install auto-discovery branch (when `installs =` is omitted), so
  a paths-only or paths-plus-sections file parses correctly.

### Migration

Consumers using v1.1.0 path repositories (e.g. CWMLivingWord) can
adopt the new schema by:

1. Adding `dev.cwmSiblings` to `cwm-build.config.json` listing each
   Composer package consumed via a local path repo.
2. Running `composer setup` — the wizard prompts for each sibling's
   local path, writes them to `build.properties`, and rewrites
   `composer.json`'s `repositories[]` block accordingly.
3. Re-running `composer install`.

## [1.1.0] - 2026-05-15

### Added

- **Cross-component link awareness via `extra.cwm-build-tools.joomlaLinks`.**
  Each CWM Composer package can now declare its Joomla install footprint
  in its own `composer.json`:
  ```json
  {
    "extra": {
      "cwm-build-tools": {
        "joomlaLinks": [
          { "type": "library",  "name": "cwmscripturelinks" },
          { "type": "plugin",   "group": "content", "element": "cwmsl_autolink" },
          { "type": "module",   "name": "mod_cwm_widget", "client": "site" },
          { "type": "component","name": "com_cwmthing" }
        ]
      }
    }
  }
  ```
  Consumers' `cwm-link` and `cwm-verify` discover these declarations via
  `vendor/composer/installed.json` and operate on them automatically —
  no per-consumer wiring required.
  - New `CWM\BuildTools\Config\InstalledPackageReader` parses
    `installed.json` directly (Laravel-style — `\Composer\InstalledVersions`
    strips `extra` from its accessors), surfacing each CWM dep's version,
    install path, path-repo source path (if installed via a path
    repository), and validated joomlaLinks tuples.
  - New value object `CWM\BuildTools\Config\CwmPackage`.
- **`cwm-link` walks CWM Composer deps** in addition to the consumer's own
  extensions. Per-dep links land at the same canonical Joomla paths
  (`libraries/<name>`, `plugins/<group>/<element>`, etc.) — re-running
  `cwm-link` from a different consuming repo is idempotent on shared
  targets.
  - Conflict detection: when a symlink already exists at the expected
    target but points somewhere other than this run's source, the
    conflict is reported and skipped (exit 1) rather than silently
    overwritten. New `--force` flag reinstates overwrite for the rare
    case where a developer actually wants to replace someone else's
    link.
  - `Linker::check()` return shape gains `existingRealpath` for ok/wrong/
    broken statuses so callers can compare without re-reading the link.
- **`build.properties` install role.** Each install can now declare
  `role = dev` (the default — symlink-style working install where
  `cwm-link` deploys) or `role = test` (artifact-style install for the
  new `cwm-install-zip` command). Multiple installs may share a role
  (e.g. `j5` and `j6` both as dev). Legacy flat Proclaim-style
  `build.properties` files default every install to `role = dev`.
  - New `PropertiesReader::installsFor(string $role)` filters by role.
  - `InstallConfig` gains a `role` constructor argument and
    `ROLE_DEV` / `ROLE_TEST` constants.
- **`cwm-install-zip` command.** New companion to `cwm-link`: builds nothing
  itself, but takes the most recent dist zip produced by `cwm-build`
  (matched via `build.outputGlob`) and installs it into every Joomla
  install with `role = test` by invoking the bundled Joomla CLI:
  ```
  php <joomlaRoot>/cli/joomla.php extension:install --path=<zip>
  ```
  Re-running on an existing extension triggers Joomla's upgrade path —
  install scriptfile `update()` runs, manifest `update.sql` migrations
  apply. Use this to exercise the SHIPPED artifact end-to-end (install
  scriptfile, dist exclusions, schema migrations) before a release,
  separately from the symlink-style dev workflow.
  - Implementation: new `src/Dev/ExtensionInstaller.php` and
    `src/Dev/InstallResult.php`; thin bin wrapper at
    `bin/cwm-install-zip`.
  - `--zip <path>` flag to override the `outputGlob` resolution.
  - `proc_open` is invoked array-form (no shell) per CLAUDE.md guardrails.
- **`cwm-verify --target <role>` flag.** Filters which installs are
  verified. Without `--target`, every install is verified per its
  declared role.
  - For `role = dev` installs, the new
    `CWM\BuildTools\Dev\DevTargetVerifier` checks: every expected
    symlink is in place (self + every CWM dep); each installed dep
    version satisfies the constraint in the consuming project's
    `composer.json`; each path-repo dep has a clean working tree
    (`git -C <source> status --porcelain`).
  - For `role = test` installs, the existing `ExtensionVerifier` now
    also walks each CWM dep's declared joomlaLinks and confirms each
    one is registered in `#__extensions` at the right `(type,
    element, folder, client_id)` tuple.
  - New public method `ExtensionVerifier::expectedFromPackages(list<CwmPackage>): list<array>`
    folds dep declarations into the existing expected-extension shape.
  - `lookup()` now filters by `client_id` when supplied, so two modules
    with the same element in different clients (site vs administrator)
    resolve unambiguously.

### Changed (non-breaking)

- `Linker::check()` return shape now includes an `existingRealpath` key
  for `ok`, `wrong`, and `broken` statuses. Existing callers reading
  only `status` and `message` are unaffected.
- `ExtensionVerifier::verify()` signature gains an optional
  `array $packages = []` parameter. Existing callers passing
  `(InstallConfig, bool)` continue to work unchanged.
- `templates/build.properties.tmpl` documents the `role` field and ships
  with a commented-out `[j5-test]` block for the new artifact-target
  install.

### Migration

Consumers pin to `^1.1`. Per-repo migration:

1. `composer require --dev cwm/build-tools:^1.1`
2. Add `extra.cwm-build-tools.joomlaLinks` to your `composer.json`,
   derived from your `manifests.extensions[]` in
   `cwm-build.config.json` (one tuple per declared extension).
3. (Optional) Add a `[j5-test]` block with `role = test` to your
   `build.properties` to enable `cwm-install-zip` and
   `cwm-verify --target test`.
4. Re-run `composer cwm-link` — output now shows the deps section;
   existing links are reported as idempotent.
5. Re-run `composer cwm-verify` — output now shows per-dep version,
   link state, and (for path-repo deps) working-tree cleanliness.

## [1.0.2] - 2026-05-14

### Added

- **versionTracking profiles** — consumers can now declare
  `"profile": "component" | "library" | "package-wrapper"` in
  `cwm-build.config.json` instead of hand-authoring the entire
  `versionTracking` block. Profile defaults live in
  `templates/profiles/<name>.json` here and resolve through
  `CWM\BuildTools\Config\ProfileResolver` at every read site
  (`cwm-bump`, `cwm-release`, `substitute-tokens`).
  - The consumer's `versionTracking` key is still honored as an
    override layer: maps deep-merge, lists replace wholesale.
  - `cwm-init` detects the right profile from `extension.type` and
    pre-fills the prompt; consumers usually just hit Enter.
  - `cwm-sync-configs` prints a migration hint when a consumer has an
    inline `versionTracking` block but no `profile` declared, and a
    "safe to delete" hint when an inline block exactly matches the
    profile defaults. Never auto-rewrites `cwm-build.config.json`.

## [1.0.1] - 2026-05-14

### Added

- `cwm-release` now substitutes a placeholder token (default
  `__DEPLOY_VERSION__`) with the release version across configured source
  paths, between the manifest bump and the package build. Closes #24.
  - Opt-in via a new `substituteTokens` subkey under `versionTracking` in
    `cwm-build.config.json`:
    ```json
    {
      "versionTracking": {
        "substituteTokens": {
          "token":      "__DEPLOY_VERSION__",
          "paths":      ["admin/", "site/", "libraries/", "modules/", "plugins/"],
          "extensions": ["php"]
        }
      }
    }
    ```
  - Solves the "I don't know which version my code will ship in" problem
    for `@since` PHPDoc tags. Devs write `@since __DEPLOY_VERSION__` on
    in-flight code; the release pipeline substitutes the real version
    at cut time. Matches the convention used throughout `joomla-cms`.
  - Substitution runs only during `cwm-release` — `cwm-bump` standalone
    leaves placeholders intact so dev branches between releases stay
    free to accumulate `__DEPLOY_VERSION__` markers.
  - Always skips `vendor/`, `node_modules/`, and `.git/` directories
    regardless of configured paths (defensive — those should never be
    rewritten).
  - Files without the token are not rewritten (no spurious mtime bumps).
- New `CWM\BuildTools\Release\TokenSubstituter` class plus
  `scripts/substitute-tokens.php` CLI entry.

### Changed

- `cwm-release` pipeline is now 9 steps (was 8). The new step 2
  ("Substitute `__DEPLOY_VERSION__` placeholder") sits between bump and
  build. Steps 3-9 are the prior 2-8 renumbered. No behavior change for
  projects that don't configure `substituteTokens`.

## [1.0.0] - 2026-05-14

First stable release. The 0.x-alpha line is closed; the release pipeline,
generic builder, local-dev linker, ARS publisher, and CI workflow are all
production-ready and have shipped real releases through Proclaim,
CWMScriptureLinks, and lib_cwmscripture.

**Consumer migration:** update your `composer.json` constraint from
`"^0.5@alpha"` (or any `^0.x@alpha`) to `"^1.0"`. The CLI surface and
`cwm-build.config.json` schema are unchanged from `0.5.5-alpha` — the
1.0 cut is a stability marker, not a breaking change.

### Added

- New opt-in `versionTracking` block in `cwm-build.config.json` keeps
  `build/versions.json` and `package.json` in lockstep with manifest bumps.
  Closes #23.
  - `cwm-bump <version>` now writes `active_development.version` and
    `package.json:version` (when configured). Skipped when `--component`
    narrows the bump to a single extension type.
  - `cwm-release <version>` (step 7) writes `current.version`, recomputes
    `next.patch` / `next.minor` / `next.major`, and refreshes `_updated`.
    `active_development` is left alone — it stays pointing at whatever the
    last `cwm-bump` set, so developers explicitly advance it when starting
    minor or major work.
  - Schema:
    ```json
    {
      "versionTracking": {
        "versionsJson": "build/versions.json",
        "packageJson":  "package.json"
      }
    }
    ```
  - Either field is optional; an absent block is a no-op (no behaviour
    change for projects that don't opt in).
- New `CWM\BuildTools\Release\VersionTracker` class plus
  `scripts/version-tracker.php` CLI entry. The CLI is what `release.sh`
  step 7 shells out to (replacing the prior inline `python3 -c` heredoc).

### Changed

- `release.sh` step 7 no longer requires `github.developmentBranch`. When
  no dev branch is configured, the versions.json update happens inline on
  the release branch. The dev-branch checkout/commit/push dance still
  runs when configured, for projects with that workflow.

### Deprecated

- Top-level `versionsFile` key in `cwm-build.config.json`. Use
  `versionTracking.versionsJson` instead. The old key still works for
  this minor; will be removed in the next minor bump.

## [0.5.5-alpha] - 2026-05-12

### Added

- `cwm-verify` now validates and fixes Joomla component admin menus. It parses
  `<menu>` and `<submenu>` tags from the component manifest and checks the
  `#__menu` table in the target database. When run with `--fix`, missing menus
  are automatically created using a safe Nested Set append strategy.

## [0.5.4-alpha] - 2026-05-11

Patch release for a CLI-only autoload bug surfaced when Proclaim enabled
`versionPrompt: { enabled: true }` against v0.5.2-alpha. The fix was
described in the 0.5.3-alpha CHANGELOG but landed in #22 *after* the
v0.5.3-alpha tag was cut, so v0.5.4-alpha is the first tag that ships
it.

### Fixed

- `scripts/build.php` and `scripts/package.php` now `require_once`
  `src/Build/Prompt.php`. The CLI entry points are PSR-0-style, loading
  every class manually rather than relying on Composer's autoloader, and
  the `Prompt` class (added in 0.5.0-alpha for the 3-way version prompt)
  was missing from both. The PHPUnit suite did not catch this because
  unit tests instantiate `PackageBuilder` directly and Composer's
  autoloader resolves `Prompt` transparently — only the standalone CLI
  invocation hit the gap. Symptom: `Error: build failed — Class
  "CWM\BuildTools\Build\Prompt" not found` immediately after enabling
  `versionPrompt`. Regression test added that spawns
  `php scripts/build.php` as a child process with `versionPrompt`
  enabled and asserts no class-not-found errors in stderr.

## [0.5.3-alpha] - 2026-05-10

Intended as the patch release for the Prompt.php CLI autoload bug, but
the tag was cut before #22 landed on `main`. The fix described here
actually ships in v0.5.4-alpha; this tag is functionally equivalent to
v0.5.2-alpha. Consumers on `^0.5@alpha` should bump to v0.5.4-alpha to
pick up the fix.

## [0.5.2-alpha] - 2026-05-10

Patch release for the version-threading gap surfaced during the Proclaim
migration to v0.5.0-alpha.

### Changed

- `cwm-package` `self` include now inherits the outer wrapper's version
  for its inner `cwm-build` invocation. Previously the inner build read
  its own manifest's `<version>`; if that drifted from the package
  manifest's `<version>` (e.g. between `cwm-bump` runs, or with
  `cwm-package --version X` overriding only the outer name) the inner
  zip would land at a different version than the wrapper. This was the
  reason the v0.5.0/0.5.1 release notes asked Proclaim to **not** enable
  `versionPrompt: { enabled: true }` — an interactive prompt could
  produce mismatched inner and outer versions. With this fix, the outer
  version (whether from manifest, `--version` CLI override, or future
  prompt result) is threaded into the `self` include's `cwm-build` call
  via `PackageBuilder::build($outerVersion)`. `inline`, `subBuild`, and
  `prebuilt` includes are version-independent (their version sources
  are nested manifests, sub-build script outputs, and pre-built
  artifacts respectively) and remain unchanged. Released this as a
  patch on the alpha line because: (a) no consumer has merged the new
  binaries yet, only PRs are open against them; (b) the prior behavior
  was unintentionally inconsistent with the `self` semantic ("this same
  project") rather than a deliberate API choice. 2 new tests covering
  the threading invariant + the CLI override path; the diagnostic
  output line now includes the inherited version (`-> building self
  (X.zip) at vN.N.N`).

  Once consumers are on `^0.5@alpha` (auto-picks 0.5.2), Proclaim can
  enable `versionPrompt: { enabled: true }` and have the prompt result
  flow consistently from `cwm-package`'s outer manifest read into the
  `self` include's inner build.

## [0.5.1-alpha] - 2026-05-09

Patch release for one bug surfaced during the lib_cwmscripture migration
to v0.5.0-alpha.

### Fixed

- `cwm-build` `preBuild.mode: "ensure-minified"` gate now only checks
  primary asset extensions (`.js`, `.css`). Earlier the gate iterated
  every extension in the configured directories and reported spurious
  failures like `foo.min.js.map → expected foo.min.js.min.map` for
  source-map (`.map`) and gzip (`.gz`) companions of already-minified
  files. The first end-to-end consumer migration (lib_cwmscripture)
  surfaced this immediately; consumers of v0.5.0-alpha that hit the
  same gate failure should bump to `^0.5@alpha` (auto-picks 0.5.1) or
  pin to `0.5.1-alpha` directly. Regression test added.

## [0.5.0-alpha] - 2026-05-09

First minor bump on the alpha line. Consolidates the per-consumer build /
package scripts (Proclaim's `proclaim_build.php`, lib_cwmscripture's
`build-package.php`, CWMScriptureLinks' `build-package.php`) into two
generic binaries — `cwm-build` and `cwm-package` — driven by new
`build:` and `package:` blocks in `cwm-build.config.json`. Adds
`cwm-article`, `cwm-joomla-cms-deps`, and a parameterized
`build-assets.js` template (issue #7), plus pre-flight `git pull` /
submodule sync in `cwm-release` (issue #6).

**Schema is additive**, but `cwm-package` itself changes behavior — see
the migration guide below before bumping. Consumers pinned to `^0.4@alpha`
do **not** auto-pick this up; they must update their constraint to
`^0.5@alpha` (or pin to `0.5.0-alpha`) and adopt the new schema fields.

### Migration guide

| Concern | Old (0.4.x) | New (0.5.0) |
|---|---|---|
| Build a single zip | `"command": "php build/build-package.php"` (project script) | `"command": "cwm-build"` + new `build:` schema fields below |
| Assemble multi-ext package | `"command": "php build/proclaim_build.php package"` (project script) | `"command": "cwm-package"` + new `package:` block |
| `cwm-package` binary | thin `bash -c $build.command` shim | generic assembler reading `package:` block |
| `cwm-build` binary | did not exist | new — see below |

**Required `composer.json` change** (consumers using cwm-build-tools):

```json
{
    "require-dev": {
        "cwm/build-tools": "^0.5@alpha"
    }
}
```

**Required `cwm-build.config.json` additions** to use the new binaries:

- For a single-extension build (lib_cwmscripture-shape):
  ```json
  "build": {
      "command":    "cwm-build",
      "outputGlob": "build/dist/lib_cwmscripture-*.zip",
      "outputDir":  "build/dist",
      "outputName": "lib_cwmscripture-{version}.zip",
      "manifest":   "cwmscripture.xml",
      "scriptFile": "script.php",
      "sources": [
          { "from": "src",                    "to": "lib_cwmscripture/src" },
          { "from": "media/lib_cwmscripture", "to": "media/lib_cwmscripture" }
      ],
      "excludes": [".git", ".DS_Store", "node_modules"],
      "preBuild": {
          "mode": "ensure-minified",
          "dirs": ["media/lib_cwmscripture/js", "media/lib_cwmscripture/css"]
      }
  }
  ```

- For a Proclaim-shape strict build, additionally set `excludeMatchMode:
  "strict"`, `vendorPrune: true`, `includeRoots`, `includeRootExtensions`,
  `excludeExtensions`, `excludePaths`, and `preBuild.mode: "run"` with
  `preBuild.command: "npm install && npm run build"`.

- For a multi-extension package wrapper:
  ```json
  "package": {
      "manifest":     "build/pkg_proclaim.xml",
      "outputDir":    "build/dist",
      "outputName":   "pkg_proclaim-{version}.zip",
      "innerLayout":  "packages-prefix",
      "installer":    "build/script.install.php",
      "languageFiles": [
          { "from": "build/language/en-GB/en-GB.pkg_proclaim.sys.ini",
            "to":   "language/en-GB/en-GB.pkg_proclaim.sys.ini" }
      ],
      "includes": [
          { "type": "self",     "outputName": "com_proclaim.zip" },
          { "type": "subBuild", "path": "libraries/lib_cwmscripture",
            "buildScript": "build/build-package.php",
            "distGlob":    "build/dist/lib_cwmscripture-*.zip",
            "outputName":  "lib_cwmscripture.zip" }
      ]
  }
  ```

After migration the project's own `build/build-package.php` /
`build/proclaim_build.php` scripts can be deleted.

### Added

- `cwm-build` 3-way interactive version prompt — new optional
  `build.versionPrompt: { enabled, timeout }` config field. When enabled
  AND the build is run interactively AND no `--version` override is given,
  cwm-build offers Proclaim's existing 3-way menu before opening the zip:
  (1) keep the manifest version, (2) use a date-stamped pre-release
  (`<version>.YYYYMMDD`), or (3) enter a custom value. Default for `timeout`
  is 10 seconds; choosing nothing within the countdown picks option 1.
  CI / `$CWM_NONINTERACTIVE` short-circuits to manifest version with a
  single diagnostic line. `cwm-release` continues to pass `--version`
  through to the build command, so the release pipeline is unaffected —
  this only fires for ad-hoc local `cwm-build` runs. 5 new tests covering
  the non-interactive bypass, override short-circuit, schema validation,
  and the timeout default. The interactive 3-way path stays manual
  (PHPUnit can't fake a PTY).

- `cwm-package` rewritten — replaces the prior thin shell-pass-through wrapper
  (`bash -c $build.command`) with a generic Joomla multi-extension package
  assembler driven by a new `package:` block in `cwm-build.config.json`. New
  classes: `src/Build/PackageConfig` and `src/Build/Packager`; CLI script
  `scripts/package.php`. Supports four `includes[]` entry types:
  - `self` — invoke `cwm-build` on the project's own `build:` block, then
    bundle the result. Handles Proclaim's "step 3: build com_proclaim".
  - `subBuild` — array-form `proc_open` of `php <buildScript> [args]` inside
    `path`, then glob `distGlob` (relative to `path`) for the produced zip.
    Handles Proclaim's two `passthru('php …/build-package.php …')` calls
    (including the `--plugin-only` arg) during transition while sub-extensions
    still ship their own scripts.
  - `prebuilt` — assume already on disk; glob `distGlob` (project-relative).
    Multiple matches → most-recently modified wins.
  - `inline` — nested `BuildConfig`-shaped block; cwm-build runs in-process
    on it. Handles CSL's `plg_task_cwmscripture` (a sibling directory built
    in-process).

  Other features: `innerLayout` (`"root"` for outer-zip entries at root vs
  `"packages-prefix"` for `packages/<outputName>` paths — Proclaim's layout),
  optional `installer` scriptfile, `languageFiles[]` with explicit `from`/`to`
  paths, opt-in `verify.expectedEntries[]` self-check (CSL's verifyPackage
  feature). Staging dir is a unique scratch dir under `sys_get_temp_dir()`
  cleaned up on success or failure (no shell-driven `rm -rf` calls; native
  PHP recursion with `is_link()` guards per CLAUDE.md).

  20 new unit tests / 79 assertions covering all 4 include types, both inner
  layouts, version override, installer + language file placement, verify
  pass/fail, and config validation (required fields, invalid type, invalid
  layout, subBuild missing path, inline missing nested config). PR D of #5.

- `cwm-build` strict-mode + filtering features for the Proclaim-shape build
  flow. New optional `build:` schema fields (PR C of #5):
  - `excludeMatchMode: "strict"` — Proclaim's 4-mode pattern matching
    (exact / prefix-with-slash / contained-with-slashes / suffix-after-slash)
    that catches `.git` at any depth without over-matching the substring "git"
    inside unrelated filenames. Defaults to `"contains"` (PR B behavior).
  - `excludeExtensions: ["map"]` — bare extension allowlist; `.map` files
    are dropped at any path.
  - `excludePaths: ["media/backup/*.sql"]` — fnmatch glob patterns matched
    against the relative path; covers Proclaim's `media/backup/*.sql` rule.
  - `vendorPrune: true` — drop Composer metadata (`installed.json`,
    `installed.php`) and doc/license files (`README*`, `CHANGELOG*`,
    `BACKERS*`, `AUTHORS*`, `CONTRIBUTING*`, `UPGRADE*`, `SECURITY*`,
    `LICENSE*`, `COPYING*`) inside any `vendor/` subtree.
  - `includeRoots: ["admin/", "media/", ...]` — subdirectory allowlist;
    only files starting with one of these prefixes are included.
  - `includeRootExtensions: ["php", "xml", "txt", "md"]` — root-level
    files (no `/` in path) with one of these extensions are also admitted
    through the include filter (Proclaim's `proclaim.xml`, `LICENSE.txt`,
    `README.md` at project root).
  - `preBuild.mode: "run"` + `preBuild.command` — auto-execute a shell
    command (`passthru`) before the zip walk; non-zero exit aborts.
    Matches Proclaim's `npm install && npm run build` step. Build config
    is trusted (committed by the project author) so shell semantics are
    OK per the threat model.
  11 new tests / 56 assertions covering each of the above plus the
  combined Proclaim-shape (strict + vendor-prune + includeRoots +
  includeRootExtensions). Defaults preserve PR B's behavior; adopting any
  of these is opt-in. The interactive 3-way version prompt
  (`versionPrompt`) is deferred to a small follow-up after PR A
  (`Build\Prompt`) merges.

- `cwm-build` binary + `scripts/build.php` + `src/Build/PackageBuilder` +
  `src/Build/BuildConfig` — generic Joomla extension zip builder driven by a
  `build:` block in `cwm-build.config.json`. Phase 1 covers the
  lib_cwmscripture build shape: read manifest version, optionally gate on
  presence of `*.min.{js,css}` siblings (`preBuild.mode: "ensure-minified"`),
  walk one or more source directories with a per-source zip-path prefix, apply
  loose `str_contains` excludes. CLI flags `-v`/`--verbose`, `--version <ver>`
  override, `--help`. New schema fields: `build.outputDir`, `outputName`
  (supports `{version}`), `manifest`, `scriptFile`, `sources[]`, `excludes`,
  `preBuild`. Coexists with the existing `build.command` / `build.outputGlob`
  fields used by `cwm-release` — consumers migrate by setting
  `build.command: "cwm-build"`. Strict-mode filtering, vendor pruning, auto-
  run pre-build, and the interactive 3-way version prompt land in subsequent
  PRs (still part of #5). 8 new unit tests / 39 assertions covering the
  end-to-end build, version override, gate pass/fail, and config validation.

- `CWM\BuildTools\Build\Prompt` — extracted the interactive `ask()` helper
  (with the fixed countdown ANSI redraw — the `\r\033[K` clear-to-EOL that
  prevents stray "0" artifacts when "(10s):" is replaced by "(9s):") from
  Proclaim's `build/proclaim_build.php` into a reusable PSR-4 class. Honors
  `$CI` and `$CWM_NONINTERACTIVE` for CI-safe defaults; uses array-form
  `proc_open` for the `stty` calls (no shell, no metachar interpretation —
  per the project's security guardrails). Foundation for the upcoming
  `cwm-build` / `cwm-package` consolidation (#5). 7 unit tests covering the
  non-interactive paths and `isNonInteractive()` env detection.

- `templates/build-assets.js` — generic version of Proclaim's
  `build/build-assets.js` that copies images, mirrors a manually-managed
  vendor source tree, and cherry-picks files/dirs out of npm packages in
  `node_modules/`. Driven by a new `assets:` block in
  `cwm-build.config.json`; supports CSS minification (`minifyCss: true`),
  pre-clean of a destination subdir (`cleanDest`), and filename glob
  filters on directory copies (`match: "*.umd.js"`). Schema paths are
  source-tree paths so adopting this template doesn't require manifest
  changes — the `<media folder=…>` element keeps controlling install-time
  destination as before. Wire from `package.json` `build:assets`.
  Reported in #7.

- `cwm-joomla-cms-deps` binary + `scripts/joomla-cms-deps.php` — generic
  version of the Proclaim-side `build/joomla-cms-deps.php` that clones
  `joomla-cms` source for unit tests to require directly. New optional
  config fields `testing.joomlaCmsVersion` (defaults to `5.4.3`) and
  `testing.joomlaCmsPath` (defaults to `<cwd-parent>/joomla-cms`); CLI
  flags `-v`/`--version` and `-p`/`--path` override either. Backward-
  compatible with the legacy `tests.joomla_cms_path` key in
  `build.properties` so existing Proclaim setups keep working before
  consumers migrate. Wire from `composer.json` `post-install-cmd`.
  Reported in #7.

- `cwm-article` binary + `scripts/cwm-article.sh` — generic version of the
  Proclaim-side `build/cwm-article.sh` that posts a "<Extension> X.Y.Z
  Released" announcement to christianwebministries.org, features it, and
  un-features the previous featured article. Reads `extension.name`,
  `extension.displayName` (new optional field — falls back to stripping
  `pkg_/com_/lib_/mod_/plg_` from `extension.name` and uppercasing the first
  char), `manifests.package` (version-detection source when no VERSION arg),
  and `github.owner`/`github.repo` from `cwm-build.config.json`. CWM-team
  body copy and `christianwebministries.org` site URL stay hard-coded — this
  binary is for CWM-family releases. Wire into release step 8 by setting
  `announcement.command: "cwm-article"` in `cwm-build.config.json`. Reported
  in #7.
- `cwm-release`: pre-flight steps before the version bump now (a) `git fetch
  origin --prune --tags`, (b) `git pull --ff-only origin <release-branch>` and
  abort with guidance if local has diverged, (c) `git submodule update --init
  --recursive` to match working trees to recorded pointers, and (d) warn when
  a submodule pointer isn't at a tagged release commit (non-blocking — shipping
  an untagged snapshot is sometimes intentional, but should be deliberate).
  Catches the "I forgot to pull" and "submodule working tree on a different
  commit than recorded" failure modes that surfaced during the Proclaim 10.3.2
  release. Reported in #6.

## [0.4.1-alpha] - 2026-05-08

Fixes and scaffolder completion driven by the first end-to-end consumer
adoption pass (Proclaim — see Proclaim PR #1218 / cwm-build-tools issues
#2 and #4). The CLI surface is unchanged from `v0.4.0-alpha`; consumers
pinned to `^0.4@alpha` pick this up automatically.

### Fixed

- `PropertiesReader::installs()` no longer fails on `build.properties` files whose
  comments contain PHP-INI-reserved characters like `()`, `[]`, `!`, or `?`.
  PHP's `parse_ini_*` raises a syntax error on those even when they appear inside
  `#`/`;` comment lines, so consumers shipping stock comments such as
  `# Full path(s) to your install` were tripping `cwm-link-check`, `cwm-verify`,
  and any other command that reaches `installs()`. Comment lines are now stripped
  before parsing. Reported in #2.
- `PropertiesReader::fromLegacyFlat()` now detects an absolute `builder.joomla_dir`
  (POSIX `/foo`, Windows `C:\foo`, UNC `\\server\share`) and ignores it with a
  stderr warning, instead of concatenating it onto each install path and producing
  nonsense like `/Sites/j5-dev/Volumes/.../GitHub/joomla-cms`. Proclaim's existing
  `build.properties` uses the same key as a separate absolute CMS-source path; the
  collision broke `cwm-link-check` / `cwm-verify` until the value was unset.
  Reported in #2.2.
- `release.sh`: `git describe --tags` now runs against `HEAD` (the bump commit we
  just pushed) instead of `HEAD~1`, so the previous-tag lookup resolves correctly
  even on the first release of a session. The step-3 staging now does
  `git add -u` (tracked changes only) before the catch-all `git add -A`, with a
  comment explaining the safety. Pre-checks already gate on a clean tree.
- `bump.php`: validates the package manifest exists before rewriting it (matches
  the existing sub-extension behavior). Drops the unused `PROJECT_ROOT` constant.
- `cwm-ars-create-stream` 404 fallback now echoes the values the user passed
  in (`--name`, `--element`, `--type`, `--category-id`) as a copy-paste-friendly
  form template, plus a deep link straight to the Update Streams admin view at
  the configured `ars.endpoint`. Saves having to scroll back through shell history.
- `ExtensionVerifier::verify()` default `$reconcile` flipped from `true` to
  `false`. The `verify.php` CLI passes the right flag either way; this just makes
  direct callers safer (no automatic INSERTs unless explicitly requested).
- `setup.php`: refuses to run without `cwm-build.config.json` (with a hint
  pointing at `cwm-init`); refuses to run when stdin is not a TTY (CI-safe);
  lowercases install ids so they match what `LinkResolver` / `ExtensionVerifier`
  expect; warns when the configured Joomla path doesn't exist; prints a
  next-steps banner after writing `build.properties`.
- `clean.php`: explicit notice when `cwm-build.config.json` is missing or invalid,
  instead of silently scanning nothing.
- `scripts/sync-languages.py` cache files (`translations.json`, `sources.json`)
  now live under `<project_root>/build/.cwm-cache/` instead of inside the install
  directory at `libraries/vendor/cwm/build-tools/scripts/`. The previous location
  was wiped by every `composer install`, silently destroying the translation cache
  (~1.3 MB in the Proclaim case) and re-billing the API on the next sync. Reported
  in #4.8.

### Added — `cwm-init` is functional

`bin/cwm-init` previously dispatched to a `scripts/init.php` that didn't
exist. It's now a working interactive scaffolder.

- Walks the project tree to detect: package manifest (`build/pkg_*.xml`,
  `pkg_*.xml`), top-level extension type/name (component, library, package
  wrapper), sub-extension manifests (libraries, plugins, modules, including
  symlinked ones — deduped by `realpath()`), GitHub origin from `.git/config`
  (no subprocess), preferred release branch (prefers `main`/`master`,
  falls back to `origin/HEAD`), development branch (prefers
  `development`/`develop`), build command + output directory paired together
  (Proclaim's `build/proclaim_build.php` → `build/packages/`, CWMScripture's
  `build/build-package.php` → `build/dist/`), changelog file, versions.json,
  and announcement command. Every prompt is pre-filled with what was found;
  press Enter to accept or type an override.
- Warns at runtime when `releaseBranch` and `developmentBranch` resolve to
  the same value and offers a re-prompt (release.sh step 7 churns when
  they're identical).
- Manages consumer `composer.json`: adds `cwm/build-tools` to `require-dev`
  with `^0.4@alpha`, adds the VCS `repositories[]` entry for the GitHub repo,
  and wires 15 standard `vendor/bin/cwm-*` composer scripts. Existing entries
  are preserved — the conflict report names them so the consumer can finish
  the migration by hand. Idempotent: re-running won't duplicate any entry.
- Seeds `vendors[]` from `build/check-vendor-versions.js` /
  `build/update-vendors.js` if they exist, falling back to `package.json`
  `dependencies`. Scoped packages (`@vendor/name`) get the leaf as the
  default display label.
- Detects stale runtime artifacts left behind by tools cwm-build-tools now
  provides (`build/__pycache__/`, the old translation/source caches, plus
  10 migrated `build/` scripts) and offers — but never automatically does
  — to remove them. Default is N because deleting tracked files needs
  consumer review.
- Emits a `package.json` migration suggestion block. SOURCE_DIR / OUTPUT_DIR
  are too project-specific to auto-rewrite — the safe path is to surface
  the recommended shape so the consumer can copy-paste while reviewing the
  paths against their own source layout. Path arguments in legacy commands
  are preserved verbatim into the `SOURCE_DIR` / `OUTPUT_DIR` env vars
  where extractable; placeholders are emitted otherwise.
- `--non-interactive` accepts all detected defaults (CI-friendly).
  `--force` overwrites an existing `cwm-build.config.json`.
- After writing the config, runs `cwm-sync-configs` automatically so the
  managed gitignore block lands on the same run.

### Added — `cwm-sync-configs` handlers

- `eslint.config.mjs` handler: writes a starter wrapper that imports
  `templates/eslint.config.base.mjs` from the consumer's vendor-dir
  (resolved from `composer.json` `config.vendor-dir`). When a config
  already exists, it leaves it alone — but prints the exact `import` line
  to add when the existing file doesn't yet extend the shared base.
- `gitignore.outputPaths[]` and `gitignore.mediaPaths[]` config schema
  fields. When present, these REPLACE the auto-derived defaults, letting a
  project with a non-standard layout (Proclaim's `/media/com_proclaim/` +
  `/media/lib_cwmscripture/` mix instead of a single `/media/<stripped>/`)
  not fight the generator. `cwm-init` populates them by walking
  `<project>/media/<x>/(js|css)/` to find dirs that actually receive built
  JS/CSS.
- The auto-derived defaults are now scoped to extension types where the
  convention holds: `library` and `component` map cleanly to
  `/media/<stripped>/`; `package`, `plugin`, and `module` no longer get
  bogus media patterns. Output dir comes from `build.outputGlob`'s
  dirname so `build/packages/` (Proclaim) and `build/dist/` (CWMScripture)
  both render correctly without config.
- New gitignore entry: `/build/.cwm-cache/` (where the relocated
  sync-languages cache now lives).

### Added — testing scaffold

- `phpunit.xml` + `tests/Dev/` with 40 unit tests / 100 assertions:
  `PropertiesReaderTest` (12 tests, including regressions for the
  comment-strip and absolute-`joomla_dir` fixes above), `LinkerTest`
  (13 tests for `relativePath()` edge cases plus check / link / unlink),
  `LinkResolverTest` (9 tests for auto-derivation per extension type and
  explicit dev-link interpolation), `ExtensionVerifierTest` (6 tests for
  `expectedExtensions()` across component, library, plugin manifests).
- Strict-mode `phpunit.xml` (`failOnDeprecation`, `failOnNotice`,
  `failOnWarning`, `beStrictAboutOutputDuringTests`); random execution
  order to surface order-dependent flakes.
- `composer test` script.
- `.gitattributes` `export-ignore` + `composer.json` `archive.exclude`
  for `tests/`, `phpunit.xml`, `.github/`, `.idea/`, `.gitignore`, etc.
  — so the dist zip Composer downloads into every consuming project's
  `vendor/cwm/build-tools/` doesn't ship dev-only files.

### Added — sharper `--help` everywhere

`setup`, `link`, `link-check`, `clean`, `verify`, `joomla-install`, and
`joomla-latest` now follow a consistent `--help` shape: WHAT IT DOES,
PREREQUISITES, USAGE (with concrete examples), OPTIONS, RELATED. `verify`
also documents EXIT CODE for CI gating.

### Documentation

- README roadmap reflects Phase 1 actual state (release pipeline
  mostly done; dev-env commands shipped in `0.4.0-alpha`) and surfaces a
  Testing TODO that this release closes.

## [0.4.0-alpha] - 2026-05-07

### Added — dev-environment commands lifted from Proclaim

- `bin/cwm-setup` + `scripts/setup.php` — interactive wizard that captures one or
  more Joomla install paths, URLs, target versions, DB creds, and admin creds.
  Writes a per-developer `build.properties` (INI sections) in the consuming repo.
- `bin/cwm-link` + `scripts/link.php` — symlinks the project tree into every
  configured Joomla install. Auto-derives the standard set of links from
  `extension.*` and `manifests.extensions[]` (component admin/site/media,
  library `lib_X` → `libraries/X` + manifest mirror, `plugins/<group>/<element>`,
  `modules/[admin]/<name>`); explicit `dev.links[]` and `dev.internalLinks[]`
  entries are merged in. **All symlinks are created with relative paths** so
  the dev tree is portable across machines and CI (cwmconnect PR #88/#89 hit
  the absolute-path footgun directly).
- `bin/cwm-link-check` — verifies every expected symlink without recreating it.
  Exits non-zero on drift so CI can gate on a known-good state.
- `bin/cwm-clean` — removes every dev symlink. Real files / directories at the
  link paths are left alone — only items that are currently symlinks are touched.
- `bin/cwm-verify` — confirms each install has every project sub-extension
  registered in `#__extensions`. Reads each manifest XML to discover
  type/element/folder/namespace; uses PDO so it does not need to bootstrap
  Joomla. Pass `--fix` to reconcile drift (UPDATE state, INSERT missing
  libraries/plugins, run library install SQL). Components are flagged but
  never auto-inserted — install via the Extension Manager so the rest of the
  install lifecycle runs.
- `bin/cwm-joomla-install` — downloads the Joomla full-package release into
  every configured install path. Per-install version comes from
  `build.properties`; pass a positional argument to override globally.
  `--force` wipes the directory first.
- `bin/cwm-joomla-latest` — prints the latest stable tag from the
  `joomla/joomla-cms` releases feed.
- `src/Dev/` — `InstallConfig`, `PropertiesReader`, `LinkResolver`, `Linker`,
  `ExtensionVerifier`, `JoomlaInstaller`. The bash/PHP scripts are thin
  wrappers over these classes.
- `templates/build.properties.tmpl` — copied into a consuming repo as
  `build.properties.tmpl` (or `build.dist.properties`) and committed; each
  developer copies it to `build.properties` (gitignored) and edits.
- `templates/cwm-build.config.json.tmpl` — extended with a `dev:` block
  documenting `internalLinks[]`, `links[]`, and the `deriveLinks: false`
  escape hatch for projects with non-standard layouts.

#### Configuration split

Two files now drive the dev surface:

- `cwm-build.config.json` (committed) — what the project IS. Adds an optional
  `dev:` block describing extra symlinks and repo-internal mirror links.
  No secrets.
- `build.properties` (gitignored, INI sections) — where the developer's local
  Joomla installs live. DB and admin passwords stay out of source control.

The `PropertiesReader` also accepts Proclaim's legacy flat
`builder.joomla_paths=...` / `builder.j5dev.url=...` layout, so projects
migrating from Proclaim can drop the new toolchain in without rewriting their
`build.properties` first.

### Changed (breaking)

- Removed `ars.changelogUrl` from the config schema. Modern Akeeba ARS (verified against v7.4.x source) has no `changelogurl` field on the `#__ars_updatestreams` table — Joomla's changelog mechanism reads `<changelogurl>` from the **installed extension manifest** instead. The PATCH call in `ars-publish.sh` that previously tried to set this on the update stream was a no-op against modern ARS and has been removed. The URL now lives at `changelog.url` (was `ars.changelogUrl`) and is meant to be referenced by the manifest XML, not pushed to ARS.
- Migration: in your `cwm-build.config.json`, move the value from `ars.changelogUrl` to `changelog.url`. Delete the old key. Add a `<changelogurl>...</changelogurl>` element to your top-level extension manifests (next to `<updateservers>`) so Joomla can fetch the changelog when notifying users of updates.

### Added

- `templates/vendor-check.js` and `templates/vendor-update.js` — lifted from Proclaim's `build/check-vendor-versions.js` / `build/update-vendors.js`. Vendor list (previously hardcoded as `chart.js`, `@fancyapps/ui`, `intl-tel-input`, `sortablejs`) is now read from `cwm-build.config.json` under `vendors[]`, so any project that bundles npm libraries can adopt them. Uses `execFileSync` (no shell, no injection surface) for vendor names interpolated into commands.
- `templates/versions.json.tmpl` — template for the dev-version-state file Proclaim uses (current / next.patch / next.minor / next.major / active_development). Already consumed by `release.sh` step 7.
- `bin/cwm-ars-publish` + `scripts/ars-publish.sh` — full ARS publish (Akeeba Release System) implementation, lifted and parameterized from Proclaim's `build/ars-release.sh`. Replaces the previous PHP stub. All site/category/stream/environment/auth values now come from `cwm-build.config.json`. Auth via 1Password CLI with `ARS_API_TOKEN` env override.
- `bin/cwm-changelog` + `scripts/generate-changelog-entry.sh` — Joomla changelog XML generator, lifted from Proclaim's `build/generate-changelog-entry.sh`. Parameterized via `changelog.file`, `changelog.element`, `changelog.type` (defaulting to extension fields when not set).
- `release.sh` step 5 (changelog) and step 6 (ARS publish) now invoke the shared scripts directly instead of project-specific shell-outs.
- `bin/cwm-sync-languages` + `scripts/sync-languages.py` — shared Joomla language sync / Google Translate tool. Project root now defaults to CWD (or pass `--project-root <path>` to override). Lifted from byte-identical copies in `lib_cwmscripture` and `Proclaim`.
- `templates/eslint.config.base.mjs` — base ESLint flat-config for CWM Joomla extensions. Consuming projects extend it via `import baseConfig from '.../vendor/cwm/build-tools/templates/eslint.config.base.mjs'` and add their own globals/files.

### Removed

- `scripts/ars-publish.php` — was a stub. Replaced by `scripts/ars-publish.sh` with a real implementation.

### Phase 1 scaffold (initial)

- Initial repo skeleton with `bin/`, `scripts/`, `src/`, `templates/`, `examples/`.
- `bin/cwm-release`, `cwm-bump`, `cwm-package`, `cwm-sync-configs`, `cwm-sync-languages`, `cwm-init`.
- `scripts/release.sh` — generic 8-step release pipeline (bump, build, push, GH release, changelog, ARS, versions.json, announcement).
- `scripts/bump.php` — multi-manifest version bumper driven by `cwm-build.config.json`.
- `scripts/sync-configs.php` — managed-block syncer (currently `.gitignore`).
- `scripts/ars-publish.php` — stub for ARS API upload (manual upload until Phase 1 completes).
- `templates/gitignore-managed.txt` — universal junk block synced into projects.
- `templates/cwm-build.config.json.tmpl` — per-project config skeleton.
- `examples/package/`, `examples/library/` — reference project configs.
- `.github/workflows/joomla-package-ci.yml` — reusable workflow for Joomla extension CI.
- `src/Config/ProjectConfig.php`, `src/Build/ManifestReader.php`, `src/Release/ArsPublisher.php` — PHP class skeletons for Phase 2+.

### Open before v1.0.0

- ARS API upload implementation in `src/Release/ArsPublisher.php` (currently a stub).
- `scripts/init.php` (the actual interactive scaffolder behind `bin/cwm-init`).
- `.editorconfig` and `.php-cs-fixer.dist.php` sync handlers in `sync-configs.php`.
- Templates: `.editorconfig`, `.php-cs-fixer.base.php`, `phpunit.xml.tmpl`.
- Reusable `joomla-library-ci.yml` workflow.
- Wire CWMScriptureLinks as the first consumer to validate the design end-to-end.
