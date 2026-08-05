# PHP Upgrade Guide (Windows Server / IIS)

Step-by-step for upgrading the PHP runtime on the production Windows Server that hosts LSApp under IIS with FastCGI. Written for the case where the current install is at `E:\php-8.3.x\` and the target is the latest `8.4.x`.

The approach is **side-by-side install, then cut over** — never overwrite the running version in place. This makes rollback a one-step handler edit.

## What version to download

From [windows.php.net/download](https://windows.php.net/download/), pick the latest 8.4.x release and choose the **VS17 x64 Non Thread Safe** zip.

- **Non Thread Safe (NTS)** — required for IIS FastCGI. The Thread Safe build is only for older Apache mod_php setups; it will not work with `PHP Manager for IIS` or the FastCGI module.
- **x64** — Windows Server 2016 is 64-bit; match the OS.
- **VS17** — the Visual Studio compiler version. Requires the matching Visual C++ Redistributable installed on the server (2015-2022 x64). It is almost certainly already installed from the previous PHP install, but if the new PHP fails to start with a DLL error, grab the redist from Microsoft.

You want the zip (e.g. `php-8.4.X-nts-Win32-vs17-x64.zip`), not the installer — installers are less predictable on servers.

## Preflight checks

Before you start, confirm the basics:

```powershell
# What version is running now, and where?
E:\php-8.3.16\php.exe --version
Get-Process php | Select-Object Path -Unique

# Which extensions are currently loaded? Save this for comparison later.
E:\php-8.3.16\php.exe -m > C:\temp\php-8.3.16-modules.txt

