# SSL Certificate Renewal — CSR Generation Runbook

**Site:** `learning.gww.gov.bc.ca` (Moodle)
**Hosting:** OpenShift — TLS terminates at an **edge route** (install via the route's TLS settings, Steps 5–8).
**Issuer / CA:** Entrust OV TLS (via CSBC Service Desk). Since the Entrust G2 distrust, the chain now anchors to **Sectigo's USERTrust root** via two intermediates — see Step 5.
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

## Step 5 — When the signed cert comes back: identify the files

You'll receive **4 files** plus a cover email. **Ignore the filenames** — the cover
email is a generic IMS template (it even name-drops "SSL.com" and "Entrust G2," which may
not match what you actually got). What matters is *who signed who*. Decode each file:

```bash
cd ~/Moodle/certs
for f in *.pem; do
  echo "=== $f ==="
  openssl x509 -in "$f" -noout -subject -issuer -dates 2>/dev/null
done
```

As of the **2026 renewal**, the files mapped to this chain (leaf at the bottom is signed
by the one above it; the email's `.txt` names are in brackets):

```
USERTrust RSA Certification Authority      ← ROOT (self-signed; clients already trust it)  [TrustedRoot.txt]
  └─ Sectigo Public Server Auth Root R46   ← intermediate #2 (cross-signed → acts as intermediate)  [TLSRoot.txt]
       └─ Entrust OV TLS Issuing RSA CA 2   ← intermediate #1 (direct issuer of our cert)  [TLSChain.txt]
            └─ learning.gww.gov.bc.ca       ← our server cert / leaf
```

> ⚠️ **Why two intermediates (this is the confusing part):** Following the Entrust G2 root
> distrust, Entrust's issuing CA is now chained under **Sectigo's USERTrust root**. So between
> our leaf and the trusted root there are **two** CA certs, not one. "Sectigo … **Root** R46"
> has *"Root"* in its name but here it is functioning as an **intermediate** (it's cross-signed
> by USERTrust). Both intermediates must be served to clients, or validation fails on systems
> that don't yet have the new Sectigo root.

**Match the key** — confirm the returned leaf pairs with the `.key` you saved in Step 2.
The two modulus hashes must be identical:

```bash
openssl x509 -noout -modulus -in learning.gww.gov.bc.ca.pem      | openssl md5
openssl rsa  -noout -modulus -in learning.gww.gov.bc.ca-2026.key | openssl md5
```

---

## Step 6 — Assemble the CA-certificate bundle

OpenShift's **"CA Certificate"** field is **not** a single cert — it takes a *chain*. Stack
the **two intermediates**, issuer-of-the-leaf **first**, working up toward the root:

```bash
cd ~/Moodle/certs
cat "Entrust OV TLS Issuing RSA CA 2.pem" \
    "Sectigo Public Server Authentication Root R46.pem" \
    > ca-bundle-for-openshift.pem
```

Verify the whole chain validates (uses the root only as a local trust anchor for the check):

```bash
openssl verify \
  -CAfile   "USERTrust RSA Certification Authority.pem" \
  -untrusted ca-bundle-for-openshift.pem \
  learning.gww.gov.bc.ca.pem
# → learning.gww.gov.bc.ca.pem: OK
```

> The **USERTrust root** does **not** go on the server — clients already carry it in their
> trust store. IMS ships it only so an old internal client *missing* it can import it manually.
> Appending it to the bundle is harmless but unnecessary for public browsers.

---

## Step 7 — Install on the OpenShift route (TLS settings)

The site is fronted by an **OpenShift route** (edge-terminated TLS), not Apache/nginx on a
host. In the route's TLS settings, paste each PEM **including** its
`-----BEGIN/END-----` lines:

| Form field | What to paste |
|---|---|
| **Certificate** | `learning.gww.gov.bc.ca.pem` (the leaf — **one** cert) |
| **Private Key** | `learning.gww.gov.bc.ca-2026.key` |
| **CA Certificate** | `ca-bundle-for-openshift.pem` (the **two** intermediates from Step 6) |
| **Destination CA Certificate** | *leave blank* — that field is only for **re-encrypt** routes; ours is edge |

So: **one cert in Certificate, two stacked certs in CA Certificate.** That asymmetry is the
thing that trips people up every cycle.

---

## Step 8 — Verify after deploy

```bash
echo | openssl s_client -connect learning.gww.gov.bc.ca:443 \
  -servername learning.gww.gov.bc.ca -showcerts 2>/dev/null \
| openssl x509 -noout -dates -subject
```

- `Not After` shows the new expiry.
- For a full chain check, `-showcerts` should list the leaf **and both intermediates** being
  served. A browser padlock with no warnings on a *clean* machine (one that never manually
  imported the root) is the real proof the chain is complete.

---

## Notes & gotchas

- **Private key handling:** store the `.key` somewhere safe and access-controlled; if it leaks, the cert must be reissued/revoked. Don't commit it to git.
- **SANs are the #1 mistake** — always carry forward every `DNS:` name from the old cert.
- **Subject must match what Entrust has on file.** We mirror the live cert exactly (no locality/OU, since the current cert has none).
- **You can reuse a previous key**, but generating a fresh one each renewal is the safer default (and what this runbook does).
- **Next reminder:** the new cert will expire ~1 year after issue. Watch for the `MYSC@gov.bc.ca` 30-day reminder, or set a calendar nudge ~45 days out.

---

*Last run: June 2026 — renewed the cert expiring Jul 12, 2026; new cert valid Jun 16 → Dec 31, 2026, installing on the OpenShift edge route (Steps 5–8 documented this cycle). Author: Allan Haggett.*
