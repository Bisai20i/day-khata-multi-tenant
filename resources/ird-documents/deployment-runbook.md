# Deployment Runbook

**Application URL:** {{HOSTING_APP_URL}}
**Application directory:** {{HOSTING_APP_PATH}}
**Server:** {{HOSTING_SERVER_OS}}, {{HOSTING_WEB_SERVER}}, PHP {{HOSTING_PHP_VERSION}}, {{HOSTING_DB_ENGINE}} {{HOSTING_DB_VERSION}}

Internal operating document for the hosting operator. Every command is run from the
application directory as the user that owns it (never as root, except where noted).

## 1. Server prerequisites

- PHP 8.3 or newer with the extensions `pdo_mysql`, `openssl`, `mbstring`, `dom`, `xml`,
  `zip`, `zlib`, `gd`, `intl`, `fileinfo`.
- MySQL 8 (or MariaDB) server, plus the client tools `mysqldump` and `mysql`.
- Composer 2, and Node.js with npm for building the browser assets.
- A web server pointing its document root at `{{HOSTING_APP_PATH}}/public`, answering for the
  central domain(s) and for `*.<TENANT_BASE_DOMAIN>` (every business gets a sub-domain).
- A TLS certificate covering the central domain and the business sub-domains (a wildcard
  certificate for `*.<TENANT_BASE_DOMAIN>`).
- The database user in `DB_USERNAME` must be allowed to create databases: a new database
  `tenant<id>` is created for every new business.

## 2. Environment (`.env`) for production

| Variable | Value | Why |
| --- | --- | --- |
| `APP_ENV` | `production` | Enables production-only behaviour such as HSTS |
| `APP_DEBUG` | `false` | Never show stack traces to users |
| `APP_URL` | {{HOSTING_APP_URL}} | Base for generated links |
| `CENTRAL_DOMAINS` | central host name(s), comma-separated | Where the platform administration is served |
| `TENANT_BASE_DOMAIN` | parent domain of the business sub-domains | Businesses are reached at `<name>.<TENANT_BASE_DOMAIN>` |
| `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | MySQL settings | Central database; business databases use the same server |
| `QUEUE_CONNECTION` | `database` | Jobs are stored in the central database |
| `TRUSTED_PROXIES` | `*` or the proxy IPs, comma-separated | Required when a load balancer or reverse proxy terminates TLS. Set this **before** turning on the redirect, otherwise every request looks like HTTP and redirects forever |
| `FORCE_HTTPS_REDIRECT` | `true` | Redirect HTTP to HTTPS and generate `https://` links |
| `SESSION_SECURE_COOKIE` | `true` | Session cookie only sent over HTTPS |
| `MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | SMTP account | Password resets and backup-failure alerts (platform settings can override the mail account) |
| `MYSQLDUMP_PATH` | full path to `mysqldump`, or empty if it is on `PATH` | Used by every backup |
| `MYSQL_PATH` | full path to `mysql`, or empty if it is on `PATH` | Used by the restore command |
| `BACKUP_RETENTION_DAYS` | `2555` (minimum effective value 365) | Backup retention |
| `CBMS_MODE` | `live` once the IRD account is confirmed (default `simulation` never calls the IRD) | Real-time invoice reporting |
| `CBMS_BASE_URL` | `https://cbapi.ird.gov.np` | IRD CBMS endpoint |

**Configuration cache warning.** `TRUSTED_PROXIES` (read in `bootstrap/app.php`) and
`MYSQLDUMP_PATH` (read in the backup code) are read with `env()` outside the `config/` files.
After `php artisan config:cache` Laravel no longer loads `.env`, so those two values are only
seen if they are set as real environment variables of the PHP-FPM pool, the cron user and the
queue worker. Either set them there, or do not run `config:cache`.

Find the `mysqldump` path with `command -v mysqldump` and check that both the web server user
and the cron user can run it (`<path> --version`).

## 3. First deployment

```
cd {{HOSTING_APP_PATH}}
composer install --no-dev --optimize-autoloader
cp .env.example .env            # then edit as in section 2
php artisan key:generate
php artisan migrate --force             # central database
php artisan tenants:migrate --force     # every business database (none yet on a fresh install)
php artisan storage:link
npm ci && npm run build
php artisan route:cache
php artisan view:cache
php artisan event:cache
php artisan platform-admin:create       # first platform administrator
```

`storage/` and `bootstrap/cache/` must be writable by the web server user.

## 4. Scheduler (cron)

Add exactly one cron entry for the application user, running every minute:

```
* * * * * cd {{HOSTING_APP_PATH}} && php artisan schedule:run >> /dev/null 2>&1
```

Check it with `crontab -l` and `php artisan schedule:list`. Scheduled tasks (time zone
Asia/Kathmandu): daily backups 20:00, backup pruning 20:30, CBMS send pending hourly, CBMS
retry failed at :30 past each hour, CBMS nightly sync 00:05, fiscal-year auto-start daily.

## 5. Queue worker

New-business provisioning and CBMS sending run as queued jobs. Keep one worker running
under Supervisor (or systemd):

```
[program:daykhata-worker]
command=php {{HOSTING_APP_PATH}}/artisan queue:work database --sleep=3 --tries=1 --max-time=3600
directory={{HOSTING_APP_PATH}}
user=<application user>
autostart=true
autorestart=true
stopwaitsecs=3600
redirect_stderr=true
stdout_logfile={{HOSTING_APP_PATH}}/storage/logs/worker.log
```

After `supervisorctl reread && supervisorctl update`, check with `supervisorctl status`.

## 6. Every later deployment

```
cd {{HOSTING_APP_PATH}}
php artisan down
git pull                                   # or unpack the release
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan tenants:migrate --force        # before serving the new code
npm ci && npm run build
php artisan route:cache
php artisan view:cache
php artisan event:cache
php artisan queue:restart                  # workers reload the new code
php artisan up
```

Take a backup first if the release contains database migrations (`php artisan backups:run-daily`
backs up every active business).

## 7. Post-deployment checks

1. `curl -I http://<central domain>/` returns `301` to `https://` (redirect is on).
2. `curl -I https://<central domain>/login` shows `Strict-Transport-Security` and
   `Content-Security-Policy` headers.
3. Log in to a business and create a manual backup on the Backups page; it must show
   `completed`.
4. `php artisan schedule:list` shows the jobs in section 4, and the cron entry exists.
5. `supervisorctl status` shows the worker `RUNNING`.
6. Send a test email from the platform settings page.