# Check IIS FastCGI registration for the current binary
%windir%\system32\inetsrv\appcmd list config -section:system.webServer/fastCgi
```

Note the full path of the currently-registered `php-cgi.exe` — you will update that path in IIS after the new version is installed.

## Required extensions

LSApp uses these PHP extensions. Verify the old `php.ini` has them enabled (they will all be enabled in the new one too after you copy the config forward):

| Extension | Purpose |
|-----------|---------|
| `pdo_sqlite` | Main database connection (required) |
| `sodium` | Encrypted settings (`app_settings` table) (required) |
| `curl` | Demographic API, CHES, GitHub, ELM sync (required) |
| `mbstring` | String handling across the app (required) |
| `openssl` | TLS for cURL, session cookies (required) |
| `fileinfo` | Upload MIME detection (required) |
| `gd` | Profile image EXIF rotation / resize (required) |
| `simplexml` | iCal export, occasional XML parsing |
| `zip` | XLSX export via `XlsxWriter` |
| `intl` | Locale-aware string comparisons (optional but recommended) |

If the old `php -m` output includes all of these, the new install will too once you copy `php.ini` forward.

## Backup

Back up the three things that matter:

1. **Current PHP install directory** — already versioned as `E:\php-8.3.x\`, but make a zip if you want an easy rollback asset.
2. **Current `php.ini`** — copy `E:\php-8.3.x\php.ini` to a safe location. This is the config file you will port forward.
3. **IIS config** — `%windir%\system32\inetsrv\config\applicationHost.config`. Take a copy before making handler-mapping changes.

```powershell
Copy-Item %windir%\system32\inetsrv\config\applicationHost.config C:\temp\applicationHost.backup.config
Copy-Item E:\php-8.3.16\php.ini C:\temp\php.ini.from-8.3.16
```

## Install the new PHP side by side

1. Unzip the new release to `E:\php-8.4.X\` (keep the version in the folder name so future upgrades follow the same pattern).

2. Copy the old `php.ini` into the new directory as a starting point:

   ```powershell
   Copy-Item E:\php-8.3.16\php.ini E:\php-8.4.X\php.ini
   ```

3. Open `E:\php-8.4.X\php.ini` and update any absolute paths that reference the old version:

   - `extension_dir = "ext"` — leave as relative, or update if absolute.
   - `error_log = ...` — usually points at a storage path, leave alone unless it referenced the old PHP folder.
   - `upload_tmp_dir`, `session.save_path` — typically point at `E:\WebSites\keplerlms-data\...` or similar; leave alone.

4. Check the PHP 8.4 upgrade notes at [php.net/manual/en/migration84.php](https://www.php.net/manual/en/migration84.php) for any deprecated directives that need removing from `php.ini`. As of 8.4 this is minimal — a few function-level deprecations, nothing that should affect LSApp directly.

5. Smoke-test the new install from CLI before touching IIS:

   ```powershell
   E:\php-8.4.X\php.exe --version
   E:\php-8.4.X\php.exe -m                 # should list all required extensions
   E:\php-8.4.X\php.exe -r "var_dump(extension_loaded('sodium'));"
   ```

   If any required extension is missing, check that the `extension=sodium`, `extension=pdo_sqlite`, etc. lines are uncommented in the new `php.ini` and that the `ext\` directory contains the DLLs.

6. CLI test the app:

   ```powershell
   cd E:\WebSites\Prod\BCPSA\Intranet\wwwroot\lsapp5000
   E:\php-8.4.X\php.exe -r "require 'includes/config.php'; require 'includes/db_connection.php'; echo 'DB connection OK', PHP_EOL;"
   ```

   This exercises the autoloader, config, and SQLite — a quick way to catch any runtime incompatibility before cutting over IIS.

## Update IIS FastCGI

Two things to update: the FastCGI process pool (so IIS knows about the new `php-cgi.exe`) and the handler mapping (so `*.php` requests route to it).

### Option A: GUI (IIS Manager)

1. Open **IIS Manager** → server node (top of tree) → **FastCGI Settings**.
2. Either:
   - **Add Application** → Full Path: `E:\php-8.4.X\php-cgi.exe` → OK. Then edit the handler mapping to point at this new one.
   - Or **edit the existing entry** and change the path from `E:\php-8.3.16\php-cgi.exe` to `E:\php-8.4.X\php-cgi.exe`.
3. Server node → **Handler Mappings** → double-click the `*.php` entry → change the Executable path to the new `php-cgi.exe`.
4. Optional: click **Request Restrictions** → make sure Invoke handler is `File or folder`.

### Option B: appcmd (faster, scriptable)

```cmd
%windir%\system32\inetsrv\appcmd set config -section:system.webServer/fastCgi /+"[fullPath='E:\php-8.4.X\php-cgi.exe']" /commit:apphost

%windir%\system32\inetsrv\appcmd set config -section:system.webServer/handlers /[name='PHP_via_FastCGI'].scriptProcessor:E:\php-8.4.X\php-cgi.exe /commit:apphost
```

(The handler name — `PHP_via_FastCGI` above — will differ depending on how the original install configured it. Check first with `appcmd list config -section:system.webServer/handlers`.)

### Restart IIS

```cmd
iisreset
```

Full `iisreset` is appropriate because FastCGI process pools cache the executable path at process start.

## Update ancillary things that reference the old PHP path

Search for anywhere the old PHP path is hardcoded and update:

- **Windows Task Scheduler** — Open Task Scheduler and check any task that runs `php.exe` (the unified scheduler's Task Scheduler entry runs every minute as a gateway; 2 AM is only the content scanner's internal daily full-pass, not a separate task). Update the Action's **Program/script** field if it uses the full path to the old binary.
- **Unified task scheduler inside LSApp** — `includes/scheduler.php` builds sub-task commands from the `PHP_CLI` constant. It defaults to `PHP_BINARY` but is meant to be pinned in `config.local.php` on IIS (`define('PHP_CLI', 'E:\\php-8.4.x\\php.exe');`). Update that define to the new binary so sub-tasks launch the upgraded PHP; also update the Task Scheduler Action that runs `run_scheduler.php`.
- **`.bat` or `.cmd` wrappers** — grep any script in `C:\` or `E:\` that references `E:\php-8.3.16\`.
- **Environment PATH** — if the old PHP folder is in `PATH`, replace it with the new one.
- **Your own muscle memory** — the shell commands you keep running (`E:\php-8.3.16\php.exe ...`) should be updated too.

```powershell
# Find any .bat or .cmd files that reference the old path
Get-ChildItem -Path E:\,C:\ -Recurse -Include *.bat,*.cmd -ErrorAction SilentlyContinue |
  Select-String -Pattern 'php-8\.3\.16' | Select-Object Path -Unique
