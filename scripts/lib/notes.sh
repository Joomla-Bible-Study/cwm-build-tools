#!/usr/bin/env bash
#
# Release-notes assembly for the release pipeline.
#
# Sourceable rather than executable so the logic can be exercised by
# tests/shell — see issue #52. Pure functions of their arguments and of
# files they are handed; fetching the generated notes from GitHub stays
# with the caller.

# Resolve the hand-written notes file for a version.
#
# The configured pattern carries a {version} placeholder, e.g.
# "build/release-notes-{version}.md". A release nobody wrote notes for is
# normal, so a missing file is not an error — it just means the generated
# notes stand alone.
#
# Arguments:
#   $1  configured pattern, may be empty (feature unconfigured)
#   $2  version
#
# Outputs:
#   The path on stdout when the file exists; nothing otherwise.
#
# Returns:
#   0 found, 1 no file (unconfigured, or nothing written for this version).
cwm_resolve_notes_file() {
    local pattern="$1" version="$2" candidate

    if [ -z "$pattern" ]; then
        return 1
    fi

    candidate="${pattern//\{version\}/$version}"

    if [ ! -f "$candidate" ]; then
        return 1
    fi

    printf '%s\n' "$candidate"
}

# Assemble the release-notes body from a hand-written file and the
# generated notes.
#
# What GitHub generates is a list of pull request titles — accurate, and
# written for us rather than for the person deciding whether to update.
# So the hand-written notes lead when they exist, and the generated list
# is kept beneath a "## Changes" heading so nothing is lost. Without a
# file, the generated notes pass through untouched.
#
# Arguments:
#   $1  path to the hand-written notes file, may be empty
#   $2  the generated notes text
#
# Outputs:
#   The assembled body on stdout.
cwm_assemble_release_notes() {
    local notes_file="$1" generated="$2"

    if [ -z "$notes_file" ] || [ ! -f "$notes_file" ]; then
        printf '%s\n' "$generated"

        return 0
    fi

    printf '%s\n\n## Changes\n\n%s\n' "$(cat "$notes_file")" "$generated"
}

# Whether a release with hand-written notes still needs its changelog entry.
#
# Step 6 generates the Joomla changelog entry from the release body when the
# changelog file has none. From hand-written notes that keeps their bullets
# but none of their paragraphs or categories, so the entry is better written
# alongside the notes; the generator skips a version that is already there.
# The release pre-flight warns while there is still time to add one.
#
# Arguments:
#   $1  path to the changelog XML, may be empty (unconfigured)
#   $2  version
#
# Returns:
#   0 the file exists and has no entry for the version, 1 otherwise.
cwm_changelog_needs_entry() {
    local changelog="$1" version="$2"

    if [ -z "$changelog" ] || [ ! -f "$changelog" ]; then
        return 1
    fi

    ! grep -qF "<version>${version}</version>" "$changelog"
}

# Whether hand-written release notes have a security section.
#
# The headings the changelog generator turns into <security>: "Security" or
# "Security fixes", at level 2 or 3, in any case. 10.7.10's notes used
# "## Security fixes". Used to warn when such a release is about to go out
# without an ARS security level, which would leave it unflagged in Joomla.
#
# Arguments:
#   $1  Path to the notes file; may be empty or missing.
#
# Returns:
#   0 when the file has such a heading, 1 otherwise.
cwm_notes_have_security_section() {
    [ -n "$1" ] && [ -f "$1" ] \
        && grep -q -i -E '^#{2,3}[[:space:]]+security([[:space:]]+fixes)?[[:space:]]*$' "$1"
}
