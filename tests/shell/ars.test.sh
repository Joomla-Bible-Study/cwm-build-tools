#!/usr/bin/env bash
#
# Tests for scripts/lib/ars.sh.
#
# What is left in that file after the lookups moved to PHP: deriving the ARS
# release alias, and refusing to publish an item with no environments (#58) —
# a guard that runs here, before the 1Password and GitHub round-trips, so a
# misconfigured project fails in a second rather than half way through.

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=helpers.sh
source "${SCRIPT_DIR}/helpers.sh"
# shellcheck source=../../scripts/lib/ars.sh
source "${SCRIPT_DIR}/../../scripts/lib/ars.sh"

# --- Alias derivation --------------------------------------------------------
assert_equals "proclaim" "$(cwm_ars_alias_prefix pkg_proclaim "")" "pkg_ prefix is stripped"
assert_equals "cwmscripture" "$(cwm_ars_alias_prefix lib_cwmscripture "")" "lib_ prefix is stripped"
assert_equals "scripture" "$(cwm_ars_alias_prefix pkg_cwmscripturelinks scripture)" \
    "an explicit ars.aliasPrefix wins"
assert_equals "custom" "$(cwm_ars_alias_prefix custom "")" "an unprefixed name passes through"

assert_equals "proclaim-10-3-6" "$(cwm_ars_release_alias proclaim 10.3.6)" \
    "dots become dashes: the alias is a URL slug"
assert_equals "proclaim-10-4-0-beta1" "$(cwm_ars_release_alias proclaim 10.4.0-beta1)" \
    "a pre-release suffix survives the slug"

# The release and item lookups moved to src/Release/ArsPublisher.php, and so
# did their tests — see tests/Release/ArsPublisherTest.php, which keeps every
# case that used to live here (the 10.3.1 vs 10.3.10 substring near-miss, the
# other-pkg_proclaim basename near-miss, an item with no url, unparseable
# bodies) and adds the ones a shell function could not express.

# --- Environments validation -------------------------------------------------
# Publishing an item with NO environments makes ARS emit update XML with
# bogus php_minimum / targetplatform values that block the update on every
# real site (Proclaim 10.3.4-10.4.0). The publish must refuse instead.

check_envs() {
    if cwm_ars_validate_environments "$1"; then echo ok; else echo fail; fi
}

assert_equals "ok" "$(check_envs '["45","46","48","49","50"]')" "a string-id array is valid"
assert_equals "ok" "$(check_envs '[45, 46]')" "a numeric-id array is valid"
assert_equals "fail" "$(check_envs 'null')" "an unset key (json null) is refused"
assert_equals "fail" "$(check_envs '[]')" "an empty array is refused"
assert_equals "fail" "$(check_envs '')" "an empty string is refused"
assert_equals "fail" "$(check_envs '"45"')" "a bare string is refused: must be an array"
assert_equals "fail" "$(check_envs '{"45": true}')" "an object is refused"
assert_equals "fail" "$(check_envs '["45", ""]')" "a blank id inside the array is refused"
assert_equals "fail" "$(check_envs 'not json')" "malformed JSON is refused"

# --- Local artifact vs the asset users download (#132) --------------------------
# ARS `type: link` items point at the GitHub asset, so publishing the local
# file's checksums when the two differ makes Joomla refuse the update while the
# feed stays valid and ARS reports success.

# Identical: the local checksums provably describe the served bytes.
cwm_ars_local_matches_asset 389213 "abc123" 389213 "sha256:abc123"
assert_equals "0" "$?" "same size and digest means the local file is the served bytes"

# Different size — the cheap half. This is pkg_licenseportal 1.5.1: 392410
# served against 388404 local, which a size check alone would have caught.
cwm_ars_local_matches_asset 388404 "31d1fb0d6f36" 392410 "sha256:f7cf344d2a33"
assert_equals "1" "$?" "a size difference is enough to know they differ"

# Same size, different content. This is 1.5.0, and the reason size alone is not
# enough: identical byte counts, different bytes, hidden for two releases.
cwm_ars_local_matches_asset 389213 "72e5ae2db827" 389213 "sha256:b3c16981a684"
assert_equals "1" "$?" "equal sizes with different digests still differ"

# No digest: undecidable, not "fine". GitHub added the field recently, so an
# older release carries none — and 1.5.0 proves equal sizes prove nothing.
cwm_ars_local_matches_asset 389213 "72e5ae2db827" 389213 ""
assert_equals "2" "$?" "a missing digest is undecidable rather than a match"

cwm_ars_local_matches_asset 389213 "72e5ae2db827" 389213 "null"
assert_equals "2" "$?" "gh's literal null is treated as no digest"

# A size mismatch outranks a missing digest: already known to differ.
cwm_ars_local_matches_asset 100 "aaa" 200 ""
assert_equals "1" "$?" "a size difference decides even without a digest"

# --- The entry point refuses what the pipeline refuses ------------------------
# ars-publish.sh sourced lib/version.sh for the tag and maturity helpers but
# never asked whether the version was releasable, so `cwm-ars-publish -v
# 10.5.11-dev` reached the update server while `cwm-release 10.5.11-dev` was
# rejected at its first step (#155). The gate runs before the artifact check,
# the config reads and every network round-trip, so this exercises it without
# any of them.
ARS_WORK="$(mktemp -d)"
trap 'rm -rf "$ARS_WORK"' EXIT
echo '{}' > "${ARS_WORK}/cwm-build.config.json"

run_publish() {
    (cd "$ARS_WORK" && bash "${SCRIPT_DIR}/../../scripts/ars-publish.sh" -v "$1" -f absent.zip 2>&1)
}

