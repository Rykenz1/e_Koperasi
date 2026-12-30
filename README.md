# e_Koperasi

e_Koperasi multi-outlet inventory and express pre-order system built with a LAMP
stack and vanilla HTML/CSS/JS.

## Features

- Role-based login for `Admin`, `Staff`, `Delivery`, and `Customer` accounts.
- **Admin dashboard**
  - Manage outlets and staff accounts, including outlet-bound Delivery accounts.
  - Master catalog with search and category/group/branch/stock filters.
  - Product groups/variants (e.g. Fanta Orange, Fanta Grape), each variant with
    its own price and image.
  - Per-branch stock breakdown and branch-scoped inventory views.
  - Bulk repeater for adding multiple master products/variants in one save,
    each row with its own image dropzone, searchable category/group comboboxes,
    and an optional variant/flavour name when a group is chosen.
  - Master product, group, and variant management.
  - Bulk image uploader (Inventories → **Bulk images**): drop or choose many
    images, filenames are matched to products/groups automatically
    (`Fanta Orange.jpg`, `Fanta.png` for a group image, `id-12.jpg` for a
    specific product), ambiguous/unmatched files can be reassigned from a
    searchable product/group picker, and existing images are skipped unless
    "Replace images" is checked. Each file uploads individually so failures are isolated.
- **Outlet dashboard**
  - Outlet-scoped inventory, stock adjustment, reorder levels, and availability.
  - Add standalone products or bulk-assign existing catalog products to the outlet.
    The "From Catalog" tab uses repeatable rows, each with a searchable catalog
    picker, initial stock, low-stock alert level, and availability; a batch saves
    all-or-nothing.
  - For grouped variants, master fields are admin-managed; staff edit only
    branch stock settings.
  - Live order queue: paid active orders (`Pending`/`Ready` with
    `payment_status = 'Success'`) refresh every 4 seconds, with the sidebar
    counter updating on every tab. `Pending` is displayed as "Pending prepare".
    A live search box filters the active cards by order token as you type.
  - Read-only Order History tab for Completed/Cancelled orders, and a
    "Cancel Order" action on active cards that restores stock in a transaction
    and refunds a `Success` payment. Delivery orders show the hostel address,
    courier, and delivery status; staff assign or reassign a ready delivery to
    a Delivery account at the same outlet.
- **Delivery dashboard (`Delivery` role)**
  - Outlet-bound courier accounts see **My Deliveries**, an **Available for
    Delivery** pool of ready unassigned paid orders, and **History**.
  - Couriers can atomically claim an available delivery or handle one assigned
    by outlet staff, then start delivery and mark it delivered. Marking
    delivered completes the order and records `date_of_delivery` in the same
    transaction. Lists poll every 4 seconds.
- **Customer storefront**
  - Guest browsing and customer login/register; admin/staff/delivery accounts
    see a Dashboard link.
  - Branch selector for active outlets with location, contact, and operating hours.
  - Live search, category pills, in-stock filter, category-headed product sections in the All view, grouped variants, and stock badges.
  - Per-outlet `localStorage` cart with quantity limits and outlet/account scoping.
  - Pickup or hostel delivery checkout (RM 1.50 delivery fee, hostel block and
    room number required), simulated payment, retry/cancel, and order history
    with delivery status.
- **Reports (`reports.php`, Admin + Staff)**
  - Read-only sales report scoped by a period filter (Today, Last 7 days, Last 30 days, This month, This year, or a custom range up to 366 days).
  - Admin sees all outlets by default or filters to one outlet, and gets an
    outlet performance comparison table in the all-outlets view. Staff are
    locked to their own outlet.
  - KPI cards for revenue (including delivery fees), paid orders, average order
    value, completed orders, and cancelled orders.
  - CSS-only revenue trend bar chart (daily totals, or monthly totals for spans
    over 62 days) with y-axis gridlines, best/active/average summary cards, and
    value labels above bars when the range has at most 7 buckets. Also top
    products by quantity, category share, payment method split, and pickup vs
    delivery split with average delivery time.
  - No CSV export; the page is on-screen only and needs no schema changes.
