#!/usr/bin/env bash
# Points the channel pointers (release 'channels', files 'stable' and 'beta') to the new version, but never backwards.
# Usage: .github/scripts/update-channels.sh <version>   (needs gh and GH_TOKEN)
set -euo pipefail

version="${1:?Usage: update-channels.sh <version>}"
version="${version#v}"
repo="${GITHUB_REPOSITORY:?GITHUB_REPOSITORY is missing}"
lib="$(mktemp)"
sed '$d' cli/infravo >"$lib"
# shellcheck disable=SC1090
source "$lib"
rm -f "$lib"

gh release view channels --repo "$repo" >/dev/null 2>&1 \
    || gh release create channels --repo "$repo" --prerelease --title "Update channels" --notes "Pointers to the latest version per channel (stable, beta). Maintained automatically; do not delete."

channels=(beta)
case "$version" in *-*) ;; *) channels+=(stable) ;; esac

mkdir -p pointers
for channel in "${channels[@]}"; do
    current="$(gh release download channels --repo "$repo" --pattern "$channel" --output - 2>/dev/null | tr -d '[:space:]' || true)"
    if [ -z "$current" ] || version_gt "$version" "$current"; then
        printf '%s\n' "$version" >"pointers/$channel"
        gh release upload channels "pointers/$channel" --repo "$repo" --clobber
        printf 'Channel %s: %s -> %s\n' "$channel" "${current:-empty}" "$version"
    else
        printf 'Channel %s stays at %s (newer than %s)\n' "$channel" "$current" "$version"
    fi
done
