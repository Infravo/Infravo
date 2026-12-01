#!/usr/bin/env bash
# Prints the CHANGELOG.md section of a version (without its heading) and fails if there is none or it is empty.
# Usage: .github/scripts/release-notes.sh <version> [<changelog>]
set -euo pipefail

version="${1:?Usage: release-notes.sh <version> [<changelog>]}"
version="${version#v}"
changelog="${2:-CHANGELOG.md}"

[ -f "$changelog" ] || { printf 'ERROR: %s does not exist.\n' "$changelog" >&2; exit 1; }

notes="$(awk -v version="$version" '
    /^## \[/ {
        if (found) exit
        heading = $0
        sub(/^## \[/, "", heading)
        sub(/\].*$/, "", heading)
        if (heading == version) { found = 1; next }
    }
    /^\[[^]]+\]: / { if (found) exit }
    found { print }
' "$changelog" | sed -e '/./,$!d' | sed -e ':a' -e '/^\n*$/{$d;N;ba' -e '}')"

if [ -z "${notes//[[:space:]]/}" ]; then
    printf 'ERROR: %s has no entries for %s. Add a "## [%s] - YYYY-MM-DD" section with the changes before tagging.\n' "$changelog" "$version" "$version" >&2
    exit 1
fi

printf '%s\n' "$notes"