- **Customers (`customers.php`, Admin only)**
  - Searchable, filterable (All / Active / Suspended / Banned) and paginated
    list of Customer accounts showing username, full name, email, email
    verification state, and account status (with the stored reason).
  - Admins can Suspend or Ban a customer with a required reason, or Reactivate
    a blocked customer. Suspended/Banned customers are signed out on their next
    request and cannot log in; the login page shows the status and reason only
    after the password is verified. Blocked accounts also cannot reset their
    password through `forgot_password.php`.
- Profile management for every signed-in role: update username/name/phone,
  change email with current-password confirmation, and change password. Login,
  register, and profile password fields include a show/hide toggle.
- Email verification for self-registered customers and self-service email
  changes: a 6-digit OTP (10-minute expiry, 5-attempt cap, 60-second resend
  cool-down, 5 codes/hour cap) is stored hashed in `email_otp`; unverified
  logins are redirected to `verify_otp.php`. Local development logs the OTP to
  the terminal; AWS sends it through a separate `/send-otp` Lambda/API Gateway
  route using Gmail SMTP.
- Product image uploads with drag & drop and server-side validation.
- Stock audit history (`inventory_transaction`) with date range, product, type, staff and text filters plus pagination, and low/out-of-stock indicators.
- Responsive admin and outlet dashboards: the sidebar becomes an off-canvas drawer, cards/toolbars stack, and modals and bulk-add rows fit phone screens.

## Requirements

- PHP 8.2+ (local development uses the XAMPP build)
- MariaDB 10.4+ or MySQL
- Apache, or the PHP built-in server

## Local setup (XAMPP on Linux)

```bash
# Start Apache + MariaDB
sudo /opt/lampp/lampp start

# Create and import the database (first time)
/opt/lampp/bin/mysql -uroot -e \
  "CREATE DATABASE IF NOT EXISTS e_koperasi_db CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;"
/opt/lampp/bin/mysql -uroot e_koperasi_db < e_koperasi_db.sql

# Existing database upgrading an older dump:
/opt/lampp/bin/mysql -uroot --default-character-set=utf8mb4 e_koperasi_db \
  < db/migrations/001_order_tokens.sql
/opt/lampp/bin/mysql -uroot --default-character-set=utf8mb4 e_koperasi_db \
  < db/migrations/002_delivery_system.sql
/opt/lampp/bin/mysql -uroot --default-character-set=utf8mb4 e_koperasi_db \
  < db/migrations/003_username_case_sensitive.sql
/opt/lampp/bin/mysql -uroot --default-character-set=utf8mb4 e_koperasi_db \
  < db/migrations/004_pickup_schedule.sql
/opt/lampp/bin/mysql -uroot --default-character-set=utf8mb4 e_koperasi_db \
  < db/migrations/005_email_verification.sql
/opt/lampp/bin/mysql -uroot --default-character-set=utf8mb4 e_koperasi_db \
  < db/migrations/006_outlet_fulfillment.sql
/opt/lampp/bin/mysql -uroot --default-character-set=utf8mb4 e_koperasi_db \
  < db/migrations/007_customer_account_status.sql

# Serve the app from the repository root (local mode prints OTP emails to the terminal)
APP_ENV=local MAIL_MODE=log /opt/lampp/bin/php -S localhost:8000
```

Open <http://localhost:8000/index.php> for the storefront, or
<http://localhost:8000/login.php> to sign in.

Database defaults live in `includes/db_connect.php` and can be overridden with
the `DB_HOST`, `DB_USER`, `DB_PASS`, and `DB_NAME` environment variables.

When an outlet Staff/Admin marks a **Pickup** order `Ready`, or a Delivery
account starts delivery (`Out_Of_Delivery`) or marks it `Delivered`, the app
POSTs `{"order_id": <id>, "event": "<event>"}` to the URL in `NOTIFY_API_URL`
(AWS Lambda/API Gateway, `aws/send_email_lambda.py`), where `event` is `ready`,
`out_for_delivery`, or `delivered`. The Lambda looks up the order and emails the
customer with the matching subject/body; an absent `event` defaults to `ready`
for backward compatibility. If `NOTIFY_API_URL` is unset the hook is skipped; a
failed call is logged and never blocks or reverts the status update. On AWS set
it via Apache `SetEnv` (mod_php) or `env[NOTIFY_API_URL]` in the PHP-FPM pool
config.

