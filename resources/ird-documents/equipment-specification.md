# Equipment and Software Specification

**Applicant:** {{APPLICANT_NAME}} (PAN {{APPLICANT_PAN}})
**Software:** {{SOFTWARE_NAME}}, version {{SOFTWARE_VERSION}}
**Application URL:** {{HOSTING_APP_URL}}

This document lists the hardware, system software and application components the billing
software runs on. Hosting facts that depend on the operator's contract are filled in from the
registration settings; everything else is read from the application's own source and configuration.

## 1. Server hardware

| Item | Specification |
| --- | --- |
| Hosting provider | {{HOSTING_PROVIDER}} |
| Provider registration (Nepal) | {{HOSTING_PROVIDER_REGISTRATION}} |
| Country of the server | {{HOSTING_COUNTRY}} |
| Data-centre / server location | {{HOSTING_SERVER_LOCATION}} |
| Processor | {{HOSTING_CPU}} |
| Memory (RAM) | {{HOSTING_MEMORY}} |
| Storage | {{HOSTING_STORAGE}} |

## 2. System software

| Item | Specification |
| --- | --- |
| Operating system | {{HOSTING_SERVER_OS}} |
| Web server | {{HOSTING_WEB_SERVER}} |
| PHP runtime | {{HOSTING_PHP_VERSION}} (the application requires PHP 8.3 or newer) |
| Database engine | {{HOSTING_DB_ENGINE}} {{HOSTING_DB_VERSION}} |
| TLS certificate issuer | {{HOSTING_SSL_PROVIDER}} |
| Database backup tool | `mysqldump` (path set by `MYSQLDUMP_PATH`, else taken from the system `PATH`) |
| Required PHP extensions | `pdo_mysql`, `openssl`, `mbstring`, `dom`, `xml`, `zip`, `zlib`, `gd`, `intl`, `fileinfo` (required by the PDF and Excel libraries the application ships with) |

## 3. Application components

| Component | Purpose |
| --- | --- |
| Laravel framework 13 | Web application framework (server side) |
| stancl/tenancy 3.10 | Multi-tenancy: each business gets its own physical database |
| Inertia.js 3 with Vue 3.5 | Browser user interface |
| barryvdh/laravel-dompdf 3 | PDF invoices, credit/debit notes and reports |
| maatwebsite/excel 4 | Excel exports of registers and reports |
| Laravel scheduler and database queue | Daily backups, backup retention, CBMS (IRD) synchronisation |

Version constraints are taken from the application's `composer.json` and `package.json`.

## 4. Client requirements

Any current desktop or mobile browser with JavaScript enabled (Chrome, Edge, Firefox, Safari).
No software is installed on the taxpayer's computers. Invoices are printed from the browser as
PDF on A4 (or A5 if the business chooses it), or on a thermal receipt printer for point-of-sale bills.

## 5. Network

- The application is reached only over HTTPS at {{HOSTING_APP_URL}}; plain HTTP requests are
  redirected to HTTPS when `FORCE_HTTPS_REDIRECT=true`.
- Outbound HTTPS to the IRD CBMS endpoint (`https://cbapi.ird.gov.np` by default) is needed for
  real-time invoice reporting.
- Outbound SMTP is needed for password resets and backup-failure alerts.