assert_contains "$(run_publish 10.5.11-dev)" "Development versions cannot be released" \
    "a -dev version is refused before anything is published"

# The gate is the version, not the arguments: a releasable pre-release gets
# past it and stops at the missing artifact instead.
assert_contains "$(run_publish 10.5.11-alpha1)" "artifact not found" \
    "an -alpha version passes the gate"

# --- cwm-ars-reorder --apply needs the token user's time zone ----------------
# Every write sends each release's dates back, and ARS reads them in that
# user's zone, so without ars.timezone each run would shift every date again.
# The refusal comes before the token is read: a stub op leaves a marker when
# 1Password is asked, and fails, so no run here reaches the network.
REORDER_WORK="$(mktemp -d)"
STUB_BIN="$(mktemp -d)"
trap 'rm -rf "$ARS_WORK" "$REORDER_WORK" "$STUB_BIN"' EXIT
printf '#!/usr/bin/env bash\ntouch "%s/asked"\nexit 1\n' "$STUB_BIN" > "${STUB_BIN}/op"
chmod +x "${STUB_BIN}/op"

run_reorder() {
    rm -f "${STUB_BIN}/asked"
    printf '%s\n' "$1" > "${REORDER_WORK}/cwm-build.config.json"
    (cd "$REORDER_WORK" && ARS_API_TOKEN='' PATH="${STUB_BIN}:${PATH}" \
        bash "${SCRIPT_DIR}/../../scripts/ars-reorder.sh" --apply 2>&1)
}

asked() {
    if [ -e "${STUB_BIN}/asked" ]; then echo yes; else echo no; fi
}

assert_contains "$(run_reorder '{"ars": {"endpoint": "https://example.org", "categoryId": 7}}')" \
    "needs ars.timezone" "--apply without ars.timezone is refused"
assert_equals "no" "$(asked)" "the refusal comes before 1Password is asked"

run_reorder '{"ars": {"endpoint": "https://example.org", "categoryId": 7, "timezone": "America/Chicago"}}' > /dev/null
assert_equals "yes" "$(asked)" "with ars.timezone set, --apply goes on to the token"

# --- Security severity ------------------------------------------------------
# CWM's ARS fork stores 0 None to 4 Critical. The same names as
# ArsPublisher::SECURITY_LEVELS, refused the same way when unknown.
assert_equals "0" "$(cwm_ars_security_level none)" "none is 0"
assert_equals "1" "$(cwm_ars_security_level LOW)" "a level name in any case"
assert_equals "3" "$(cwm_ars_security_level high)" "high is 3"
assert_equals "4" "$(cwm_ars_security_level critical)" "critical is 4"
assert_contains "$(cwm_ars_security_level severe 2>&1)" "unknown security level 'severe'" "an unknown name is refused"
assert_equals "fail" "$(cwm_ars_security_level '' >/dev/null 2>&1 && echo ok || echo fail)" "an empty name is refused"

run_publish_args() {
    (cd "$ARS_WORK" && bash "${SCRIPT_DIR}/../../scripts/ars-publish.sh" "$@" 2>&1)
}

OUT="$(run_publish_args -v 10.5.11-alpha1 -f absent.zip -s severe)"
assert_contains "$OUT" "unknown security level 'severe'" "cwm-ars-publish refuses an unknown -s level"
case "$OUT" in
    *"artifact not found"*) FAIL=$((FAIL + 1)); echo "  FAIL: the level must be checked before the artifact" ;;
    *) PASS=$((PASS + 1)) ;;
esac

# Printed with its source, so a level left exported from another release shows.
assert_contains "$(ARS_SECURITY=high run_publish_args -v 10.5.11-alpha1 -f absent.zip)" \
    "Security level: high (from ARS_SECURITY)" "a level from ARS_SECURITY is printed as such"
assert_contains "$(ARS_SECURITY=high run_publish_args -v 10.5.11-alpha1 -f absent.zip -s low)" \
    "Security level: low (from -s)" "-s wins over ARS_SECURITY"

# cwm-release checks --security right after parsing, before the config is read,
# so an empty directory is enough to exercise it.
REL_WORK="$(mktemp -d)"
trap 'rm -rf "$ARS_WORK" "$REORDER_WORK" "$STUB_BIN" "$REL_WORK"' EXIT

run_release() {
    (cd "$REL_WORK" && bash "${SCRIPT_DIR}/../../scripts/release.sh" "$@" 2>&1)
}

assert_contains "$(run_release 1.2.3 --security severe)" "unknown security level 'severe'" \
    "cwm-release refuses an unknown --security level"
assert_contains "$(run_release 1.2.3 --security)" "--security needs a level" \
    "cwm-release names what a bare --security lacks"
assert_contains "$(run_release 1.2.3 --security high --tag-only)" "--tag-only publishes nothing to ARS" \
    "--security with --tag-only is refused"
assert_contains "$(ARS_SECURITY=high run_release 1.2.3)" "ignoring ARS_SECURITY=high" \
    "cwm-release ignores an exported ARS_SECURITY, and says so"

# --- The post-flight advice names a command that runs -----------------------
# No consumer defines a cwm-verify-update-stream composer script, so
# `composer cwm-verify-update-stream` stops with "Command is not defined".
RELEASE_SH="${SCRIPT_DIR}/../../scripts/release.sh"
assert_equals "0" "$(grep -c 'composer cwm-verify-update-stream' "$RELEASE_SH")" \
    "release.sh suggests no composer script that consumers lack"
assert_contains "$(cat "$RELEASE_SH")" 'composer exec -- cwm-verify-update-stream ${VERSION}' \
    "the re-check advice runs the binary through composer exec"

finish