Email verification OTP uses its own API Gateway route (`POST /send-otp`) and
Lambda (`aws/send_otp_lambda.py`), keeping the order-notification Lambda
contract unchanged. The Lambda requires `SMTP_USER`, `SMTP_APP_PASS`, and
`OTP_API_SECRET`, and sends via Gmail SMTP port 465. On the app server set:

- `APP_ENV=local MAIL_MODE=log` locally: OTP emails go to the PHP terminal log.
- On AWS (default `APP_ENV=production`, `MAIL_MODE=lambda`): set `OTP_API_URL`
  to the `/send-otp` API Gateway URL and `OTP_API_SECRET` to the same shared
  secret configured on the Lambda. The PHP app sends it as `X-OTP-Secret`.
- `MAIL_MODE=log` is refused unless `APP_ENV=local`, so production can never
  leak codes into logs. If the Lambda call fails, registration still succeeds
  and the verify page offers a resend.

> `includes/db_connect.php` is tracked (it holds no secrets; config is
> env-driven). `e_koperasi_db.sql` and `run_php.sh` are intentionally gitignored.
> They exist locally but are not guaranteed in a fresh clone, so keep them in
> sync with the schema and code.

## Project structure

```text
e_Koperasi/
├── css/
│   ├── style.css       # Shared theme: tokens, reset, alerts, badges, modal, forms
│   ├── dashboard.css   # Shared dashboard chrome: topbar, sidebar, cards, FAB
│   ├── inventory.css   # Shared inventory cards, filters, badges, stock tables
│   ├── outlet.css      # Outlet dashboard only (loads after the shared files)
│   ├── delivery.css    # Delivery dashboard styles
│   ├── auth.css        # login/register/forgot-password/verify-otp pages (self-contained)
│   ├── storefront.css  # Shared storefront header, catalog, cards, cart drawer
│   ├── checkout.css    # Checkout + simulated payment
│   ├── orders.css      # Customer order history
│   ├── profile.css     # Account/profile settings page
│   ├── reports.css     # Sales reports page (reports.php)
│   └── customers.css   # Customers page (customers.php)
├── js/
│   ├── main.js         # Shared helpers: openModal, closeModal, toggleMenu
│   ├── auth.js         # Password show/hide toggle (login, register, profile)
│   ├── otp.js          # 6-box OTP entry: digits only, auto-advance, paste/backspace
│   ├── upload.js       # Drag & drop image component for [data-dropzone]
│   ├── dashboard.js    # Sidebar toggle (used by both dashboards)
│   ├── admin.js        # admin_dashboard.php only
│   ├── outlet.js       # outlet_dashboard.php only
│   ├── delivery.js     # delivery_dashboard.php only (4s delivery polling)
│   ├── storefront.js   # Cart helpers + storefront UI; exposes window.StorefrontCart
│   ├── checkout.js     # Builds and submits the checkout payload
│   ├── orders.js       # Clears the cart after a paid order
│   └── customers.js    # Prefills the Suspend/Ban reason modal (customers.php)
├── api/
│   ├── fetch_orders.php       # JSON order-queue feed for the outlet dashboard
│   ├── fetch_deliveries.php   # JSON job feed for the Delivery dashboard
│   └── upload_product_image.php # Admin one-image upload endpoint for Bulk images
├── includes/
│   ├── db_connect.php        # DB connection + session_start() (tracked, env-driven)
│   ├── csrf_helpers.php      # Shared CSRF token/field/validation helpers
│   ├── otp_helpers.php       # DB-backed email OTP issue/verify + resend/attempt limits
│   ├── mailer.php            # OTP mail transport (local log / AWS Lambda API)
│   ├── upload_image.php      # Image validation, WebP conversion, storage, and deletion
│   ├── s3_client.php         # Minimal SigV4 S3 client (PutObject/DeleteObject) for image storage
│   ├── storefront_helpers.php # Outlet/catalog/stock/CSRF/audit helpers
│   ├── order_queue_helpers.php # Active queue + order history queries with delivery fields
│   ├── order_token_helpers.php # Per-outlet daily token allocation/formatting
│   ├── delivery_helpers.php    # Delivery fee, status labels, courier + job queries
│   ├── notification_helpers.php # Customer order-status email hook (NOTIFY_API_URL)
│   ├── account_helpers.php     # Customer account status block-message helpers
│   └── report_helpers.php      # Read-only report period resolution + sales queries
├── uploads/products/   # Uploaded product images (placeholder + .htaccess tracked)
├── index.php           # Public customer storefront
├── checkout.php        # Pickup or delivery checkout (CSRF + stock locking)
├── payment.php         # Simulated payment success/failure/cancel
├── my_orders.php       # Customer order history
├── profile.php         # Account/profile settings for all roles
├── login.php
├── forgot_password.php # Guest password reset (verify on-file details, set new password)
├── register.php
├── verify_otp.php      # Enter/resend the 6-digit registration or email-change OTP
├── aws/
│   ├── send_email_lambda.py # Order-status notification Lambda (event-based emails)
│   └── send_otp_lambda.py # Separate Lambda: secret header + Gmail SMTP OTP email
├── logout.php
├── admin_dashboard.php
├── outlet_dashboard.php
├── delivery_dashboard.php # Delivery staff jobs, available pool, history
├── reports.php         # Sales reports (Admin all outlets / Staff own outlet)
├── customers.php       # Customer directory + Suspend/Ban/Reactivate (Admin only)
├── e_koperasi_db.sql   # Local schema/data dump (gitignored)
├── db/migrations/      # Versioned schema migrations (committed)
├── run_php.sh          # Local convenience launcher (gitignored)
├── AGENTS.md           # Guidance for coding agents
└── README.md
```

