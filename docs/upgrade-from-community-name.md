# Moving from `community/librenms-akvorado` to `paulierco/librenms-akvorado`

Starting with `v0.40.1`, the Composer package name is **`paulierco/librenms-akvorado`** (previously `community/librenms-akvorado`) so new users can install it directly from Packagist with a single command.

Nothing else changed: the LibreNMS plugin name (`akvorado-flow`), PHP namespace, database settings, environment variables, routes, permissions, and Artisan commands stay identical.

## Why existing installs must move

Composer reads `composer.json` from the repository's default branch (`main`) and uses that package name for every tag. Once the default branch uses `paulierco/librenms-akvorado`, Composer finds all versions only under the new name. The old `community/librenms-akvorado` name stops resolving — including during LibreNMS's nightly `daily.sh` update.

When LibreNMS runs `daily.sh` while `community/librenms-akvorado` is still listed in `composer.plugins.json`, the plugin update step fails with (exit code `2`):

```text
Running composer update community/librenms-akvorado
> LibreNMS\ComposerHelper::preUpdate
Loading composer repositories with package information
Updating dependencies
Your requirements could not be resolved to an installable set of packages.

  Problem 1
    - Root composer.json requires community/librenms-akvorado 0.40.0 (exact version match: 0.40.0 or 0.40.0.0), found community/librenms-akvorado[v0.40.0] in the lock file but not in remote repositories, make sure you avoid updating this package to keep the one from the lock file.

Running update with --no-dev does not mean require-dev is ignored, it just means the packages will not be installed. If dev requirements are blocking the update you have to resolve those problems.

Installation failed, reverting ./composer.json and ./composer.lock to their original content.
```

## 1. Back up your plugin settings first

Run all commands below in your LibreNMS directory (usually `/opt/librenms`) as the `librenms` user, not as `root`.

> **Security note:** The backup file (`~/librenms-plugins-backup.sql`) dumps LibreNMS's `plugins` table and **can contain your encrypted Akvorado bearer token**. `umask 077` and `chmod 600` ensure only the `librenms` user can read it. Delete the file once you have confirmed the upgrade worked.

<!-- e2e:backup -->
~~~sh
(
  umask 077
  set -a
  . ./.env
  set +a
  printf '[client]\nuser=%s\npassword=%s\n' "$DB_USERNAME" "$DB_PASSWORD" > ~/librenms-my.cnf
  if [ -n "${DB_SOCKET:-}" ]; then
    printf 'socket=%s\n' "$DB_SOCKET" >> ~/librenms-my.cnf
  else
    printf 'host=%s\nport=%s\n' "${DB_HOST:-127.0.0.1}" "${DB_PORT:-3306}" >> ~/librenms-my.cnf
  fi
  mysqldump --defaults-extra-file=~/librenms-my.cnf --single-transaction --no-tablespaces "$DB_DATABASE" plugins > ~/librenms-plugins-backup.sql
  rm -f ~/librenms-my.cnf
  chmod 600 ~/librenms-plugins-backup.sql
)
grep -q akvorado-flow ~/librenms-plugins-backup.sql && echo "Backup OK" || echo "BACKUP FAILED - do not continue"
~~~

Keep the round brackets around the commands. They keep the strict file permissions and the database password out of the rest of your session. Otherwise, the web server might not be able to read the newly installed files.

**Continue only if you see `Backup OK`.** If the backup failed, your database password probably contains special characters. Make the backup with a password prompt instead (use your own database user and name):

~~~sh
(umask 077; mysqldump -u librenms -p --single-transaction --no-tablespaces librenms plugins > ~/librenms-plugins-backup.sql)
grep -q akvorado-flow ~/librenms-plugins-backup.sql && echo "Backup OK" || echo "BACKUP FAILED - do not continue"
~~~

To restore a backup in this case, use `mysql -u librenms -p librenms < ~/librenms-plugins-backup.sql`.

On MariaDB systems, a stderr notice saying `mysqldump: Deprecated program name` is harmless and does not affect the backup file.

## 2. Switch to the new package name

**Warning: Do not open the Plugin Admin page (`Overview → Plugins → Plugin Admin`) between `plugin:remove` and `plugin:add`. When that page opens, LibreNMS calls `PluginManager::cleanupPlugins()`, which deletes the database settings of any v2 plugin that is not currently installed — including your Akvorado URL, token, exporter map, record modes, and custom port names.**

Run these commands directly after the backup, without visiting the Plugin Admin page in between:

<!-- e2e:move -->
~~~sh
./lnms plugin:remove community/librenms-akvorado
./lnms plugin:add paulierco/librenms-akvorado 0.40.1 && php artisan config:clear && php artisan view:clear && php artisan route:clear
~~~

## 3. Check that it worked

Verify from the command line that `composer.plugins.json` lists only `paulierco/librenms-akvorado` (not `community/librenms-akvorado`):

<!-- e2e:verify-cli -->
~~~sh
grep -n "librenms-akvorado" "${LIBRENMS_COMPOSER_PLUGINS:-composer.plugins.json}"
~~~

Expected output contains only `"paulierco/librenms-akvorado": "0.40.1"`.

Then verify in the LibreNMS web UI:

1. Open **Overview → Plugins → Plugin Admin** and confirm **akvorado-flow** is still enabled.
2. Open **Overview → Plugins → Akvorado — Settings** and confirm your saved Akvorado URL, token status, exporter map, record modes, custom port names, and MCP toggle are intact, then select **Test saved connection**.
3. Open a device's **Akvorado** tab and confirm flow data loads. If you use the built-in MCP server, confirm your client call still succeeds with its existing token.
4. Once verified, remove the backup file: `rm -f ~/librenms-plugins-backup.sql`.

## 4. Remove the old Composer repository entry

If your server can reach Packagist, remove the old `akvorado-flow` global Composer repository entry after moving:

<!-- e2e:remove-repo -->
~~~sh
./scripts/composer_wrapper.php config --global --unset repositories.akvorado-flow
~~~

If your LibreNMS server cannot reach Packagist, keep the `git` repository entry from the collapsed section in the [README](../README.md#install) so Composer continues fetching releases from GitHub without hitting GitHub's anonymous API limit.

## Restoring your settings from the backup

If settings were lost (for example, if the Plugin Admin page was opened while the plugin was removed), finish installing `paulierco/librenms-akvorado` first, then restore the `plugins` table from `~/librenms-plugins-backup.sql` and clear caches:

<!-- e2e:restore -->
~~~sh
(
  umask 077
  set -a
  . ./.env
  set +a
  printf '[client]\nuser=%s\npassword=%s\n' "$DB_USERNAME" "$DB_PASSWORD" > ~/librenms-my.cnf
  if [ -n "${DB_SOCKET:-}" ]; then
    printf 'socket=%s\n' "$DB_SOCKET" >> ~/librenms-my.cnf
  else
    printf 'host=%s\nport=%s\n' "${DB_HOST:-127.0.0.1}" "${DB_PORT:-3306}" >> ~/librenms-my.cnf
  fi
  mysql --defaults-extra-file=~/librenms-my.cnf "$DB_DATABASE" < ~/librenms-plugins-backup.sql
  rm -f ~/librenms-my.cnf
)
php artisan config:clear && php artisan view:clear && php artisan route:clear && php artisan cache:clear
~~~

After restoring, confirm **akvorado-flow** is enabled and all settings are back, then delete `~/librenms-plugins-backup.sql`.
