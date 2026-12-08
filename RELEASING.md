# Release process

**English** · [Deutsch](RELEASING.de.md)

A release is created by a Git tag. The pipeline builds and checks everything; you only prepare the metadata and check the results.

## 1. Prepare

1. **Check `docker/release.meta`** (values for the release manifest):
   - `min_upgrade_from`: the oldest version that may update directly. Raise it when a migration no longer understands earlier states.
   - `requires_cli`: the oldest CLI version that can install this release. Set it to the new version as soon as the CLI (`cli/infravo`) changes for updates, e.g. new commands or a changed `.env` template.
   - `breaking`: `true` if features are removed or defaults change. The interface then warns before the update.
2. **New `.env` keys or a changed Compose file:** increase `CLI_TEMPLATE` in `cli/infravo` and add a function `env_step_<n>` that creates the missing keys with `ensure_env`. `requires_cli` must then be at least this version (the pipeline checks that).
3. **Database migrations** must run forwards and be safe to repeat after an abort; the rollback restores the backup and does not reverse migrations.
4. **Test locally:** `vendor/bin/phpunit` and `shellcheck -x -S warning cli/infravo install.sh docker/entrypoint.sh .github/scripts/*.sh`.
5. **Write the changelog:** in `CHANGELOG.md`, rename `## [Unreleased]` to `## [1.4.0] - YYYY-MM-DD`, add a new empty `## [Unreleased]` above it and update the compare links at the end. Describe every change for administrators: what is new, changed or fixed, and what to do when updating (`### Added`, `### Changed`, `### Fixed`, `### Upgrade notes`). This section becomes the release notes on GitHub; without it the release stops.
6. Merge the changes; `main` must be green.

## 2. Tag

```sh
git tag v1.4.0          # pre-release: v1.4.0-rc.1 (only goes to the 'beta' channel)
git push origin v1.4.0
```

Versions follow X.Y.Z (semantic versioning); a suffix like `-rc.1` marks a pre-release.

## 3. What the pipeline does (`.github/workflows/release.yml`)

| Step | Result |
|---|---|
| `checks` | `.github/scripts/check-release.sh`: versions in `release.meta` are valid and not newer than the release, `breaking` is valid, a changed `CLI_TEMPLATE` comes with a matching `requires_cli`; `.github/scripts/release-notes.sh` finds a non-empty section for the version in `CHANGELOG.md`. If a check fails, nothing is published. |
| `build` | Builds `infravo` (app), `infravo-web`, `infravo-updater` and `infravo-ocr` natively on amd64 and arm64 runners (no emulation), generates SBOM and provenance, scans each platform with Trivy (critical, fixable vulnerabilities abort) and pushes them by digest. |
| `images` | Combines both platforms into one multi-arch image per name, publishes it to `ghcr.io/<organization>/…` with its tags and signs the images with cosign (GitHub OIDC, no own key). |
| `release` | Creates `infravo` (CLI), `compose.yaml`, `install.sh`, `VERSION` and `release.json` (with image digests and PHP version), computes `SHA256SUMS`, signs them (`SHA256SUMS.sig`/`.pem`) and publishes everything as a GitHub release with the `CHANGELOG.md` section as its description. Pre-releases are marked as "Pre-release". |
| `channels` | Points the channel pointers (`stable`, `beta`) in the release `channels` to the new version, but never backwards. |

## 4. Check

```sh
# Signature of the checksums (adjust organization/repository)
cosign verify-blob --certificate SHA256SUMS.pem --signature SHA256SUMS.sig \
  --certificate-identity-regexp '^https://github.com/<organization>/<repository>/' \
  --certificate-oidc-issuer https://token.actions.githubusercontent.com SHA256SUMS
sha256sum -c SHA256SUMS

# Image signature
cosign verify ghcr.io/<organization>/infravo:1.4.0 \
  --certificate-identity-regexp '^https://github.com/<organization>/<repository>/' \
  --certificate-oidc-issuer https://token.actions.githubusercontent.com
```

On a test server: `infravo update check` (shows the new release), then `infravo update`. `infravo doctor` and the audit log (`update.completed`) should show no errors.

## 5. Channels

| Channel | Contains | Switch |
|---|---|---|
| `stable` (default) | finished releases only | `infravo channel stable` |
| `beta` | pre-releases as well (`-rc.1`, `-beta.2`) | `infravo channel beta` or `infravo install --channel beta` |

The pointers are the files `stable` and `beta` in the release `channels` (`…/releases/download/channels/stable`). Switching to `stable` never downgrades: an installed pre-release stays until `stable` reaches a newer version.

## 6. Corrections and recalls

- **Bug found, release not yet distributed:** delete the release and the tag, reset the pointer in the release `channels` (`gh release upload channels pointers/stable --clobber` with the previous version), merge the fix and tag again. Never reuse version numbers.
- **Bug in a distributed release:** reset the pointer to the last good version so nobody updates to it automatically, and publish a patch release (`X.Y.Z+1`). Anyone who already updated can go back with `infravo rollback` (discards newer data).
- **Vulnerability in a base image:** a new patch release is enough; the pipeline rebuilds everything on current base images.

## 7. Offline bundles

For customers without internet access, `infravo bundle create --version 1.4.0` (on a machine with Docker and internet) creates a file with the CLI, release files and all images; import with `infravo install --bundle …` or `infravo update --bundle …`. Please transfer the `.sha256` file separately.

## 8. Security monitoring

- **Daily scan** (`.github/workflows/security.yml`, 04:00 UTC, or by hand under Actions → Security scan): scans the images of the current stable release on both platforms with Trivy (critical and high, only with a fix) and runs `composer audit` and `npm audit` on `main`. Findings go into one open issue labelled `security-scan`; GitHub notifies the repository's watchers. When everything is clean again, the issue is closed. A scan that fails makes the run fail, which GitHub reports by e-mail.
- **Automatic security release:** when the only critical findings are system packages (Debian, Alpine) that already have a fix, the scan publishes the next patch release itself: it adds the CHANGELOG section, pushes it to `main`, tags it and starts the release workflow, which rebuilds all images with the fixed packages. It only does that when `main` has no changes since the published release apart from `.github/` and Markdown files, and when no newer tag is waiting for its release; otherwise it explains in the issue why it did not. Run the scan by hand with "auto_release" off to only report. If `main` is protected against direct pushes, allow the GitHub Actions bot or turn the automatic release off.
- **Dependabot** (`.github/dependabot.yml`): weekly grouped pull requests for Composer, npm, the Docker base images and GitHub Actions. Turn on "Dependabot security updates" under Settings → Code security to get security fixes as soon as an advisory is published. Nothing is merged automatically.