## Data model

Main tables:

| Table | Purpose |
| :--- | :--- |
| `user` | Accounts, roles, outlet assignment, and `email_verified_at` |
| `email_otp` | Hashed one-shot email verification OTPs (purpose, expiry, attempts, consumed time) |
| `outlet` | Branch details, operating hours, and Pickup/Delivery availability |
| `category` | Product categories |
| `product_group` | Variant families such as "Fanta" |
| `product` | Catalog products and variants |
| `outlet_inventory` | Per-branch stock, reorder level, and availability |
| `inventory_transaction` | Stock audit trail |
| `order_token_counter` | Per-outlet, per-day allocator for 3-digit order tokens |
| `orders`, `order_item`, `payment`, `delivery` | Order, payment, and delivery records |

### Product groups and variants

A product group represents a family of variants while every variant remains a
normal `product` row. This preserves the existing order and inventory foreign
keys.

- `product.group_id` points at a `product_group`, or is `NULL` for a standalone
  product.
- `product.variant_name` stores the flavour/variant label.
- `UNIQUE (group_id, variant_name)` prevents duplicate variants in one group.
- The display name is generated as `group_name + " " + variant_name`.
- The group owns the shared category and image; each variant has its own price
  and image.
- Deleting a group ungroups its variants (`ON DELETE SET NULL`); it does not
  delete the products.
- Deleting a product with order or stock history is blocked by foreign keys.

Admin inventory URLs:

- All products: `admin_dashboard.php?tab=inventories`
- Branch-scoped view: `admin_dashboard.php?tab=inventories&outlet_id=<id>`

### Customer storefront flow

- `index.php` works for guests and customers. It resolves the outlet from
  `?outlet_id=`, then the session, then the first active branch by name.
- The catalog reads only `outlet_inventory` rows with `status = 'Active'`.
  Grouped variants share the group image/category but keep their own price,
  image, and branch stock; each variant card chip switches the displayed data.
- The cart is stored in `localStorage` under `ekoperasi_storefront_cart_v1`,
  scoped by outlet and account. Switching outlets with items prompts before
  clearing; logging out clears it.
- Each outlet enables Pickup and/or Delivery in the Admin dashboard (at least
  one is required). Checkout keeps an unavailable method visible but disabled,
  defaults to an available one, and the server rejects submissions using a
  disabled method.
