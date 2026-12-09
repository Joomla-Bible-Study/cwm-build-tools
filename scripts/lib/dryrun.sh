#!/usr/bin/env bash
#
# Dry-run plumbing for the release pipeline.
#
# Sourceable rather than executable so the flag parsing and the command
# wrapper can be exercised by tests/shell — the same reason lib/artifacts.sh
# and lib/ars.sh exist.
#
# What is being protected here is narrow but expensive to get wrong: a
# --dry-run that quietly executes one of the nine steps anyway has tagged,
# pushed or published something the operator was told would not happen. So
# the wrapper is a single choke point, and its behaviour is pinned by tests
# rather than by reading the call sites.

# Split release.sh's top-level flags out of the argument list.
#
# Every flag is stripped in the same pass, so a caller can put any of them
# anywhere relative to the version: `release.sh --dry-run 1.2.3`,
# `release.sh 1.2.3 --skip-tests --tag-only`, and other combinations all work.
#
# Arguments:
#   The caller's "$@".
#
# An unrecognised option is an error, not a positional. `--dry-runn` used to
# fall through to CWM_ARGS, where it was ignored, and the release ran for real
# while the operator believed they had asked for a preview — which is exactly
# what happened cutting pkg_cwmscripture 1.2.2. The flag being dropped is the
# one that says "do not do any of this", so silence is the worst response.
#
# Only arguments beginning with `-` are judged. A version never does, so a
# mistyped version still reaches the semver check that already exists, with a
# better message than this function could give.
#
# Sets:
#   CWM_DRY_RUN    1 when --dry-run/-n was present, else 0.
#   CWM_SKIP_TESTS 1 when --skip-tests was present, else 0.
#   CWM_TAG_ONLY   1 when --tag-only was present, else 0.
#   CWM_PR         1 when --pr was present, else 0.
#   CWM_HELP       1 when --help/-h was present, else 0.
#   CWM_SECURITY   The level given with --security, or empty. Only the syntax
#                  is checked here; release.sh validates the level itself.
#   CWM_ARGS       Array of the non-flag arguments (may be empty).
#   CWM_BAD_FLAG   The offending option when the return status is non-zero.
#   CWM_BAD_MESSAGE What was wrong with it, when "unknown option" is not.
#
# Returns:
#   0 normally, 1 when an option is unrecognised or lacks its value.
cwm_parse_dry_run() {
    CWM_DRY_RUN=0
    CWM_SKIP_TESTS=0
    CWM_TAG_ONLY=0
    CWM_PR=0
    CWM_HELP=0
    CWM_SECURITY=''
    CWM_ARGS=()
    CWM_BAD_FLAG=''
    CWM_BAD_MESSAGE=''

    local args=("$@")
    local i=0 arg

    while [ "$i" -lt "${#args[@]}" ]; do
        arg="${args[$i]}"

        # shellcheck disable=SC2034  # CWM_SKIP_TESTS/CWM_TAG_ONLY/CWM_PR/CWM_HELP/CWM_SECURITY are read by release.sh, not this file
        case "$arg" in
            --dry-run|-n)  CWM_DRY_RUN=1 ;;
            --skip-tests)  CWM_SKIP_TESTS=1 ;;
            --tag-only)    CWM_TAG_ONLY=1 ;;
            --pr)          CWM_PR=1 ;;
            --help|-h)     CWM_HELP=1 ;;
            --security=*)  CWM_SECURITY="${arg#--security=}" ;;
            --security)
                # The level is the next argument. One starting with "-" is the
                # next flag, and taking it would swallow --dry-run, say.
                i=$((i + 1))

                if [ "$i" -lt "${#args[@]}" ] && [ "${args[$i]#-}" = "${args[$i]}" ]; then
                    CWM_SECURITY="${args[$i]}"
                fi
                ;;
            --)            ;;
            -*)            CWM_BAD_FLAG="$arg"; return 1 ;;
            *)             CWM_ARGS+=("$arg") ;;
        esac

        # shellcheck disable=SC2034  # CWM_BAD_FLAG/CWM_BAD_MESSAGE are read by release.sh, not this file
        case "$arg" in
            --security|--security=*)
                if [ -z "$CWM_SECURITY" ]; then
                    CWM_BAD_FLAG='--security'
                    CWM_BAD_MESSAGE='--security needs a level: none, low, medium, high or critical.'

                    return 1
                fi
                ;;
        esac

        i=$((i + 1))
    done

    return 0
}

# Run a command, or describe it when CWM_DRY_RUN is 1.
#
# Always called in array form — `cwm_mutate git commit -m "$msg"` — so the
# arguments are passed through untouched. Nothing is re-evaluated by a shell,
# which matters because release messages and notes carry arbitrary text.
#
# Arguments:
#   $@  The command and its arguments.
#
# Returns:
#   The command's exit status, or 0 when describing.
cwm_mutate() {
    if [ "${CWM_DRY_RUN:-0}" = "1" ]; then
        printf '  [dry-run] would run: %s\n' "$*"

        return 0
    fi

    "$@"
}

# Report a step that is being skipped wholesale under --dry-run.
#
# Used where simulating the individual commands would be misleading — the
# versions.json step stashes and switches branches, and a partially-described
# version of that reads as though the sequence were safe to interrupt.
#
# Arguments:
#   $1  What is being skipped, and why.
cwm_skip_in_dry_run() {
    printf '  [dry-run] skipped: %s\n' "$1"
}
