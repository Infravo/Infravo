#!/usr/bin/env bash
# Checks before a release that docker/release.meta and the CLI match the version.
# Usage: .github/scripts/check-release.sh <version> [<previous tag>]
set -euo pipefail

version="${1:?Usage: check-release.sh <version> [<previous tag>]}"
version="${version#v}"
previous_tag="${2:-}"

# Reuse the version comparison from the CLI (without the call to main at the end).
lib="$(mktemp)"
sed '$d' cli/infravo >"$lib"
# shellcheck disable=SC1090
source "$lib"
rm -f "$lib"

failed=0
fail() { printf 'ERROR: %s\n' "$*" >&2; failed=1; }
meta() { sed -n "s/^$1=//p" docker/release.meta | head -n1; }
valid_version() { [[ "$1" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[A-Za-z0-9.]+)?$ ]]; }

valid_version "$version" || fail "The version '${version}' is not of the form X.Y.Z or X.Y.Z-prerelease."

for key in min_upgrade_from requires_cli; do
    value="$(meta "$key")"
    if [ -z "$value" ]; then fail "docker/release.meta has no value for $key."; continue; fi
    valid_version "$value" || { fail "$key=$value is not a valid version."; continue; }
    version_ge "$version" "$value" || fail "$key=$value is newer than the release $version."
done

breaking="$(meta breaking)"
[ "$breaking" = true ] || [ "$breaking" = false ] || fail "breaking must be true or false (found: '${breaking}')."

if [ -n "$previous_tag" ] && git rev-parse -q --verify "refs/tags/$previous_tag" >/dev/null; then
    old_template="$(git show "$previous_tag:cli/infravo" | sed -n 's/^CLI_TEMPLATE=//p' | head -n1)"
    new_template="$(sed -n 's/^CLI_TEMPLATE=//p' cli/infravo | head -n1)"
    if [ "$old_template" != "$new_template" ]; then
        printf 'Note: CLI_TEMPLATE changes from %s to %s.\n' "$old_template" "$new_template"
        version_ge "$(meta requires_cli)" "$version" || fail "CLI_TEMPLATE changed; requires_cli must be at least $version so older updaters do not half-process the release."
    fi
    old_compose="$(git show "$previous_tag:docker/compose.production.yaml" | sha256sum | cut -d' ' -f1)"
    new_compose="$(sha256sum docker/compose.production.yaml | cut -d' ' -f1)"
    if [ "$old_compose" != "$new_compose" ] && [ "$old_template" = "$new_template" ]; then
        printf 'Note: compose.production.yaml changed, but CLI_TEMPLATE did not. If new .env keys are needed, increase CLI_TEMPLATE and add env_step_<n>.\n'
    fi
fi

if [ "$failed" = 0 ]; then printf 'Release check passed: %s (min_upgrade_from=%s, requires_cli=%s, breaking=%s)\n' "$version" "$(meta min_upgrade_from)" "$(meta requires_cli)" "$breaking"; fi
exit "$failed"
