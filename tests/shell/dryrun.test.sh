#!/usr/bin/env bash
#
# Tests for scripts/lib/dryrun.sh.
#
# The wrapper is the single point where --dry-run is honoured across all nine
# release steps. If it executes anything, the operator was told a tag, a push
# or an ARS publish would not happen and it did — so the case that matters
# most here is the boring one: that the command really did not run.

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=helpers.sh
source "${SCRIPT_DIR}/helpers.sh"
# shellcheck source=../../scripts/lib/dryrun.sh
source "${SCRIPT_DIR}/../../scripts/lib/dryrun.sh"

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

# --- Flag parsing ------------------------------------------------------------
cwm_parse_dry_run 1.2.3
assert_equals "0" "$CWM_DRY_RUN" "no flag means a real run"
assert_equals "1.2.3" "${CWM_ARGS[*]}" "the version survives parsing"

cwm_parse_dry_run 1.2.3 --dry-run
assert_equals "1" "$CWM_DRY_RUN" "--dry-run after the version is found"
assert_equals "1.2.3" "${CWM_ARGS[*]}" "and is removed from the arguments"

cwm_parse_dry_run --dry-run 1.2.3
assert_equals "1" "$CWM_DRY_RUN" "--dry-run before the version is found"
assert_equals "1.2.3" "${CWM_ARGS[*]}" "argument order does not matter"

cwm_parse_dry_run -n 1.2.3
assert_equals "1" "$CWM_DRY_RUN" "-n is accepted as the short form"

# No positional arguments at all: release.sh then prompts for the version, so
# CWM_ARGS must be empty rather than carrying the flag through.
cwm_parse_dry_run --dry-run
assert_equals "1" "$CWM_DRY_RUN" "the flag alone is recognised"

assert_equals "0" "${#CWM_ARGS[@]}" "no positional arguments remain"

# --- Unrecognised options ----------------------------------------------------
#
# The case this exists for: a mistyped --dry-run used to be filed as a
# positional and ignored, so a run the operator believed was a preview
# published for real (pkg_cwmscripture 1.2.2, issue #73).
if cwm_parse_dry_run 1.2.3 --dry-runn; then
    assert_equals "non-zero" "0" "a mistyped --dry-run must not be accepted"
else
    assert_equals "--dry-runn" "$CWM_BAD_FLAG" "the offending option is reported back"
fi

if cwm_parse_dry_run --nope; then
    assert_equals "non-zero" "0" "an unknown long option is rejected"
else
    assert_equals "--nope" "$CWM_BAD_FLAG" "and named"
fi

if cwm_parse_dry_run -x 1.2.3; then
    assert_equals "non-zero" "0" "an unknown short option is rejected"
else
    assert_equals "-x" "$CWM_BAD_FLAG" "and named"
fi

# A version is never flag-shaped, so it is still treated as a positional and
# left to the semver check, which gives a better message than this parser could.
cwm_parse_dry_run 1.2.3rc
assert_equals "1.2.3rc" "${CWM_ARGS[*]}" "a malformed version is still a positional"

# --help must not be mistaken for a version to release.
cwm_parse_dry_run --help
assert_equals "1" "$CWM_HELP" "--help is recognised"
assert_equals "" "${CWM_ARGS[*]:-}" "and does not become the version"

cwm_parse_dry_run -h
assert_equals "1" "$CWM_HELP" "-h is the short form"

# A bare -- is a conventional separator, not an unknown option.
cwm_parse_dry_run -- 1.2.3
assert_equals "1.2.3" "${CWM_ARGS[*]}" "a bare -- separator is ignored"


# A version that merely looks flag-ish is not swallowed.
cwm_parse_dry_run 1.2.3-beta1
assert_equals "1.2.3-beta1" "${CWM_ARGS[*]}" "a pre-release version passes through"

# --- --skip-tests, parsed in the same pass -----------------------------------
cwm_parse_dry_run 1.2.3
assert_equals "0" "$CWM_SKIP_TESTS" "no flag means the gate runs"

cwm_parse_dry_run 1.2.3 --skip-tests
assert_equals "1" "$CWM_SKIP_TESTS" "--skip-tests after the version is found"
assert_equals "1.2.3" "${CWM_ARGS[*]}" "and is removed from the arguments"

cwm_parse_dry_run --skip-tests --dry-run 1.2.3
assert_equals "1" "$CWM_SKIP_TESTS" "both flags are recognised together..."
assert_equals "1" "$CWM_DRY_RUN" "...regardless of order..."
assert_equals "1.2.3" "${CWM_ARGS[*]}" "...leaving only the version behind"

# --- --tag-only, parsed in the same pass (#176) ------------------------------
# A release that publishes nothing. If the flag were dropped, the run would
# publish a GitHub release and an ARS item, so it must parse every time.
cwm_parse_dry_run 1.2.3
assert_equals "0" "$CWM_TAG_ONLY" "no flag means a full release"

cwm_parse_dry_run 1.2.3 --tag-only
assert_equals "1" "$CWM_TAG_ONLY" "--tag-only after the version is found"
assert_equals "1.2.3" "${CWM_ARGS[*]}" "and is removed from the arguments"

