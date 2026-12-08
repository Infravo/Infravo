#!/usr/bin/env bash
# Turns the results of the daily security scan into a Markdown report for the GitHub issue.
# Usage: .github/scripts/security-report.sh <results dir> <version> <report.md> <os-fixes.md>
#   <results dir>/trivy/<image>-<arch>.json   Trivy JSON per image and platform
#   <results dir>/composer-audit.json         composer audit --format=json
#   <results dir>/npm-audit.json              npm audit --json
# Prints key=value lines (for $GITHUB_OUTPUT):
#   total             number of findings in the report
#   critical          number of critical image findings
#   critical_os_only  true when there are critical image findings and all of them are in system packages, so a rebuild fixes them
#   fingerprint       changes whenever the set of findings changes
set -euo pipefail

dir="${1:?Usage: security-report.sh <results dir> <version> <report.md> <os-fixes.md>}"
version="${2:?version missing}"
report="${3:?report path missing}"
os_fixes="${4:?os-fixes path missing}"

# Prints table rows; e escapes a value for a Markdown table cell.
cell() { jq -r 'def e: tostring | gsub("\\|"; "\\|") | gsub("[\r\n]+"; " "); '"$1"; }
sha() { if command -v sha256sum >/dev/null; then sha256sum; else shasum -a 256; fi; }

# Image findings, one row per image, package, vulnerability and versions; platforms are merged.
image_rows='[]'
images_checked=0
for file in "$dir"/trivy/*.json; do
    [ -e "$file" ] || continue
    name="$(basename "$file" .json)"
    rows="$(jq --arg image "${name%-*}" --arg platform "${name##*-}" '[(.Results // [])[] | . as $result | ($result.Vulnerabilities // [])[]
        | {image: $image, platform: $platform, class: $result.Class, pkg: .PkgName, id: .VulnerabilityID, severity: .Severity,
           installed: .InstalledVersion, fixed: (.FixedVersion // ""), title: (.Title // "")}]' "$file")"
    image_rows="$(jq -n --argjson all "$image_rows" --argjson rows "$rows" '$all + $rows')"
    images_checked=$((images_checked + 1))
done
image_rows="$(jq '[group_by([.image, .pkg, .id, .installed, .fixed])[] | .[0] + {platforms: (map(.platform) | unique | join(", "))}]
    | sort_by((if .severity == "CRITICAL" then 0 else 1 end), .image, .pkg, .id)' <<<"$image_rows")"

composer_rows='null'
if jq -e . "$dir/composer-audit.json" >/dev/null 2>&1; then
    composer_rows="$(jq '[(.advisories // {}) | to_entries[] | .value[]
        | {pkg: .packageName, title: (.title // ""), cve: (.cve // "-"), link: (.link // ""), severity: (.severity // "-")}]' "$dir/composer-audit.json")"
fi
npm_rows='null'
if jq -e . "$dir/npm-audit.json" >/dev/null 2>&1; then
    npm_rows="$(jq '[(.vulnerabilities // {}) | to_entries[] | .value | select(.severity == "high" or .severity == "critical")
        | {pkg: .name, severity, range: (.range // "-"), fix: (if .fixAvailable == false then "no" else "yes" end)}]' "$dir/npm-audit.json")"
fi

image_count="$(jq length <<<"$image_rows")"
composer_count="$(jq 'if . == null then 0 else length end' <<<"$composer_rows")"
npm_count="$(jq 'if . == null then 0 else length end' <<<"$npm_rows")"
critical="$(jq '[.[] | select(.severity == "CRITICAL")] | length' <<<"$image_rows")"
critical_os_only="$(jq '([.[] | select(.severity == "CRITICAL")] | length > 0) and all(.[] | select(.severity == "CRITICAL"); .class == "os-pkgs")' <<<"$image_rows")"

{
    printf '<!-- security-scan -->\n'
    printf 'Daily security scan of release **%s** and of `main`.\n\n' "$version"
    printf '## Images\n\n'
    if [ "$images_checked" -eq 0 ]; then
        printf 'Not checked: the image scans produced no results.\n\n'
    elif [ "$image_count" -eq 0 ]; then
        printf 'No critical or high vulnerabilities with a fix (%s scans, every image on every platform).\n\n' "$images_checked"
    else
        printf 'Critical and high vulnerabilities that already have a fix. The release scan stops a release on critical ones.\n\n'
        printf '| Image | Package | Vulnerability | Severity | Installed | Fixed | Platforms | Title |\n|---|---|---|---|---|---|---|---|\n'
        cell '.[] | "| \(.image|e) | `\(.pkg|e)` | \(.id|e) | \(.severity|e) | \(.installed|e) | \(.fixed|e) | \(.platforms|e) | \(.title|e) |"' <<<"$image_rows"
        printf '\n'
    fi
    printf '## Composer (main)\n\n'
    if [ "$composer_rows" = 'null' ]; then
        printf 'Not checked: composer audit produced no result.\n\n'
    elif [ "$composer_count" -eq 0 ]; then
        printf 'No advisories.\n\n'
    else
        printf '| Package | Advisory | CVE | Severity |\n|---|---|---|---|\n'
        cell '.[] | "| `\(.pkg|e)` | [\(.title|e)](\(.link|e)) | \(.cve|e) | \(.severity|e) |"' <<<"$composer_rows"
        printf '\n'
    fi
    printf '## npm (main, production dependencies, high and critical)\n\n'
    if [ "$npm_rows" = 'null' ]; then
        printf 'Not checked: npm audit produced no result.\n\n'
    elif [ "$npm_count" -eq 0 ]; then
        printf 'No advisories.\n\n'
    else
        printf '| Package | Severity | Affected | Fix available |\n|---|---|---|---|\n'
        cell '.[] | "| `\(.pkg|e)` | \(.severity|e) | \(.range|e) | \(.fix|e) |"' <<<"$npm_rows"
        printf '\n'
    fi
} >"$report"

{
    jq -r '[.[] | select(.severity == "CRITICAL")] | group_by([.image, .pkg, .installed, .fixed])[]
        | "  - `\(.[0].pkg)` \(.[0].installed) → \(.[0].fixed) in the image `\(.[0].image)` (\(map(.id) | unique | join(", ")))"' <<<"$image_rows"
} >"$os_fixes"

fingerprint="$(jq -c -n --argjson images "$image_rows" --argjson composer "$composer_rows" --argjson npm "$npm_rows" \
    '[$images[]? | [.image, .pkg, .id, .fixed]] + [$composer[]? | [.pkg, .title]] + [$npm[]? | [.pkg, .severity]] | sort' | sha | cut -c1-16)"

printf 'total=%s\n' "$((image_count + composer_count + npm_count))"
printf 'critical=%s\n' "$critical"
printf 'critical_os_only=%s\n' "$critical_os_only"
printf 'fingerprint=%s\n' "$fingerprint"