- Checkout supports pickup or delivery. Delivery adds a RM 1.50 fee
  (`orders.delivery_fee` included in `orders.total_amount` and `payment.amount`)
  and requires `hostel_block` and `room_number`, stored on a `delivery` row
  created inside the same transaction. Pickup orders can optionally set a
  pickup date and time (`orders.pickup_datetime`, `NULL` for delivery and for
  pickup orders left blank); when given, both are required and must fall
  between the current time and 7 days ahead. The server re-reads prices, locks stock
  with `FOR UPDATE`, allocates the next per-outlet daily order token
  (`001`–`999`) via `order_token_counter`, writes `order_item` plus `Stock_Out`
  audit rows, and creates a `payment` row with status `Pending`. The token is
  display-only; `order_id` remains the internal key. Outlet staff, Delivery, and
  customers (`my_orders.php` and `payment.php`) all see the token as the primary
  order label, with `Ref #<order_id>` as a secondary unique reference on customer
  pages. Orders above 999 per outlet per day are rejected.
- `payment.php` is a demo gateway: "Payment Successful" sets the payment to
  `Success` while the order stays `Pending`; "Payment Failed" leaves it
  `Pending` for retry. Cancelling after a failure sets the order to `Cancelled`,
  deletes any linked `delivery` row, restores stock, and writes `Stock_In` audit
  rows.
- A successful payment redirects to `my_orders.php` with a one-time cart-clear
  flag. `login.php` accepts `?redirect=` only for `index.php`, `checkout.php`,
  `payment.php`, `my_orders.php`, and `profile.php`, and honors a safe redirect
  for all roles; otherwise Admin goes to `admin_dashboard.php`, Staff to
  `outlet_dashboard.php`, Delivery to `delivery_dashboard.php`, and Customer to
  `index.php`.
- `user.email_verified_at` is `NULL` for newly self-registered customers until
  they enter the OTP on `verify_otp.php`; existing accounts and admin-created
  Staff/Delivery/Admin accounts are verified. Changing email from `profile.php`
  resets verification, logs the session out, and starts a new OTP verification.
- `user.account_status` (`ENUM('Active','Suspended','Banned')`, default `Active`)
  with `status_reason` and `status_updated_at` is Admin-managed from
  `customers.php` for Customer accounts only. Suspended/Banned customers are
  blocked after `password_verify()` in `login.php` with the status and reason
  shown, have their existing sessions cleared and redirected by the session
  guard in `includes/db_connect.php`, and cannot start a password reset in
  `forgot_password.php`.
- `email_otp` rows store a `password_hash()` of the code, never the plaintext,
  and expire after 10 minutes. Each account has one active code: issuing a new
  one consumes older unused codes; 5 wrong guesses consume the code; resends are
  limited to one per 60 seconds and 5 per hour. Verification/expiry/attempts are
  checked with DB `NOW()` inside a transaction with `FOR UPDATE`.
- OTP email transport is env-selected in `includes/mailer.php`. Local uses
  `APP_ENV=local MAIL_MODE=log` (OTP printed to terminal log only); AWS uses
  `MAIL_MODE=lambda` with `OTP_API_URL` + `OTP_API_SECRET` to call the separate
  `/send-otp` Lambda (`aws/send_otp_lambda.py`). The Lambda verifies the
  `X-OTP-Secret` header before sending through Gmail SMTP (`SMTP_USER`,
  `SMTP_APP_PASS`). A send failure never rolls back the account; `verify_otp.php`
  reports it and offers **Resend Code**.
- The login page links to `forgot_password.php`. Password reset itself still
  uses the on-file username/email/phone check and has no mail step: a matching
  row opens a 10-minute verified window to set a new password. Wrong details
  give a generic error and repeated failures trigger a short session cool-down.
  The user is not logged in after resetting.

### Live order queue

- `js/outlet.js` polls `api/fetch_orders.php` every 4 seconds. The sidebar
  counter updates on every tab; the card list is rebuilt only on the orders tab
  and only when its data changes.
- The endpoint returns `{ count, orders, delivery_staff }` and is restricted to
  Staff/Admin sessions with an assigned `outlet_id`; unauthorized callers receive
  HTTP 401. Orders are scoped to that outlet and limited to `Pending`/`Ready`
  orders whose payment is `Success` (unpaid/failed orders stay hidden). Each
  order includes an `items` array (name, quantity, unit price, subtotal) and,
  for delivery orders, address/status/courier fields.
