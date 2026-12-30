# e-Koperasi — Agent Guide

Read this file first, then `README.md` for setup and the human-facing file layout.

## Project snapshot

e_Koperasi multi-outlet inventory and express pre-order system.
LAMP stack, vanilla PHP/HTML/CSS/JS. No framework, package manager, or build step.

- PHP 8.2+ / MariaDB 10.4+ (local XAMPP)
- Database: `e_koperasi_db`
- Auth roles: `Admin`, `Staff`, `Delivery`, `Customer`
- Entry points: `index.php` (public storefront), `login.php` (authentication), `delivery_dashboard.php` (Delivery role)

## Local commands

```bash
# Start XAMPP services (Linux)
sudo /opt/lampp/lampp start

# Lint PHP after editing
/opt/lampp/bin/php -l admin_dashboard.php
/opt/lampp/bin/php -l outlet_dashboard.php
/opt/lampp/bin/php -l index.php
/opt/lampp/bin/php -l checkout.php
/opt/lampp/bin/php -l payment.php
/opt/lampp/bin/php -l my_orders.php
/opt/lampp/bin/php -l login.php
/opt/lampp/bin/php -l forgot_password.php
/opt/lampp/bin/php -l register.php
/opt/lampp/bin/php -l verify_otp.php
/opt/lampp/bin/php -l profile.php
/opt/lampp/bin/php -l includes/otp_helpers.php
/opt/lampp/bin/php -l includes/mailer.php
/opt/lampp/bin/php -l api/fetch_orders.php
/opt/lampp/bin/php -l api/fetch_deliveries.php
/opt/lampp/bin/php -l api/upload_product_image.php
/opt/lampp/bin/php -l includes/storefront_helpers.php
/opt/lampp/bin/php -l includes/upload_image.php
/opt/lampp/bin/php -l includes/s3_client.php
/opt/lampp/bin/php -l includes/order_queue_helpers.php
/opt/lampp/bin/php -l includes/order_token_helpers.php
/opt/lampp/bin/php -l includes/delivery_helpers.php
/opt/lampp/bin/php -l delivery_dashboard.php
/opt/lampp/bin/php -l reports.php
/opt/lampp/bin/php -l customers.php
/opt/lampp/bin/php -l includes/report_helpers.php
/opt/lampp/bin/php -l includes/account_helpers.php
/opt/lampp/bin/php -l includes/db_connect.php

# Serve from the repo root
/opt/lampp/bin/php -S localhost:8000

# Database shell
/opt/lampp/bin/mysql -uroot e_koperasi_db

# Import schema (first setup)
/opt/lampp/bin/mysql -uroot e_koperasi_db < e_koperasi_db.sql

# Apply schema migrations that post-date an existing dump
/opt/lampp/bin/mysql -uroot --default-character-set=utf8mb4 e_koperasi_db < db/migrations/001_order_tokens.sql
/opt/lampp/bin/mysql -uroot --default-character-set=utf8mb4 e_koperasi_db < db/migrations/002_delivery_system.sql
/opt/lampp/bin/mysql -uroot --default-character-set=utf8mb4 e_koperasi_db < db/migrations/003_username_case_sensitive.sql
/opt/lampp/bin/mysql -uroot --default-character-set=utf8mb4 e_koperasi_db < db/migrations/004_pickup_schedule.sql
/opt/lampp/bin/mysql -uroot --default-character-set=utf8mb4 e_koperasi_db < db/migrations/005_email_verification.sql
/opt/lampp/bin/mysql -uroot --default-character-set=utf8mb4 e_koperasi_db < db/migrations/006_outlet_fulfillment.sql
/opt/lampp/bin/mysql -uroot --default-character-set=utf8mb4 e_koperasi_db < db/migrations/007_customer_account_status.sql
```

`includes/db_connect.php` supports `DB_HOST`, `DB_USER`, `DB_PASS`, and `DB_NAME`,
falling back to `127.0.0.1` / `root` / empty password / `e_koperasi_db`.

## Architecture map

