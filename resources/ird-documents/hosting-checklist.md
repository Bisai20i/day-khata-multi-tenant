# Hosting Checklist (Schedule 7)

**Applicant:** {{APPLICANT_NAME}} (PAN {{APPLICANT_PAN}})
**Hosting operator:** {{HOSTING_PROVIDER}}
**Application URL:** {{HOSTING_APP_URL}}

The IRD procedure requires the server and its operator to be in Nepal, the server location to
be notified to the IRD in advance, and the IRD to be able to inspect the server. Each item
below must be confirmed, with evidence attached, before the registration is submitted.
The software cannot confirm these facts itself; they are provided by the operator.

## 1. Location and operator

| # | Check | Value / evidence | Done |
| --- | --- | --- | --- |
| 1.1 | The server is physically located in Nepal | {{HOSTING_COUNTRY}}, {{HOSTING_SERVER_LOCATION}} | [ ] |
| 1.2 | The hosting operator is a company registered in Nepal | {{HOSTING_PROVIDER}}, registration {{HOSTING_PROVIDER_REGISTRATION}} (attach certificate) | [ ] |
| 1.3 | The server location has been notified to the IRD in writing before go-live | Attach the letter and its acknowledgement | [ ] |
| 1.4 | Any change of server location or operator will be notified to the IRD in advance | Signed undertaking | [ ] |
| 1.5 | Off-site backups (if any) are also kept in Nepal | {{HOSTING_OFFSITE_BACKUP}} | [ ] |

## 2. IRD access to the server

| # | Check | Value / evidence | Done |
| --- | --- | --- | --- |
| 2.1 | A named contact arranges IRD inspections | {{HOSTING_IRD_ACCESS_CONTACT}} | [ ] |
| 2.2 | A read-only database account can be issued to IRD inspectors on request (SELECT privilege only, on the business databases named `tenant<id>`) | Procedure agreed with the operator | [ ] |
| 2.3 | IRD inspectors can be given a read-only user inside a business's account (a role holding only view and report permissions) | Procedure agreed with the business | [ ] |
| 2.4 | Inspector access is logged and withdrawn after the inspection | Activity log / operator log | [ ] |

## 3. Server configuration

| # | Check | Value / evidence | Done |
| --- | --- | --- | --- |
| 3.1 | Valid TLS certificate on the application URL and every business sub-domain | {{HOSTING_SSL_PROVIDER}} | [ ] |
| 3.2 | `FORCE_HTTPS_REDIRECT=true`, `TRUSTED_PROXIES` and `SESSION_SECURE_COOKIE=true` set in production | Deployment runbook section 3 | [ ] |
| 3.3 | Cron runs `php artisan schedule:run` every minute | `crontab -l` output | [ ] |
| 3.4 | Queue worker is running under a process supervisor | Supervisor status output | [ ] |
| 3.5 | `mysqldump` is installed and a manual backup succeeds | A `completed` row on the Backups page | [ ] |
| 3.6 | A restore drill into a scratch database has been carried out | Date and result recorded | [ ] |
| 3.7 | Server time zone and clock are correct (NTP); the application uses Asia/Kathmandu | `timedatectl` output | [ ] |
| 3.8 | Database engine and version | {{HOSTING_DB_ENGINE}} {{HOSTING_DB_VERSION}} | [ ] |
| 3.9 | PHP version | {{HOSTING_PHP_VERSION}} | [ ] |

## 4. Sign-off

| Role | Name | Signature | Date |
| --- | --- | --- | --- |
| Software provider | {{APPLICANT_CONTACT_PERSON}} | | |
| Hosting operator | {{HOSTING_PROVIDER}} | | |
