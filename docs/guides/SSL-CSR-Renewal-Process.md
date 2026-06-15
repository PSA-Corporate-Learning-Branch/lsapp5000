# SSL Certificate Renewal — CSR Generation Runbook

**Site:** `learning.gww.gov.bc.ca` (Moodle)
**Issuer / CA:** Entrust OV TLS (via CSBC Service Desk)
**Cert lifetime:** ~1 year. Renewal reminders arrive from `MYSC@gov.bc.ca` starting ~30 days before expiry.

This is a reusable runbook. Each year, **re-verify the live cert first** (Step 1) rather than trusting the values cached in this doc — names or fields can change.

---

## Background

When a cert is approaching expiry, the CSBC Service Desk emails a reminder, and (this cycle) **Kurt Concepcion** forwarded it asking us to *"generate a .csr for the site."*

The job on our side is simple:
1. Generate a fresh **private key** + a **CSR** (Certificate Signing Request) locally.
2. Send **only the `.csr`** to Kurt / the Service Desk — they get it signed by Entrust.
3. Keep the **`.key`** safe; we need it to install the signed cert that comes back.

> A CSR mainly encodes the **domain name(s)** and **subject fields**. The private key never leaves your machine. The CA can (and sometimes does) override org fields, but matching the existing cert avoids questions.

---

## Prerequisites

- macOS with OpenSSL 3.x. Confirm:
  ```bash
  openssl version
  ```
  Expected: `OpenSSL 3.x` (Homebrew, at `/opt/homebrew/bin/openssl`). The stock macOS LibreSSL also works but `-addext` support varies — prefer the Homebrew `openssl`.
- You must be able to reach the site to read the current cert (Step 1). This worked from the open internet for `learning.gww.gov.bc.ca`; if a future site is internal-only, run Step 1 from the gov network/VPN.

---

## Step 1 — Read the current cert (capture the exact fields to match)

```bash
echo | openssl s_client -connect learning.gww.gov.bc.ca:443 \
  -servername learning.gww.gov.bc.ca 2>/dev/null \
| openssl x509 -noout -subject -issuer -dates -ext subjectAltName
```

Record the **Subject** and **all SAN entries**. As of the 2026 renewal:

- **Subject:** `C=CA, ST=British Columbia, O=Government of the Province of British Columbia, CN=learning.gww.gov.bc.ca`
- **SANs:** `DNS:learning.gww.gov.bc.ca, DNS:www.learning.gww.gov.bc.ca`
- **Key:** RSA 2048-bit · **Sig:** SHA-256

> ⚠️ **Don't drop the `www.` SAN.** The cert covers both `learning.gww.gov.bc.ca` and `www.learning.gww.gov.bc.ca`. The CSR must list both or the `www` host stops working.

---

## Step 2 — Generate the private key + CSR

Pick a working folder and name the files by year so renewals don't collide:

```bash
cd ~/Moodle/certs        # create/choose a folder you control
YEAR=$(date +%Y)

openssl req -new -newkey rsa:2048 -nodes \
  -keyout "learning.gww.gov.bc.ca-${YEAR}.key" \
  -out    "learning.gww.gov.bc.ca-${YEAR}.csr" \
  -subj "/C=CA/ST=British Columbia/O=Government of the Province of British Columbia/CN=learning.gww.gov.bc.ca" \
  -addext "subjectAltName=DNS:learning.gww.gov.bc.ca,DNS:www.learning.gww.gov.bc.ca"
```

What the flags do:
- `-newkey rsa:2048` — new 2048-bit RSA key (matches current cert; 4096 also accepted if you prefer).
- `-nodes` — don't encrypt the key with a passphrase (so the web server can start unattended).
- `-keyout` / `-out` — the private key and the CSR.
- `-subj` — sets the subject non-interactively so you can't fat-finger a field.
- `-addext "subjectAltName=..."` — embeds **both** SANs. This is the part people forget.

This writes two files:
- `learning.gww.gov.bc.ca-2026.key` ← **private — keep secret, never email**
- `learning.gww.gov.bc.ca-2026.csr` ← this is what you send

---

## Step 3 — Verify the CSR before sending

```bash
openssl req -in learning.gww.gov.bc.ca-2026.csr -noout -text -verify
```

Confirm in the output:
- `Subject:` matches Step 1.
- `X509v3 Subject Alternative Name:` lists **both** `learning.gww.gov.bc.ca` and `www.learning.gww.gov.bc.ca`.
- `Public-Key: (2048 bit)` and a valid signature (`verify ... OK` / `verify OK`).

---

## Step 4 — Send the CSR

Reply to Kurt / the Service Desk and **attach (or paste) the `.csr` file only**.

```bash
cat learning.gww.gov.bc.ca-2026.csr      # paste-able PEM block (-----BEGIN CERTIFICATE REQUEST-----)
```

- ✅ Send: the `.csr`
- ❌ Never send: the `.key`
- Reference the original ticket (this cycle: `Ref:MSG19373295…`) so they can tie it to the renewal.

---

## Step 5 — When the signed cert comes back

You'll receive the issued certificate (and usually an Entrust intermediate/chain).

1. **Match the key:** confirm the returned cert pairs with your saved `.key` —
   the two modulus hashes must be identical:
   ```bash
   openssl x509 -noout -modulus -in issued-cert.crt | openssl md5
   openssl rsa  -noout -modulus -in learning.gww.gov.bc.ca-2026.key | openssl md5
   ```
2. **Install** the cert + chain + key on the Moodle web server (Apache/nginx — whoever owns the host). If CSBC installs it, hand off the issued cert; keep the key under our control.
3. **Verify** after deploy:
   ```bash
   echo | openssl s_client -connect learning.gww.gov.bc.ca:443 \
     -servername learning.gww.gov.bc.ca 2>/dev/null \
   | openssl x509 -noout -dates -subject
   ```
   `Not After` should show the new ~1-year expiry.

---

## Notes & gotchas

- **Private key handling:** store the `.key` somewhere safe and access-controlled; if it leaks, the cert must be reissued/revoked. Don't commit it to git.
- **SANs are the #1 mistake** — always carry forward every `DNS:` name from the old cert.
- **Subject must match what Entrust has on file.** We mirror the live cert exactly (no locality/OU, since the current cert has none).
- **You can reuse a previous key**, but generating a fresh one each renewal is the safer default (and what this runbook does).
- **Next reminder:** the new cert will expire ~1 year after issue. Watch for the `MYSC@gov.bc.ca` 30-day reminder, or set a calendar nudge ~45 days out.

---

*Last run: June 2026 — cert expiring Jul 12, 2026. Author: Allan Haggett.*