| Path | Responsibility |
| :--- | :--- |
| `customers.php` | Admin-only customer directory: search/filter/paginate `role = 'Customer'` accounts (username, full name, email, verified, status + reason); POST `suspend`/`ban` (required reason) and `reactivate` via CSRF-protected modal forms, PRG with session flash. Non-Admin redirected to `login.php` |
| `login.php`, `register.php`, `logout.php` | Authentication, session setup; Suspended/Banned customers are blocked after password verification with the status + reason shown; safe redirect whitelist (`index.php`, `checkout.php`, `payment.php`, `my_orders.php`, `profile.php`) honored for all roles, otherwise role defaults (Delivery → `delivery_dashboard.php`). `register.php` is CSRF-protected and inserts the customer unverified; unverified password-verified logins redirect to `verify_otp.php` instead of creating a login session |
| `verify_otp.php` | Pending-verification page: submits the 6-digit email OTP or requests a resend (CSRF, DB-backed cooldown/attempts) |
| `includes/otp_helpers.php` | `otp_issue()`, `otp_verify_email()`, resend wait calculation, pending-verification session/flash helpers; stores `password_hash()` OTP rows in `email_otp` |
| `includes/mailer.php` | `send_otp_email()`: env-selected OTP transport (`APP_ENV=local MAIL_MODE=log` only logs the OTP; production defaults to Lambda mode with `OTP_API_URL` + `OTP_API_SECRET`) |
| `aws/send_otp_lambda.py` | Separate `/send-otp` API Gateway Lambda: checks `X-OTP-Secret`, validates JSON, sends OTP through Gmail SMTP (`SMTP_USER`, `SMTP_APP_PASS`) |
| `aws/send_email_lambda.py` | Order-status notification Lambda (`NOTIFY_API_URL`): reads `order_id` + optional `event` (default `ready`, allowed `ready`/`out_for_delivery`/`delivered`), loads order/customer/outlet from RDS, emails via Gmail SMTP |
| `forgot_password.php` | Guest password reset in two steps: verify username + email + phone on file, then set a new password (CSRF, prepared statements, 10-minute verified window, session attempt throttle). Only `account_status = 'Active'` accounts can verify or reset. No email/SMTP; does not log the user in |
| `admin_dashboard.php` | Admin-only outlets, staff/Delivery accounts, and master inventory; POST handlers and all admin UI, including the bulk add-products repeater |
| `outlet_dashboard.php` | Outlet-scoped inventory, stock adjustment, catalog assignment, orders/audit views, and delivery assignment/reassignment |
| `delivery_dashboard.php` | Delivery role dashboard: assigned jobs, unassigned ready-delivery pool (claim), status transitions, and history |
| `reports.php` | Read-only sales reports for Admin (all outlets or one, with outlet comparison in the all-outlets view) and Staff (own outlet only); period filter, KPI cards, CSS revenue chart, top products, category/payment/fulfilment splits. On-screen only, no CSV export |
| `api/fetch_orders.php` | JSON feed of active paid orders (`Pending`/`Ready` with `payment_status = 'Success'`) plus delivery fields and outlet Delivery staff; RBAC + 401 for unauthorized callers |
| `api/fetch_deliveries.php` | JSON feed of `{ mine, available, history, counts }` for the signed-in Delivery account's outlet; masks customer/room/items in the available pool; RBAC + 401 |
| `api/upload_product_image.php` | Admin-only, CSRF-protected upload endpoint for the Inventories **Bulk images** modal: validates one image per request, calls `assign_image_to_target()` in `includes/upload_image.php`, returns JSON; 401/403 for guests/non-Admin/bad CSRF, 422 for existing image without overwrite or invalid files |
| `index.php` | Public storefront: outlet selector, catalog filters, grouped variants, cart drawer |
| `checkout.php` | Pickup or delivery checkout; CSRF, address validation, optional pickup date/time, delivery fee, stock locking, order/payment/delivery creation |
| `payment.php` | Simulated payment success/failure/retry and cancel with stock restoration and delivery-row cleanup; shows order token with `Ref #<order_id>` |
| `my_orders.php` | Customer order history with delivery fee/address/status; clears the cart after a paid order; shows order token with `Ref #<order_id>` |
| `profile.php` | Account/profile settings for all roles: details, email, password. Changing email resets `email_verified_at`, invalidates old OTPs, clears the login session, issues/sends a new OTP, and redirects to `verify_otp.php` |
| `includes/db_connect.php` | mysqli connection + session bootstrap (cookie hardening; env-driven config). After connecting, clears any Customer session whose `account_status` is not `Active` (regenerates session, stores `login_error_flash`, redirects to `login.php`) |
| `includes/account_helpers.php` | `ACCOUNT_STATUS_*` constants, `account_block_message()` (login error with reason), `account_status_for_action()` for Suspend/Ban |
| `includes/csrf_helpers.php` | `csrf_token()`, `csrf_valid()`, `csrf_field()` shared by dashboards and storefront |
| `includes/upload_image.php` | Image validation, WebP conversion (`cwebp`), storage, deletion, `product_image_url()` render-time URL resolution, and `assign_image_to_target()` (shared product/group image attach used by the admin bulk image tool) |
| `includes/s3_client.php` | Dependency-free SigV4 S3 client (`s3_put_object`, `s3_delete_object`, `s3_public_url`) driven by `AWS_S3_BUCKET`/`AWS_REGION`/`ASSET_BASE_URL`; instance-role credentials via IMDSv2, or env keys |
| `includes/storefront_helpers.php` | Outlet/catalog/stock/audit helpers; CSRF wrappers delegate to `csrf_helpers.php` |
| `includes/order_queue_helpers.php` | Shared outlet order queries: active paid queue (`fetch_outlet_order_queue`) and read-only history (`fetch_outlet_order_history`) with item lines, token labels, and delivery fields |
| `includes/order_token_helpers.php` | `allocate_order_token()` / `format_order_token()` for per-outlet daily tokens |
| `includes/delivery_helpers.php` | Delivery fee constant/helper, status labels/badges, outlet Delivery staff lookup, and dashboard job queries |
| `includes/notification_helpers.php` | `notify_order_event($order_id, $event)` POSTs `{"order_id", "event"}` to `NOTIFY_API_URL` with short timeouts; non-fatal email hook for `ready`, `out_for_delivery`, `delivered` |
| `includes/report_helpers.php` | Read-only reporting helpers: period resolution (`report_resolve_range`), and sales/KPI queries (`report_summary`, `report_revenue_series`, `report_top_products`, `report_category_sales`, `report_payment_methods`, `report_fulfilment`, `report_outlet_performance`) |
| `db/migrations/001_order_tokens.sql` | Adds `orders.order_token`, backfills existing orders, creates/seeds `order_token_counter` |
| `db/migrations/002_delivery_system.sql` | Adds `Delivery` role, `orders.delivery_fee`, nullable `delivery.staff_delivery_id`, and drops the old UNIQUE key |
| `db/migrations/003_username_case_sensitive.sql` | Switches `user.username` to a binary (`utf8mb4_bin`) collation so username matches are case-sensitive while email matches stay case-insensitive |
| `db/migrations/004_pickup_schedule.sql` | Adds nullable `orders.pickup_datetime` for optional scheduled pickup on Pickup orders |
| `db/migrations/005_email_verification.sql` | Adds `user.email_verified_at` (existing users backfilled verified), creates `email_otp` with FK cascade to `user` |
| `db/migrations/006_outlet_fulfillment.sql` | Adds `outlet.pickup_enabled` and `outlet.delivery_enabled` (both default 1, at least one required) |
| `db/migrations/007_customer_account_status.sql` | Adds `user.account_status` (`Active`/`Suspended`/`Banned`, default `Active`), `status_reason`, `status_updated_at` |
| `css/style.css` | Shared tokens, reset, alerts, badges, modal, forms |
| `css/dashboard.css` | Shared dashboard chrome: topbar, sidebar, cards, FAB |
| `css/inventory.css` | Shared inventory cards, filters, badges, stock tables, add-product tabs |
| `css/outlet.css` | Outlet-only overrides |
| `css/delivery.css` | Delivery dashboard styles |
| `css/reports.css` | Sales reports page styles (KPI cards, CSS bar chart, share bars, responsive grid) |
| `css/customers.css` | Customers page overrides (wider table, status/reason cells, action buttons, modal hint) |
| `css/auth.css` | Login/register pages |
| `css/storefront.css` | Shared storefront header, catalog, cards, cart drawer |
| `css/checkout.css` | Checkout and payment simulation styles |
| `css/orders.css` | Customer order history styles |
| `css/profile.css` | Account/profile settings styles |
| `js/main.js` | `openModal`, `closeModal`, `toggleMenu`, outside-click close |
| `js/auth.js` | Password show/hide toggle (`.password-toggle`); loaded by login, register, and profile |
| `js/otp.js` | Six-box OTP entry on `verify_otp.php`: digits only, auto-advance, backspace/arrow navigation, and paste support |
| `js/upload.js` | Generic `[data-dropzone]` drag/drop image component |
| `js/dashboard.js` | Sidebar toggle |
| `js/admin.js` | Admin-only modal prefill, outlet fulfillment toggle validation, and product-group/variant helpers |
| `js/outlet.js` | Outlet-only add/edit modal logic, inventory filtering, and 4s order-queue polling |
| `js/delivery.js` | Delivery dashboard 4s polling and card builder (createElement/textContent) |
| `js/customers.js` | Prefills the Suspend/Ban modal on `customers.php` from row data attributes |
| `js/storefront.js` | Cart storage helpers + storefront UI; exposes `window.StorefrontCart` |
| `js/checkout.js` | Validates the localStorage cart and submits the order payload |
| `js/orders.js` | Clears the cart when `window.ORDERS_PAGE.clearCart` is true |
| `e_koperasi_db.sql` | Local schema/data dump (gitignored) |
| `run_php.sh` | Local convenience launcher (gitignored) |