```

## Verify the upgrade

1. **PHP version in a browser**: drop a temporary file at `E:\WebSites\Prod\BCPSA\Intranet\wwwroot\lsapp5000\phpinfo.php`:

   ```php
   <?php phpinfo();
   ```

   Hit it in a browser, confirm the version says 8.4.X, confirm loaded extensions, then **delete the file**. Do not leave a phpinfo page exposed.

2. **Settings page** renders without the "Encryption not configured" banner (confirms the `LSAPP_ENCRYPTION_KEY` env var is still being read by the new FastCGI workers).

3. **Demographic API** — from the settings page, trigger a person lookup; confirm it still returns data (proves libsodium decryption works under the new PHP).

4. **Scheduler** — open `/settings/scheduler.php` and run one task with "Run Now". Confirm it executes.

5. **Log check** — tail the PHP error log for a few minutes:

   ```powershell
   Get-Content <path-to-error-log> -Wait -Tail 50
   ```

   Look for deprecation notices. PHP 8.4 adds a few; they will not break the app but they should be triaged.

## Rollback plan

If something breaks, rolling back takes under a minute:

1. In IIS Manager → FastCGI Settings, edit the handler path back to `E:\php-8.3.16\php-cgi.exe`.
2. Handler Mappings → `*.php` → change Executable back.
3. `iisreset`.
4. Revert any Task Scheduler Action paths.

The old `E:\php-8.3.16\` directory stays on disk until you are confident the upgrade is stable — **do not delete it until at least one full weekly cycle has passed**, including a 2am scheduled scan and a weekly backup job.

## Cleanup (later)

After the new version has been running cleanly for a week:

```powershell
Remove-Item -Recurse E:\php-8.3.16\
```

Update any remaining references (internal documentation, team onboarding notes) to point at the new path.

## Troubleshooting

| Symptom | Likely cause |
|---------|--------------|
| `500.0` Internal Server Error on every page | Handler mapping points at a `php-cgi.exe` that does not exist or is the wrong architecture. |
| `500.21` — "Handler is not in the modules list" | FastCGI module isn't installed/enabled, or the new binary was not registered under FastCGI Settings before the handler mapping was changed. |
| "Encryption not configured" banner reappears | The IIS worker is running but can no longer see `LSAPP_ENCRYPTION_KEY`. Recycle the app pool; if that doesn't help, `iisreset`. If the env var was set at App Pool scope, confirm it survived whatever config edit you made. |
| Missing extension at runtime (e.g. `Call to undefined function sodium_crypto_secretbox`) | The extension line is commented out in the new `php.ini`, or the corresponding DLL is not present in `ext\`. Compare `php -m` output between old and new. |
| Slow first response after upgrade | Normal — FastCGI process pool is cold. Subsequent requests should be fast. If it stays slow, check `max_requests` and `instanceMaxRequests` in FastCGI settings. |
| Task Scheduler task silently fails | Action path still points at the old `php.exe`, which no longer exists after cleanup. Update the Action. |

## References

- [PHP Windows downloads](https://windows.php.net/download/)
- [PHP 8.4 migration notes](https://www.php.net/manual/en/migration84.php)
- [Microsoft IIS — PHP on IIS](https://learn.microsoft.com/en-us/iis/application-frameworks/scenario-build-a-php-website-on-iis/configuring-step-1-install-iis-and-php)
- Internal: [Kepler Server Access](kepler.md), [Production Deployment](../development/production-deployment.md)
