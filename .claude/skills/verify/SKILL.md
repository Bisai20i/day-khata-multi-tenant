---
name: verify
description: Run day-khata in an isolated copy and drive it in a headless browser to verify a change without touching the working checkout or its database.
---

# Verify day-khata

1. Copy the project to a temp folder, leaving out `.git`, `storage/logs`, `database/database.sqlite` and `public/hot`.
2. In the copy: set `APP_URL=http://127.0.0.1:9111` in `.env`, `touch database/database.sqlite`, then
   `php artisan migrate --seed --force`, `php artisan db:seed --class=PlatformAdminSeeder --force`, `npm run build`.
3. `php artisan serve --host=127.0.0.1 --port=9111` (background).
4. Drive it with `playwright-core` installed outside the project, `chromium.launch({ channel: 'msedge' })`.
5. Central admin: `http://127.0.0.1:9111/login`, `admin@example.com` / `password`. Create a tenant at `/tenants/create`
   (queue is `sync`, so it provisions inline). Tenant is `http://<subdomain>.localhost:9111/login`; the owner email is
   shown read-only on the create form.
6. Before posting anything in the tenant: a fiscal year (`/fiscal-years`), an item category, then items.

Gotchas: wait a few seconds after login; new sale and new purchase are panels opened from `/sales` and `/purchases`
(no `/create` URL); stub `window.print` with `context.addInitScript`; the "Blocked script execution in about:srcdoc"
console error on estimate preview is the dev-only Boost browser logger.
