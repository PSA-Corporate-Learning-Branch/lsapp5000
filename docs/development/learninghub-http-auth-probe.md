# Learning Hub authentication checks

This CLI tool verifies IDIR access, WordPress login, and access to the existing batched sync page without Playwright. It never runs a sync, publishes feeds, submits account settings, or registers a scheduled task. It does not load LSApp configuration or connect to its database.

## Deploy and configure

Deploy the committed LSApp code through the normal process. This probe needs PHP 8.4 with cURL and DOM, trusted CA certificates, and network access to WordPress and IDIR. It needs no Composer packages, database migrations, WordPress plugin changes, or scheduler changes. The WordPress plugin must already provide the batched sync page (version 3.2.1 or later with the same interface).

Configure these values for the **PHP CLI process on the LSApp server**:

| Variable | Purpose |
|----------|---------|
| `IDIR_USER` | IDIR service-account username, currently ELMSYNC |
| `IDIR_PASS` | That account's current IDIR password |
| `LH_USER` | WordPress username or email used by the working automation |
| `LH_PASS` | That account's normal WordPress login password |

These are LSApp process credentials. Nothing needs to be added to WordPress's `wp-config.php`. `LH_PASS` is the normal login password, not an application password: the probe uses the same form login as the existing Playwright script.

Alternatively, put the values in a private credentials file **outside the IIS web root**, readable only by the operator or service account. Fill in this template there, keeping it out of Git:

```dotenv
IDIR_USER=ELMSYNC
IDIR_PASS='replace-with-current-IDIR-password'
LH_USER='replace-with-WordPress-username'
LH_PASS='replace-with-WordPress-password'
```

Values must be single-line. Surrounding single or double quotes are removed; their contents are otherwise literal. There is no interpolation, escape expansion, or inline comment parsing. Do not put passwords in command-line arguments or shell history.

## First server test

From the deployed LSApp directory, inspect the connection without credentials:

```powershell
php tools/learninghub-auth-probe.php
```

Then verify both logins and sync-page access. If credentials are in PHP's process environment:

```powershell
php tools/learninghub-auth-probe.php --wordpress
$LASTEXITCODE
```

If using a private file, pass its path explicitly. This example follows the storage location in the deployment guide; substitute the actual server path:

```powershell
php tools/learninghub-auth-probe.php --wordpress "--env-file=D:\inetpub\data\lsapp\learninghub-auth.env"
$LASTEXITCODE
```

Success ends with verified WordPress account login and access to the batched sync page, and exits `0`. The command only posts the login form and reads the profile and sync page; it never calls `admin-ajax.php` or confirms the administration email. Its output excludes passwords, cookies, nonce values, user/profile data, and response bodies, so it can be shared for diagnosis.

Deploying this code does not enable automatic synchronization. After the server check succeeds, the remaining integration is a separate worker that drives the existing small sync batches and connects to feed publishing or the LSApp scheduler.

## Modes and exit codes

- No flags: inspect IDIR redirects without credentials. Exit `2` means the recognized login form was reached.
- `--login`: verify IDIR and fetch the WordPress REST index. Requires `IDIR_USER` and `IDIR_PASS`.
- `--wordpress`: includes the IDIR check, then verifies WordPress login and the batched sync page. Requires all four values.
- `--env-file=/private/path/file.env`: read the required keys from that file instead of the environment. Requires one of the login modes.
- Exit `0`: all requested checks passed.
- Exit `1`: configuration, network, login, permissions, or unsupported-flow failure. HTTP 200 containing a login page is not success.

All required values are checked before any network request. A login failure is not retried. WordPress profile access can succeed while the sync-page check fails because of permissions or an older plugin.

The local automation's ignored configuration can also be used:

```bash
php tools/learninghub-auth-probe.php --wordpress --env-file=/absolute/path/to/automations/elm-sync/.env
```

## Login flow and boundaries

IDIR first prepares a hidden form and then submits it to SiteMinder. Its username and password fields start empty and are filled by JavaScript from HTML-encoded literals. A post-login page similarly restores the original SAML request. The probe decodes only these observed data patterns in PHP; it does not execute JavaScript.

Cookies and responses stay in memory. Each login step is submitted at most once, redirects are bounded, and a 307/308 after an authentication POST is refused. TLS verification stays enabled. Allowed HTTPS hosts are `corporatelearning.gww.gov.bc.ca`, `logon7.gov.bc.ca`, `sfs7.gov.bc.ca`, and `lsaapp.gww.gov.bc.ca`. IDIR credentials go only to the two verified IDIR endpoints; WordPress credentials go only to a verified WordPress login form on the Learning Hub host. The SAML response goes only to the observed assertion consumer, `https://lsaapp.gww.gov.bc.ca/acs`.

The profile check verifies a WordPress session. The sync-page check verifies that the account can obtain the current plugin's batched controls, nonce, and expected AJAX URL. Neither check exercises an actual sync command or unattended recovery. Connectivity must be tested from the LSApp server itself.

If upstream login forms change or an interactive challenge appears, the probe stops. Inspect the new requirements without disabling TLS or retrying credentials in a loop.

## Validation

On 2026-10-29, both modes passed against production from the developer workstation:

- IDIR/REST-index check: 12 HTTP requests, approximately 3.3 seconds.
- Complete WordPress check: 16 HTTP requests, approximately 6.6 seconds, including authenticated profile and batched sync-page access.

No sync commands or account-setting changes were submitted. The working [Playwright automation](https://github.com/PSA-Corporate-Learning-Branch/automations/blob/main/tests/learninghub-sync.spec.ts) confirms the same two-account login arrangement.

Offline checks use synthetic credentials and responses:

```bash
vendor/bin/phpunit tests/Unit/LearningHubAuthProbeTest.php tests/Unit/LearningHubWordPressProbeTest.php
vendor/bin/phpcs includes/learninghub_auth_probe.php includes/learninghub_wordpress_probe.php tools/learninghub-auth-probe.php tests/Unit/LearningHubAuthProbeTest.php tests/Unit/LearningHubWordPressProbeTest.php
vendor/bin/phpstan analyse -c phpstan-includes.neon includes/learninghub_auth_probe.php includes/learninghub_wordpress_probe.php --no-progress --debug
```

The tests cover both IDIR steps, SAML forwarding, WordPress login/profile verification, sync access, unexpected destinations and account actions, returned login forms, redirect limits, POST replay refusal, credential configuration, and secret-free diagnostics. The WordPress success test asserts that the login is the only POST and that no sync or account-setting request is sent.
