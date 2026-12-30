#!/bin/sh
# Install or upgrade community/librenms-akvorado inside the LibreNMS container
# using LibreNMS's normal plugin procedure (`./lnms plugin:add`).
#
# Modes:
#   prepare-repo           Copy mounted /src/plugin-pr into a local git VCS repo
#                          containing tag v0.39.1 (from git history) and tag v0.40.0
#                          (exact PR working tree) and register it in Composer.
#   install <version>      Run `./lnms plugin:add community/librenms-akvorado <version>`
#                          plus Laravel cache clears (exact documented procedure).

set -eu

MODE="${1:-}"
VERSION="${2:-}"
VCS_DIR="/tmp/akvorado-plugin-vcs"

case "$MODE" in
  prepare-repo)
    rm -rf "$VCS_DIR"
    mkdir -p "$VCS_DIR"
    cp -a /src/plugin-pr/. "$VCS_DIR/"
    cd "$VCS_DIR"
    git config user.email "e2e-ci@example.net"
    git config user.name "E2E CI"
    git config --global --add safe.directory "$VCS_DIR"
    # Ensure tag v0.39.1 exists for upgrade test (saved modes stay and count as manual)
    if ! git rev-parse -q --verify "refs/tags/v0.39.1" >/dev/null 2>&1; then
      echo "ERROR: git tag v0.39.1 is missing (checkout must use fetch-depth: 0)." >&2
      exit 1
    fi
    # Commit any uncommitted PR working-tree files so Composer VCS sees exact PR code
    if [ -n "$(git status --porcelain)" ]; then
      git add -A
      git commit -q -m "E2E snapshot of PR working tree"
    fi
    git tag -f v0.40.0 HEAD

    cd /opt/librenms
    composer config --global repositories.akvorado-flow vcs "$VCS_DIR"
    echo "Prepared local Composer VCS repository at $VCS_DIR (tags: v0.39.1, v0.40.0)"
    ;;

  install)
    if [ -z "$VERSION" ]; then
      echo "Usage: $0 install <version>" >&2
      exit 1
    fi
    cd /opt/librenms
    echo "Installing community/librenms-akvorado $VERSION via ./lnms plugin:add ..."
    ./lnms plugin:add community/librenms-akvorado "$VERSION" \
      && php artisan config:clear \
      && php artisan view:clear \
      && php artisan route:clear
    # Verify Composer actually installed the requested version (never silently stay on an older version)
    INSTALLED_VER="$(php -r '
      $j = json_decode((string) file_get_contents("/opt/librenms/vendor/composer/installed.json"), true);
      foreach (($j["packages"] ?? $j ?? []) as $p) {
        if (($p["name"] ?? "") === "community/librenms-akvorado") {
          echo ltrim((string) ($p["version"] ?? ""), "v");
          exit(0);
        }
      }
      exit(1);
    ')"
    if [ "$INSTALLED_VER" != "$VERSION" ]; then
      echo "ERROR: Expected community/librenms-akvorado $VERSION in vendor/composer/installed.json, got ${INSTALLED_VER:-missing}." >&2
      exit 1
    fi
    echo "Installed community/librenms-akvorado $VERSION successfully (verified in vendor/composer/installed.json)."
    ;;

  *)
    echo "Usage: $0 {prepare-repo|install <version>}" >&2
    exit 1
    ;;
esac