- The active queue search filters rendered cards by `data-order-token` on each
  keystroke (optional leading `#`, whitespace trimmed, substring match on the
  zero-padded token), without refetching or changing the sidebar counter. An
  active search is reapplied after poll rebuilds, and no-match feedback is
  separate from the genuine "no pending or ready orders" message.
- Required items are expanded by default on each order card. The `Hide Items` /
  `Show Items` button collapses just that order's list; collapsed orders are
  remembered across poll-driven rebuilds.
- Polled cards mirror the server-rendered markup and submit the same status POST
  (`Pending` → `Ready`; pickup `Ready` → `Completed`). Delivery orders cannot be
  completed from the outlet dashboard: staff assign/reassign a same-outlet
  Delivery account once the order is `Ready`, and the courier completes it.
  Order cards in the active queue and history show the 3-digit `order_token` (for
  example `Order #005`) instead of `order_id`; actions and polling still use
  `order_id` internally. `Pending` orders display as "Pending prepare".
- Order cards also expose a "Cancel Order" action (`action=cancel_order`) for
  `Pending`/`Ready` orders: it restores stock, writes `Stock_In` audit rows,
  deletes any linked delivery row, and flips a `Success` payment to `Refunded`.
  Cancellation is blocked once a delivery is `Out_Of_Delivery`. The sidebar
  "Orders" group also has a read-only "Order History" sub-tab listing
  Completed/Cancelled orders for the outlet.

### Delivery workflow

- Delivery accounts use a dedicated `Delivery` role and require an `outlet_id`;
  each account serves only its assigned outlet. Login default is
  `delivery_dashboard.php`; `profile.php` returns there.
- A delivery order starts with `orders.order_status = Pending` and a `delivery`
  row in `Pending` with `staff_delivery_id = NULL`. Once paid and marked `Ready`
  by outlet staff, it appears in the **Available for Delivery** pool.
- Outlet staff can assign a `Pending` or `Assigned` ready delivery to any
  `Delivery` account at the same outlet, and can reassign until the courier
  starts. Alternatively, a Delivery account can atomically claim an unassigned
  ready job; only one claim succeeds.
- Couriers move `Assigned` → `Out_Of_Delivery` → `Delivered`. Marking delivered
  sets `date_of_delivery`, sets `delivery_status = 'Delivered'`, and sets
  `orders.order_status = 'Completed'` in the same transaction.
- Available-pool cards and API entries hide customer name, phone, room number,
  and item lines until the job is claimed. `api/fetch_deliveries.php` returns
  `{ mine, available, history, counts }` and is restricted to Delivery sessions
  with an outlet (HTTP 401 otherwise).

## Conventions

- **No inline `<style>` blocks.** CSS lives in `css/` and behavior lives in `js/`.
  Small inline `<script>` blocks are allowed only for server-to-JS data payloads
  such as `window.BRANCH_STOCK` / `window.PRODUCT_GROUPS`.
- Load JS in dependency order: `main.js` → `upload.js` → `dashboard.js` → page-specific file.
  Storefront pages use `main.js` → `storefront.js` → page-specific file, and all
  of them expose `window.StorefrontCart`.
- Load CSS in dependency order: `style.css` → `dashboard.css` → `inventory.css` → page-specific CSS.
  Storefront pages use `style.css` → `storefront.css` → page-specific CSS.
- Inline `onclick` attributes that pass PHP data stay in the PHP (for example,
  `onclick='openEditProductModal(<?php echo json_encode($p); ?>)'`) because
  external `.js` files cannot execute PHP. Only the function definitions move
  into `.js`.
- Keep existing user changes and avoid broad rewrites of unrelated markup or CSS.

## Product images

Staff can attach a photo when creating an item and replace it from the Edit
Item dialog. Uploads are drag-and-drop or click-to-browse.

| Piece | Location |
| :--- | :--- |
| Validation + storage | `includes/upload_image.php` (`save_product_image`, `assign_image_to_target`, `delete_product_image`, `product_image_url`) |
| Bulk uploader | Admin Inventories → **Bulk images** (`admin_dashboard.php`, `js/admin.js`, `api/upload_product_image.php`) |
| S3 transport | `includes/s3_client.php` — SigV4 `PutObject`/`DeleteObject` over cURL (no Composer/SDK) |
| Drag & drop UI | `js/upload.js` — any `[data-dropzone]` element becomes a drop target |
| Styles | `.dropzone*` in `css/style.css`, `.item-thumb` in `css/inventory.css` |
| Stored path | `product.image_url`: absolute asset URL when S3 is enabled, otherwise `uploads/products/<file>` on local disk |

