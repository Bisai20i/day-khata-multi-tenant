# 13. Trial end, grace period and read-only expiry

Agreed with the user on 2026-12-16. Implemented and then restructured the same day; not yet run.

## Behaviour

| State | When | Tenant experience |
|---|---|---|
| Active | today <= access end, or no access end | Normal |
| Grace | after access end, up to grace end | Full access, warning banner for every user |
| Expired | after grace end | Read-only: view, print, export. No create, edit, cancel or delete |

- **Access end** = `license_ends_at` if set, else `trial_ends_at`, else none (never expires).
- **Grace end** = the later of (access end + `default_grace_period_days`) and `tenants.grace_extended_until`.
- All three are whole days in `Asia/Kathmandu`; the named day is included. 0 grace days means read-only the day after access ends.
- Access end and grace end are stored on the tenant row; the state depends on today and is not stored. No new `TenantStatus`, no cron. Scheduled backups, CBMS sending and fiscal year start keep running.
- Suspend stays separate and manual.
- A perpetual licence (start set, end blank) still follows the trial date, so clear the trial end date for such a tenant.
- A change to the default grace days applies at once to every tenant.
- A change of access end starts a new period: a grace extension of the old one is cleared.

Out of scope: email reminders, warnings before the access end, payments.

## Design

### Model (central)

- Migration `database/migrations/*_add_subscription_dates_to_tenants_table.php`, with `down()`:
  - `grace_extended_until` (date, nullable): what a platform owner enters.
  - `access_ends_on`, `grace_ends_on` (date, nullable, indexed): calculated, stored as `Y-m-d`, never entered.
- `App\Support\Subscription\Subscription`: the only place with date rules (calculation, state, days left). `$tenant->subscription()` returns it.
- `Tenant`: a `saving` hook recalculates the stored dates when a trial, licence or extension date changes, and clears the extension when the access end changes. `recalculateSubscriptionDates()` rewrites every tenant.
- `scopeInGrace` / `scopeExpired` compare the stored dates.
- `PlatformSetting`: stancl's `CentralConnection` trait (tenant requests read it); saving new grace days calls `recalculateSubscriptionDates()`.
- New `App\Enums\SubscriptionState`: `Active`, `Grace`, `Expired`.
- `isTrialExpired()` is whole-day inclusive, like `isLicenseExpired()`. `isPastGracePeriod()` (days since suspension) is removed.
- No backfill (no production data): a tenant saved before this change has no stored dates until it is next saved with a trial or licence date, or the default grace days change.
- Writes that skip model events (query builder `update`) do not recalculate.

### Read-only enforcement

- New middleware `EnsureSubscriptionWritable`, applied to the `auth:web` group in `routes/tenant.php`.
- GET, HEAD and OPTIONS always pass.
- When expired, other methods are refused except: `tenant.logout`, the profile password route, creating a backup, and switching the active branch (session only).
- Inertia requests: redirect back `withErrors(['subscription' => ...])`, so forms stay open and do not report success. JSON and AJAX requests: 403 with the same message.
- Login and impersonation sit outside the group and keep working. An impersonating platform admin is read-only too.
- The check reads only the tenant row; platform settings are read for the support email once it refuses.

### Tenant UI

- `HandleInertiaRequests`: `tenant.subscription` = `null` when active, else `{state, kind: 'trial'|'license', grace_ends_on, days_left, support_email}`.
- `AppLayout.vue`: banner for grace and expired; show `errors.subscription` when a write is refused.
- `useOpenFiscalYear.js`: `hasOpenFiscalYear` is also false when expired, which hides the posting buttons on about 30 pages with no per-page edits. The fiscal year banner must read the raw prop instead.
- `Pos.vue`: show the expiry message, not "No open fiscal year".
- Other create and edit buttons stay visible; the server refuses them.

### Central panel

- `PUT /tenants/{tenant}/grace` (`can:platform-owner`), `updateGrace()`: `grace_extended_until` (date after the default grace end, or blank to remove the extension) and a required `reason` when setting it. Refused when the tenant has no access end. Logged as `tenant.update_grace`.
- Tenant show: state badge, access end and grace end, "Extend grace" card. Fix the "access is restricted" sentence.
- Tenant list: state badge and a subscription filter (in grace, expired).
- Dashboard: "In grace" and "Expired" lists replace "Past grace period". "Expiring within 7 days" covers licences as well as trials.
- Settings copy: grace days are how long a tenant keeps full access before becoming read-only, and they apply to existing tenants too.

## Work chunks (in order)

1. **Model:** migration, `Subscription.php`, `Tenant.php`, `SubscriptionState.php`, `PlatformSetting.php`, `PlatformSettingController.php`.
2. **Enforcement:** the middleware, `routes/tenant.php`, `HandleInertiaRequests.php`.
3. **Tenant UI:** `AppLayout.vue`, `useOpenFiscalYear.js`, `Pos.vue`.
4. **Central backend:** `TenantController.php`, `DashboardController.php`, `routes/central-tenants.php`.
5. **Central UI:** tenant `Show.vue` and `Index.vue`, `Dashboard.vue`, settings `Edit.vue`.
6. Review the diff, run Pint, update `mem.md`.

No tests are written; verification is code review.

## Existing tests this breaks

- `tests/Feature/Central/Tenants/GracePeriodTest.php`: tests only the removed suspension-based grace period.
- `tests/Feature/Central/DashboardControllerTest.php`: its `tenantsPastGracePeriod` case.

Removed and trimmed on 2026-12-16 with the user's approval.
