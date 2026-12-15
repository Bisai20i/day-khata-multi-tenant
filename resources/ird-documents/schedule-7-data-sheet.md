# Schedule 7 Data Sheet (Tripartite Agreement)

**Applicant (software provider):** {{APPLICANT_NAME}}
**PAN:** {{APPLICANT_PAN}}
**Address:** {{APPLICANT_ADDRESS}}
**Contact:** {{APPLICANT_CONTACT_PERSON}}, {{APPLICANT_PHONE}}, {{APPLICANT_EMAIL}}

Technical facts for the tripartite agreement between the Inland Revenue Department, the
software provider and the hosting operator.

## 1. Software

| Item | Value |
| --- | --- |
| Software name | {{SOFTWARE_NAME}} |
| Version | {{SOFTWARE_VERSION}} |
| Type | Web-based (cloud) billing and accounting, multi-business |
| Application URL | {{HOSTING_APP_URL}} |

## 2. Hosting

| Item | Value |
| --- | --- |
| Hosting operator | {{HOSTING_PROVIDER}} |
| Operator registration in Nepal | {{HOSTING_PROVIDER_REGISTRATION}} |
| Server country | {{HOSTING_COUNTRY}} |
| Server location (data centre) | {{HOSTING_SERVER_LOCATION}} |
| Operating system | {{HOSTING_SERVER_OS}} |
| Web server | {{HOSTING_WEB_SERVER}} |
| PHP version | {{HOSTING_PHP_VERSION}} |
| IRD inspection contact | {{HOSTING_IRD_ACCESS_CONTACT}} |

## 3. Database

| Item | Value |
| --- | --- |
| Engine and version | {{HOSTING_DB_ENGINE}} {{HOSTING_DB_VERSION}} |
| Data separation | One physical database per business, created by stancl/tenancy (multi-database mode). Database name: `tenant` followed by the business's tenant id. |
| Central database | Holds the list of businesses, their domains, platform administrators and the job queue; holds no invoices. |
| Backups | Daily at 20:00 Asia/Kathmandu, kept 2555 days by default (never less than 365); see the Backup and Recovery Procedure. |

## 4. Transport security (SSL/TLS)

| Item | Value |
| --- | --- |
| Certificate issuer | {{HOSTING_SSL_PROVIDER}} |
| HTTPS enforcement | `FORCE_HTTPS_REDIRECT=true`: every plain-HTTP request is answered with a permanent (301) redirect to HTTPS, and all generated links use `https://`. |
| Reverse proxy | Declared with `TRUSTED_PROXIES`, so the application sees the original HTTPS scheme and client IP. |
| HSTS | `Strict-Transport-Security: max-age=31536000` on HTTPS responses in production. |
| Session cookie | HTTPS-only (`SESSION_SECURE_COOKIE=true`). |

## 5. IRD integration

| Item | Value |
| --- | --- |
| Real-time reporting | IRD CBMS API (`/api/bill` and `/api/billreturn`), sent when the invoice or credit note is issued |
| CBMS base URL | `https://cbapi.ird.gov.np` (configurable as `CBMS_BASE_URL`) |
| Excise, health service tax, ESF | Not supported; reported as 0 (see the Excise Statement) |

## 6. Signatures

| Party | Name | Signature | Date |
| --- | --- | --- | --- |
| Software provider | {{APPLICANT_NAME}} | | |
| Hosting operator | {{HOSTING_PROVIDER}} | | |
| Inland Revenue Department | | | |