Rules enforced server-side: JPG/PNG/WEBP only (checked by content, not by the
filename), 5 MB cap, and server-generated `prod_<uniqid>` filenames. New
uploads are converted to a single `.webp` asset (quality 82, max edge 1600px,
EXIF/ICC retained) via `convert_product_image_to_webp()` before storage. The
encoder is looked up from `CWEBP_PATH`, `/opt/lampp/bin/cwebp`, `/usr/bin/cwebp`,
or `/usr/local/bin/cwebp`. If no `cwebp` binary is available, the validated
original is stored instead; an upload that is already WebP and within 1600px is
stored byte-for-byte. Replacing a photo deletes the old file only after the new
row commits. Existing JPG/PNG paths stay valid. `uploads/products/` also denies
script execution via `.htaccess`.

The Admin **Bulk images** modal matches filenames client-side against the
`window.IMAGE_TARGETS` payload (all master products and groups), then posts
one image at a time to `api/upload_product_image.php` (Admin session + CSRF).
The endpoint re-validates the target and calls `assign_image_to_target()`,
which reuses `save_product_image()`, so WebP conversion and S3/local storage
behave exactly like the edit dialog. Targets with an existing image require
the overwrite flag, and old files are deleted only when no product or group
still references them.

### S3 image storage

Set `AWS_S3_BUCKET` on the app server (Apache `SetEnv` or PHP-FPM `env[...]`)
to store validated uploads in S3 instead of `uploads/products/`; when it is
unset, uploads stay on local disk (the XAMPP development default). Objects keep
the same key layout as local disk (`uploads/products/<file>`), so:

```bash
aws s3 sync uploads/products/ s3://<bucket>/uploads/products/ --exclude ".htaccess"
```

Environment variables (see `includes/s3_client.php`):

- `AWS_S3_BUCKET` — bucket name (enables S3 mode).
- `AWS_REGION` (or `AWS_DEFAULT_REGION`) — bucket region (default `ap-southeast-1`).
- `ASSET_BASE_URL` — public base URL mapped to the bucket root, e.g. a
  CloudFront domain `https://dxxxx.cloudfront.net` (default
  `https://<bucket>.s3.<region>.amazonaws.com`). The bucket (or CloudFront
  origin) must serve `/uploads/products/*` publicly.
- Credentials: the EC2/Elastic Beanstalk instance role (IMDSv2) is used when no
  static keys are set; `AWS_ACCESS_KEY_ID` / `AWS_SECRET_ACCESS_KEY` (and
  `AWS_SESSION_TOKEN`) override, including for local testing.
  `AWS_EC2_METADATA_DISABLED=true` skips the instance-profile lookup.
- `AWS_S3_ENDPOINT` (and `AWS_S3_FORCE_PATH_STYLE=1`) — optional custom
  S3-compatible endpoint for local testing (MinIO/LocalStack).

New uploads store the absolute `ASSET_BASE_URL/uploads/products/<file>` URL in
`product.image_url` / `product_group.image_url`. Legacy relative rows keep
working because render-time reads go through `product_image_url()`, which maps
`uploads/products/...` paths to `ASSET_BASE_URL` whenever S3 is enabled (the
tracked `default.png` placeholder always stays local). Deletion accepts either
form and removes the matching S3 object. The IAM role needs `s3:PutObject` and
`s3:DeleteObject` on `arn:aws:s3:::<bucket>/uploads/products/*`.

## Verification

There is no automated test suite. At minimum:

```bash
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
/opt/lampp/bin/php -l includes/storefront_helpers.php
/opt/lampp/bin/php -l includes/order_queue_helpers.php
/opt/lampp/bin/php -l includes/order_token_helpers.php
/opt/lampp/bin/php -l includes/delivery_helpers.php
/opt/lampp/bin/php -l api/fetch_orders.php
/opt/lampp/bin/php -l api/fetch_deliveries.php
/opt/lampp/bin/php -l delivery_dashboard.php
/opt/lampp/bin/php -l reports.php
/opt/lampp/bin/php -l customers.php
/opt/lampp/bin/php -l includes/report_helpers.php
/opt/lampp/bin/php -l includes/account_helpers.php
/opt/lampp/bin/php -l includes/db_connect.php
```