## Data model rules

- `product_group` represents a variant family (e.g. Fanta).
- Each variant is still a normal `product` row:
  - `product.group_id` points at the group, or `NULL` for a standalone product.
  - `product.variant_name` holds the flavour/variant label.
  - `UNIQUE (group_id, variant_name)` prevents duplicate variants in a group.
  - Display name is rebuilt as `group_name + " " + variant_name`.
- Group owns the shared category and image; each variant keeps its own price and image.
- `product.group_id` uses `ON DELETE SET NULL`; deleting a group ungroups its variants instead of deleting them.
- Deleting a product that has order or stock-history rows is intentionally blocked by foreign keys.
- `inventory_transaction` is the stock audit trail; writes to it must stay consistent with `outlet_inventory` changes.
- `outlet.pickup_enabled` and `outlet.delivery_enabled` are admin-managed Fulfillment toggles (both default on; a DB CHECK and the admin handlers require at least one). Checkout keeps a disabled method visible but disabled, selects the first available method by default, and rejects a POST using a disabled method server-side.
- Checkout supports `Pickup` and `Delivery`. Delivery adds `delivery_fee` (RM 1.50 via `DELIVERY_FEE`/`delivery_fee_for_method()`) to `orders.total_amount` and `payment.amount`, requires `hostel_block` and `room_number`, and inserts a `delivery` row (`Pending`, `staff_delivery_id = NULL`) inside the checkout transaction. Item subtotals stay item-only.
- Checkout writes are transactional: lock `outlet_inventory` with `FOR UPDATE`, re-read prices from `product`, allocate the next `orders.order_token` from `order_token_counter` for that outlet/day, insert the order/items (and delivery row), decrement stock, and log `Stock_Out` with a branch Staff (or Admin) actor.
- Order tokens are per outlet per calendar day, stored as `orders.order_token` (1–999) and displayed zero-padded (`001`–`999`). Different outlets may share the same token; `order_id` stays the internal key for actions, redirects, and audit remarks. `allocate_order_token()` must stay inside the checkout transaction (`order_token_counter` is locked until commit/rollback); never compute `MAX(order_token)+1` in application code. The counter caps each outlet at 999 tokens per day and rejects further checkout for that day. Customer-facing pages (`my_orders.php` cards and payment/placed/cancel flash messages, `payment.php` heading and summary) also show `order_token_label` as the primary order label with `order_id` as a secondary `Ref #<order_id>` next to the payment reference or in the summary, keeping the token staff/couriers see consistent across roles; all URLs, POST actions, redirects, and audit remarks still use `order_id`.
- `orders.pickup_datetime` (`DATETIME NULL`) holds the optional scheduled pickup for Pickup orders; it stays `NULL` for Delivery and for Pickup orders left blank. Checkout validates it against `SELECT NOW()` from the DB (same clock as `orders.order_date`): date + time are both-or-neither, strict `Y-m-d` / `H:i`, between today and today + 7 days, and not already passed. `storefront_pickup_label()` in `includes/storefront_helpers.php` formats it for the payment summary, My Orders, outlet queue/history cards, and `api/fetch_orders.php` (`pickup_label`). Delivery checkout is unchanged.
- `orders.order_status` and `payment.payment_status` are independent. A successful simulated payment sets payment `Success` but leaves the order `Pending`; staff move pickup orders `Ready` → `Completed`, while Delivery orders are completed by the Delivery account.
- `Delivery` is a dedicated `user.role` value and requires `user.outlet_id`; Delivery accounts are outlet-bound (only their outlet's jobs/claims are visible). `delivery.staff_delivery_id` is nullable (unassigned) and non-unique; `delivery.order_id` is `UNIQUE` (one delivery row per order).
- Delivery lifecycle: paid order `Pending` → outlet staff mark `Ready`; staff assign/reassign a same-outlet Delivery account while delivery is `Pending`/`Assigned` (`assign_delivery`), or a Delivery account atomically claims an unassigned `Ready` paid job (`claim_delivery`, conditional UPDATE so only one wins); courier moves `Assigned` → `Out_Of_Delivery` (`start_delivery`) → `Delivered` (`mark_delivered`, sets `date_of_delivery = NOW()` and `orders.order_status = 'Completed'` in the same transaction). Ownership/outlet/status checks must stay inside transactions with `FOR UPDATE` locks.
- The outlet generic status endpoint allows `Pending → Ready` for all orders, and `Ready → Completed` only for Pickup orders; Delivery orders cannot be completed by outlet staff. Marking a **Pickup** order `Ready` (only when the UPDATE succeeds) calls `notify_order_event($order_id, 'ready')`, which POSTs `{"order_id": ..., "event": "ready"}` to `getenv('NOTIFY_API_URL')` with short cURL timeouts; Delivery orders are excluded from that endpoint. Delivery notifications are sent on courier actions instead: `start_delivery` after commit sends `out_for_delivery`, and `mark_delivered` after commit sends `delivered`. Calls are skipped when the env var is unset and failures are only logged, never blocking/reverting the status. `aws/send_email_lambda.py` reads `event` (missing defaults to `ready`, unknown returns 400) to choose the email subject/body. Outlet cancellation is allowed only while order is `Pending`/`Ready` and delivery is not `Out_Of_Delivery`/`Delivered`. Cancelling restores stock and writes `Stock_In` audit rows in the same transaction as `Cancelled`; it also flips a `Success` payment to `Refunded` and deletes the linked `delivery` row. Both `payment.php` (customer failed payment) and `outlet_dashboard.php` `cancel_order` delete the delivery row; fee is refunded through the payment amount.
- `api/fetch_deliveries.php` returns `mine`, `available`, `history`, and `counts` for the Delivery session's outlet; the available pool and its API entries must hide customer name, phone, room number, and items until claimed. `js/delivery.js` mirrors the PHP card markup and never uses `innerHTML` with DB data.
- `user.username` is `UNIQUE` (`uq_username`) and case-sensitive (`utf8mb4_bin`). `login.php` matches on `email OR username`; email matching stays case-insensitive while username matching is case-sensitive, and the explicit `CONVERT(... USING utf8mb4) COLLATE utf8mb4_bin` keeps that true even before the migration is applied. Duplicate usernames would still make login non-deterministic.
- `user.account_status` (`ENUM('Active','Suspended','Banned')`, default `Active`) with `status_reason` (`VARCHAR(255) NULL`) and `status_updated_at` is Admin-managed from `customers.php` for `role = 'Customer'` only. `login.php` checks the status only after `password_verify()` and shows the status + reason (never on a wrong password); the `db_connect.php` guard kicks an already signed-in customer whose status is no longer Active and passes the same message via `login_error_flash`; `forgot_password.php` only accepts Active accounts. Suspend and Ban both block login; they differ in label/severity only. There is intentionally no delete/soft-delete function and no `deleted_at` column.
- `user.email_verified_at` (`DATETIME NULL`) gates login for self-registered customers. Migration 005 backfills existing accounts, and Admin-created Staff/Delivery/Admin accounts are inserted with `email_verified_at = NOW()`; only `register.php` inserts `NULL`. Email OTPs live in `email_otp` (hashed with `password_hash()`, purpose, email snapshot, attempts, expiry, consumed_at), not in `user` columns. OTP verification uses DB `NOW()` and `FOR UPDATE` in a transaction; issuing a new code consumes older unused ones; limits are 10-minute TTL, 5 attempts, 60-second resend cooldown, and 5 sends/hour. Transport is env-driven (`includes/mailer.php`): local uses `APP_ENV=local MAIL_MODE=log` (OTP only in terminal log; refused outside local), AWS uses `MAIL_MODE=lambda` (default in production) with `OTP_API_URL` + `OTP_API_SECRET` calling the separate `/send-otp` Lambda (`aws/send_otp_lambda.py`, env `SMTP_USER`, `SMTP_APP_PASS`, `OTP_API_SECRET`, header `X-OTP-Secret`). Send failures leave the account created and are surfaced on `verify_otp.php` with Resend Code.

## Current behavior that must be preserved

- Admin manages the master catalog, groups, variants, outlets, and staff/Delivery accounts. Delivery accounts require an outlet and appear in the Staffs tab.
- Admin can edit staff/Delivery/Admin accounts from the Staffs tab (`edit_staff`, `#editStaffModal`, `openEditStaffModal` in `js/admin.js`): fullname, username, email, phone, role, outlet, and an optional new password (blank keeps the current hash). Changing to Admin clears `outlet_id`; Staff/Delivery require one. Duplicate username (case-sensitive) or email (case-insensitive) is rejected. An admin's own row keeps no 3-dot menu and the server rejects self-edits (use `profile.php`). A Delivery account with `Assigned`/`Out_Of_Delivery` jobs cannot be re-roled or moved to another outlet until those jobs are reassigned or completed.
- The Inventories "+" button opens a bulk add form. Each row has a trash button,
  a compact image dropzone between the trash and product name, product name,
  searchable Category/Group comboboxes (each with a
  sticky "+ Create ..." item), an optional Variant/Flavour Name column that is
  shown only when a group is selected, and price. Row 1 cannot be deleted;
  "Add product +" appends rows. New category/group names (`name:` combobox
  values) are find-or-created on submit inside the same transaction. Grouped
  rows require a variant name and derive `product_name` as group + variant.
  Un-touched blank rows are skipped; the batch is all-or-nothing and uploaded
  images are deleted on rollback. Client-side validation (`js/admin.js`) blocks
  submit with one `#bulkError` alert at the top of the modal for an empty form,
  a missing product name/category/variant, or an invalid price; the modal stays
  open and the error clears on the next edit. The form uses `novalidate` so
  native tooltips do not replace this alert. There is no server-side modal
  reopen flag; a full-page server error simply shows the page alert.
- Admin can backfill existing images via Inventories → **Bulk images** (shown only in the all-branches view). The modal lists every master product and group via `window.IMAGE_TARGETS`; filenames are matched client-side after case/punctuation normalization against product full names, variant names, group names, and explicit `id-<n>`/`group-<n>` overrides. Ambiguous/unmatched files are reassigned through a per-row searchable combobox (`.bulk-images-combobox`, reusing the outlet catalog picker's `.catalog-option` styles and keyboard navigation); invalid type/size rows are marked and skipped. Existing images are skipped by default; "Replace images that already exist" opts into overwrite. Uploads are sequential one-file `fetch()` calls to `api/upload_product_image.php` (CSRF from `#bulkImagesCsrf`), never one large form POST. The endpoint re-validates Admin role/CSRF/target and calls `assign_image_to_target()`, which reuses `save_product_image()` (WebP + S3/local unchanged), rejects replacing an existing image unless `overwrite=1`, and deletes the old object only when no product or group references it. Results stay visible per row (errors retryable) with a "Reload inventory" action; the modal body `.bulk-images-body` is the scroll container so combobox panels flip above/below without being clipped; product/group matching and DOM updates avoid `innerHTML` with DB/user data.
- Admin does **not** distribute products to branches; branch staff add catalog items to their outlet.
- Outlet staff may still create standalone products from the outlet dashboard.
- The outlet add-item modal's "From Catalog" tab is a repeatable bulk form
  (`#existingProductForm`, `#catalogBulkRows`, `#catalogRowTemplate`) posted as
  `assign_catalog_products`. Each row has a searchable master-product combobox
  (`.catalog-product-value` hidden input, array name `product_id[]`) plus Initial Stock,
  Low-Stock Alert, and Availability. `outlet_dashboard.php` emits unassigned master
  products as `window.CATALOG_PRODUCTS` JSON (name, group, category, price) and
  `js/outlet.js` filters them client-side; products selected in another row are hidden
  from that row's picker. The first row cannot be deleted and "Add product +" appends
  rows via the template. Rows left at the defaults (blank product, stock 10, alert 5,
  Active) are skipped; completed rows are validated client-side and again server-side
  for product, non-negative whole-number stock/alert, duplicate product, and existing
  outlet inventory. The handler adds every row in one transaction (all-or-nothing),
  logging `Stock_In` only when initial stock is greater than zero. It reuses the
  `.combobox` CSS in `css/inventory.css` and the `.bulk-*` shell, with the row grid in
  `css/outlet.css`; it is self-contained (the admin bulk-add combobox in `js/admin.js`
  stays separate). There is no server-side modal reopen on validation failure.
- For grouped variants, outlet staff can edit only branch stock, reorder level, and availability.
  Name, category, price, and image are admin-managed and read-only at the outlet.
- Admin inventory URLs:
  - All products: `admin_dashboard.php?tab=inventories`
  - Branch-scoped view: `admin_dashboard.php?tab=inventories&outlet_id=<id>`
- Group filter sentinel: `0` = all groups, `-1` = ungrouped, `> 0` = group ID.
- Outlet catalog picker groups variants with `<optgroup>`.
- Storefront outlet selection precedence: `?outlet_id=`, then session, then first active outlet by name; `?outlet_id=` updates the session.
- Storefront catalog uses only `outlet_inventory.status = 'Active'`. Grouped cards share the group image/category, but each variant chip swaps price, image, stock badge, and add-button state.
- In the "All" view (including with search/in-stock filters), catalog cards render in `.catalog-category` sections with a category heading, groups first then standalone products. Selecting a single category pill renders the flat grid with headings hidden. Empty sections are hidden by `applyFilters()`. In grouped view the per-card `.badge-cat` and standalone category hint are hidden because the section heading already shows the category.
- Guests browse freely; customer checkout requires login and returns via a whitelisted `login.php?redirect=`. The whitelist is `index.php`, `checkout.php`, `payment.php`, `my_orders.php`, and `profile.php`, and a safe redirect is honored for all roles (otherwise Admin → `admin_dashboard.php`, Staff → `outlet_dashboard.php`, Delivery → `delivery_dashboard.php`, Customer → `index.php`). Non-customer roles see a Dashboard link on the storefront and are bounced to their dashboard from checkout/payment/orders; Delivery accounts can open `profile.php` (returns to `delivery_dashboard.php`).
- Email verification: new registrations redirect to `verify_otp.php` with a 6-digit code and the customer cannot log in until verified; unverified login with the correct password re-establishes the pending session and redirects there. `verify_otp.php` uses CSRF for verify/resend, keeps the email address in the page, and shows the resend cooldown/attempt errors from `otp_helpers.php`. Changing email in `profile.php` re-runs the same flow for the new address; reverting/expiring a code requires Resend Code. Admin-created accounts and pre-migration accounts are already verified.
- Cart localStorage key: `ekoperasi_storefront_cart_v1`. It is scoped by outlet and account; switching outlets with items prompts first, logout clears it, and a successful payment clears it on the orders page.
- Never trust cart prices or quantities: `checkout.php` revalidates both against the selected outlet's catalog.
- Every state-changing POST (storefront and both dashboards) requires a CSRF token. Dashboards guard at the top of the POST block and render `csrf_field()` in each form; `js/outlet.js` reads `<meta name="csrf-token">` for the forms it rebuilds during polling.
- The outlet sidebar "Orders" nav item is an expandable group with two sub-tabs: "Orders" (active queue) and "Order History" (read-only Completed/Cancelled orders for that outlet). The group opens automatically on either sub-tab.
- The outlet order queue polls `api/fetch_orders.php` every 4 seconds from `js/outlet.js`. The sidebar `#orderQueueCount` badge updates on every tab; `#orderQueueList` exists only on the orders tab and is rebuilt only when its data signature changes (items included).
- The active queue has a live client-side token search (`#orderSearch`) above `#orderQueueList`: cards carry `data-order-token` and are shown/hidden on every `input` event by a normalized substring match on the zero-padded token (optional leading `#`, whitespace trimmed). It does not refetch or change the sidebar badge; the current query is reapplied after poll rebuilds. No-match feedback lives in `#orderSearchStatus`/`#orderSearchEmpty`, separate from the queue's genuine empty state.
- The active queue includes only orders with `payment_status = 'Success'` (and `order_status` in `Pending`/`Ready`); unpaid/failed orders stay hidden until payment succeeds. `Pending` orders are displayed as "Pending prepare". The read-only Order History tab lists `Completed`/`Cancelled` orders for that outlet.
- Order cards show required items expanded by default; the `.order-toggle` button collapses only that order, and collapsed order IDs are kept in a `Set` so the state survives poll rebuilds. The PHP cards and JS cards share `.order-card`, `.order-items`, `.order-item-name`, `.order-item-qty`, `.order-item-price`, and `.items-collapsed` markup/classes.
- Order cards expose a "Cancel Order" button in both the PHP and JS builders. It posts `action=cancel_order`, confirms first, and the server restores stock in a transaction. For Delivery orders it is hidden while `Out_Of_Delivery`/`Delivered`, and the server rejects cancellation once out for delivery.
- Outlet queue/history cards include delivery address, delivery status badge, customer phone, and assigned courier for Delivery orders. On a `Ready` Delivery order, staff see a courier picker (`assign_delivery`, `Pending`/`Assigned` only) instead of `Complete Handover`; `api/fetch_orders.php` returns `delivery_staff` for that picker.
- `api/fetch_orders.php` mirrors the dashboard guard: no `user_id`, a non-Staff/Admin role, or an empty `outlet_id` returns HTTP 401 JSON. Admin accounts without an assigned outlet are intentionally unauthorized here.
- `delivery_dashboard.php` and `api/fetch_deliveries.php` require role `Delivery` and an `outlet_id`; the API returns 401 for guest/customer/staff callers. All POST actions (`claim_delivery`, `start_delivery`, `mark_delivered`) verify CSRF, ownership, outlet, payment success, order status, and valid delivery status transitions. Delivery polling uses `<meta name="csrf-token">` and `createElement`/`textContent` like the outlet queue.
- Polled cards must match the PHP markup: `.item-card` → `.item-info` (`h3` with status badge + detail `p`) and `.card-actions` POST form. Build them with `createElement`/`textContent`, never `innerHTML` with DB data. Outlet queue/history cards, cancel confirms, and staff flash messages show the zero-padded `order_token_label` (`Order #005`), not `order_id`; `data-order-id`, item-list IDs, hidden `order_id` inputs, and polling identity still use `order_id`. Customer `my_orders.php` cards and `payment.php` show the same token as the heading/Order label plus a secondary `Ref #<order_id>` so the two sides match.
- `api/fetch_orders.php` includes `order_token` and `order_token_label` for each order; `js/outlet.js` includes the label in its signature and card heading/cancel confirm.
- `customers.php` is the Admin-only customer directory (linked from the Admin sidebar on `admin_dashboard.php` and `reports.php`): GET filters `q` (username/fullname/email, case-insensitive LIKE, max 100 chars) and `status` (`all`/`Active`/`Suspended`/`Banned`), page size 30, filter chips and pagination preserve active filters, and all queries are prepared. Rows show username, full name, email, Verified/Unverified badge, status badge + stored reason, and actions. Suspend/Ban open `#customerStatusModal` (prefilled by `js/customers.js`) with a required reason (whitespace collapsed, max 255); Reactivate is a confirm-guarded POST form. All POSTs verify CSRF, only target `role = 'Customer'`, redirect back with a session flash preserving the filters, and never expose email in the URL. PHP output is escaped with `customer_e()`; `js/customers.js` fills the modal via `textContent`/`value` only.
- The outlet Stock Logs tab is server-side filtered and paginated via GET params: `log_date_from`, `log_date_to`, `log_product`, `log_type`, `log_staff`, `log_q`, `log_sort`, `log_page`. All filters are validated/ignored when invalid, scoped to the session's `outlet_id`, and use prepared statements. Page size is 30; the dropdown options are distinct values from that outlet's logs. Pagination links preserve every active filter. The report is read-only, so no CSRF token is needed. Keep the Type column as plain text (no badges).
- `reports.php` is read-only (GET only, no CSRF needed) for `Admin` and `Staff`. Admin sees all outlets by default with an outlet filter and an outlet performance table only in the all-outlets view; Staff is locked to `$_SESSION['outlet_id']` and ignores any `outlet_id` GET param. Periods are presets (`today`, `7d`, `30d`, `month`, `year`) or validated `custom` `date_from`/`date_to` (reversed ranges are swapped; spans over 366 days fall back to the last 30 days with a notice). All figures use `orders.order_date` in the period, and "paid" means `payment.payment_status = 'Success'` (payment is 1:1 with orders). Revenue/avg order/payment/fulfilment use `payment.amount` (includes delivery fees); top products and categories use `order_item.subtotal` (item-only). The revenue chart is CSS-only bars (daily buckets up to 62 days, monthly after) with y-axis ticks/gridlines, best/active/average summary cards, and value labels above bars only when there are at most 7 buckets (hidden on phones); the page loads no chart library. Keep the page on-screen only (no CSV export) and keep `reports.php` linked from both dashboard sidebars.

## UI conventions

- Do not add inline `<style>` blocks. Keep CSS in `css/` and JS in `js/`.
- Avoid inline `<script>` blocks too, except small server-to-JS data payloads such as
  `window.BRANCH_STOCK` / `window.PRODUCT_GROUPS` in `admin_dashboard.php`.
- JS load order: `main.js` → `upload.js` → `dashboard.js` → page-specific file.
  Storefront pages use `main.js` → `storefront.js` → page-specific file; `storefront.js`
  must load before `checkout.js` and `orders.js`. Auth/profile pages (`login.php`,
  `register.php`, `forgot_password.php`, `profile.php`) and `admin_dashboard.php`
  load `js/auth.js` directly for password visibility toggles.
- CSS load order: `style.css` → `dashboard.css` → `inventory.css` → page-specific CSS.
  Storefront pages use `style.css` → `storefront.css` → page-specific CSS.
  `delivery_dashboard.php` uses `style.css` → `dashboard.css` → `delivery.css` and
  loads `main.js` → `delivery.js`.
- Inline `onclick` handlers may pass PHP data (external JS cannot execute PHP).
  Prefer `json_encode(..., JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)`
  when embedding rows into attributes.
- Dashboards are responsive. At `<=900px` the sidebar becomes an off-canvas
  drawer (`dashboard.js` toggles `.mobile-open` + `body.nav-open`; the shared
  `dashboard.css` block draws the backdrop), and at `<=600px` cards, toolbars,
  log tables and modals adapt to phone widths. Bulk-add rows stack below 700px.
  Responsive rules live at the bottom of `css/dashboard.css` and
  `css/inventory.css`; `outlet.css` only re-lowers its own base spacing because
  it loads last. Do not reintroduce fixed sidebar widths or single-line bulk rows.
- Keep existing user changes and avoid broad rewrites of unrelated markup/CSS.

## Verification checklist

1. Run `php -l` on every edited PHP file.
2. Load the page with a valid Admin/Staff session and check the browser console.
3. For inventory changes, exercise:
   - add standalone product
   - add variant to new and existing group
   - duplicate variant rejection
   - edit group rename (children renamed)
   - attach/ungroup product
   - remove from group / delete group
   - outlet catalog assignment and grouped-variant edit locking
4. Check the database rows (`product`, `product_group`, `outlet_inventory`) after writes.
5. For storefront changes, exercise with guest and customer sessions:
   - browse two outlets and switch with/without items in the cart
   - search, category pills, in-stock toggle, and variant switching
   - add/increase/decrease/remove with stock limits
   - guest checkout redirect-back and login redirect whitelist
   - pickup checkout, delivery checkout (fee + address validation), simulated success, simulated failure/retry, and cancel
   - pickup date/time: both blank, valid future slot, one field only (client + server error), past time, more than 7 days ahead, and switching to Delivery (fields hidden, disabled, cleared); confirm `orders.pickup_datetime` and the display on payment.php, my_orders.php, and outlet queue/history (PHP + polled cards)
   - stock restoration + `Stock_In` audit rows after cancel, delivery-row cleanup, cart clearing after success
   - Admin/Staff/Delivery storefront header and dashboard bounce
6. Check the browser console on `index.php`, `checkout.php`, `payment.php`, `my_orders.php`, and `delivery_dashboard.php`.
7. For outlet queue polling, check `php -l api/fetch_orders.php`, hit the endpoint as guest/customer/Delivery/staff (401 vs `{count, orders, delivery_staff}`), verify cross-outlet orders are excluded, then insert (or use) a paid order (`payment_status = 'Success'`, `order_status` `Pending`/`Ready`) and confirm the badge and cards update within 4 seconds without console errors.
8. For delivery, create a Delivery account via Admin, then verify: available pool hides customer/room/items; claim is atomic; staff assign/reassign works only for same-outlet Delivery accounts and `Pending`/`Assigned`; `start_delivery`/`mark_delivered` enforce ownership and set `order_status = 'Completed'`; staff cancel is blocked while `Out_Of_Delivery`; `api/fetch_deliveries.php` returns 401 for guest/staff/customer; both dashboards' lists update within 4 seconds.
9. For reports, check `reports.php` as Admin (all outlets, outlet filter, outlet performance only in the all-outlets view), Staff (locked to own outlet even with another `outlet_id` in the URL), and guest/Customer/Delivery (redirected to login). Exercise each period preset, a reversed custom range, an over-366-day custom range (falls back to 30 days with a notice), an empty period, and cross-check KPI totals directly with SQL.
10. For customer account status, open `customers.php` as Admin and test search/filter/pagination, Suspend and Ban with a required reason (blank rejected), login as the blocked customer (correct password shows status + reason, wrong password stays generic), Reactivate restores login, an already signed-in customer is kicked to `login.php` with the message, `forgot_password.php` refuses blocked accounts, and non-Admin roles are redirected away. Remove test rows afterward.
11. For email verification, run with `APP_ENV=local MAIL_MODE=log` and read codes from the terminal (or use `MAIL_MODE=lambda` with `OTP_API_URL`/`OTP_API_SECRET` against the deployed `/send-otp` Lambda). Register a new customer, confirm login is blocked before verification, wrong codes increment attempts (lock after 5), resend within 60 seconds is refused, expired/used codes are refused, the correct code sets `user.email_verified_at` and consumes the OTP, and login then succeeds. Changing email from `profile.php` should clear the session, reset `email_verified_at`, and send a new code. Confirm `MAIL_MODE=log` is refused when `APP_ENV` is not `local`. Clean up test `user` rows (OTP rows cascade).
12. Remove test rows and restore the database to its prior state.

## Known gotchas

- `.item-card.inactive-card` uses `opacity`, which creates a stacking context.
  Open dropdowns in those cards need the z-index lift in `css/inventory.css`.
- XAMPP PHP GD has no WebP support and Imagick is absent. Product uploads are
  converted to WebP with the bundled `/opt/lampp/bin/cwebp` (needs `proc_open`);
  `CWEBP_PATH` overrides the binary, and if no encoder is found the validated
  original is stored. On Amazon Linux install `libwebp-tools` if `cwebp` is
  missing (`/usr/bin/cwebp` is checked). Existing JPG/PNG images stay valid.
- Product images use S3 when `AWS_S3_BUCKET` is set (keys stay under
  `uploads/products/`, public base is `ASSET_BASE_URL` or the bucket S3 URL;
  credentials come from env keys or the EC2 instance role via IMDSv2). New
  uploads store an absolute URL in `image_url`, while legacy relative rows are
  mapped at render time with `product_image_url()`; `default.png` always stays
  local. With `AWS_S3_BUCKET` unset everything falls back to local disk, so
  local XAMPP development needs no AWS configuration. Sync existing files with
  `aws s3 sync uploads/products/ s3://<bucket>/uploads/products/ --exclude ".htaccess"`.
- `mysqldump --routines` fails on this local MariaDB (`mysql.proc` column mismatch).
  Use plain `mysqldump -uroot --single-transaction e_koperasi_db`.
- `e_koperasi_db.sql` and `run_php.sh` are gitignored. `includes/db_connect.php` is
  tracked (it holds no secrets; config is env-driven). Versioned migrations live in
  `db/migrations/` (tracked by `.gitignore`); keep running databases and
  `e_koperasi_db.sql` in sync with them.
- `order_token_counter` needs the migration applied before running checkout code; the existing `orders.order_token` is `NOT NULL`, so an unmigrated DB fails checkout inserts.
- `002_delivery_system.sql` needs to be applied before using delivery checkout, Delivery accounts, or delivery assignment. It drops `UNIQUE(staff_delivery_id)` and adds a replacement index first (the FK needs an index), makes `staff_delivery_id` nullable, adds `Delivery` to `user.role`, and adds `orders.delivery_fee`.
- Delivery role accounts without an `outlet_id` are rejected by `delivery_dashboard.php` and `api/fetch_deliveries.php`; Admin creates Delivery accounts with an outlet in the Staffs tab.
- `index.php` is now the public storefront; customer login defaults to it. A safe `?redirect=`
  is honored for all roles, with a whitelist of `index.php`, `checkout.php`, `payment.php`,
  `my_orders.php`, and `profile.php`.
- `mysqli` has no `in_transaction` property. Use `try { $conn->rollback(); } catch (Throwable $ignored) {}` in `catch` blocks (as in `checkout.php`, `payment.php`, and `outlet_dashboard.php`). Do not guard with `$conn->in_transaction`.
- Session cookies set `Secure` only when HTTPS is detected (`$_SERVER['HTTPS']` or `X-Forwarded-Proto`), so `php -S localhost:8000` still works. Do not hardcode `secure => true` locally.
- `api/fetch_orders.php` and `api/fetch_deliveries.php` must include `db_connect.php` via `__DIR__ . '/../includes/db_connect.php'`; a bare `../includes/...` resolves against the server working directory, not the script directory.
- `js/storefront.js` returns early when there is no `#productGrid`, but still exposes `window.StorefrontCart`; `checkout.js` and `orders.js` rely on that.
- No automated test suite; verify with lint, browser checks, and direct SQL inspection.

## When changing the project

- Update `README.md` for user-facing setup/architecture changes.
- Update this file when conventions, commands, schema rules, or important behavior change.
- Keep changes consistent with existing PHP/HTML/CSS/JS style; do not introduce a framework
  or build tool unless explicitly requested.
