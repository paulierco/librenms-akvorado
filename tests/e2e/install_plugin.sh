#!/bin/sh
# Install, move, and verify paulierco/librenms-akvorado inside the LibreNMS container
# using LibreNMS's normal plugin procedure (`./lnms plugin:add`, `./lnms plugin:remove`)
# and the `git` Composer repository type (matching README.md).
#
# Modes:
#   prepare-repo                      Copy /src/plugin-pr into a local git repo with
#                                     tag v0.40.0 (community/librenms-akvorado) on the
#                                     default branch `main` and tag v0.40.1 (PR working tree,
#                                     paulierco/librenms-akvorado) on a separate ref, then
#                                     register it with Composer using type `git`.
#   switch-default-to-new             Move default branch `main` to v0.40.1 and clear Composer cache.
#   register-git                      Register the local repo with Composer using type `git`.
#   install <package> <version>       Run `./lnms plugin:add <package> <version>` + cache clears.
#   remove <package>                  Run `./lnms plugin:remove <package>`.
#   run-doc-block <marker>            Execute the exact shell block after <!-- e2e:<marker> -->
#                                     from docs/upgrade-from-community-name.md verbatim.
#   daily-plugins-step <expect>       Run LibreNMS daily.sh's exact plugin step
#                                     (`expect-pass` or `expect-fail`).
#   assert-plugins-json <pkg> <ver>   Assert composer.plugins.json requires ONLY <pkg>:<ver>.
#   assert-repo-unset                 Assert global repositories.akvorado-flow is removed.
#   assert-backup-perms               Assert ~/librenms-plugins-backup.sql is mode 0600 and non-empty.

set -eu

MODE="${1:-}"
VCS_DIR="/tmp/akvorado-plugin-vcs"
DOC_FILE="/src/plugin-pr/docs/upgrade-from-community-name.md"

verify_installed_pkg() {
  PKG="$1"
  VER="$2"
  INSTALLED_VER="$(php -r '
    $pkg = $argv[1];
    $j = json_decode((string) file_get_contents("/opt/librenms/vendor/composer/installed.json"), true);
    foreach (($j["packages"] ?? $j ?? []) as $p) {
      if (($p["name"] ?? "") === $pkg) {
        echo ltrim((string) ($p["version"] ?? ""), "v");
        exit(0);
      }
    }
    exit(1);
  ' "$PKG" || true)"
  if [ "$INSTALLED_VER" != "$VER" ]; then
    echo "ERROR: Expected $PKG $VER in vendor/composer/installed.json, got ${INSTALLED_VER:-missing}." >&2
    exit 1
  fi
}

verify_absent_pkg() {
  PKG="$1"
  if php -r '
    $pkg = $argv[1];
    $j = json_decode((string) file_get_contents("/opt/librenms/vendor/composer/installed.json"), true);
    foreach (($j["packages"] ?? $j ?? []) as $p) {
      if (($p["name"] ?? "") === $pkg) {
        exit(0);
      }
    }
    exit(1);
  ' "$PKG"; then
    echo "ERROR: Package $PKG is still present in vendor/composer/installed.json." >&2
    exit 1
  fi
}