cwm_parse_dry_run --tag-only --dry-run --skip-tests 1.2.3
assert_equals "1" "$CWM_TAG_ONLY" "--tag-only combines with the other flags..."
assert_equals "1" "$CWM_DRY_RUN" "...--dry-run still applies..."
assert_equals "1.2.3" "${CWM_ARGS[*]}" "...and only the version is left"

# --- --pr, parsed in the same pass ---------------------------------------------
# Releases through pull requests. Dropped, the run would push straight to a
# branch a ruleset protects, so it must parse every time too.
cwm_parse_dry_run 1.2.3
assert_equals "0" "$CWM_PR" "no flag means a plain run"

cwm_parse_dry_run 1.2.3 --pr
assert_equals "1" "$CWM_PR" "--pr after the version is found"
assert_equals "1.2.3" "${CWM_ARGS[*]}" "and is removed from the arguments"

cwm_parse_dry_run --pr --dry-run --tag-only 1.2.3
assert_equals "1" "$CWM_PR" "--pr combines with the other flags..."
assert_equals "1" "$CWM_TAG_ONLY" "...--tag-only still applies..."
assert_equals "1.2.3" "${CWM_ARGS[*]}" "...and only the version is left"

if cwm_parse_dry_run 1.2.3 --tag-onyl; then
    assert_equals "non-zero" "0" "a mistyped --tag-only must not be accepted"
else
    assert_equals "--tag-onyl" "$CWM_BAD_FLAG" "a mistyped --tag-only is rejected, not ignored"
fi

# --- The wrapper actually withholds the command ------------------------------
CWM_DRY_RUN=1
rm -f "${WORK}/evidence"
out="$(cwm_mutate touch "${WORK}/evidence")"
assert_equals "0" "$([ -e "${WORK}/evidence" ] && echo 1 || echo 0)" \
    "under --dry-run the command does not run"
assert_contains "$out" "would run: touch" "and is described instead"

CWM_DRY_RUN=0
cwm_mutate touch "${WORK}/evidence"
assert_equals "1" "$([ -e "${WORK}/evidence" ] && echo 1 || echo 0)" \
    "with the flag off the command does run"

# --- Exit status -------------------------------------------------------------
# release.sh runs under `set -e`, so a described command must report success;
# otherwise a dry run aborts at step 1.
CWM_DRY_RUN=1
cwm_mutate false >/dev/null
assert_equals "0" "$?" "a described command reports success under set -e"

CWM_DRY_RUN=0
cwm_mutate false
assert_equals "1" "$?" "a real command's failure is propagated"

# --- Arguments are passed through untouched ----------------------------------
# Release notes and commit messages carry arbitrary text; nothing may be
# re-evaluated by a shell on the way through.
CWM_DRY_RUN=0
got="$(cwm_mutate printf '%s' 'a b; rm -rf /  $(echo hi) `date`')"
assert_equals 'a b; rm -rf /  $(echo hi) `date`' "$got" \
    "metacharacters reach the command verbatim"

CWM_DRY_RUN=1
out="$(cwm_mutate git commit -m 'fix: a "quoted" thing & more')"
assert_contains "$out" 'fix: a "quoted" thing & more' "the description shows the real argument"

# --- Skip announcements ------------------------------------------------------
out="$(cwm_skip_in_dry_run "stash and checkout dev")"
assert_contains "$out" "skipped: stash and checkout dev" "a skipped step says what it skipped"

# --- --security, which takes a level ----------------------------------------
# The level is either the next argument or after "=". Only the syntax is
# judged here; release.sh checks the name against the levels ARS stores.
cwm_parse_dry_run 1.2.3 --security high
assert_equals "high" "$CWM_SECURITY" "--security takes the next argument as its level"
assert_equals "1.2.3" "${CWM_ARGS[*]}" "and neither becomes the version"

cwm_parse_dry_run --security=critical --dry-run 1.2.3
assert_equals "critical" "$CWM_SECURITY" "--security=<level> is the other form"
assert_equals "1" "$CWM_DRY_RUN" "and other flags still parse beside it"

cwm_parse_dry_run 1.2.3
assert_equals "" "$CWM_SECURITY" "no --security leaves the level empty"

if cwm_parse_dry_run 1.2.3 --security; then
    assert_equals "non-zero" "0" "--security with nothing after it is refused"
else
    assert_equals "--security" "$CWM_BAD_FLAG" "a missing level names the flag"
    assert_contains "$CWM_BAD_MESSAGE" "needs a level" "and says what it needs"
fi

# Taking the next flag as the level would silently drop the dry run.
if cwm_parse_dry_run --security --dry-run 1.2.3; then
    assert_equals "non-zero" "0" "--security does not swallow the flag after it"
else
    assert_equals "--security" "$CWM_BAD_FLAG" "the flag after it is not taken as a level"
fi

if cwm_parse_dry_run --security= 1.2.3; then
    assert_equals "non-zero" "0" "an empty --security= is refused"
else
    assert_contains "$CWM_BAD_MESSAGE" "needs a level" "an empty --security= needs a level"
fi

finish
