#!/usr/bin/env bash
# Adds the CHANGELOG.md section of an automatic security release: the same application as <previous>, rebuilt with
# fixed system packages. Stops when the Unreleased section is not empty, since those changes were never reviewed.
# Usage: .github/scripts/security-release.sh <previous version> <next version> <os-fixes.md> [<CHANGELOG.md>]
set -euo pipefail

previous="${1:?Usage: security-release.sh <previous version> <next version> <os-fixes.md> [<CHANGELOG.md>]}"
previous="${previous#v}"
next="${2:?next version missing}"
next="${next#v}"
fixes="${3:?os-fixes file missing}"
changelog="${4:-CHANGELOG.md}"
today="$(date -u +%Y-%m-%d)"

[ -s "$fixes" ] || { echo "No fixed packages listed in ${fixes}." >&2; exit 1; }
grep -q "^## \[${next}\]" "$changelog" && { echo "CHANGELOG.md already has a section for ${next}." >&2; exit 1; }
unreleased="$(awk '/^## \[Unreleased\]/ { inside = 1; next } /^## \[/ { inside = 0 } inside && NF { print }' "$changelog")"
[ -z "$unreleased" ] || { echo "The Unreleased section of CHANGELOG.md is not empty; release by hand." >&2; exit 1; }
grep -q "^\[Unreleased\]: .*/compare/v${previous}\.\.\.HEAD$" "$changelog" || { echo "The Unreleased link does not start at v${previous}." >&2; exit 1; }

section="$(mktemp)"
{
    printf '## [%s] - %s\n\n' "$next" "$today"
    printf '### Security\n'
    printf -- '- **Rebuilt images with fixed system packages.** The daily security scan found critical vulnerabilities in system packages of the published images that the distributions have already fixed. This release is the same application as %s, rebuilt with the fixed packages:\n' "$previous"
    cat "$fixes"
    printf '\n### Upgrade notes\n'
    printf -- '- Only the images were rebuilt: no database, `.env`, Compose or CLI changes.\n\n'
} >"$section"

updated="$(mktemp)"
awk -v section="$section" -v from="$previous" -v to="$next" '
    /^## \[Unreleased\]/ { print; print ""; while ((getline line < section) > 0) { print line }; skip = 1; next }
    skip && /^$/ { next }
    { skip = 0 }
    $0 ~ "^\\[Unreleased\\]: " {
        base = $0; sub(/^\[Unreleased\]: /, "", base); sub(/\/compare\/.*$/, "", base)
        print "[Unreleased]: " base "/compare/v" to "...HEAD"
        print "[" to "]: " base "/compare/v" from "...v" to
        next
    }
    { print }
' "$changelog" >"$updated"
mv "$updated" "$changelog"
rm -f "$section"
printf 'CHANGELOG.md: section %s added.\n' "$next"
