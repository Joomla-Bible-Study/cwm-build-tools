#!/usr/bin/env bash
#
# vendor:check's vendorCheck.hold: a package deliberately kept on its current
# major. Proclaim keeps phpmd and pdepend on 2.x, and without a hold its weekly
# report failed on their 3.x majors forever, so the tracking issue could never
# close and its updates carried no signal.
#
# A hold covers the next major only. An update inside the held major still
# fails the check, so a hold can never hide a patch.

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=helpers.sh
source "${SCRIPT_DIR}/helpers.sh"

ROOT="$(cd "${SCRIPT_DIR}/../.." && pwd)"
CHECK="${ROOT}/templates/vendor-check.js"

WORK="$(mktemp -d)"
trap 'rm -rf "${WORK}"' EXIT

# --- heldStatus(), the decision itself ----------------------------------------
# Pulled out of the file, as vendor-check-scope.test.sh does: the script runs
# when loaded, so it can't be required.

status() {
    node -e '
        const fs  = require("fs");
        const src = fs.readFileSync(process.argv[1], "utf8");
        const cut = name => { const from = src.indexOf("function " + name); return src.slice(from, src.indexOf("\n}", from) + 2); };
        const HOLDS = { "phpmd/phpmd": "staying on 2.x" };
        eval(cut("majorOf") + cut("heldStatus"));
        const [name, current, latest, same] = process.argv.slice(2);
        const row = heldStatus(name, current, latest, same === "-" ? null : same);
        console.log(row.status + " " + row.counts + " " + row.latest);
    ' "${CHECK}" "$@"
}

assert_equals "✗ Update true 3.1.0" "$(status pdepend/pdepend 2.16.2 3.1.0 -)" "an unheld package's major is an update"
assert_equals "⏸ held false 3.0.0" "$(status phpmd/phpmd 2.15.0 3.0.0 -)" "a held package's next major is held"
assert_equals "✗ Update true 2.15.1" "$(status phpmd/phpmd 2.15.0 3.0.0 2.15.1)" "an update inside the held major still counts"
assert_equals "✗ Update true 2.16.0" "$(status phpmd/phpmd 2.15.0 2.16.0 -)" "a held package's minor is an update"
assert_equals "⏸ held false v3.0.0" "$(status phpmd/phpmd v2.15.0 v3.0.0 v2.15.0)" "a v prefix is read, and 'wanted' equal to current is no update"

# --- The whole script, against stub composer and npm --------------------------
# Each case sets what the stubs answer, then reads the rows and the exit code.

PROJECT="${WORK}/project"
STUBS="${WORK}/bin"
mkdir -p "${PROJECT}" "${STUBS}"
echo '{"require-dev": {"phpmd/phpmd": "^2.15"}}' > "${PROJECT}/composer.json"
echo '{"packages": [], "packages-dev": []}' > "${PROJECT}/composer.lock"
echo '{"devDependencies": {"eslint": "^9.0.0"}}' > "${PROJECT}/package.json"
cat > "${PROJECT}/cwm-build.config.json" <<'CONFIG'
{"vendorCheck": {"hold": {"phpmd/phpmd": "PhpStorm runs phpmd 2", "eslint": "eslint 10 needs a config rewrite"}}}
CONFIG

cat > "${STUBS}/composer" <<'STUB'
#!/usr/bin/env bash
case " $* " in
    *" outdated "*"--minor-only"*) if [ -n "${STUB_MINOR:-}" ]; then printf '%s' "${STUB_MINOR}"; else printf '{"installed":[]}'; fi ;;
    *" outdated "*) if [ -n "${STUB_OUTDATED:-}" ]; then printf '%s' "${STUB_OUTDATED}"; else printf '{"installed":[]}'; fi ;;
    *" audit "*) printf '{"advisories":{}}' ;;
esac
STUB
cat > "${STUBS}/npm" <<'STUB'
#!/usr/bin/env bash
case " $* " in
    *" outdated "*) if [ -n "${STUB_NPM:-}" ]; then printf '%s' "${STUB_NPM}"; exit 1; fi; printf '{}' ;;
    *" audit "*) printf '{"vulnerabilities":{}}' ;;
esac
STUB
chmod +x "${STUBS}/composer" "${STUBS}/npm"

PHPMD_MAJOR='{"installed":[{"name":"phpmd/phpmd","version":"2.15.0","latest":"3.0.0"}]}'
ESLINT_MAJOR='{"eslint":{"current":"9.1.0","wanted":"9.1.0","latest":"10.0.0"}}'

run() {
    (cd "${PROJECT}" && PATH="${STUBS}:${PATH}" node "${CHECK}" 2>&1; echo "exit=$?")
}

OUT="$(STUB_OUTDATED="${PHPMD_MAJOR}" STUB_NPM="${ESLINT_MAJOR}" run)"
assert_contains "${OUT}" "exit=0" "only held majors outstanding: the check passes"
assert_contains "${OUT}" "⏸ held" "a held row is marked held"
assert_contains "${OUT}" "phpmd/phpmd is held on its current major: PhpStorm runs phpmd 2" "with the reason the config gives"
assert_contains "${OUT}" "eslint is held on its current major: eslint 10 needs a config rewrite" "for npm dev dependencies too"

OUT="$(STUB_OUTDATED="${PHPMD_MAJOR}" STUB_MINOR='{"installed":[{"name":"phpmd/phpmd","version":"2.15.0","latest":"2.15.1"}]}' run)"
assert_contains "${OUT}" "exit=1" "an update inside a held major fails the check"
assert_contains "${OUT}" "2.15.1" "and names the update inside the major"

OUT="$(STUB_OUTDATED='{"installed":[{"name":"pdepend/pdepend","version":"2.16.2","latest":"3.1.0"}]}' run)"
assert_contains "${OUT}" "exit=1" "an unheld package's major still fails the check"

OUT="$(STUB_NPM='{"eslint":{"current":"9.1.0","wanted":"9.2.0","latest":"10.0.0"}}' run)"
assert_contains "${OUT}" "exit=1" "npm's wanted, inside the held major, fails the check"

finish
