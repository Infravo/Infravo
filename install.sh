#!/bin/sh
# Installer for the Infravo CLI.
#   curl -fsSL https://get.infravo.de | sudo sh
# Options via environment variables: INFRAVO_VERSION (default: latest), INFRAVO_RELEASE_BASE, INFRAVO_BIN_DIR, INFRAVO_HOME.
# Further arguments are passed on to 'infravo install', e.g.  … | sudo sh -s -- --domain infravo.example.com
set -eu

VERSION="${INFRAVO_VERSION:-latest}"
BASE="${INFRAVO_RELEASE_BASE:-https://github.com/infravo/infravo/releases}"
BIN_DIR="${INFRAVO_BIN_DIR:-/usr/local/bin}"

say() { printf '==> %s\n' "$*"; }
fail() { printf 'xx %s\n' "$*" >&2; exit 1; }

command -v docker >/dev/null 2>&1 || fail "Docker is not installed. Instructions: https://docs.docker.com/engine/install/"
docker compose version >/dev/null 2>&1 || fail "'docker compose' (version 2) is missing."
command -v curl >/dev/null 2>&1 || command -v wget >/dev/null 2>&1 || fail "curl or wget is required."

url() {
    if [ "$VERSION" = latest ]; then printf '%s/latest/download/%s' "$BASE" "$1"; else printf '%s/download/v%s/%s' "$BASE" "${VERSION#v}" "$1"; fi
}

get() {
    if command -v curl >/dev/null 2>&1; then curl -fsSL --retry 3 --connect-timeout 10 -o "$2" "$1"; else wget -q -O "$2" "$1"; fi
}

sha256() {
    if command -v sha256sum >/dev/null 2>&1; then sha256sum "$1" | awk '{print $1}'; else shasum -a 256 "$1" | awk '{print $1}'; fi
}

tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT

if [ -n "${INFRAVO_SOURCE_DIR:-}" ]; then
    say "Loading the Infravo CLI from $INFRAVO_SOURCE_DIR"
    cp "$INFRAVO_SOURCE_DIR/infravo" "$tmp/infravo"
else
    say "Downloading the Infravo CLI ($VERSION)"
    get "$(url infravo)" "$tmp/infravo" || fail "The CLI could not be downloaded ($(url infravo))."
    get "$(url SHA256SUMS)" "$tmp/SHA256SUMS" || fail "SHA256SUMS could not be downloaded."
    expected="$(awk '$2 == "infravo" || $2 == "*infravo" {print $1}' "$tmp/SHA256SUMS")"
    [ -n "$expected" ] && [ "$expected" = "$(sha256 "$tmp/infravo")" ] || fail "The checksum of the CLI does not match. Aborting."
    say "Checksum verified"
fi

mkdir -p "$BIN_DIR" 2>/dev/null || true
if [ -w "$BIN_DIR" ]; then
    install -m 0755 "$tmp/infravo" "$BIN_DIR/infravo"
else
    fail "No write permission for $BIN_DIR. Please run with sudo or set INFRAVO_BIN_DIR."
fi
say "Installed: $BIN_DIR/infravo"

if [ "$#" -gt 0 ] || [ -r /dev/tty ]; then
    say "Starting the setup (cancel with Ctrl+C; later: infravo install)"
    if [ "$VERSION" != latest ]; then set -- --version "${VERSION#v}" "$@"; fi
    exec "$BIN_DIR/infravo" install "$@"
fi
printf 'Continue with:  infravo install\n'
