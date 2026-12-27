# Northstar POS backend

Laravel 13 and PostgreSQL REST API for the Northstar Nuxt point-of-sale workspace. The API persists shops, users, catalog and directory records, stock, purchases, expenses, receipts, payments, and credit accounts. A super admin, represented by the API role `platform_admin`, provisions shops and their administrators.

See [POS architecture](docs/architecture.md) for domain boundaries, analytics definitions, and the remaining delivery roadmap.

## Contents

- [Frontend API integration](API_README.md)
- [POS API frontend guide and response envelope](API_FRONTEND_README.md)
- [Roles and permissions frontend guide](ROLES_FRONTEND_README.md)
- [Run locally](#run-locally)
- [Run tests](#run-tests)
- [First sale walkthrough](#first-sale-walkthrough)
- [Connect Nuxt](#connect-nuxt)
- [Roles and permissions](#roles-and-permissions)
- [API routes](#api-routes)
- [Analytics filters](#analytics-filters)
- [Bulk imports](#bulk-imports)
- [Audit trail](#audit-trail)
- [Checkout](#checkout)
- [Subscriptions and M-Pesa](#subscriptions-and-m-pesa)
- [Email notifications](#email-notifications)
- [Deploy and operate](#deploy-and-operate)
- [Troubleshooting](#troubleshooting)

## Run locally

For the API response contract, endpoint map, and frontend helper, see [POS API frontend guide](API_FRONTEND_README.md). For detailed request bodies and workflows, see [Frontend API integration](API_README.md).

Install PHP 8.4.1 or later with the Composer platform extensions, including `pdo_pgsql`, `simplexml`, and `zip`. Start PostgreSQL and create an empty database and an application login. For example, from a terminal where `psql -d postgres` connects as a PostgreSQL administrator:

```sql
CREATE ROLE northstar LOGIN;
\password northstar
CREATE DATABASE northstar OWNER northstar;
```

Run these in the backend directory. Preserve an existing `.env`.

```bash
composer install
composer check-platform-reqs
test -f .env || cp .env.example .env
```

Set `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD` in `.env`. Keep `DB_CONNECTION=pgsql`; set `DB_SSLMODE=require` (or the TLS mode required by your provider) for production PostgreSQL. `CACHE_STORE=database` uses the application's PostgreSQL database for shared cache and rate-limit state; its cache tables are created by the migrations. Keep `SESSION_DRIVER=array` for the bearer-token API unless a browser-session flow is deliberately introduced. Generate the application key once per environment. Then apply the schema and start the server.

```bash
php artisan key:generate  # Skip if APP_KEY is already set.
php artisan migrate
php artisan serve
```

Open `http://localhost:8000/up` to check that Laravel boots. Use `php artisan migrate:status` and a request to the API to verify the database connection.

In another terminal, create the platform administrator. You will be prompted to set a password.

```bash
php artisan pos:platform-admin you@example.com
```

Database seeding does not create users, shops, or sample business records. Create real business data through the authenticated API.

```bash
php artisan db:seed
```

Set `FRONTEND_URL` to the exact Nuxt origin, such as `http://localhost:3000`. It configures CORS and the destination of account setup and password reset links. CORS also accepts HTTPS origins on `*.vercel.app` and `ntglobaltechnologiessolutions.co.ke` (including its subdomains). See [Email notifications](#email-notifications) for local and production delivery. Allow at least 5 MB for individual uploads in PHP and allow multipart overhead in the PHP and reverse proxy request size limits.

## Run tests

The integration suite uses PostgreSQL and creates/drops a uniquely named schema for each test. Create a dedicated test database, configure credentials with permission to create schemas in that database, and never point the suite at production or a database containing data you need to preserve.

```bash
createdb northstar_test
POS_TEST_DATABASE=northstar_test composer test
```

`POS_TEST_DATABASE` must contain only letters, numbers, and underscores and end in `_test`. The tests isolate their tables in temporary schemas but will create and drop those schemas in the configured database. Clear cached Laravel configuration before running if `bootstrap/cache/config.php` exists.

## First sale walkthrough

Run this in Bash with `curl` and `jq` against a local development database after creating a platform admin. The walkthrough creates a new shop and example records each time.

```bash
set -euo pipefail

API=http://127.0.0.1:8000/api/v1
STAMP=$(date +%s)
ADMIN_EMAIL="admin-${STAMP}@example.com"
: "${PLATFORM_ADMIN_EMAIL:?Set PLATFORM_ADMIN_EMAIL to your platform admin email}"
: "${PLATFORM_ADMIN_PASSWORD:?Set PLATFORM_ADMIN_PASSWORD to your platform admin password}"
: "${ADMIN_PASSWORD:?Set ADMIN_PASSWORD to a password for the example shop administrator}"
JSON=(-H 'Accept: application/json' -H 'Content-Type: application/json')

SUPER_TOKEN=$(curl -fsS "${JSON[@]}" "$API/auth/login" \
  -d "$(jq -n --arg email "$PLATFORM_ADMIN_EMAIL" --arg password "$PLATFORM_ADMIN_PASSWORD" \
    '{email:$email,password:$password}')" | jq -er '.data.token')

SHOP_ID=$(curl -fsS "${JSON[@]}" -H "Authorization: Bearer $SUPER_TOKEN" "$API/shops" \
  -d "$(jq -n --arg email "$ADMIN_EMAIL" --arg password "$ADMIN_PASSWORD" \
    '{shop_name:"Northstar Demo",name:"Shop Administrator",email:$email,password:$password}')" | jq -er '.data.shop_id')

ADMIN_TOKEN=$(curl -fsS "${JSON[@]}" "$API/auth/login" \
  -d "$(jq -n --arg email "$ADMIN_EMAIL" --arg password "$ADMIN_PASSWORD" \
    '{email:$email,password:$password}')" | jq -er '.data.token')
AUTH=(-H "Authorization: Bearer $ADMIN_TOKEN")

BRANCH_ID=$(curl -fsS "${JSON[@]}" "${AUTH[@]}" "$API/branches" \
  -d '{"name":"Main Branch"}' | jq -er '.data.id')
PRODUCT_ID=$(curl -fsS "${JSON[@]}" "${AUTH[@]}" "$API/products" \
  -d '{"name":"Tea","sku":"TEA-001","barcode":"0012345","price_minor":15000,"cost_minor":9000}' | jq -er '.data.id')
CASHIER_ID=$(curl -fsS "${JSON[@]}" "${AUTH[@]}" "$API/users" \
  -d "$(jq -n --arg email "cashier-${STAMP}@example.com" --arg password "$ADMIN_PASSWORD" \
    --argjson branch "$BRANCH_ID" \
    '{name:"Register Cashier",email:$email,password:$password,role:"cashier",branch_id:$branch}')" | jq -er '.data.id')
CASHIER_TOKEN=$(curl -fsS "${JSON[@]}" "$API/auth/login" \
  -d "$(jq -n --arg email "cashier-${STAMP}@example.com" --arg password "$ADMIN_PASSWORD" \
    '{email:$email,password:$password}')" | jq -er '.data.token')
REGISTER_ID=$(curl -fsS "${JSON[@]}" -H "Authorization: Bearer $ADMIN_TOKEN" "$API/registers" \
  -d "$(jq -n --argjson branch "$BRANCH_ID" --argjson user "$CASHIER_ID" \
    '{branch_id:$branch,assigned_user_id:$user,name:"Main till"}')" | jq -er '.data.id')
SHIFT_ID=$(curl -fsS "${JSON[@]}" -H "Authorization: Bearer $CASHIER_TOKEN" "$API/registers/$REGISTER_ID/shifts" \
  -d "$(jq -n --arg key "$(php -r 'require "vendor/autoload.php"; echo Illuminate\Support\Str::uuid();')" \
    '{idempotency_key:$key,opening_cash_minor:0}')" | jq -er '.data.id')

curl -fsS "${JSON[@]}" "${AUTH[@]}" "$API/inventory/adjustments" \
  -d "$(jq -n --argjson branch "$BRANCH_ID" --argjson product "$PRODUCT_ID" \
    '{branch_id:$branch,product_id:$product,delta:10,note:"Opening count"}')" | jq

CHECKOUT_KEY=$(php -r 'require "vendor/autoload.php"; echo Illuminate\Support\Str::uuid();')
SALE_ID=$(curl -fsS "${JSON[@]}" -H "Authorization: Bearer $CASHIER_TOKEN" "$API/sales/checkout" \
  -d "$(jq -n --arg key "$CHECKOUT_KEY" --argjson branch "$BRANCH_ID" --argjson shift "$SHIFT_ID" --argjson product "$PRODUCT_ID" \
    '{idempotency_key:$key,branch_id:$branch,shift_id:$shift,items:[{product_id:$product,quantity:2}],method:"cash"}')" | jq -er '.data.id')

curl -fsS "${JSON[@]}" "${AUTH[@]}" "$API/receipts/$SALE_ID" | jq
curl -fsS "${JSON[@]}" "${AUTH[@]}" "$API/analytics?branch_id=$BRANCH_ID" | jq
curl -fsS "${JSON[@]}" "${AUTH[@]}" "$API/audit-events?action=sale.checkout&subject_id=$SALE_ID" | jq

printf 'Shop %s, branch %s, receipt %s\n' "$SHOP_ID" "$BRANCH_ID" "$SALE_ID"
```

Expected results are 8 units remaining, a KES 300 receipt at the default zero tax rate, and one checkout audit event with the sale ID. Analytics reports KES 120 estimated gross profit for the sample sale. Use the returned IDs for subsequent requests.

## Connect Nuxt

For the response envelope, pagination format, copyable fetch helper, and complete endpoint map, use [POS API frontend guide](API_FRONTEND_README.md). Every JSON response has `data`, `meta`, and `errors`; read the endpoint payload from `response.data` and pagination from `response.meta.pagination`. Use [API_README.md](API_README.md) for request fields and workflow-specific rules.

1. Call `POST /auth/login` with `email` and `password`. The envelope's `data` contains `user` and a bearer token valid for 12 hours.
2. As the super admin, call `POST /shops` with `shop_name`, `name`, and `email`. To add an administrator to an existing shop, call `POST /shops/{shop}/administrators` with `name` and `email`. Both operations queue an account setup email; the recipient chooses their password from the link. The API assigns the `administrator` role from the route and uses the shop in the URL.
3. Sign in as that shop administrator, create a branch, and add staff. Use `GET /me` to initialize role-aware navigation. Shop and branch authorization are enforced by the API based on the authenticated user.
4. Use `POST /auth/forgot-password` with `email` and `POST /auth/reset-password` with `email`, `token`, `password`, and `password_confirmation`. The reset revokes active tokens. `POST /auth/logout` revokes the current token.

The Nuxt starter's local-storage workflows still require wiring to these endpoints. Camera scanning and printer dialogs stay in the browser. Retail checkout records M-Pesa, card, and bank transfer as tenders. Subscription billing has a separate Daraja STK Push integration. Printer hardware bridges are outside this implementation.

## Roles and permissions

| Role | Scope | Main responsibilities |
| --- | --- | --- |
| Super admin (`platform_admin`) | Platform | List and onboard shops, create shop administrators, and view platform-administrator audit activity. |
| Shop administrator (`administrator`) | Entire shop | Perform all shop operations across branches, manage roles and access, set credit limits and settings, and review shop audit history. |
| Branch manager (`branch_manager`) and store manager (`store_manager`) | Assigned branch | Checkout, stock operations, purchasing, branch staff visibility, finance, and analytics. |
| Cashier (`cashier`) and teller (`teller`) | Assigned branch | Checkout, sales and receipts, product lookup, and customer entry. |
| Accountant (`accountant`) | Assigned branch | Sales and receipts, purchase visibility, expenses, payments, and analytics. |
| Stock clerk (`stock_clerk`) | Assigned branch | Products, suppliers, inventory adjustments, and purchasing. |

Each non-administrator shop account requires one branch. Cross-branch transfers, credit limit changes, and credit repayments are shop administrator operations. Catalog and directory records are shared within the shop according to the applicable role permissions. Branch-scoped operations stay within the assigned branch.

These permissions are enforced by the API, not just by frontend navigation: authenticated users can read or mutate only the domains granted to their role. A business administrator can access all branches in their own shop; branch and store managers, cashiers, tellers, accountants, and stock clerks are restricted to their assigned branch for operational records. Managers can see branch staff and shared shop settings, while other roles receive only the directory and operational data needed for their responsibilities. Platform administrators can access platform data and read a selected shop's records; platform analytics can return separate results for every shop. The frontend may use `GET /me` to shape navigation, but the API remains authoritative.

## API routes

Routes below are relative to `/api/v1`.

| Area | Routes and input |
| --- | --- |
| Onboarding | `GET /shops`, `POST /shops`, and `POST /shops/{shop}/administrators` for super admins (`platform_admin`). |
| Staff | `GET /team[/{id}]`, `GET /users[/{id}]`, `POST /users`, `PATCH /users/{id}`. Create fields are `name`, `email`, `role`, and `branch_id`; a password is generated server-side and a setup link is emailed. `PATCH` can optionally change a password. `POST /users/invitations` is an equivalent create flow. |
| Directories | `GET /{resource}[/{id}]`, `POST /{resource}`, `PATCH /{resource}/{id}` for `branches`, `products`, `customers`, `suppliers`, and `expenses`. Lists accept `q`. Products also accept exact `barcode` lookup and expose `image_url`; stock-authorized users upload/replace images at `POST /products/{id}/image` and remove them with `DELETE` on that route. |
| Imports | `GET /{resource}/template`, `POST /{resource}/import` for `products`, `users`, `customers`, and `suppliers`. Upload multipart field `file` as CSV or XLSX. Import reads the first worksheet, with one header row and at most 500 records and 5 MB. The entire import rolls back on a row error. |
| Inventory | `GET /inventory` accepts `branch_id`, `product_id`, and `low_stock=1`. `GET /inventory/{branch}/{product}` reads a balance. `PUT` on that route sets `reorder_level`. Crossing from above to at/below the reorder level queues one low-stock email per authorized inventory user (shop administrators and inventory-authorized users in that branch); remaining below does not repeat the alert until stock recovers and crosses again. |
| Movements | `GET /inventory/movements`. `POST /inventory/adjustments` takes `branch_id`, `product_id`, signed `delta`, and `note`. `POST /inventory/transfers` takes `from_branch_id`, `to_branch_id`, `product_id`, `quantity`, and optional `note`. |
| Purchases | `GET /purchases[/{id}]`, `POST /purchases`, `PATCH /purchases/{id}`. Send `branch_id`, `supplier_id`, and `items` with `product_id`, `quantity`, and `cost_minor`. `POST /purchases/{id}/receive` receives the full order and can be retried. Received orders are locked. |
| Registers and shifts | `GET /registers`, `POST /registers`, `PATCH /registers/{id}`, `POST /registers/{id}/shifts`, `GET /shifts/{id}`, `POST /shifts/{id}/cash-movements`, and `POST /shifts/{id}/close`. Configure a named branch register and assign a branch cashier/teller. Opening and closing are performed by its assigned user. Open, cash-movement, and close requests require an `idempotency_key` UUID. Closeout compares opening cash plus cash payments attached to the shift and paid-ins, less cash refunds, payouts, and drops, against the counted amount. Electronic tenders do not contribute to till cash. |
| Sales, receipts, and returns | `POST /sales/checkout`, `GET /sales[/{id}]`, `GET /receipts[/{id}]`, `GET /sales/{sale}/returns`, and `POST /sales/{sale}/returns`. Checkout accepts either one `method` or `tenders` with `method`, `amount_minor`, and optional `reference`; the tender total must equal the server-calculated sale total. At branches with an active register, checkout requires that user's open `shift_id`. |
| Returns | A return takes `idempotency_key`, open `shift_id`, `refund_method`, and `items` with original `product_id` and return `quantity`. `restock` defaults to false; set it true only for items accepted back into sellable stock. Refund methods are recorded, not initiated through M-Pesa/card providers. `refund_method: credit` reduces the original customer's current outstanding balance and cannot exceed it. Returned quantity is capped against prior returns. |
| Credit and payments | `GET /credit-customers`, `POST /credit-customers/{customer}/repayments`, `GET /payments[/{id}]`, `POST /payments`. A repayment or manual payment takes `idempotency_key` (UUID), `branch_id`, `method`, `amount_minor`, and optional `reference` and `shift_id`. Payments are append-only. |
| Analytics | `GET /analytics`, `GET /reports`, and `GET /dashboard` accept `from` and `to` as inclusive `YYYY-MM-DD` dates, optional `branch_id`, and `timezone`. The default is the past seven days including today in `Africa/Nairobi`. |
| Audit trail | `GET /audit-events` for shop and platform administrators. Filters include `from`, `to`, `actor_id`, `action`, `branch_id`, `subject_type`, and `subject_id`. |
| Settings | `GET /settings`, `PATCH /settings` for `name`, `currency`, `tax_bps`, and `receipt`; dedicated receipt editing uses `GET` and `PATCH /receipt-settings`. `PATCH /preferences` accepts `theme`, `paper_mm` (58, 80, or 210), and `print_after_checkout`. |

A branch takes `name` and optional `address`. Products take `name`, `sku`, `price_minor`, `cost_minor`, and optional `barcode`, `category`, and `variant`. Upload or replace a product image with multipart `image` at `POST /api/v1/products/{id}/image`; remove it with `DELETE` on the same route. Images are limited to JPEG, PNG, or WebP up to 5 MB and product responses expose `image_url` (or `null`). Stock-authorized users can upload and remove images. The default VPS storage is the local public disk, so create the public symlink with `php artisan storage:link` and include `storage/app/public` in backups. Suppliers and customers take `name` and optional `email`, `phone`, and `address`. Administrators can set `credit_limit_minor` on customers. Expenses take `branch_id`, `description`, `amount_minor`, and `incurred_on` as `YYYY-MM-DD`.

Receipt settings are shop-wide and administrator-only. `PATCH /api/v1/receipt-settings` accepts a JSON object with arbitrary receipt design data, including nested text, layout, and style settings; updates merge at the top level, and the total settings object is limited to 16 KB (nested depth 8, string values 2 KB). For example:

```json
{
  "header": {
    "title": "Welcome",
    "lines": ["Fresh food, every day"]
  },
  "sections": [
    { "type": "text", "text": "Thank you for supporting local." }
  ],
  "style": { "accent": "#336699", "fontSize": "small" }
}
```

Read the current receipt design from `GET /api/v1/receipt-settings`. Upload or replace the logo using multipart `image` at `POST /api/v1/receipt-settings/logo`; remove it with `DELETE` on that route. Logo uploads accept JPEG, PNG, or WebP up to 5 MB. The receipt-settings response includes `logo_url` when a logo is present; clients cannot set the server-managed logo path or URL through PATCH. Receipt design is stored as data for the client to render, not as a server-generated preview. As with other public-disk images, configure `php artisan storage:link` and include the storage directory in backups.

### Analytics filters

Use `GET /api/v1/analytics` for combined sales, purchases, and financial data.

| Filter | Behavior |
| --- | --- |
| `from`, `to` | Inclusive local dates in `YYYY-MM-DD` format. |
| `from_at`, `to_at` | Exact timestamps with seconds and a numeric UTC offset. The first is inclusive and the second is exclusive. Supply both for analytics and use them in place of `from` and `to`. |
| `timezone` | IANA timezone for daily buckets and local business dates. Defaults to `Africa/Nairobi`. |
| `branch_id` | Filters all sections to an authorized branch. |
| `salesperson_id`, `customer_id`, `product_id`, `payment_method` | Combine to filter completed receipts and their tenders. Product filtering selects whole receipts containing the product. Customer filtering also applies to credit repayments. |

`GET /sales` and `GET /receipts` list routes also support date or timestamp bounds, timezone, branch, salesperson, customer, product, and payment-method filters. Purchases and expenses follow the branch and reporting period. Expenses are stored by local date, including when the report uses exact timestamps. Inventory shows current branch balances.

```text
GET /api/v1/analytics?from=2026-11-01&to=2026-11-25&branch_id=1&salesperson_id=42&payment_method=mpesa
```

### Analytics response

The analytics routes return gross sales totals, returns issued during the period, `net_sales_minor`, daily sales, payment and refund mixes, cashier totals, and inventory summaries. `financial_summary` includes pre-tax sales, tax, returned amounts, estimated cost net of returned sellable stock, recorded expenses, credit sales, credit returns, and credit repayments. `gross_profit_minor` subtracts returned pre-tax sales and adjusts estimated cost only for items explicitly restocked. `top_products` returns up to 20 product IDs ranked by pre-tax sales with units sold. `purchases` includes orders placed during the period, orders received during the period, and the total cost of received items in minor units. Receiving costs are tracked separately from the sale-time costs used to estimate gross profit. The date range filters financial activity. Stock summaries report current balances.

### Bulk imports

Download the matching template at `GET /api/v1/{resource}/template`. Upload UTF-8 CSV or XLSX using multipart field `file` at `POST /api/v1/{resource}/import`. Imports create records in the authenticated shop, with a 5 MB file limit, a 500-record limit, and validation before the transaction commits. Customer and user imports require a shop administrator. Supplier and product imports require stock-management permissions. Use audited stock, purchase, and checkout operations for changes that post financial or stock movements.

Using the API and authorization variables from the walkthrough:

```bash
curl -fsS "${AUTH[@]}" "$API/products/template" -o products-template.csv
curl -fsS -H 'Accept: application/json' "${AUTH[@]}" "$API/products/import" \
  -F 'file=@products.csv'
```

Save the populated template as `products.csv` before uploading. Keep identifiers such as SKUs and barcodes as text in spreadsheets so leading zeros survive. For XLSX, put the header and values on the first worksheet. Use invitation links for individual account setup.

### Audit trail

Run `php artisan migrate` to create the audit table. Audit events record successful sign-ins, sign-outs, password resets, shop onboarding, user changes, directory changes, imports, inventory operations, purchases, checkout, returns, register and shift operations, payments, repayments, and settings changes from that point forward. Business mutations and their audit entries commit together. Retrying a completed checkout, return, repayment, payment, or goods receipt leaves one event for the committed operation.

Shop administrators see events for their own shop. Platform administrators see platform-administrator activity, including onboarding, across shops. The API returns 50 newest-first events per page. Date filters apply to inclusive UTC dates. Each event records the actor, role, action, affected record and branch where applicable, timestamp, and limited operation details such as imported record IDs or stock movement IDs. Passwords, tokens, request bodies, and file contents are excluded. Failed requests and record reads are outside this business audit trail.

Example: `GET /api/v1/audit-events?action=sale.checkout&branch_id=1&from=2026-11-01`

The database blocks updates, deletes, and truncation of audit rows through ordinary SQL. Use a separate migration account and a non-owner application role in production so application credentials cannot disable the audit trigger or drop the table.

## Checkout

Money fields ending in `_minor` are integer minor units. KES 125.50 is `12550`. The tax rate is stored in basis points, so 16% is `1600`. Currency defaults to KES and can be changed before monetary records are created.

Example `POST /api/v1/sales/checkout` body:

```json
{
  "idempotency_key": "47dc8275-a160-4cbe-a9ea-764d4ffa8420",
  "branch_id": 1,
  "shift_id": 1,
  "items": [{"product_id": 1, "quantity": 2}],
  "tenders": [
    {"method": "cash", "amount_minor": 10000},
    {"method": "mpesa", "amount_minor": 13200, "reference": "provider-reference"}
  ]
}
```

Use `cash`, `mpesa`, `card`, `bank_transfer`, or `credit`. For a single tender, `method` and optional top-level `reference` remain supported. For split tenders, provide `tenders` instead; their amounts must sum exactly to the backend-calculated total. Credit requires `customer_id` and only the credit portion increases the customer's balance. Optional `customer` fields are `name`, `phone`, and `email`. The backend calculates totals from the shop's prices and tax settings. It commits the sale, stock movements, credit balance, and tenders together. An identical retry by the same user returns the existing sale. Reusing the key for a different request returns `409`.

## Subscriptions and M-Pesa

The super admin configures plan names, prices and terms. Use `interval_months` values of 1, 3, 6, or 12 for monthly, quarterly, half-yearly, or yearly plans. The API also supports custom terms from 1 to 36 months. Subscription invoices are in KES, use whole-shilling amounts for STK Push, and preserve the plan name, term, and price at issuance. For example, `30000` represents KES 300.

| Action | Route and request |
| --- | --- |
| List plans | `GET /api/v1/billing/plans`. Shop users see active plans. |
| Manage plans | Super admin `POST /api/v1/billing/plans` with `name`, `interval_months`, `amount_minor`, and optional `active`. Edit via `PATCH /api/v1/billing/plans/{id}`. |
| Create invoice | Shop administrator `POST /api/v1/billing/invoices` with `plan_id` and a UUID `idempotency_key`. |
| Review invoices | `GET /api/v1/billing/invoices` and `GET /api/v1/billing/invoices/{id}`. Open invoices with no unresolved payment may be cancelled via `POST /api/v1/billing/invoices/{id}/cancel`. |
| Request STK Push | `POST /api/v1/billing/invoices/{id}/mpesa` with `phone` and a UUID `idempotency_key`. Save the returned attempt ID. |
| Check payment | `POST /api/v1/billing/payments/{attempt}/reconcile` checks the attempt against Daraja. Use `GET /api/v1/billing/subscription` for current coverage and status. |
| Review exceptions | Super admin `GET /api/v1/billing/reconciliation`, optionally filtered by `state` or `shop_id`. |

Apply the migrations and configure the Daraja application in `.env`:

```dotenv
MPESA_ENVIRONMENT=sandbox
MPESA_CONSUMER_KEY=
MPESA_CONSUMER_SECRET=
MPESA_SHORTCODE=
MPESA_PASSKEY=
MPESA_CALLBACK_URL=https://pos.example.com/api/v1/billing/mpesa/callback
MPESA_TRANSACTION_TYPE=CustomerPayBillOnline
```

Use the registered shortcode, transaction type, and credentials for your Daraja environment. The callback must be reachable over HTTPS. Run `php artisan schedule:run` every minute using the Laravel scheduler, or run `php artisan pos:reconcile-subscriptions` on demand.

- A pending prompt, callback, or network error cannot activate a subscription. The backend confirms the matching merchant and checkout IDs through the authenticated Daraja status query before marking the invoice paid.
- A confirmed payment extends coverage once, from the current end date when coverage is active or from confirmation when coverage has elapsed. Renewal requires another invoice and customer-authorized STK prompt. Subscription status is available to Nuxt while POS routes stay accessible.
- Use the same UUID for an identical retry. A new STK request is blocked while the current attempt is unresolved. Unknown submissions and pending attempts older than 24 hours go to review.
- Query a review attempt again if it has a checkout ID. If the provider confirms no debit, a super admin may call `POST /api/v1/billing/reconciliation/{attempt}/close-review` with `confirmed_no_debit: true` and `provider_reference` after reviewing the provider portal. This action is audited. Escalate unresolved debits to provider support.
- Reconciliation covers subscription invoice payment confirmation. Merchant settlement statements and retail till reconciliation are outside this flow.

## Email notifications

- New platform/shop administrators and staff receive a password-setup link. This includes the `pos:platform-admin` command, shop onboarding, direct account creation, staff invitations, and user imports. A random temporary password is generated server-side; it is never emailed or exposed through the API. Setup links use the password recovery page and expire after 60 minutes. A person can request a new link from the sign-in page.
- Customers created manually or through import receive a welcome message when their record includes an email address.
- To email an itemized sales receipt, send `"email_receipt": true` to `POST /sales/checkout`. Provide `customer.email` in the request or select a customer account with a saved email address. The receipt goes to the email captured on the sale. An identical checkout retry does not queue another email.
- A low-stock alert is queued when stock crosses from above to at/below its configured reorder level. It is sent to the shop administrator(s) and the affected branch's stock-authorized roles (branch manager, store manager, and stock clerk); finance-only and sales-only users do not receive it. A continuing low balance does not create daily repeat alerts. Stock must recover above the threshold before a later crossing sends another alert.
- A daily operations email is scheduled for 07:00 `Africa/Nairobi` for the previous business date. Shop administrators receive all branches; other recipients receive only their assigned branch. Stock clerks receive current stock balances, low-stock items, and purchase summaries; accountants receive sales and purchase summaries; branch/store managers receive all sections. A delivery ledger prevents the scheduler from queueing the same user's report twice for a date.

For local development, keep `MAIL_MAILER=log` and `QUEUE_CONNECTION=sync`. Messages are written to `storage/logs/laravel.log`. The log contains local setup links, so use test addresses and keep the log private.

```dotenv
MAIL_MAILER=brevo
MAIL_FROM_ADDRESS=pos@example.com
MAIL_FROM_NAME="NTGlobalTechnologies POS"
QUEUE_CONNECTION=database
DB_QUEUE=default
BREVO_SMTP_HOST=smtp-relay.brevo.com
BREVO_SMTP_PORT=587
BREVO_SMTP_SCHEME=smtp
BREVO_SMTP_USERNAME=your-brevo-smtp-login
BREVO_SMTP_KEY=your-brevo-smtp-key
```

In Brevo, use the SMTP login and SMTP key, not an API key. Verify the sender address/domain in Brevo and configure its SPF/DKIM records before sending production mail. Store the SMTP key in the VPS secret store or protected environment file; never commit it. The example app configures Laravel's `brevo` mailer to use Brevo's SMTP relay over STARTTLS on port 587. Use `BREVO_SMTP_SCHEME=smtps` with port 465 only if that is the endpoint configured for your account.

After configuring production mail, verify real delivery with `php artisan pos:mail-test recipient@example.com`. The command fails when the mailer is `log` or `array`, and reports SMTP delivery errors without printing mail credentials.

Run the migrations to create the cache and queue tables, then supervise a worker:

```bash
php artisan migrate --force
php artisan queue:work database --queue=mail,default --sleep=2 --tries=3 --timeout=30
```

With the default PostgreSQL connection used for the database queue, new mail jobs commit with the corresponding business records. Workers retry failed jobs. Check failures with `php artisan queue:failed` and use `php artisan queue:retry <id>` after resolving the delivery issue. Restart long-running workers after deployments. SMTP delivery is asynchronous and an ambiguous provider response can result in redelivery.

After updating production environment values, run `php artisan config:clear` before `php artisan config:cache`, and restart queue workers so they load the new mail settings. Never print or share the output of commands that dump resolved configuration: it may contain SMTP and database credentials.

## Deploy and operate

1. Serve Laravel over HTTPS with the web root at `public/`. Set `APP_ENV=production`, `APP_DEBUG=false`, and the real `APP_URL` and `FRONTEND_URL`. Store `APP_KEY`, database credentials, and mail credentials in the environment's secret store.
2. Run `composer install --no-dev --optimize-autoloader` during the build. Run `php artisan migrate --force` with the schema migration account during deployment, then cache configuration and routes. Keep `storage/` and `bootstrap/cache/` writable by the runtime. Use the non-owner application role described in [Audit trail](#audit-trail) for API traffic.
3. Configure shared rate-limit storage for multiple API instances and set up SMTP and a supervised worker for email delivery. Run `php artisan storage:link` and configure the system cron to invoke `php artisan schedule:run` every minute for daily reports and subscription reconciliation. Verify the origin, invitation link, sign-in, and receipt printing on the intended register devices.
4. Back up PostgreSQL and `storage/app/public` regularly, and test restoring both business and audit tables and product images. Monitor checkout errors, database lock waits, disk usage, and mail delivery. Confirm applicable fiscal invoicing requirements before going live. The current backend records tenders and returns, and prints receipt data through the frontend. Retail settlement and eTIMS integration remain in the [architecture roadmap](docs/architecture.md).
5. The [VPS deployment workflow](.github/workflows/deploy-vps.yml) runs the PostgreSQL integration test suite before deploying pushes to `main`; it can also be started manually from the Actions tab. Configure these repository or `production` environment secrets: `VPS_HOST`, `VPS_USER`, `VPS_SSH_KEY` (private key for a deploy user), `VPS_KNOWN_HOSTS` (the VPS host key entry, verified against its fingerprint; use `[host]:port` for a non-default SSH port), `VPS_DEPLOY_PATH` (an absolute application directory), `VPS_MIGRATION_DB_USERNAME`, and `VPS_MIGRATION_DB_PASSWORD`. `VPS_SSH_PORT` is optional and defaults to `22`. The deploy user must be able to write the application directory and run Composer and PHP 8.4 with the required extensions. Keep `storage/` and `bootstrap/cache/` writable by both the deploy user and PHP runtime. Configure the VPS `.env` with production settings and the non-owner application database role, and configure the web server to serve that directory's `public/` folder. The workflow uses the migration credentials only for `php artisan migrate --force`. Deployment preserves root `.env*` files, `storage/`, `vendor/`, and `public/storage`, synchronizes the remaining application files, installs production dependencies, runs migrations, rebuilds Laravel caches, and signals queue workers to restart. Back up the database and uploaded files before the first deployment; the workflow does not provision the VPS, configure PostgreSQL, or create the `.env` file.

## Troubleshooting

| Symptom | Check |
| --- | --- |
| Could not connect to PostgreSQL | Confirm the service is running and the host, port, database, username, and password agree with `.env`. Run `php artisan migrate:status`. Clear cached configuration with `php artisan config:clear` after changing local settings. |
| `401` on an authenticated request | Check the bearer header. Sign in again if the token expired, the user signed out, or their credential or access change revoked the token. |
| `403` or `404` on a shop operation | Confirm the role and assigned branch through `GET /me`. Use IDs from the authenticated shop. |
| `409` during checkout or repayment | Compare the submitted payload with the original request for that UUID. Reuse the UUID for an identical retry and create a new UUID for a new transaction. |
| `422` during checkout or import | Read the JSON `errors` object. Check stock and available credit for checkout, or compare upload headers and reported rows with the template. |
| `429` on repeated calls | Wait for the rate-limit window, using `Retry-After` when returned. Debounce dashboard filters and avoid parallel upload retries. |
| Browser blocks a request | Confirm `FRONTEND_URL` exactly matches the browser origin, including scheme and port. |
| Invitation or reset email is missing | Look in the local Laravel log when using the log mailer. With SMTP, verify transport configuration and sender delivery. |

Useful commands for checking the running version and routes:

```bash
php artisan about
php artisan route:list --path=api/v1
php artisan migrate:status
composer audit
```
