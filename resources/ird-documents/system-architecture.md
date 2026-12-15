# System Architecture

**Applicant:** {{APPLICANT_NAME}} (PAN {{APPLICANT_PAN}})
**Software:** {{SOFTWARE_NAME}}, version {{SOFTWARE_VERSION}}
**Application URL:** {{HOSTING_APP_URL}}

## 1. Overview

The software is a web-based (cloud) accounting and billing system. Businesses use it through a
browser; all data is stored on the server at {{HOSTING_SERVER_LOCATION}}, {{HOSTING_COUNTRY}},
operated by {{HOSTING_PROVIDER}}.

```
 Browser (staff of a business)          Browser (platform administrator)
            |  HTTPS                                |  HTTPS
            v                                       v
 +-----------------------------------------------------------------+
 | Web server ({{HOSTING_WEB_SERVER}}) + PHP {{HOSTING_PHP_VERSION}}                     |
 |   Laravel application                                           |
 |     - business sub-domain  -> tenant routes (billing, books)    |
 |     - central domain       -> platform administration           |
 |   Scheduler (cron, every minute)   Queue worker (database queue) |
 +-----------------------------------------------------------------+
            |                         |                     |
            v                         v                     v
   Central database          One database per        Private file storage
   (businesses, domains,     business               (backups, logos)
    platform admins, jobs)   (tenant<id>)
            |
            v  HTTPS (outbound)
   IRD CBMS API (https://cbapi.ird.gov.np)
```

## 2. Layers

| Layer | Technology | Role |
| --- | --- | --- |
| Presentation | Vue 3 pages served through Inertia.js | Forms, lists, reports in the browser. No business rule is decided in the browser; the server re-validates everything. |
| Application | Laravel 13 (PHP) | Routing, permission checks, validation, posting of invoices and ledger entries, PDF and Excel output. |
| Tenancy | stancl/tenancy 3.10 | Identifies the business from the domain name and switches the database connection to that business's own database. |
| Data | {{HOSTING_DB_ENGINE}} {{HOSTING_DB_VERSION}} | One central database plus one physical database per business, named `tenant<tenant id>`. |
| Background | Laravel scheduler and database queue | Daily backups (20:00), backup retention (20:30), fiscal-year start, CBMS sending and retries. |

## 3. Multi-tenancy and data isolation

- A business is identified by its own domain or sub-domain. Requests to a business domain
  are refused on the central domain and vice versa.
- After identification, every database query runs against that business's own database.
  There is no shared table holding two businesses' invoices.
- Background jobs carry the business id and run inside that business's context.

## 4. Security

- HTTPS for all traffic; HTTP is redirected to HTTPS (`FORCE_HTTPS_REDIRECT`), the
  `Strict-Transport-Security` header is sent in production, and the proxy in front of the
  application is declared with `TRUSTED_PROXIES`.
- Security headers on every page: Content-Security-Policy, `X-Content-Type-Options: nosniff`,
  Referrer-Policy and `frame-ancestors 'none'`.
- Passwords are stored as bcrypt hashes. CBMS credentials are stored encrypted.
- Every business route is guarded by a named permission; the business owner manages roles.

## 5. Document flow (sales invoice)

1. A user with the sales permission enters the invoice. The server validates it, takes the
   next number from the fiscal-year sequence and posts the invoice, its ledger entries and stock
   movements in one database transaction.
2. The Schedule 5 register row (`master_bills`) is written when the invoice is issued and
   refreshed on every later print, cancellation, return or CBMS response.
3. In IRD mode with CBMS enabled, a queued job sends the invoice to the IRD CBMS API and stores
   the response in the CBMS sync log.
4. Printing writes a print-log row and produces the PDF. From then on the invoice is locked in
   IRD mode; corrections go through a credit note.

## 6. Reports available to the IRD

Sales and purchase VAT books, sales and purchase return registers, sales and purchase
registers, the unified VAT register, the Schedule 5 register, TDS report, cancelled
documents, corrected invoices, print log and activity log. The tax books and registers are
available as PDF, Excel and XML.
