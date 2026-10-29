# Learning Hub HTTP authentication experiment

This CLI probe tests whether LSApp can reach the production Learning Hub REST index through IDIR without Playwright. It does not run a sync, publish feeds, change WordPress content, or register a scheduled task. It does not load LSApp configuration or connect to its database.

## Run it

Requires PHP 8.4 with cURL and DOM, trusted CA certificates, and network access to the production WordPress and IDIR hosts. No Composer packages are needed to run the probe.

Inspect the login flow without submitting credentials:

```bash
php tools/learninghub-auth-probe.php
```

Try one login flow using the existing, gitignored ELM automation configuration:

```bash
php tools/learninghub-auth-probe.php --login --env-file=/absolute/path/to/automations/elm-sync/.env
```

Alternatively, supply `IDIR_USER` and `IDIR_PASS` through the process environment and omit `--env-file`. Do not put passwords in command-line arguments or shell history. The file parser reads only these two keys. Values must be single-line; surrounding single or double quotes are removed, and the contents are otherwise literal. There is no interpolation, escape expansion, or inline comment parsing. The probe does not read `LH_USER` or `LH_PASS`.

The known IDIR flow has two distinct credential posts: the visible CLP form prepares a hidden form, which is then submitted to the SiteMinder credential collector. The hidden username/password fields are initially blank; the page fills them from HTML-encoded JavaScript string literals. A post-login page similarly restores the original SAML request. The probe reads and decodes only those observed data patterns in PHP; it does not execute JavaScript. Each step is submitted at most once. A returned login page, an unsupported interactive step, a 307/308 after a POST, or a destination outside the explicit allowlist stops the probe. Never automate repeated failures against the account.

Exit codes:

- `0`: the expected WordPress REST index returned HTTP 200 and recognizable WordPress JSON.
- `2`: inspection reached the recognized IDIR form, without submitting credentials.
- `1`: configuration, network, authentication, or unsupported-flow failure. A login page returning HTTP 200 is not success.

Cookies and authentication response bodies remain in process memory. Diagnostics contain fixed labels and HTTP status codes; they omit credentials, URLs with query strings, cookies, assertions, and raw response bodies. TLS verification stays enabled. The tool accepts only the observed HTTPS hosts `corporatelearning.gww.gov.bc.ca`, `logon7.gov.bc.ca`, `sfs7.gov.bc.ca`, and `lsaapp.gww.gov.bc.ca`. Credentials are posted only to the two explicitly named IDIR endpoints. A SAML response issued by the SAML gateway can be submitted only to the observed assertion consumer, `https://lsaapp.gww.gov.bc.ca/acs`, which redirects back to Learning Hub.

## What this proves

A successful result proves access through the SSO gateway to the REST index from the machine running the command. It does **not** prove WordPress administrator authentication, sync permissions, unattended session renewal, or connectivity from a different server. WordPress credentials/application passwords and a privileged sync endpoint are a separate next step.

On 2026-10-29, the complete CLI probe successfully authenticated from the developer workstation and retrieved the production WordPress REST index as JSON. The fresh session took 12 HTTP requests and approximately 3.3 seconds. No WordPress account login or content sync was performed. The user's fresh private-window browser login also succeeded. The working [Playwright automation](https://github.com/PSA-Corporate-Learning-Branch/automations/blob/main/tests/learninghub-sync.spec.ts) confirms that WordPress account login is a separate step after IDIR.

Repeat the probe from the LSApp server before wiring it into feed publishing or the scheduler. If the upstream login flow changes, inspect the new requirements without disabling TLS or replaying credentials in a retry loop.

## Offline checks

```bash
vendor/bin/phpunit tests/Unit/LearningHubAuthProbeTest.php
vendor/bin/phpcs includes/learninghub_auth_probe.php tools/learninghub-auth-probe.php tests/Unit/LearningHubAuthProbeTest.php
vendor/bin/phpstan analyse includes/learninghub_auth_probe.php tools/learninghub-auth-probe.php --no-progress --debug
```

The tests use synthetic credentials and responses. They cover the two-stage login, SAML forwarding, rejection of unexpected destinations, a returned login form, redirect limits, POST replay refusal, JSON verification, and secret-free diagnostics.
