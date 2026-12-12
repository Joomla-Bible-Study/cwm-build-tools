# cwm-build-tools

Shared build, release, and CI tooling for CWM Joomla extensions.

**📖 Documentation: <https://joomla-bible-study.github.io/cwm-build-tools/>**
— [How to use](docs/how-to-use.md) (setup + everyday commands) ·
[JavaScript & JoomlaDialog](docs/javascript-and-joomladialog.md) (ESM JS builds, `JoomlaDialog`, Joomla 6/7 modal migration) ·
[`CLAUDE.md`](CLAUDE.md) (architecture + guardrails).

## Why this exists

Across `Proclaim`, `lib_cwmscripture`, `CWMScriptureLinks`, and `plg_task_cwmscripture` we kept duplicating the same machinery — version-bump scripts, package zip builders, release pipelines, ARS publish steps, CI workflows, lint/format configs. When one project fixed a bug or added a step, the others drifted. This repo is the single source of truth.

## What it provides

| Surface | What | Where |
|---|---|---|
| **CLI tools** | `cwm-release`, `cwm-bump`, `cwm-build`, `cwm-package`, `cwm-sync-configs`, `cwm-sync-languages`, `cwm-ars-publish`, `cwm-changelog`, `cwm-article`, `cwm-init`, `cwm-setup`, `cwm-link`, `cwm-link-check`, `cwm-lint-deprecations`, `cwm-clean`, `cwm-verify`, `cwm-joomla-install`, `cwm-joomla-latest`, `cwm-joomla-cms-deps`, `cwm-site-create` | `bin/` |
| **Scripts** | Generic 9-step release pipeline, multi-manifest version bumper, config syncer | `scripts/` |
| **PHP library** | `ProjectConfig`, `ManifestReader`, `PackageBuilder`, `Packager`, `ArsPublisher`, `VersionTracker`, `TokenSubstituter`, `LinkResolver`, `Linker`, `PropertiesReader`, `ExtensionVerifier` | `src/` (PSR-4 `CWM\BuildTools\`) |
| **Reusable GH Actions** | `joomla-package-ci.yml`, `joomla-library-ci.yml` (called via `workflow_call`) | `.github/workflows/` |
| **Synced config templates** | `.gitignore` block, `.editorconfig`, `.php-cs-fixer.base.php`, `phpunit.xml.tmpl`, `build.properties.tmpl`, `cwm-build.config.json.tmpl`, `eslint.config.base.mjs`, `rollup.config.js`, `build-css.js`, `build-scss.js`, `minify-js.js`, `build-assets.js`, `vendor-check.js`, `vendor-update.js`, `versions.json.tmpl`, per-extension-type `profiles/` | `templates/` |

## Distribution

This is a developer-tooling library. It ships as a **Composer dev dependency** (or, optionally, a git submodule for projects without composer). It is **not** distributed via Akeeba Release System — ARS is for end-user Joomla extensions, not internal build tooling.

## How projects consume it

Add as a Composer dev dependency:

```json
{
  "require-dev": { "cwm/build-tools": "^1.0" },
  "scripts": {
    "release":         "vendor/bin/cwm-release",
    "bump-version":    "vendor/bin/cwm-bump",
    "package":         "vendor/bin/cwm-package",
    "sync-configs":    "vendor/bin/cwm-sync-configs",

    "setup":           "vendor/bin/cwm-setup",
    "link":            "vendor/bin/cwm-link",
    "link-check":      "vendor/bin/cwm-link-check",
    "clean":           "vendor/bin/cwm-clean",
    "verify":          "vendor/bin/cwm-verify",
    "joomla-install":  "vendor/bin/cwm-joomla-install",
    "joomla-latest":   "vendor/bin/cwm-joomla-latest",
    "site-create":     "vendor/bin/cwm-site-create"
  }
}
```

**Why `bump-version` and not `bump`:** Composer 2.4+ ships a built-in
`composer bump` command (which bumps composer.json constraints to
match installed versions) that takes priority over user-defined
scripts of the same name. Using `bump-version` (or any other distinct
alias) avoids the silent override.

Drop a `cwm-build.config.json` at the project root describing the extension layout (see `examples/`). Then:

```bash
composer release -- 1.2.0            # full pipeline: bump → build → tag → GH release → ARS publish
composer release -- 1.2.0 --dry-run  # print the plan, change nothing
composer bump-version -- 1.2.0       # version bump only (NOT 'bump' — that's a built-in Composer command)
composer package                     # build zip(s) only
composer sync-configs                # refresh managed config blocks
```

`--dry-run` walks all nine steps and writes nothing — no bump, build, commit,
tag, push, GitHub release, ARS publish or announcement. The read-only checks
still run, so it will tell you the version is malformed, the artifact glob
would pick up a stale zip, or the branch has diverged from origin, before any
of it is irreversible.

Reusable CI — `joomla-package-ci.yml` for a package of several extensions,
`joomla-library-ci.yml` for a repository that is one library:

```yaml
# .github/workflows/ci.yml in your project
jobs:
  ci:
    uses: Joomla-Bible-Study/cwm-build-tools/.github/workflows/joomla-package-ci.yml@v1
    with:
      php-version: '8.5'
      node-version: '24'
```

`v1` is a moving tag, re-pointed at each release — the CI equivalent of the
`^1.0` Composer constraint above. Pipeline fixes arrive without editing
anything; only a breaking change to the workflow inputs moves you to `@v2`.
Pin an exact tag (`@v1.9.1`) if a project needs a pipeline that cannot change
under it.

## Design principles

### Code lives here, config lives in projects

- **Code** (release pipeline logic, ARS publish, builder, bumper) is shipped as `src/` PHP and `scripts/` bash. Bug fixes ship via `composer update`. Never duplicated.
- **Config** (which manifests to bump, which ARS endpoint, GitHub repo info) lives in each project's `cwm-build.config.json`. Single source of truth per project.
- **Templates** (gitignore, editorconfig, etc.) are pulled into projects via `cwm-sync-configs` using a managed-block strategy that preserves project-specific entries.

### Managed-block sync, not full-file overwrite

For files where projects have legitimate local additions (most notably `.gitignore`), `cwm-sync-configs` writes between explicit markers:

```
# Project-specific entries (sync ignores these)
/local-test-fixtures/

# === cwm-build-tools: managed (do not edit between markers) ===
.DS_Store
node_modules/
vendor/
.php-cs-fixer.cache
# === cwm-build-tools: end managed ===
```

Lines outside the markers are never touched. Multiple block types are supported (e.g. `extension paths`, auto-generated from the project's extension name).

### Inheritance for tooling configs

For `.php-cs-fixer.dist.php` and similar, the project's local file is a thin wrapper that requires the upstream base:

```php
// .php-cs-fixer.dist.php
return require __DIR__ . '/vendor/cwm/build-tools/templates/.php-cs-fixer.base.php';
```

For ESLint, the project's `eslint.config.mjs` imports and extends the base:

```js
// eslint.config.mjs
import baseConfig from './vendor/cwm/build-tools/templates/eslint.config.base.mjs';

export default [
    ...baseConfig,
    {
        files: ['**/*.js', '**/*.mjs', '**/*.es6.js'],
        languageOptions: {
            globals: {
                MyExtension: 'readonly',  // project-specific globals
            },
        },
    },
];
```

Project-specific rule overrides go in the wrapper, not by forking the base.

### Independent versioning

`cwm-build-tools` itself uses semver and is stable as of `v1.0.0`. Projects pin to a major (`^1.0`); bug fixes and new pipeline steps land as patches and minors, and projects pick them up via `composer update`. Breaking schema or CLI changes are reserved for the next major (`v2.0.0`) and will be documented in `CHANGELOG.md` under a `### Changed (breaking)` heading.

## Local dev environment

`cwm-setup`, `cwm-link`, `cwm-link-check`, `cwm-clean`, `cwm-verify`,
`cwm-joomla-install`, and `cwm-joomla-latest` form the **dev-environment**
surface — separate from the release pipeline. They let a contributor point
the repo at one or more local Joomla installs (J5, J6, J7, ...), keep the
extension symlinked into each one, verify the extensions table is in sync,
and bootstrap fresh Joomla checkouts.

Two files drive this surface:

| File | Committed? | Purpose |
|---|---|---|
| `cwm-build.config.json` | yes | What the project IS — extension layout, manifest paths, optional `dev:` block (link rules, repo-internal mirror links). No secrets. |
| `build.properties` | **no — gitignore it** | Where the developer's local Joomla installs live: paths, URLs, target versions, DB credentials, admin credentials. Per-developer. |

A new contributor's first run looks like:

```bash
cp vendor/cwm/build-tools/templates/build.properties.tmpl build.properties
composer setup            # interactive wizard — fills in real values
composer joomla-install   # optional: download Joomla into each path
composer link             # symlink the project into each install
composer verify            # confirm extensions registered, fix drift
```

Day-to-day:

```bash
composer link-check        # are my dev symlinks still healthy?
composer clean             # remove every dev symlink (clean install test)
composer joomla-latest     # what's the newest Joomla?
```

### Disposable sites with DDEV

`cwm-site-create` builds a working, linked Joomla dev site, so a contributor needs
only Docker and [DDEV](https://ddev.com) rather than a local Apache/PHP/MySQL
install:

```bash
ddev config global --instrumentation-opt-in=false   # once; your choice, not ours
composer package                                    # build what will be installed
composer site-create -- j6 --dry-run                # see the plan, change nothing
composer site-create -- j6                          # a folder named j6 beside the project
```

It creates the DDEV stack, mounts the project where the relative symlinks
`cwm-link` writes will resolve inside the container, publishes the database on a
free host port, downloads Joomla and runs Joomla's headless installer, installs
the project's built package, records the site in `build.properties`, and links
the project's source into it. It ends by printing the site URL and the Super
User login.

Options: `--joomla <x.y.z>`, `--php <x.y>`, `--site-name`, `--admin-user`,
`--admin-password`, `--admin-email`, `--db-port`, `--path`,
`--package auto|<zip>|none`, `--role dev|test`, `--no-register`,
`--stack-only`, `--force`. Set `CWM_JOOMLA_PACKAGE_URL` to fetch Joomla from a
mirror or a local zip.

- **The package** is installed through Joomla's own installer, inside the
  container, so the messages you see are the installer's. A package goes in as
  one unit and Joomla installs its children, so the project does not declare an
  order. If an extension's install script reports a step it could not finish, it
  is shown as a warning after the install; the install itself still counts as
  done.
- **`build.properties`** gets a marked block for the site, and the site's id is
  added to the `builder.installs` line. Every other line is left as it was. The
  block holds the site's database and admin passwords, so the command refuses to
  run unless git ignores the file. Site ids ending in `dev` are refused, because
  the properties reader strips that suffix.
- **Verifying and resetting** work from the host: `cwm-verify` and
  `cwm-reset-testsite` read the site's credentials from `configuration.php` as
  always, and reach its database at the `db_host` recorded in `build.properties`,
  because the host `configuration.php` names (`db`) only resolves inside the
  container. A `role=test` site is the one to exercise them on.
- **Installing the built zip again** with `cwm-install-zip` runs Joomla's own
  `extension:install` inside the site's container through `ddev exec`, for the
  same reason. `Dev\JoomlaCli` builds that command, so a project's own scripts
  can run Joomla's CLI the same way on a MAMP site or a DDEV one.
- **A test site runs without Mutagen** (`performance_mode: none`). It is checked
  from the host, and with Mutagen, DDEV's default on macOS, what the site writes
  reaches the host only after a sync. A dev site keeps DDEV's default.
- **A test site has Joomla's guided tours turned off.** A fresh install starts
  the "Welcome to Joomla!" tour on the first admin visit, and the tour sends
  every admin page back to the dashboard, so a check that opens an admin form
  never reaches it. A dev site keeps them.
- **Test sites share one folder.** Without `--path`, a test site goes in
  `$CWM_SITES_DIR`, or `~/Sites-Tests`, under its id, whatever the project. It
  mounts no source tree, since it holds an installed copy and links to nothing,
  so it can live anywhere and needs nothing from the project's disk. One folder
  for every project's test sites is one folder to keep out of backup, sync and
  real-time scanning, which can interfere with an installer's own clean-up. A dev
  site still defaults to a folder beside the project, where its links resolve.
- **Linking** (`--role dev`, the default) replaces the installed copy with links
  to your source, so edits reach the site as you save (a new file appears inside
  the container in tens of milliseconds, and PHP's opcache picks up an edit
  within 2 seconds). Switching branches is reflected the same way. What does
  not follow a branch switch is the database schema and built assets such as
  `npm run build` output. `--role test` keeps the installed copy instead, for
  exercising the built package itself. `cwm-link --install <id>` re-links one
  site, and refuses a test site.

**Resetting and removing.** `cwm-site-reset <id>` returns a `role=test` site to a
known state and reinstalls the built package, so each run of an install test
starts clean (a stale extension row makes Joomla treat a fresh install as an
update). It runs `cwm-reset-testsite` for that site, so the project needs the
`testSite.reset` block that command reads. `cwm-site-remove <id>` deletes a site
this tool made: its DDEV project, its folder and its `build.properties` record.
It prints the plan and does nothing until you add `--yes`, refuses anything
`cwm-site-create` did not make, and unlinks (never follows) the symlinks a linked
dev site holds into your source.

### Seeding

`cwm-seed` puts a project's test data on a site and takes it off again. The tool
owns none of the data; the project declares **layers** (PHP scripts) and
**profiles** (named sets of layers):

```json
"seed": {
  "marker": "cwmseed-",
  "defaultProfile": "test",
  "layers": [
    { "name": "content",   "script": "build/seed/content.php",   "description": "the baseline" },
    { "name": "scenarios", "script": "build/seed/scenarios.php", "description": "awkward cases" }
  ],
  "profiles": { "test": ["content", "scenarios"] }
}
```

```bash
composer seed -- --list                       # marker, layers, profiles
composer seed -- test                         # every role=test site
composer seed -- test --install j6            # one named site; may be role=dev
composer seed -- test --install j6 --remove   # take it off again
```

A layer is run as `php <script> apply` or `remove` from the project root. It is
told which site it is working on through environment variables (`CWM_SEED_ACTION`,
`CWM_SEED_LAYER`, `CWM_SEED_MARKER`, `CWM_SEED_SITE_ID`, `CWM_SEED_SITE_PATH`,
`CWM_SEED_SITE_ROLE` and, when `build.properties` records one, `CWM_SEED_DB_HOST`),
and gets its database with `TestSite::fromSeedEnvironment()`. Every row a layer
writes should carry `CWM_SEED_MARKER`, so `remove` can find exactly what was
written and nothing else. Layers run in the order declared; `--remove` reverses
that and carries on past a failure, so cleanup tries everything, while applying
stops at the first failure. It only ever touches an install listed in
`build.properties`: with no `--install`, the `role=test` installs, and a
`role=dev` install only when you name it.

Seed data is not demo data. Demo data is small, clean and meant for users. Seed
data is for developers and CI, and is deliberately awkward.

Site and source paths are resolved through symlinks first, because `cwm-link`
links from real paths. The site must sit no more than three directory levels
below the nearest folder it shares with the project, since that is how far the
container can climb from its docroot.

Symlinks are derived automatically from the project's
`manifests.extensions[]` plus the top-level `extension` block — components
get `admin/` + `site/` + `media/` mirrored, libraries get
`libraries/<name>` + the manifest stub under
`administrator/manifests/libraries/`, plugins land at
`plugins/<group>/<element>`, modules at `modules/[admin]/<name>`.

A component whose manifest sits outside `admin/` also gets two links inside
the repo: `admin/<manifest>` and `admin/<scriptfile>`, the install script the
manifest declares. Joomla's installer copies both into
`administrator/components/<name>/`, which on a dev site is `admin/`.
Without them, the site has no manifest there and the dashboard shows no
version. `cwm-sync-configs` adds both to the managed `.gitignore` block, so
they never show up untracked. A real file at either path is never replaced.

Anything that doesn't fit those rules (cross-repo libs, language file
overrides, submodules) goes in `dev.links[]`, or in `dev.internalLinks[]` for
links inside the repo. An explicit entry wins over a derived one with the
same target. Fully custom layouts can set `dev.deriveLinks: false` and list
every link by hand.

**All symlinks are created with relative paths** so the dev tree remains
portable across machines and CI. (Earlier toolchains baked absolute paths
in, which broke every machine except the one the symlinks were originally
created on.)

## Per-project config: `cwm-build.config.json`

```json
{
  "extension": {
    "type": "package",
    "name": "pkg_cwmscripture"
  },
  "manifests": {
    "package": "build/pkg_cwmscripture.xml",
    "extensions": [
      { "type": "library", "path": "libraries/lib_cwmscripture/cwmscripture.xml" },
      { "type": "plugin",  "path": "scripturelinks.xml" },
      { "type": "plugin",  "path": "plg_task_cwmscripture/cwmscripture.xml" }
    ]
  },
  "build": {
    "command": "php build/build-package.php",
    "outputGlob": "build/dist/pkg_cwmscripture-*.zip"
  },
  "ars": {
    "endpoint": "https://www.christianwebministries.org/index.php?option=com_ars",
    "category": "Scripture Library"
  },
  "github": {
    "owner": "Joomla-Bible-Study",
    "repo": "CWMScriptureLinks"
  },
  "dev": {
    "deriveLinks": true,
    "links": [
      {
        "source": "language/admin/en-GB/en-GB.com_yourextension.ini",
        "target": "{joomlaPath}/administrator/language/en-GB/en-GB.com_yourextension.ini"
      }
    ]
  }
}
```

`dev.*` is consumed by the local-dev commands only — release-pipeline
commands ignore it. `{joomlaPath}` in `dev.links[].target` is substituted at
runtime with each install's path from `build.properties`.

See `examples/` for full per-extension-type setups (library, content-plugin, package).

### Version tracking (opt-in)

Projects that maintain a `build/versions.json` and/or a `package.json` can
opt into automatic sync alongside manifest bumps:

```json
{
  "versionTracking": {
    "versionsJson": "build/versions.json",
    "packageJson":  "package.json"
  }
}
```

When the block is present:

- **`cwm-bump X.Y.Z`** writes `active_development.version = X.Y.Z` and
  `package.json:version = X.Y.Z`. Skipped when `--component` narrows the
  bump to a single extension type.
- **`cwm-release X.Y.Z`** (step 8) writes `current.version = X.Y.Z`,
  recomputes `next.{patch,minor,major}`, refreshes `_updated`, and reopens
  `active_development` on the new `next.patch` — so the pointer devs read
  for `@since` tags names an unreleased version again instead of the one
  that just shipped. A cycle already open ahead of the release (a
  `10.6.0-dev` while `10.5.10` ships) is left alone.

  Opt out with `"activeDevelopment": {"advanceOnRelease": false}` to keep
  opening cycles by hand; `cwm-release` then warns instead when the pointer
  is left on the released version. Add `"devSuffix": "-dev"` if your cycles
  run as `10.5.11-dev` — `cwm-bump` clears the suffix at release time.

Either field is optional. Omit the whole block to keep the prior
behaviour (only XML manifests get bumped).

#### `@since __DEPLOY_VERSION__` placeholder substitution

Add a `substituteTokens` subkey to opt into release-time `@since` tag
substitution. Devs write `@since __DEPLOY_VERSION__` in source on
in-flight code; `cwm-release` replaces the token with the real version
between bump and build, so the released zip carries correct tags.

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

- Substitution runs only during `cwm-release` (step 2). `cwm-bump`
  standalone leaves placeholders alone so dev branches between releases
  stay free to accumulate `__DEPLOY_VERSION__` markers.
- `vendor/`, `node_modules/`, and `.git/` directories are always skipped
  regardless of configured paths.
- Files without the token aren't touched — no spurious mtime bumps.
- Matches the convention used throughout `joomla-cms` for `@since` tags
  on in-flight code.

## License

GPL-2.0-or-later. Matches the Joomla ecosystem and the consuming extensions.