case "$MODE" in
  prepare-repo)
    rm -rf "$VCS_DIR"
    mkdir -p "$VCS_DIR"
    cp -a /src/plugin-pr/. "$VCS_DIR/"
    cd "$VCS_DIR"
    git config user.email "e2e-ci@example.net"
    git config user.name "E2E CI"
    git config --global --add safe.directory "$VCS_DIR"
    if ! git rev-parse -q --verify "refs/tags/v0.40.0" >/dev/null 2>&1; then
      echo "ERROR: git tag v0.40.0 is missing (checkout must use fetch-depth: 0)." >&2
      exit 1
    fi
    # Tag the exact PR working tree as v0.40.1 on a separate branch
    git checkout -q -B v0401-pr
    if [ -n "$(git status --porcelain)" ]; then
      git add -A
      git commit -q -m "E2E snapshot of v0.40.1 PR working tree"
    fi
    git tag -f v0.40.1 HEAD

    # Put v0.40.0 (old package name community/librenms-akvorado) on the default branch `main`
    git checkout -q -B main v0.40.0
    OLD_NAME="$(php -r '$j = json_decode((string) file_get_contents("composer.json"), true); echo $j["name"] ?? "";')"
    if [ "$OLD_NAME" != "community/librenms-akvorado" ]; then
      echo "ERROR: Expected default branch v0.40.0 composer.json name community/librenms-akvorado, got $OLD_NAME" >&2
      exit 1
    fi

    cd /opt/librenms
    composer clear-cache >/dev/null 2>&1 || true
    composer config --global repositories.akvorado-flow git "$VCS_DIR"
    echo "Prepared local Composer git repository at $VCS_DIR (default branch main=v0.40.0 [$OLD_NAME]; tag v0.40.1 ready)"
    ;;

  switch-default-to-new)
    cd "$VCS_DIR"
    git checkout -q -B main v0.40.1
    NEW_NAME="$(php -r '$j = json_decode((string) file_get_contents("composer.json"), true); echo $j["name"] ?? "";')"
    if [ "$NEW_NAME" != "paulierco/librenms-akvorado" ]; then
      echo "ERROR: Expected switched default branch v0.40.1 composer.json name paulierco/librenms-akvorado, got $NEW_NAME" >&2
      exit 1
    fi
    cd /opt/librenms
    composer clear-cache >/dev/null 2>&1 || true
    echo "Switched default branch main of $VCS_DIR to v0.40.1 ($NEW_NAME) and cleared Composer cache."
    ;;

  register-git)
    cd /opt/librenms
    composer config --global repositories.akvorado-flow git "$VCS_DIR"
    composer clear-cache >/dev/null 2>&1 || true
    echo "Registered Composer git repository akvorado-flow -> $VCS_DIR"
    ;;

  install)
    PKG="${2:-}"
    VER="${3:-}"
    if [ -z "$PKG" ] || [ -z "$VER" ]; then
      echo "Usage: $0 install <package> <version>" >&2
      exit 1
    fi
    cd /opt/librenms
    echo "Installing $PKG $VER via ./lnms plugin:add ..."
    ./lnms plugin:add "$PKG" "$VER" \
      && php artisan config:clear \
      && php artisan view:clear \
      && php artisan route:clear
    verify_installed_pkg "$PKG" "$VER"
    echo "Installed $PKG $VER successfully (verified in vendor/composer/installed.json)."
    ;;

  remove)
    PKG="${2:-}"
    if [ -z "$PKG" ]; then
      echo "Usage: $0 remove <package>" >&2
      exit 1
    fi
    cd /opt/librenms
    ./lnms plugin:remove "$PKG"
    verify_absent_pkg "$PKG"
    echo "Removed $PKG successfully."
    ;;

  run-doc-block)
    MARKER="${2:-}"
    if [ -z "$MARKER" ]; then
      echo "Usage: $0 run-doc-block <marker>" >&2
      exit 1
    fi
    TMP_SCRIPT="/tmp/akv-doc-block-${MARKER}.sh"
    php -r '
      $file = $argv[1];
      $marker = $argv[2];
      $md = (string) file_get_contents($file);
      $pattern = "/<!--\\s*e2e:" . preg_quote($marker, "/") . "\\s*-->\\s*(?:~~~|```)sh\\r?\\n(.*?)\\r?\\n(?:~~~|```)/s";
      if (! preg_match($pattern, $md, $m)) {
          fwrite(STDERR, "ERROR: Could not find <!-- e2e:$marker --> sh block in $file\n");
          exit(1);
      }
      echo $m[1] . "\n";
    ' "$DOC_FILE" "$MARKER" > "$TMP_SCRIPT"
    echo "=== Executing verbatim doc block [$MARKER] ==="
    cat "$TMP_SCRIPT"
    echo "=== Output [$MARKER] ==="
    cd /opt/librenms
    set +e
    sh -eu "$TMP_SCRIPT"
    RC=$?
    set -e
    rm -f "$TMP_SCRIPT"
    if [ "$RC" -ne 0 ]; then
      echo "ERROR: Doc block [$MARKER] failed with exit code $RC" >&2
      exit "$RC"
    fi
    echo "=== Completed doc block [$MARKER] (exit 0) ==="
    ;;

  daily-plugins-step)
    EXPECT="${2:-expect-pass}"
    cd /opt/librenms
    BAK_DIR="$(mktemp -d)"
    cp composer.json "$BAK_DIR/composer.json"
    cp composer.lock "$BAK_DIR/composer.lock"
    PLUGINS="$(php daily.php -f composer_get_plugins)"
    echo "daily.sh composer_get_plugins => [$PLUGINS]"
    OUT_FILE="$BAK_DIR/daily-step.log"
    set +e
    (
      set -e
      if [ -n "$PLUGINS" ]; then
        # Exact lines from LibreNMS 26.12.2 daily.sh post-pull:
        # shellcheck disable=SC2086
        FORCE=1 php scripts/composer_wrapper.php --no-interaction require --update-no-dev --no-install $PLUGINS
      fi
      php scripts/composer_wrapper.php --no-interaction install --no-dev
    ) >"$OUT_FILE" 2>&1
    RC=$?
    set -e
    if [ "$EXPECT" = "expect-fail" ]; then
      cp "$BAK_DIR/composer.json" composer.json
      cp "$BAK_DIR/composer.lock" composer.lock
      echo "=== TEST D EXACT DAILY.SH ERROR (exit=$RC) ==="
      cat "$OUT_FILE"
      echo "=== END TEST D ERROR ==="
      rm -rf "$BAK_DIR"
      if [ "$RC" -eq 0 ]; then
        echo "ERROR: Test D expected daily.sh plugin step to fail with old package name, but it exited 0!" >&2
        exit 1
      fi
      exit 0
    fi
    cat "$OUT_FILE"
    rm -rf "$BAK_DIR"
    if [ "$RC" -ne 0 ]; then
      echo "ERROR: Test C expected daily.sh plugin step to succeed, but it exited $RC!" >&2
      exit "$RC"
    fi
    verify_installed_pkg "paulierco/librenms-akvorado" "0.40.1"
    verify_absent_pkg "community/librenms-akvorado"
    echo "PASS Test C: daily.sh plugin step succeeded with paulierco/librenms-akvorado:0.40.1."
    ;;

  assert-plugins-json)
    PKG="${2:-}"
    VER="${3:-}"
    cd /opt/librenms
    php -r '
      require "/opt/librenms/vendor/autoload.php";
      $file = \LibreNMS\ComposerHelper::getPluginsFile();
      if (! is_file($file)) {
          fwrite(STDERR, "ERROR: Plugins file not found: $file\n");
          exit(1);
      }
      $json = json_decode((string) file_get_contents($file), true);
      $req = is_array($json["require"] ?? null) ? $json["require"] : [];
      echo "Plugins file ($file): " . json_encode($req) . "\n";
      if (count($req) !== 1 || ($req[$argv[1]] ?? null) !== $argv[2]) {
          fwrite(STDERR, "ERROR: Expected ONLY {$argv[1]}:{$argv[2]} in $file, got " . json_encode($req) . "\n");
          exit(1);
      }
      if (array_key_exists("community/librenms-akvorado", $req)) {
          fwrite(STDERR, "ERROR: Old package name community/librenms-akvorado still present in $file\n");
          exit(1);
      }
    ' "$PKG" "$VER"
    ;;

  assert-repo-unset)
    cd /opt/librenms
    if composer config --global repositories.akvorado-flow >/dev/null 2>&1; then
      echo "ERROR: Global Composer repository repositories.akvorado-flow is still configured!" >&2
      exit 1
    fi
    echo "PASS: Global Composer repository repositories.akvorado-flow is unset."
    ;;

  assert-backup-perms)
    BACKUP_PATH="$(sh -c 'printf %s ~/librenms-plugins-backup.sql')"
    php -r '
      $file = $argv[1];
      if (! is_file($file)) {
          fwrite(STDERR, "ERROR: Backup file missing: $file\n");
          exit(1);
      }
      clearstatcache(true, $file);
      $size = filesize($file);
      $mode = fileperms($file) & 0777;
      $owner = fileowner($file);
      $uid = function_exists("posix_geteuid") ? posix_geteuid() : $owner;
      $body = (string) file_get_contents($file);
      if ($size <= 0 || ! str_contains($body, "INSERT INTO")) {
          fwrite(STDERR, "ERROR: Backup file is empty or missing INSERT INTO: $file (size=$size)\n");
          exit(1);
      }
      if ($mode !== 0600) {
          fwrite(STDERR, sprintf("ERROR: Expected mode 0600 on %s, got %04o\n", $file, $mode));
          exit(1);
      }
      if ($owner !== $uid) {
          fwrite(STDERR, "ERROR: Backup file owner ($owner) != current uid ($uid)\n");
          exit(1);
      }
      if (! str_contains($body, "akvorado-flow")) {
          fwrite(STDERR, "ERROR: Backup file does not contain akvorado-flow row\n");
          exit(1);
      }
      echo sprintf("PASS backup file %s verified (size=%d, mode=%04o, owned by uid %d, contains plugins dump).\n", $file, $size, $mode, $owner);
    ' "$BACKUP_PATH"
    ;;

  *)
    echo "Usage: $0 {prepare-repo|switch-default-to-new|register-git|install <pkg> <ver>|remove <pkg>|run-doc-block <marker>|daily-plugins-step <expect>|assert-plugins-json <pkg> <ver>|assert-repo-unset|assert-backup-perms}" >&2
    exit 1
    ;;
esac
