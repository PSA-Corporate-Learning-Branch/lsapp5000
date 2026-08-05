# Managing configuration on Windows without `config.local.php`

> Status: recommendation / for assessment. Captures options for setting LSApp's
> runtime configuration on the Windows/IIS production host (Server 2016, PHP via
> FastCGI) in a way that's easier to manage than the FastCGI Environment
> Variables collection editor, and without relying on `config.local.php`.

## Background

`includes/config.php` resolves almost every deployable setting from an
environment variable first, then falls back to a built-in default (or to a
`define()` in `config.local.php` if present, since that file is loaded before the
defaults). Keys that already support `getenv()` include:

- `STORAGE_DIR`
- `DATABASE_PATH`, `BACKUPS_DIR`, `NEWSLETTER_DB_PATH`, `CONTENT_INVENTORY_DB_PATH`, `SURVEYS_DB_PATH`, `SQLITE_BACKUP_MIRROR_DIR`
- `APP_BASE_PATH`
- `LSAPP_ENCRYPTION_KEY`, `LSAPP_INCLUDES_DIR`
- `CHES_CLIENT_ID`, `CHES_CLIENT_SECRET`, `CHEFS_ENCRYPTION_KEY`
- `COURSES_PRIVATE_URL`, `COURSES_PUBLIC_URL` (added so the published-course base
  URLs no longer require `config.local.php`)

Because everything is `getenv()`-driven, `config.local.php` is optional — it's
just one of three ways to supply the same values.

The pain point: today these are set in the **IIS FastCGI Settings → Environment
Variables collection editor**, a nested dialog that is tedious to read, diff, or
script.

## Option A (recommended): machine-level environment variables

PHP's `getenv()` reads the process environment block, and IIS worker processes
(including `php-cgi.exe`) inherit the **machine** environment. Set the values
once, system-wide, and manage them with PowerShell.

```powershell
# Set (scriptable, idempotent — safe to keep in a deploy script)
[Environment]::SetEnvironmentVariable('STORAGE_DIR',         'E:\WebSites\keplerlms-data\storage', 'Machine')
[Environment]::SetEnvironmentVariable('COURSES_PRIVATE_URL', 'https://<intranet-host>/courses',    'Machine')
[Environment]::SetEnvironmentVariable('COURSES_PUBLIC_URL',  'https://<public-host>/courses',      'Machine')

# List everything currently set at machine scope (the part the UI makes painful)
[Environment]::GetEnvironmentVariables('Machine') | Sort-Object Name | Format-Table -Auto

# Remove one
[Environment]::SetEnvironmentVariable('COURSES_PUBLIC_URL', $null, 'Machine')
```

(`setx VAR value /M` does the same from `cmd`, but PowerShell's listing/removal
is nicer.)

### Gotcha: restart the service stack, not just the pool

The IIS WAS service caches the environment block at startup, so an app-pool
*recycle* alone will **not** pick up new machine variables. Restart the stack:

```powershell
iisreset                      # simplest; brief downtime
# or, more targeted:
Restart-Service WAS -Force    # also restarts W3SVC
```

### Verify

```powershell
& "E:\php-8.3.30\php-cgi.exe" -r "echo getenv('COURSES_PUBLIC_URL');"
```

Bonus: machine variables apply to **both** PHP installs (8.3.16 and 8.3.30)
automatically, instead of being configured per FastCGI handler.

## Option B: script the FastCGI collection (keep per-handler, skip the UI)

If you'd rather keep the variables scoped per handler (where they are now) but
never open that dialog again, edit `applicationHost.config` programmatically —
the UI is just editing
`<system.webServer><fastCgi><application><environmentVariables>`.

```powershell
$cfg      = "MACHINE/WEBROOT/APPHOST"
$fullPath = "E:\php-8.3.30\php-cgi.exe"
$filter   = "system.webServer/fastCgi/application[@fullPath='$fullPath']/environmentVariables"

# Add/update one
Add-WebConfigurationProperty -PSPath $cfg -Filter $filter -Name "." `
  -Value @{name='COURSES_PUBLIC_URL'; value='https://<public-host>/courses'}

# List them
Get-WebConfiguration -PSPath $cfg -Filter "$filter/environmentVariable" |
  Select-Object name, value