Then check the affected page in a browser with a valid session and inspect the
database rows for writes. For inventory/variant changes, exercise add, edit,
attach/ungroup, group rename/delete, outlet catalog assignment, and the
grouped-variant edit restrictions.

For the storefront, check guest browsing, outlet switching with a non-empty
cart, variant switching, quantity/stock limits, guest checkout redirect-back,
pickup checkout, delivery checkout with the RM 1.50 fee and address validation,
simulated success/failure/retry/cancel, stock restoration, and cart clearing
after a paid order.

For delivery, create Delivery accounts per outlet, then exercise available-pool
claiming, staff assign/reassign, `Start Delivery`, `Mark Delivered` (order
becomes `Completed`), cancellation blocked while out for delivery, and
`api/fetch_deliveries.php` returning 401 for guest/staff/customer callers.

For the live queue, check the endpoint as a guest/customer (401) and as staff
(JSON), confirm another outlet's orders are excluded, then use a paid order
(`payment_status = 'Success'`) and verify the badge and cards update within
4 seconds with no console errors.

For reports, check `reports.php` as Admin (all outlets, outlet filter, outlet
performance table), as Staff (locked to the session outlet even if the URL
passes another `outlet_id`), and confirm guest/Customer/Delivery callers are
redirected. Exercise the period presets, a reversed custom range, a range over
366 days (falls back to 30 days with a notice), and an empty period.

For customer account status, open `customers.php` as Admin: search and filter,
Suspend and Ban a customer with a reason (blank reason is rejected), verify the
login error shows the status and reason only with the correct password,
Reactivate and confirm login works, confirm a currently logged-in customer is
kicked to the login page, and confirm `forgot_password.php` refuses a blocked
account. Non-Admin roles must be redirected away.

For email verification, run locally with `APP_ENV=local MAIL_MODE=log` and read
the 6-digit code from the terminal (or set `MAIL_MODE=lambda` with `OTP_API_URL`
and `OTP_API_SECRET` to test the deployed Lambda). Register a new customer,
confirm login is blocked before verification, try a wrong code (attempt count
increments, locks after 5), try resend before 60 seconds (cooldown message),
verify the correct code, then log in. Also check an expired code is rejected and
that changing email from `profile.php` logs the user out and sends a fresh code.

## Known gotchas

- Inactive inventory cards use `opacity`, which creates a stacking context.
  Open dropdown menus are lifted by `.inventory-list .item-card:focus-within`
  and `.inventory-list .item-card:has(.dropdown-menu.show)` in
  `css/inventory.css`.
- `mysqldump --routines` fails on this local MariaDB (`mysql.proc` column
  mismatch). Use plain `mysqldump -uroot --single-transaction e_koperasi_db`.
- Customer login defaults to `index.php`; a safe `?redirect=` override is
  honoured for all roles and limited to `index.php`, `checkout.php`,
  `payment.php`, `my_orders.php`, and `profile.php`.
- `payment.php` deliberately keeps `order_status = 'Pending'` after a successful
  payment; outlet staff mark pickup orders `Ready`/`Completed`, while delivery
  orders are completed by the assigned courier.
- Delivery accounts are outlet-bound and use the dedicated `Delivery` role; the
  delivery migration must be applied before checkout inserts delivery rows or
  admin creates Delivery accounts.
- Usernames are case-sensitive (`003_username_case_sensitive.sql` sets
  `user.username` to `utf8mb4_bin`); emails remain case-insensitive.
- The `localStorage` cart is client-side only. Server prices and stock are
  always revalidated in `checkout.php`, so tampered cart data cannot change
  totals or oversell stock.
- Admin accounts without an `outlet_id` are rejected by both
  `outlet_dashboard.php` and `api/fetch_orders.php`; assign an outlet first.
- `api/fetch_orders.php` uses `__DIR__ . '/../includes/db_connect.php'` so the
  include works regardless of the server's working directory.
