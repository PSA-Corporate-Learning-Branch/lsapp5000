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

## Recommendation

Use **Option A (machine environment variables)**. It centralizes all config
(`STORAGE_DIR`, `LSAPP_ENCRYPTION_KEY`, `CHES_*`, the course URLs) in one
PowerShell-manageable place, eliminates the collection-editor pain, and every key
above already supports `getenv()`. Just remember the `iisreset` after changes.

If all secrets move there too, `config.local.php` can be retired entirely; the
app falls back to its built-in defaults for anything left unset.

### Security note

Machine environment variables are no worse than the status quo. Both the FastCGI
collection (stored in `applicationHost.config`) and machine env vars are
plaintext-readable by box administrators. `config.local.php` is also safe from
web disclosure as long as `.php` is mapped to the PHP handler (IIS executes it
rather than serving its source, and `define()` statements emit no output) — but
keeping secrets out of web root via env vars is the stronger posture.