```

Still requires recycling the FastCGI app afterward (`iisreset` or recycle the
pool), but it's text-based, diff-able, and scriptable.

## The BOM trap: never edit `config.local.php` in Notepad

This one cost weeks of confused debugging, so it gets its own section.

**Notepad's "UTF-8" has historically meant "UTF-8 *with* BOM".** On older Windows
builds it is the only UTF-8 Notepad writes; on Windows 10 1903+ there are two
separate entries ("UTF-8" and "UTF-8 with BOM") that are trivial to confuse. So
opening a PHP file on the box, changing a `define()`, and saving puts three
invisible bytes (`EF BB BF`) at the top of the file.

PHP emits everything before `<?php` verbatim. A BOM in an *included* file
therefore prepends those bytes to **every response the app produces**, which:

- **corrupts binary output** — images served through a PHP endpoint arrive with
  three junk bytes on the front and fail to decode;
- **breaks `header()`** with "headers already sent", because output began before
  any header call;
- is **invisible** in a browser or an editor, and survives a hard refresh.

### It has already happened here

Documentation-hub images were broken on production for months (#49) and the cause
was exactly this: a BOM on a prod-box PHP file. It was finally caught in July 2026
because a CLI diagnostic printed two `U+FEFF` characters before its own first
`echo` — the only reason anyone saw it at all was that the output happened to be
copied into a context that rendered them.

The culprit was `config.local.php`. It is the highest-risk file for this in the
whole tree:

- it lives **only on the box** (gitignored), so no diff, review, or CI ever sees it;
- it is **hand-edited on prod**, which is the only way BOMs get introduced here;
- it is loaded by `config.php`, so it taints **every** page.

Nothing in the repository can protect it. Every PHP file tracked in git is
BOM-free, and staying that way is not the issue — the risk is entirely in the
untracked file on the server.

### Detect

Scan the app tree for BOMs (works on PowerShell 5 and 7):

```powershell
cd E:\WebSites\Prod\BCPSA\Intranet\wwwroot\lsapp5000
Get-ChildItem -Recurse -Filter *.php | ForEach-Object {
  $fs = [System.IO.File]::OpenRead($_.FullName)
  $b = New-Object byte[] 3
  $n = $fs.Read($b,0,3); $fs.Close()
  if ($n -eq 3 -and $b[0] -eq 0xEF -and $b[1] -eq 0xBB -and $b[2] -eq 0xBF) { $_.FullName }
}
```

Anything it prints has a BOM. It should print nothing.

A quicker smoke test: run any CLI tool and check that its first line starts flush
against the left margin, with no invisible characters before the first letter.

```powershell
E:\php-8.3.30\php.exe tools\check_people_id_integrity.php
```

### Strip

**Do not** try to fix this by re-saving in Notepad — that is what introduced it.
Remove the bytes directly. Back up first: this file holds the storage path and
possibly `LSAPP_ENCRYPTION_KEY`, and a mangled copy takes the site down.

```powershell
Copy-Item config.local.php "config.local.php.bak-$(Get-Date -Format yyyyMMdd-HHmmss)"

$path  = (Resolve-Path .\config.local.php).Path
$bytes = [System.IO.File]::ReadAllBytes($path)
$i = 0
while ($bytes.Length -ge $i+3 -and $bytes[$i] -eq 0xEF -and $bytes[$i+1] -eq 0xBB -and $bytes[$i+2] -eq 0xBF) { $i += 3 }
if ($i -eq 0) {
  "No BOM found."
} elseif ($i -ge $bytes.Length) {
  "REFUSING: file is nothing but BOMs — restore the backup."
} else {
  [System.IO.File]::WriteAllBytes($path, $bytes[$i..($bytes.Length-1)])
  "Stripped $($i/3) BOM(s)."
}
```

This is byte-exact — no re-encoding, no line-ending changes. The `while` loop
matters: BOMs **stack**. A file edited twice by two BOM-adding tools carries two,
and a single-shot strip leaves one behind and looks like it failed.

### Edit safely

If you must change the file on the box, write it with an explicit no-BOM encoder:

```powershell
$text = [System.IO.File]::ReadAllText($path)
$text = $text -replace 'OLD_VALUE', 'NEW_VALUE'

$utf8NoBom = New-Object System.Text.UTF8Encoding $false   # $false = do not emit BOM
[System.IO.File]::WriteAllText($path, $text, $utf8NoBom)
```

The `$false` is the whole trick. Note `Set-Content -Encoding UTF8` in **PowerShell
5 writes a BOM**; PowerShell 7 defaults to no BOM. Do not rely on remembering
which shell you are in — pass the encoder explicitly.

## Recommendation

Use **Option A (machine environment variables)**. It centralizes all config
(`STORAGE_DIR`, `LSAPP_ENCRYPTION_KEY`, `CHES_*`, the course URLs) in one
PowerShell-manageable place, eliminates the collection-editor pain, and every key
above already supports `getenv()`. Just remember the `iisreset` after changes.

Most secrets can move to machine env vars. `config.local.php` cannot be retired
entirely, though: `APP_PUBLIC_URL` (required in production so outbound email and
GitHub links are absolute — #246/#248) is `define()`-only, with no `getenv()`
fallback, so it must be set in `config.local.php`.

**Retiring it also removes the BOM trap for good.** The section above is a
mitigation for a file that should not need to exist: it is the only PHP file the
app loads that is edited by hand, on the server, with no diff and no review.
Machine environment variables cannot carry a BOM into PHP's output. That is a
better argument for Option A than the collection-editor ergonomics are.

### Security note

Machine environment variables are no worse than the status quo. Both the FastCGI
collection (stored in `applicationHost.config`) and machine env vars are
plaintext-readable by box administrators. `config.local.php` is also safe from
web disclosure as long as `.php` is mapped to the PHP handler (IIS executes it
rather than serving its source, and `define()` statements emit no output) — but
keeping secrets out of web root via env vars is the stronger posture.
