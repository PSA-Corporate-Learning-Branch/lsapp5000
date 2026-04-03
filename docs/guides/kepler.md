# Kepler Server Access

Kepler is the web server that hosts course content managed by the Corporate Learning Branch. It is a Windows-based IIS server split into two parts:

1. **\Learning** — directories at `https://gww.bcpublicservice.gov.bc.ca/learning/`
   Requires IDIR authentication.
2. **\NonSSOLearning** — directories at `https://learn.bcpublicservice.gov.bc.ca/`
   Publicly accessible.

Kepler is managed by the [Corporate Services Division](https://insider.gww.gov.bc.ca/corporate-services/).

## Mapping the Drive

To access Kepler via file explorer, map one of these network paths:

- `\\Kepler.dmz\Learning`
- `\\Kepler.dmz\NonSSOLearning`

## Access Control

Write access is controlled via the security group **`PSA_w_ELM_prod_C`**.

> The current list of people with Kepler access and designated iStore submitters is maintained in the [LSApp Kepler page](/lsapp/documentation/kepler.php), which queries the staff directory in real time.

## Requesting Access

Corporate Learning designated iStore submitters may make requests through a permissible portal. Any Director may also submit these requests via email.

**To request access:**

Send an email to [ItServiceRequest@gov.bc.ca](mailto:ItServiceRequest@gov.bc.ca) with the following template:

```
Subject: Request: Add user to PSA_w_ELM_prod_C on Kepler

Dear IT Service Request Team,

Please add:

[Full Name] ([IDIR]) [Email]

to security group PSA_w_ELM_prod_C on Kepler.

Thank you,

The Corporate Learning Branch
```

BCC `Corporatelearning.admin@gov.bc.ca` on the request so admin records are kept up to date.

## Related

- [Video Embedding Guide](video-embedding.md) — how to embed videos hosted on Kepler
- [Snowplow Analytics](snowplow.md) — analytics tracking for Kepler-hosted pages
