# PHP Upgrade Guide (Windows Server / IIS)

This is the runbook for upgrading PHP on the production Windows Server that hosts LSApp under IIS with FastCGI. It covers patch upgrades such as **8.3.36 → 8.3.37**. For 8.3 → 8.4, also read [Minor-version upgrades](#minor-version-upgrades).

The approach is **side-by-side install, then cut over**:

- The new build goes in its own folder next to the old one (`E:\php-8.3.37` beside `E:\php-8.3.36`). The running version is never overwritten.
- Nothing live changes until the PHP handler mapping is switched.
- Rolling back means switching it back.

| | |
|---|---|
| **Applies to** | IIS 10 on Windows Server 2016, PHP 8.x NTS x64 via FastCGI |
| **Downtime** | Seconds (app pool recycle) |
| **Time** | About 30 minutes |
| **Rollback** | About 1 minute: point the handler back at the old build |

_Last reviewed: 2026-11-23_

## At a glance

1. Download the NTS x64 zip and verify its SHA-256.
2. Extract it to a new folder next to the current build.
3. Carry over `php.ini` and anything that isn't in the zip. Fix hard-coded old paths.
4. Smoke-test the new build from the command line, including LSApp's extensions and database connection.
5. **Clone the FastCGI application, including its environment variables** ([script](#appendix-a-copy-phpfastcgiappps1)).
6. Point the PHP handler mapping at the new `php-cgi.exe`.
7. Update everything else that runs PHP: LSApp's `config.local.php` (`PHP_CLI`), the scheduler task and PATH.
8. Recycle the app pools.
9. Verify, including LSApp's settings page, the demographic API and the scheduler.

Keep the old build for rollback until the next upgrade (see [Cleanup](#cleanup)).

---

## 0. Before you start

- Read the changelog for the new release: <https://www.php.net/ChangeLog-8.php>
- Book a change window and let users know, even though downtime should only be seconds.
- Do every step in **one elevated, 64-bit Windows PowerShell** session: "Run as administrator", and not the "(x86)" version. 32-bit PowerShell can't see `applicationHost.config`.

Set these once per session. Every command below uses them. Each PHP build lives in its own versioned folder at the root of `E:`, so normally you only change the two version numbers.

```powershell
$OldVer    = '8.3.36'
$NewVer    = '8.3.37'
$Handler   = 'PHP_via_FastCGI'     # name of the PHP handler mapping (step 6 shows how to find it)
$LsappRoot = 'E:\WebSites\Prod\BCPSA\Intranet\wwwroot\lsapp5000'

$Old = "E:\php-$OldVer"            # E:\php-8.3.36
$New = "E:\php-$NewVer"            # E:\php-8.3.37
Import-Module WebAdministration
```

Check what's running now:

```powershell
& "$Old\php.exe" -v     # e.g. PHP 8.3.36 (cli) ... (NTS Visual C++ 2019 x64). The new build must be the same flavour.

# The FastCGI applications IIS knows about. $Old\php-cgi.exe should be one of them.
Get-WebConfiguration -PSPath 'MACHINE/WEBROOT/APPHOST' -Filter 'system.webServer/fastCgi/application' |
    Select-Object fullPath, arguments
```

## 1. Download and verify

Get the **VS16 x64 Non Thread Safe** zip from <https://windows.php.net/download/>.

- IIS with FastCGI needs the **NTS** build. The Thread Safe build won't work.
- Get the zip, not an installer. Installers are less predictable on servers.

You can download it in a browser, or on the server:

```powershell
[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12   # needed on Server 2016 / PS 5.1
$Zip = "$env:USERPROFILE\Downloads\php-$NewVer-nts-Win32-vs16-x64.zip"
Invoke-WebRequest "https://windows.php.net/downloads/releases/php-$NewVer-nts-Win32-vs16-x64.zip" -OutFile $Zip -UseBasicParsing
```

> Once a newer patch is released, older zips move to `https://windows.php.net/downloads/releases/archives/`.

Compare the hash with the SHA256 listed on the download page:

```powershell
(Get-FileHash $Zip -Algorithm SHA256).Hash
```

## 2. Extract side-by-side

```powershell
Unblock-File $Zip                         # clear the "downloaded from the internet" flag so the DLLs aren't blocked
Expand-Archive $Zip -DestinationPath $New
Test-Path "$New\php-cgi.exe"              # should be True
```

## 3. Carry over config and extras

**List everything the old build has that the new zip doesn't:**

```powershell
function Get-RelFiles($root) { Get-ChildItem $root -Recurse -File | ForEach-Object { $_.FullName.Substring($root.Length) } }
Compare-Object (Get-RelFiles $Old) (Get-RelFiles $New) |
    Where-Object SideIndicator -eq '<=' | Select-Object -ExpandProperty InputObject
```

| Only in the old build | Action |
|---|---|
| `\php.ini` | Copy it (see below) |
| Add-on extensions in `\ext\` that aren't part of the PHP download | Copy them into `$New\ext`. The same DLLs work across 8.3.x patches. |
| `cacert.pem` or other files that `php.ini` references | Copy them |
| Logs, session files, temp uploads | Don't copy them. If `php.ini` points into the old folder for these, fix the path (below). |

```powershell
Copy-Item "$Old\php.ini" "$New\php.ini"
# Examples only: copy whatever the list above showed
Copy-Item "$Old\ext\<add-on extension>.dll" "$New\ext\"
Copy-Item "$Old\cacert.pem" "$New\"
```

**Fix hard-coded paths in `php.ini`.** Settings like `extension_dir`, `curl.cainfo`, `openssl.cafile`, `error_log`, `session.save_path` and `upload_tmp_dir` are sometimes absolute paths into the version folder:

```powershell
Select-String -Path "$New\php.ini" -SimpleMatch $Old      # what still points at the old build?

$ini = "$New\php.ini"
[IO.File]::WriteAllText($ini, ([IO.File]::ReadAllText($ini) -replace [regex]::Escape($Old), $New))

Select-String -Path "$New\php.ini" -SimpleMatch $Old      # should now return nothing
```

> ⚠️ Don't edit `php.ini` or any `.php` file in Notepad on this server. It saves UTF-8 files with a hidden byte-order mark (BOM). If it happens anyway, see the Notepad BOM repair in [step 7a](#notepad-bom-repair).

> ⚠️ If `extension_dir` still points at the old folder, the new build quietly loads the **old** DLLs. Everything works until the old folder is deleted, and then it breaks.

If `error_log`, `session.save_path` or `upload_tmp_dir` now point at folders inside `$New`, create those folders and give `IIS_IUSRS` **Modify** on them. Paths that point at a data folder outside the PHP folder can stay as they are.

**Permissions.** If the PHP folders just inherit their permissions from `E:\`, there's nothing to do. If the old folder has its own explicit permissions (e.g. a grant for `IIS_IUSRS`), copy them across:

```powershell
(Get-Acl $Old).Access | Where-Object { -not $_.IsInherited }     # anything listed? Then:
$acl = Get-Acl $New
(Get-Acl $Old).Access | Where-Object { -not $_.IsInherited } | ForEach-Object { $acl.AddAccessRule($_) }
Set-Acl $New $acl
```

## 4. Smoke-test from the command line

```powershell
& "$New\php-cgi.exe" -v                       # PHP 8.3.37 (cgi-fcgi) ... NTS
& "$New\php.exe" -c "$New\php.ini" --ini      # "Loaded Configuration File" should be $New\php.ini

# Does the new build load the same modules as the old one? No output means they're identical.
Compare-Object (& "$Old\php.exe" -c "$Old\php.ini" -m) (& "$New\php.exe" -c "$New\php.ini" -m)
```

- **A popup or error about `VCRUNTIME140.dll` or `api-ms-win-crt…`:** install the latest **Microsoft Visual C++ Redistributable 2015–2022 (x64)**.
- **A module missing on the new side:** its DLL wasn't copied, or `extension_dir` is wrong.
- The `-c` flag is deliberate. If the server has a machine-level `PHPRC`, plain `php.exe` would read the *old* ini.

**LSApp's extensions.** LSApp needs the extensions below. This command lists any that the new build doesn't load. No output means they're all present.

```powershell
$need = 'pdo_sqlite', 'sodium', 'curl', 'mbstring', 'openssl', 'fileinfo', 'gd', 'SimpleXML', 'zip', 'intl'
$have = & "$New\php.exe" -c "$New\php.ini" -m
$need | Where-Object { $_ -notin $have }
```

| Extension | Used for |
|---|---|
| `pdo_sqlite` | Main database connection (required) |
| `sodium` | Encrypted settings in the `app_settings` table (required) |
| `curl` | Demographic API, CHES, GitHub, ELM sync (required) |
| `mbstring` | String handling across the app (required) |
| `openssl` | TLS for cURL, session cookies (required) |
| `fileinfo` | Upload MIME detection (required) |
| `gd` | Profile image EXIF rotation and resizing (required) |
| `simplexml` | iCal export, occasional XML parsing |
| `zip` | XLSX export via `XlsxWriter` |
| `intl` | Locale-aware string comparisons (optional but recommended) |

**Test LSApp against the new build.** This loads LSApp's config and opens the SQLite database, which catches runtime problems before IIS is touched:

```powershell
Push-Location $LsappRoot
& "$New\php.exe" -c "$New\php.ini" -r "require 'includes/config.php'; require 'includes/db_connection.php'; echo 'DB connection OK', PHP_EOL;"
Pop-Location
```

## 5. Clone the FastCGI application, including environment variables

The new `php-cgi.exe` needs its own FastCGI application with the same settings **and environment variables** as the old one. These include `PHPRC`, `PHP_FCGI_MAX_REQUESTS`, and any secrets or config the app reads with `getenv()`. LSApp reads `LSAPP_ENCRYPTION_KEY` this way, and step 9 checks that it came across.

Copying these by hand in IIS Manager is slow and easy to get wrong, so use [`Copy-PhpFastCgiApp.ps1`](#appendix-a-copy-phpfastcgiappps1).

Do this **before** you change the handler mapping. If you change the handler first, IIS Manager offers to create an empty FastCGI app for the new path, with no environment variables. If that has already happened, add `-Force` to replace the empty app.

```powershell
# Dry run: shows what would be copied and changes nothing
.\Copy-PhpFastCgiApp.ps1 -OldPath "$Old\php-cgi.exe" -NewPath "$New\php-cgi.exe" -WhatIf

# For real (backs up the IIS config first)
.\Copy-PhpFastCgiApp.ps1 -OldPath "$Old\php-cgi.exe" -NewPath "$New\php-cgi.exe"
```

What the script does:

- Copies every non-default setting and every environment variable.
- Replaces the old folder with the new one inside copied values, so `PHPRC=E:\php-8.3.36` becomes `E:\php-8.3.37`.
- Hides environment variable values in its output unless you pass `-ShowValues`.
- Reads the saved config back to confirm the environment variable count.

Nothing live changes yet, because no handler points at the new app.

To spot-check: **IIS Manager → server node → FastCGI Settings →** the new entry **→ Edit → Environment Variables (…)**.

> If execution policy blocks the script, run `Unblock-File .\Copy-PhpFastCgiApp.ps1` first, or call it with `powershell -ExecutionPolicy Bypass -File .\Copy-PhpFastCgiApp.ps1 ...`.

## 6. Cut over: point the handler at the new build

**In IIS Manager:**

1. Go to the server node → **Handler Mappings**.
2. Select the PHP mapping (usually `PHP_via_FastCGI`) and click **Edit…**.
3. Set *Executable* to the new `php-cgi.exe` and click OK.

If IIS offers to create a FastCGI application, the path you typed doesn't exactly match the app from step 5. Back out and check the path rather than letting IIS create an empty app.

**Or in PowerShell:**

```powershell
# Which handlers point at the old build? (Use the name shown here for $Handler.)
Get-WebConfiguration -PSPath 'MACHINE/WEBROOT/APPHOST' -Filter 'system.webServer/handlers/add' |
    Where-Object scriptProcessor -like "$Old\*" | Format-Table name, path, scriptProcessor -AutoSize

# Switch it
Set-WebConfigurationProperty -PSPath 'MACHINE/WEBROOT/APPHOST' `
    -Filter "system.webServer/handlers/add[@name='$Handler']" -Name scriptProcessor -Value "$New\php-cgi.exe"
```

A site can have its own PHP handler mapping (shown as *Local* under that site's Handler Mappings). If so, change it there too. The check in step 9 finds any you missed.

## 7. Update everything else that runs PHP

IIS isn't the only thing that runs PHP.

### 7a. LSApp `config.local.php` (`PHP_CLI`)

Under IIS, PHP's own `PHP_BINARY` is `php-cgi.exe`, so LSApp's `config.local.php` sets `PHP_CLI` to the full path of `php.exe`. The unified scheduler uses it to start every sub-task (email queue, newsletter campaigns, people and subscriber audits, …), and the legacy data import uses it too. If it's left on the old build, those jobs keep running 8.3.36, and they stop working once the old folder is deleted.

Update it from PowerShell, **not Notepad**:

```powershell
$cfg = Join-Path $LsappRoot 'config.local.php'
Select-String -Path $cfg -SimpleMatch "php-$OldVer"     # e.g. define('PHP_CLI', 'E:\\php-8.3.36\\php.exe');

# Saves as UTF-8 without a BOM (and removes one if Notepad already added it)
$text = [IO.File]::ReadAllText($cfg)
[IO.File]::WriteAllText($cfg, ($text -replace [regex]::Escape("php-$OldVer"), "php-$NewVer"))

Select-String -Path $cfg -SimpleMatch "php-$NewVer"     # should show the new path
& "$New\php.exe" -l $cfg                                # "No syntax errors detected"
```

The doubled backslashes (`E:\\php-…`) are normal inside a PHP string. The command only changes the folder name and leaves them alone.

The `config.local.php` copies in `learninghub\` and `resource-review\` don't normally reference PHP. This confirms nothing else in the LSApp folder points at the old build:

```powershell
Get-ChildItem $LsappRoot -Recurse -Filter 'config*.php' -File | Select-String -SimpleMatch "php-$OldVer"
```

#### Notepad BOM repair

Notepad on Windows Server 2016 saves UTF-8 files with a hidden byte-order mark (BOM): the bytes `EF BB BF` at the very start of the file. PHP sends those bytes to the browser before anything else, so every page produces output before its headers. You'll see one or more of these:

- `Cannot modify header information - headers already sent by (output started at …\config.local.php:1)`
- broken logins, sessions or redirects
- `ï»¿` at the top of pages

To fix a file, run this. It removes only those three bytes and leaves the rest of the file unchanged:

```powershell
$f = Join-Path $LsappRoot 'config.local.php'     # or any other affected file
$b = [IO.File]::ReadAllBytes($f)
if ($b.Length -gt 3 -and $b[0] -eq 0xEF -and $b[1] -eq 0xBB -and $b[2] -eq 0xBF) {
    [IO.File]::WriteAllBytes($f, [byte[]]$b[3..($b.Length - 1)])
    "BOM removed from $f"
} else {
    "No BOM in $f"
}
```

If you don't know which file has the BOM, this lists every `.php` and `.ini` file under LSApp and the new PHP folder that starts with one:

```powershell
Get-ChildItem $LsappRoot, $New -Recurse -Include *.php, *.ini -File | Where-Object {
    $fs = [IO.File]::OpenRead($_.FullName)
    try { $h = [byte[]]::new(3); $n = $fs.Read($h, 0, 3) } finally { $fs.Close() }
    $n -eq 3 -and $h[0] -eq 0xEF -and $h[1] -eq 0xBB -and $h[2] -eq 0xBF
} | Select-Object -ExpandProperty FullName
```

If pages still show the error after the fix, recycle the LSApp app pool. OPcache may still be serving the old copy of the file.

### 7b. Task Scheduler, scripts, PATH and PHPRC

LSApp's unified scheduler gateway is a Windows Task Scheduler entry that runs `tools\run_scheduler.php` every minute (see [Production Deployment §12](../development/production-deployment.md)). Its **Program** is either the full path to `php.exe` or plain `php`, which Windows finds through the machine PATH. Either way, it has to end up pointing at the new build.

```powershell
# Scheduled tasks that call the old build by full path
Get-ScheduledTask | Where-Object {
    $_.Actions | Where-Object { "$($_.Execute) $($_.Arguments) $($_.WorkingDirectory)" -like "*$Old*" }
} | Select-Object TaskPath, TaskName

# Machine PATH and PHPRC (used by tasks that run plain `php`, and by the CLI, Composer and scripts)
[Environment]::GetEnvironmentVariable('Path', 'Machine') -split ';' | Where-Object { $_ -like '*php*' }
[Environment]::GetEnvironmentVariable('PHPRC', 'Machine')

# .bat / .cmd wrappers that reference the old build (searches both drives, so it takes a while)
Get-ChildItem E:\, C:\ -Recurse -Include *.bat, *.cmd -File -ErrorAction SilentlyContinue |
    Select-String -SimpleMatch "php-$OldVer" | Select-Object Path -Unique
```

- **Scheduled tasks:** update the Action's *Program/script* in Task Scheduler.
- **PATH and PHPRC:** edit them in **System Properties → Environment Variables** (`SystemPropertiesAdvanced.exe`). Don't use `[Environment]::SetEnvironmentVariable` for PATH, because it expands `%SystemRoot%`-style entries into fixed paths.
- **Wrappers:** update any `.bat` or `.cmd` files the search found.

## 8. Recycle app pools

IIS usually picks up the handler change on its own. Recycling makes sure no old `php-cgi.exe` processes are left running.

```powershell
Get-ChildItem IIS:\AppPools | Where-Object state -eq 'Started' | ForEach-Object { Restart-WebAppPool $_.Name }
```

With default settings this is an overlapped recycle, so no requests are dropped. `iisreset` also works, but it briefly takes every site down.

## 9. Verify

**IIS is running the new build:**

```powershell
# 1. After loading a PHP page, every php-cgi process should be the new build
Get-Process php-cgi | Select-Object Id, Path, StartTime

# 2. Nothing in the IIS config still points at the old build.
#    The only expected match is the old FastCGI <application> entry, which is kept for rollback.
$roots   = @(Get-Website | ForEach-Object physicalPath) + @(Get-WebApplication | ForEach-Object physicalPath)
$configs = @("$env:windir\System32\inetsrv\config\applicationHost.config") +
           @($roots | ForEach-Object { Join-Path ([Environment]::ExpandEnvironmentVariables($_)) 'web.config' }) |
           Where-Object { Test-Path $_ } | Select-Object -Unique
Select-String -Path $configs -SimpleMatch $Old | Format-Table Path, LineNumber, Line -Wrap
```

Any `scriptProcessor="E:\php-8.3.36\…"` line is a handler still using the old build. Fix it and recycle again.

**LSApp works on the new build:**

1. **Settings page** (`/settings/`): it should load without the **Encryption not configured** banner. That shows the new `php-cgi.exe` can see `LSAPP_ENCRYPTION_KEY`, which means the environment variables came across.
2. **Demographic API:** refresh someone on their person page and confirm it returns data. This tests libsodium decryption of the stored API credentials, and cURL.
3. **Scheduler:** on **Settings → Scheduled Tasks** (`/settings/scheduler.php`), run one task with **Run Now** and confirm it succeeds. That tests `PHP_CLI`. Over the next few minutes, also confirm that tasks keep recording new runs. That tests the gateway task from step 7b.
4. **Error log:** watch the PHP error log while you use the app (this assumes `error_log` is set in `php.ini`):

   ```powershell
   $log = & "$New\php.exe" -c "$New\php.ini" -r "echo ini_get('error_log');"
   Get-Content $log -Tail 50 -Wait       # Ctrl+C to stop
   ```

5. **Optional: check which `php.ini` IIS loads.** Create a temporary file, browse to it, then **delete it right away**. `-Encoding ASCII` keeps the file free of a BOM.

   ```powershell
   Set-Content "$LsappRoot\php-version-check.php" "<?php echo PHP_VERSION, ' | ', php_ini_loaded_file();" -Encoding ASCII
   # Browse to php-version-check.php under the LSApp URL, then:
   Remove-Item "$LsappRoot\php-version-check.php"
   ```

---

## Rollback

The old build and its FastCGI app haven't been touched, so rolling back is the cutover in reverse:

```powershell
Set-WebConfigurationProperty -PSPath 'MACHINE/WEBROOT/APPHOST' `
    -Filter "system.webServer/handlers/add[@name='$Handler']" -Name scriptProcessor -Value "$Old\php-cgi.exe"
Get-ChildItem IIS:\AppPools | Where-Object state -eq 'Started' | ForEach-Object { Restart-WebAppPool $_.Name }
```

You can also do this in IIS Manager → Handler Mappings → Edit, entering the old path.

Undo the step 7 changes as well. To point `PHP_CLI` back at the old build:

```powershell
$cfg = Join-Path $LsappRoot 'config.local.php'
[IO.File]::WriteAllText($cfg, ([IO.File]::ReadAllText($cfg) -replace [regex]::Escape("php-$NewVer"), "php-$OldVer"))
```

Then revert any Task Scheduler, PATH or wrapper-script changes.

**Last resort:** restore the whole IIS config from the backup the script made. This also undoes any unrelated IIS changes made since the backup.

```powershell
& "$env:windir\System32\inetsrv\appcmd.exe" list backup
& "$env:windir\System32\inetsrv\appcmd.exe" restore backup "before-php-8.3.37-20261123-103000"
```

## Cleanup

Keep the old build until at least one full cycle of scheduled jobs has run on the new one, including the content scanner's daily ~02:00 full pass and the backup jobs. Patches arrive every couple of weeks, so the simple rule is: **at the start of each upgrade, remove the build from two upgrades ago (N-2)**.

1. Make sure nothing still points at it. Run the `Select-String` check from step 9 with that folder, and `Get-Process php-cgi`.
2. Go to IIS Manager → server node → **FastCGI Settings**, select the N-2 entry and click **Remove**.
3. Delete the N-2 folder.
4. Optionally, prune old IIS backups with `appcmd list backup` and `appcmd delete backup "<name>"`.

## Troubleshooting

| Symptom | Likely cause | Fix |
|---|---|---|
| 500.0 `The FastCGI process exited unexpectedly` | Missing VC++ runtime, wrong build (Thread Safe or x86), or a bad extension DLL | Run `& "$New\php-cgi.exe" -v` on the server console to see the real error. Install the VC++ 2015–2022 x64 redistributable. Recheck the DLLs you copied. |
| 500.0 `The <handler> scriptProcessor could not be found in <fastCGI> application configuration` | The handler path doesn't exactly match a FastCGI app's `fullPath` | Run step 5, or fix the typo in the handler path |
| **Encryption not configured** banner on the settings page, or other config missing; `getenv()` returns `false` | Environment variables aren't on the new FastCGI app | Check FastCGI Settings → new app → Environment Variables. Re-run the script with `-Force`, then recycle. |
| `Call to undefined function sodium_crypto_secretbox()` or similar | Extension DLL not copied, extension line commented out, or `extension_dir` is wrong | Redo the step 3 file list and the step 4 extension checks |
| Settings are back to PHP defaults; `php_ini_loaded_file()` is empty | `php.ini` is missing from `$New`, or `PHPRC` points somewhere else | Copy `php.ini`. Check `PHPRC` on the FastCGI app and machine-wide. |
| Still reports the old version | A site-level handler still points at the old build, or the pools weren't recycled | Run the step 9 checks, then step 8 |
| `headers already sent by (output started at …config.local.php:1)`, broken logins, or `ï»¿` at the top of pages | A BOM, from editing the file in Notepad | Run the [Notepad BOM repair](#notepad-bom-repair), then recycle the LSApp app pool |
| LSApp emails, newsletters or audits stop running (often only after the old folder is deleted) | `PHP_CLI`, the scheduler gateway task, or PATH still points at the old build | Step 7 |
| Slow first response after the upgrade | Normal: the FastCGI process pool is starting cold | If it stays slow, check `maxInstances` and `instanceMaxRequests` in FastCGI Settings |
| Script error: `Cannot read configuration file due to insufficient permissions` | Not elevated, or running 32-bit PowerShell | Run 64-bit Windows PowerShell as Administrator |

## Minor-version upgrades

A minor-version upgrade (e.g. 8.3 → 8.4) follows the same flow, with these additions:

- Start from the new build's `php.ini-production` and port your settings across. Don't copy the old `php.ini`, because directives and defaults change between minor versions.
- Add-on extensions (DLLs that aren't part of the PHP download) are built for one minor version. Get new builds instead of copying the 8.3 ones.
- Check which compiler the build uses on the download page. 8.4 and later are **VS17**, so the zip name changes (`php-8.4.x-nts-Win32-vs17-x64.zip`). Make sure the matching VC++ redistributable is installed.
- Read the migration guide (e.g. <https://www.php.net/manual/en/migration84.php>) and test the apps on a non-production server first. Watch the error log for new deprecation notices after cutover.
- PHP 8.3 gets security fixes only until 31 Dec 2027.

## References

- [PHP Windows downloads](https://windows.php.net/download/)
- [PHP 8 changelog](https://www.php.net/ChangeLog-8.php)
- [PHP 8.4 migration notes](https://www.php.net/manual/en/migration84.php)
- [Microsoft IIS: PHP on IIS](https://learn.microsoft.com/en-us/iis/application-frameworks/scenario-build-a-php-website-on-iis/configuring-step-1-install-iis-and-php)
- Internal: [Kepler Server Access](kepler.md), [Production Deployment](../development/production-deployment.md)

---

## Appendix A: Copy-PhpFastCgiApp.ps1

Save this as `Copy-PhpFastCgiApp.ps1` on the server.

| Parameter | Purpose |
|---|---|
| `-OldPath` / `-NewPath` | Full paths to the old and new `php-cgi.exe` |
| `-WhatIf` | Show what would be copied without changing anything |
| `-Force` | Replace an existing FastCGI app for `-NewPath` (e.g. an empty one IIS Manager created) |
| `-ShowValues` | Print environment variable values. They're hidden by default because they're often secrets. |
| `-NoPathRewrite` | Copy values exactly as they are, without swapping the old PHP folder for the new one |
| `-Arguments` | Choose the source app when several apps use the same `php-cgi.exe` with different arguments |

```powershell
<#
.SYNOPSIS
    Clones an IIS FastCGI application - all settings and environment variables -
    from one php-cgi.exe to another. For side-by-side PHP upgrades.

.DESCRIPTION
    Finds the FastCGI application whose fullPath is -OldPath and creates a new one for
    -NewPath with the same non-default settings (maxInstances, instanceMaxRequests,
    activityTimeout, monitorChangesTo, ...) and the same environment variables.

    Values containing the old PHP folder (e.g. PHPRC, monitorChangesTo) are rewritten to
    the new folder unless -NoPathRewrite is given.

    IIS config is backed up with 'appcmd add backup' before saving. Handler mappings are
    not touched, so nothing live changes until you switch the handler.

.EXAMPLE
    .\Copy-PhpFastCgiApp.ps1 -OldPath 'E:\php-8.3.36\php-cgi.exe' -NewPath 'E:\php-8.3.37\php-cgi.exe' -WhatIf

.EXAMPLE
    .\Copy-PhpFastCgiApp.ps1 -OldPath 'E:\php-8.3.36\php-cgi.exe' -NewPath 'E:\php-8.3.37\php-cgi.exe' -Force
    Replaces an existing (e.g. empty, IIS Manager-created) FastCGI app for the new path.
#>
#Requires -RunAsAdministrator
[CmdletBinding(SupportsShouldProcess = $true)]
param(
    [Parameter(Mandatory = $true)] [string] $OldPath,
    [Parameter(Mandatory = $true)] [string] $NewPath,
    [string] $Arguments,       # only if several FastCGI apps share -OldPath with different arguments
    [switch] $NoPathRewrite,   # copy values verbatim
    [switch] $ShowValues,      # print env var values (often secrets, so hidden by default)
    [switch] $Force            # replace an existing FastCGI app for -NewPath
)

$ErrorActionPreference = 'Stop'

if (-not [Environment]::Is64BitProcess)     { throw 'Run this from 64-bit Windows PowerShell, not the (x86) one.' }
if ($OldPath -eq $NewPath)                  { throw '-OldPath and -NewPath are the same.' }
if (-not (Test-Path -LiteralPath $NewPath)) { throw "New php-cgi.exe not found: $NewPath" }

Add-Type -Path "$env:windir\System32\inetsrv\Microsoft.Web.Administration.dll"
$fastCgiSection = 'system.webServer/fastCgi'
$sm   = New-Object Microsoft.Web.Administration.ServerManager
$apps = $sm.GetApplicationHostConfiguration().GetSection($fastCgiSection).GetCollection()

# Old folder -> new folder; case-insensitive, whole path segment only (E:\php-8.3.3 never matches E:\php-8.3.36)
$oldDir   = Split-Path -Path $OldPath -Parent
$newDir   = Split-Path -Path $NewPath -Parent
$oldDirRx = '(?i)' + [regex]::Escape($oldDir) + '(?=$|[\\/;|"\s])'
function Convert-PhpPath([object] $Value) {
    if ($NoPathRewrite -or $Value -isnot [string]) { return $Value }
    return [regex]::Replace($Value, $oldDirRx, $newDir.Replace('$', '$$'))
}

# --- Find the source FastCGI app -------------------------------------------------------
$matchArgs = $PSBoundParameters.ContainsKey('Arguments')
$source = @($apps | Where-Object {
    $_.GetAttributeValue('fullPath') -eq $OldPath -and
    (-not $matchArgs -or [string]$_.GetAttributeValue('arguments') -eq $Arguments)
})
if ($source.Count -eq 0) {
    Write-Host 'FastCGI applications on this server:' -ForegroundColor Yellow
    foreach ($a in $apps) { Write-Host ('  {0} {1}' -f $a.GetAttributeValue('fullPath'), $a.GetAttributeValue('arguments')) }
    throw "No FastCGI application found for '$OldPath'."
}
if ($source.Count -gt 1) {
    throw "Several FastCGI applications use '$OldPath' with different arguments - re-run with -Arguments."
}
$src = $source[0]

# --- Build the new app in memory (nothing saved yet) ----------------------------------
$dst = $apps.CreateElement('application')
$settings = foreach ($attr in $src.Attributes) {
    if ($attr.IsInheritedFromDefaultValue) { continue }      # leave defaults as defaults
    $value = if ($attr.Name -eq 'fullPath') { $NewPath } else { Convert-PhpPath $attr.Value }
    $dst.SetAttributeValue($attr.Name, $value)
    [pscustomobject]@{ Setting = $attr.Name; Old = $attr.Value; New = $value }
}

$dstEnv  = $dst.GetCollection('environmentVariables')
$envVars = foreach ($ev in $src.GetCollection('environmentVariables')) {
    $name     = [string]$ev.GetAttributeValue('name')
    $oldValue = [string]$ev.GetAttributeValue('value')
    $newValue = [string](Convert-PhpPath $oldValue)
    $item = $dstEnv.CreateElement('environmentVariable')
    $item.SetAttributeValue('name', $name)
    $item.SetAttributeValue('value', $newValue)
    [void]$dstEnv.Add($item)
    [pscustomobject]@{
        Name          = $name
        Value         = $(if ($ShowValues) { $newValue } else { '(hidden)' })
        PathRewritten = $(if ($newValue -ne $oldValue) { 'yes' } else { '' })
    }
}
$envCount = @($envVars).Count

# --- Does the target already exist? ---------------------------------------------------
$newArgs  = [string]$dst.GetAttributeValue('arguments')
$existing = @($apps | Where-Object {
    $_.GetAttributeValue('fullPath') -eq $NewPath -and [string]$_.GetAttributeValue('arguments') -eq $newArgs
})
if ($existing.Count -gt 0 -and -not $Force) {
    throw "A FastCGI application for '$NewPath' already exists. If it's an empty one IIS Manager created, re-run with -Force to replace it."
}

# --- Show the plan --------------------------------------------------------------------
Write-Host "`nFrom: $OldPath`nTo:   $NewPath" -ForegroundColor Cyan
$settings | Format-Table -AutoSize | Out-Host
if ($envCount -gt 0) { $envVars | Format-Table -AutoSize | Out-Host }
else { Write-Warning 'The source FastCGI application has no environment variables - is -OldPath the right one?' }
if ($existing.Count -gt 0) { Write-Warning "-Force: the existing FastCGI application for '$NewPath' will be replaced." }

# --- Save -----------------------------------------------------------------------------
if ($PSCmdlet.ShouldProcess($NewPath, "Create FastCGI application with $envCount environment variable(s)")) {
    $backup = 'before-{0}-{1:yyyyMMdd-HHmmss}' -f (Split-Path $newDir -Leaf), (Get-Date)   # e.g. before-php-8.3.37-20261123-103000
    & "$env:windir\System32\inetsrv\appcmd.exe" add backup $backup | Out-Host
    if ($LASTEXITCODE -ne 0) { throw 'IIS config backup failed - nothing was changed.' }

    foreach ($e in $existing) { $apps.Remove($e) }
    [void]$apps.Add($dst)
    $sm.CommitChanges()

    # Read back from disk to confirm it saved
    $verifyApps = (New-Object Microsoft.Web.Administration.ServerManager).GetApplicationHostConfiguration().GetSection($fastCgiSection).GetCollection()
    $saved = @($verifyApps | Where-Object {
        $_.GetAttributeValue('fullPath') -eq $NewPath -and [string]$_.GetAttributeValue('arguments') -eq $newArgs
    })
    $savedCount = if ($saved.Count -eq 1) { $saved[0].GetCollection('environmentVariables').Count } else { -1 }

    if ($savedCount -eq $envCount) {
        Write-Host "OK: FastCGI application saved for $NewPath with $savedCount environment variable(s)." -ForegroundColor Green
    } else {
        Write-Warning "Saved, but read-back found $savedCount environment variable(s) (expected $envCount). Check IIS Manager > FastCGI Settings."
    }
    Write-Host "IIS config backup: $backup   (undo: appcmd restore backup `"$backup`")"
    Write-Host 'Next: point the PHP handler mapping at the new php-cgi.exe. Nothing live has changed yet.'
}
```
