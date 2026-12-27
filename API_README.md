# NTGlobalTechnologies POS API

Frontend integration guide for the local Laravel API. This documents the registered `/api/v1` routes.

> **Response contract:** All frontend-facing JSON API responses use the standard
> `{ "data": ..., "meta": ..., "errors": ... }` envelope. See
> [API_FRONTEND_README.md](./API_FRONTEND_README.md) for the consolidated
> frontend guide and [ROLES_FRONTEND_README.md](./ROLES_FRONTEND_README.md)
> for role and permission details.

## Start the API

From the backend project root, make sure PostgreSQL is running and the `.env` database settings point to your local database. Then run:

```bash
php artisan migrate
php artisan serve --host=127.0.0.1 --port=8000
```

The local API base URL is:

```text
http://127.0.0.1:8000/api/v1
```

The root page at `http://127.0.0.1:8000/` displays `NTGlobalTechnologies POS Server is running.` The health check is `http://127.0.0.1:8000/up`. Database seeding does not create sample users or business records. Create a platform administrator with `php artisan pos:platform-admin admin@example.com`; the command queues a password-setup email. Then create shops and users through the API.

Role and branch permissions are enforced by the API independently of frontend navigation. Business administrators can access their whole shop; managers and other staff are restricted to their assigned branch for operational records and only to the API areas granted to their role. Platform-only endpoints require a platform admin. Use `GET /me` to select role-aware frontend navigation; a hidden frontend screen is not a substitute for API authorization.

Platform admins can call `GET /analytics` without selecting a shop. It returns a `shops` array containing an independent analytics report for each shop, including `shop_id`, `shop_name`, and that shop's `currency`; values in different currencies are never added together. Optional filters include `shop_id`, `branch_id`, `from`, `to`, `from_at`, `to_at`, `timezone`, `salesperson_id`, `customer_id`, `product_id`, and `payment_method`. A `branch_id` filter returns only the report for the shop that owns that branch. Shop-user analytics keeps its existing single-shop response shape and tenant scope.

Platform admins read shop-scoped collections across all shops by default. They may add `?shop_id=<opaque-shop-id>` to narrow a collection. For top-level creation of a shop-owned record without a parent record or branch, send the target `shop_id`, for example `POST /customers?shop_id=<opaque-shop-id>`. Existing records can be read and updated by their opaque ID without a shop selector; the API resolves the owning shop. Missing `shop_id` on a create that requires an explicit target returns `422`; ordinary collection reads do not require it. Shop administrators and staff remain restricted to their own shop even if a different `shop_id` is supplied.

All identifiers in API responses and requests are opaque 20-character lowercase alphanumeric strings. This includes entity IDs and foreign-key IDs such as `shop_id`, `branch_id`, and `product_id`. Treat them as strings; do not construct IDs from database sequences. The database retains numeric keys internally.

Apply the `api_public_ids` migration (`php artisan migrate --force`) before deploying this API version. Existing records receive stable public IDs lazily as the API returns them.

## Frontend connection

Set the frontend API base URL to `http://127.0.0.1:8000/api/v1`. The backend's `FRONTEND_URL` must match the browser origin exactly, including scheme and port. For example, for Nuxt on port 3000:

```dotenv
FRONTEND_URL=http://localhost:3000
```

Restart Laravel after changing `.env`. CORS also accepts HTTPS origins on `*.vercel.app` and `ntglobaltechnologiessolutions.co.ke` (including subdomains).

Send these headers on requests:

```http
Accept: application/json
Content-Type: application/json
Authorization: Bearer <token>
```

`Authorization` is required for all endpoints except login, password recovery, and the M-Pesa callback. Omit `Content-Type` when sending `FormData`; the browser must add its multipart boundary.

Example frontend helper (returns the standard response envelope):

```js
const API_BASE = 'http://127.0.0.1:8000/api/v1';

export async function api(path, { token, body, headers: suppliedHeaders, ...options } = {}) {
  const headers = new Headers(suppliedHeaders);
  headers.set('Accept', 'application/json');
  if (token) headers.set('Authorization', `Bearer ${token}`);

  const isForm = body instanceof FormData;
  if (body !== undefined && !isForm) {
    headers.set('Content-Type', 'application/json');
    body = JSON.stringify(body);
  }

  const response = await fetch(`${API_BASE}${path}`, { ...options, headers, body });
  const result = await response.json();
  if (!response.ok || result.errors) {
    const error = new Error(result.errors?.message ?? `Request failed (${response.status})`);
    error.status = response.status;
    error.code = result.errors?.code;
    error.details = result.errors?.details;
    throw error;
  }
  return result;
}

const session = await api('/auth/login', {
  method: 'POST',
  body: { email: 'admin@example.com', password: 'your-platform-admin-password' },
});
const currentUser = await api('/me', { token: session.data.token });
```

Keep the returned token in the frontend's authenticated-session state and attach it to every authenticated request. Logout with `POST /auth/logout`; it revokes the current token. The API issues bearer tokens, not cookie-based browser sessions.

## Request and response conventions

- Paths in the route tables are relative to `/api/v1`; prepend the local base URL above.
- Use JSON for normal reads and writes. Uploads use `multipart/form-data`.
- Money values use integer minor currency units: KES 125.50 is `12550`. The shop currency defaults to KES.
- IDs in route paths are opaque strings. `{id}`, `{shop}`, `{branch}`, `{product}`, `{register}`, `{sale}`, `{shift}`, `{customer}`, `{invoice}`, and `{attempt}` must come from earlier API responses.
- Every frontend-facing JSON response under `/api/v1` uses the same top-level structure:

  ```json
  {
    "data": {},
    "meta": { "pagination": null },
    "errors": null
  }
  ```

- On success, use `data` for the endpoint payload, `meta.pagination` for page
  information (or `null` for non-paginated responses), and `errors: null`.
- Paginated endpoints put the current page's records directly in `data` and
  page counts/links in `meta.pagination`. Request a different page with
  `?page=2`.
- On failure, `data` and `meta` are `null`; `errors` contains a stable `code`,
  human-readable `message`, and optional field-level `details`.
- Successful create endpoints retain their `201` status. Empty success
  responses such as logout and delete now return `200` with `"data": null`.
- Provider-specific M-Pesa callbacks are intentionally not wrapped because
  they require the provider's callback response contract. Browser CORS
  `OPTIONS` preflight and CSV/file responses are also unchanged.
- Common HTTP errors: `401` missing/invalid token, `403` permission or branch
  scope denied, `404` record not found in your scope, `409` conflicting
  operation, `422` invalid fields/request, and `429` rate limit.

Paginated success example:

```json
{
  "data": [{ "id": "tthsyr95737563kisabc", "name": "Tea" }],
  "meta": {
    "pagination": {
      "current_page": 1,
      "last_page": 3,
      "per_page": 50,
      "total": 127,
      "links": {
        "first": "https://pos.example/api/v1/products?page=1",
        "last": "https://pos.example/api/v1/products?page=3",
        "prev": null,
        "next": "https://pos.example/api/v1/products?page=2"
      }
    }
  },
  "errors": null
}
```

Validation error example (`422`):

```json
{
  "data": null,
  "meta": null,
  "errors": {
    "status": 422,
    "code": "validation_error",
    "message": "The given data was invalid.",
    "details": { "email": ["The email field is required."] }
  }
}
```
- Mutating operations with `idempotency_key` require a UUID. Retry an operation with the same key and same request body after a network failure; do not reuse that key for a different operation.

## Authentication

| Method | Route | Access | Request |
| --- | --- | --- | --- |
| `POST` | `/auth/login` | Public | `{ "email": "...", "password": "..." }` |
| `POST` | `/auth/forgot-password` | Public | `{ "email": "..." }`; returns a generic `202` response. |
| `POST` | `/auth/reset-password` | Public | `{ "email": "...", "token": "...", "password": "...", "password_confirmation": "..." }` |
| `GET` | `/me` | Authenticated | Returns the signed-in user and role/shop/branch scope. |
| `POST` | `/auth/logout` | Authenticated | Revokes the current token; returns `200` with `data: null`. |

Login returns an envelope whose `data` is `{ "user": { ... }, "token": "..." }`. Each successful login revokes that user's existing bearer token, so only the newest device/session remains logged in. Tokens are revoked after 60 minutes without an authenticated request and also expire after 12 hours. A revoked or expired token returns `401`; the frontend should clear it and require login. Passwords must be at least 12 characters. Reset links are sent to the configured frontend URL; with the local `MAIL_MAILER=log` setup, check `storage/logs/laravel.log` for the link.

## Shops, settings, and staff

| Method | Route | Access | Request / purpose |
| --- | --- | --- | --- |
| `GET` | `/shops` | `platform_admin` | List shops. |
| `POST` | `/shops` | `platform_admin` | `{ "shop_name": "...", "name": "...", "email": "..." }`; creates a shop and administrator, then queues an account setup email. |
| `POST` | `/shops/{shop}/administrators` | `platform_admin` | `{ "name": "...", "email": "..." }`; adds an administrator and queues an account setup email. |
| `GET` | `/settings` | Managers/admin | Read shop settings and capability flags. |
| `PUT` | `/settings` | Shop administrator | Update capability booleans and optional `currency`, `timezone`, or `receipt_footer_text`. Existing products prevent disabling capabilities they use. |
| `PATCH` | `/settings` | Shop administrator | Update any supplied `name`, three-letter uppercase `currency`, `tax_bps` (0–10000), or `receipt` fields. Currency can only change before monetary records exist. |
| `GET` | `/tax-categories` | Sales/stock roles | List active shop tax categories. |
| `POST` | `/tax-categories` | Shop administrator | Create `{ "name": "Standard", "rate_bps": 1600, "pricing_mode": "exclusive" }`. |
| `GET` | `/receipt-settings` | Shop user | Read receipt design and logo URL. |
| `PATCH` | `/receipt-settings` | Shop administrator | Update receipt design JSON. A design can include `header`, `sections`, and `style`; read the endpoint first for the current design. |
| `POST` | `/receipt-settings/logo` | Shop administrator | Multipart image field `image`. |
| `DELETE` | `/receipt-settings/logo` | Shop administrator | Remove receipt logo. |
| `PATCH` | `/preferences` | Authenticated shop user | Update the current user's preferences. |
| `GET` | `/team` or `/team/{id}` | Shop administrator, branch/store manager | List staff or get one staff member. |
| `GET` | `/users` or `/users/{id}` | Shop administrator, branch/store manager | Staff listing aliases. |
| `POST` | `/users` | Shop administrator | `{ "name": "...", "email": "...", "role": "...", "branch_id": "<branch-id>" }`; password is generated server-side and an account setup email is queued. |
| `PATCH` | `/users/{id}` | Shop administrator | Update supplied user fields: `name`, `email`, optional `password`, `role`, `branch_id`. |
| `POST` | `/users/invitations` | Shop administrator | `{ "name": "...", "email": "...", "role": "...", "branch_id": "<branch-id>" }`; creates the account and queues an account setup email. |

Available built-in shop roles: `administrator`, `branch_manager`, `store_manager`, `cashier`, `teller`, `accountant`, `stock_clerk`. Business-scoped roles have no branch assignment; branch-scoped roles require one. Shop users are scoped from their signed-in account and must not send a `shop_id` to access another tenant. Platform-admin reads aggregate across shops unless a `shop_id` is supplied; creates that need a shop require an explicit target.

All new user accounts receive a one-time password-setup link by email. The backend generates a long random temporary password, stores only its hash, and never emails that password. The recipient chooses their own password using the link; no password field is required in create requests or user-import templates. The setup message is delivered asynchronously on the `mail` queue, so production must have the Brevo SMTP credentials configured and a running queue worker (`php artisan queue:work database --queue=mail,default --sleep=2 --tries=3 --timeout=30`). Check failed deliveries with `php artisan queue:failed`.

### Role-based access control

| Method | Route | Access / request |
| --- | --- | --- |
| `GET` | `/roles` | Shop administrator or platform admin; list built-in and custom roles plus the assignable permission catalog. Platform admin must include `?shop_id={shop}`. |
| `GET` | `/roles/{role}` | Shop administrator or platform admin; read one role in the active shop scope. |
| `POST` | `/roles` | Shop administrator or platform admin; `{ "name": "Sales associate", "scope": "branch", "permissions": ["sales.read", "sales.create"] }`. Platform admin also supplies `shop_id`. |
| `PUT` / `PATCH` | `/roles/{role}` | Shop administrator or platform admin; update a custom role's `name`, `scope`, or `permissions`. Built-in roles are immutable. |
| `DELETE` | `/roles/{role}` | Shop administrator or platform admin; delete an unused custom role. Roles assigned to users cannot be deleted. |

`platform_admin` is a separate global account, cannot be created through shop role management, and must select a target shop for shop-scoped APIs by adding `shop_id` to the query string (or query parameters on writes). It can manage roles and users in any selected shop. A shop administrator can manage roles and users only in their own shop. A custom role cannot grant permissions the acting user does not have. Each protected action checks its explicit permission; an unrelated permission shared with a built-in role does not grant that role's other access. Built-in role names remain available for compatibility; users assigned custom roles store the returned `role_key` in their `role` field. `scope: "branch"` requires a branch assignment; `scope: "business"` is shop-wide. The backend checks permissions and tenant/branch scope independently of frontend visibility.

## Directories and imports

`{resource}` is one of `branches`, `customers`, `products`, `suppliers`, or `expenses`.

| Method | Route | Access / purpose |
| --- | --- | --- |
| `GET` | `/{resource}` | List records; supports `?page=2` and `?q=search`. Product lookup also supports exact `?barcode=value`. |
| `GET` | `/{resource}/{id}` | Read one record. |
| `POST` | `/{resource}` | Create a record. |
| `PATCH` | `/{resource}/{id}` | Update a record. |
| `PUT` | `/products/{id}` | Administrator-only product update. |
| `GET` | `/products/lookup?barcode=value` | Indexed exact barcode lookup; inactive products return `404`. |
| `GET` | `/products/search?q=prefix` | Indexed active product prefix search by name/SKU, with exact barcode matching; at most 50 results. |
| `GET` | `/{resource}/template` | Download CSV template for `products`, `users`, `customers`, or `suppliers`. |
| `POST` | `/{resource}/import` | Multipart field `file`; CSV or XLSX, up to 5 MB and 500 rows. |
| `POST` | `/products/{id}/image` | Multipart image field `image`; stock roles. |
| `DELETE` | `/products/{id}/image` | Delete product image; stock roles. |

Typical fields:

- Branch: `name`, optional `address`.
- Product: `name`, `sku`, optional `barcode`, `category`, legacy `variant`, `variants` (array of `{ "id", "size", "color" }`), `unit` (`piece`, `kg`, `m`, or `litre`), optional `unit_conversions` (up to 20 package names mapped to base-unit quantities, for example `{ "dozen": 12, "case": 24 }`), `is_weighed`, `track_stock`, `active`, `price_minor`, `cost_minor`, optional `tax_bps` (falls back to shop tax), `tax_category_id`, `tax_inclusive`, `modifiers`, `batch_number`, `expiry_date`, `requires_prescription`, and `low_stock_threshold`. `price_minor` is always per base unit: package sale prices are calculated as base-unit price × converted quantity. Weighed products must use `kg`; sell them by sending `weight` in kilograms (up to three decimal places) or a configured package `quantity` with its `unit`. Stock quantities and movements support three decimal places. `stock_qty` (on-hand) and `available_stock_qty` (after reservations) are derived from branch inventory; both are branch-scoped for staff.
- Customer/supplier: `name`, optional `email`, `phone`, `address`. Shop administrators can additionally set customer `credit_limit_minor`.
- Expense: `branch_id`, `description`, `amount_minor`, `incurred_on` (`YYYY-MM-DD`).
- Import templates are the source of truth for exact column names. Imports are atomic: a row validation error prevents the import from committing.

## Inventory and purchasing

| Method | Route | Access / request |
| --- | --- | --- |
| `GET` | `/inventory` | Read balances including `available_quantity` (`quantity - reserved_quantity`); filters: `branch_id`, `product_id`, `low_stock=1` (based on available stock). |
| `GET` | `/inventory/{branch}/{product}` | Read one branch/product balance and available quantity. |
| `PUT` | `/inventory/{branch}/{product}` | Stock roles; `{ "reorder_level": 5 }`. |
| `GET` | `/inventory/movements` | Stock roles; paginated movement history. |
| `POST` | `/inventory/adjustments` | Stock roles; `{ "branch_id": "<branch-id>", "product_id": "<product-id>", "delta": 10, "note": "Opening count" }`. |
| `POST` | `/inventory/transfers` | Shop administrator; `{ "from_branch_id": "<branch-id>", "to_branch_id": "<branch-id>", "product_id": "<product-id>", "quantity": 3, "note": "..." }`. |
| `GET` | `/purchases` or `/purchases/{id}` | Stock/finance roles; list or read purchase. |
| `POST` | `/purchases` | Stock roles; `{ "branch_id": "<branch-id>", "supplier_id": "<supplier-id>", "items": [{ "product_id": "<product-id>", "quantity": 5, "cost_minor": 1000 }] }`. Optional item `unit` selects the product base unit or configured package; `cost_minor` is the cost per selected purchase unit. The response includes converted `base_quantity`; receiving adds that many base units to stock. |
| `PATCH` | `/purchases/{id}` | Stock roles; update an unreceived purchase. |
| `POST` | `/purchases/{id}/receive` | Stock roles; receives the order into inventory; safe to retry. |

`delta` may be positive or negative, but cannot make stock negative. Products and suppliers are shared within the shop; inventory and movements are branch-scoped.

## Registers, shifts, sales, returns, and payments

| Method | Route | Access / request |
| --- | --- | --- |
| `GET` | `/registers` | Read registers visible to the user's role and branch. |
| `POST` | `/registers` | Manager/admin; `{ "branch_id": 1, "assigned_user_id": 2, "name": "Main till" }`. |
| `PATCH` | `/registers/{register}` | Manager/admin; update `name`, `assigned_user_id`, or `active`. |
| `POST` | `/registers/{register}/shifts` | Assigned cashier/teller; `{ "idempotency_key": "<uuid>", "opening_cash_minor": 0 }`. |
| `GET` | `/shifts/current` | Get the signed-in cashier's active shift, or `{ "shift": null }`. |
| `GET` | `/shifts/{shift}` | Read shift details. |
| `GET` | `/shifts/{shift}/report` | Manager/admin shift reconciliation and payment breakdown. |
| `POST` | `/shifts/{shift}/cash-movements` | `{ "idempotency_key": "<uuid>", "direction": "in", "reason": "paid_in", "amount_minor": 5000, "note": "..." }`; reasons: `paid_in`, `payout`, `drop`. |
| `POST` | `/shifts/{shift}/close` | Assigned cashier/teller; `{ "idempotency_key": "<uuid>", "counted_cash_minor": 12500, "close_note": "optional" }`. |
| `POST` | `/sales/checkout` | Sales roles; example below. |
| `POST` | `/sales` | Create an editable draft with `client_uuid`, `branch_id`, optional `register_id`, `device_id`, and optional `items`. |
| `PATCH` | `/sales/{sale}` | Replace the draft's item list; completed sales are immutable. |
| `POST` | `/sales/{sale}/discount` | Manager/admin only; `{ "discount_minor": 500 }`. |
| `POST` | `/sales/{sale}/override-price` | Manager/admin price approval; `{ "product_id": "<product-id>", "price_minor": 900, "reason": "..." }`. |
| `POST` | `/sales/{sale}/complete` | Finalize a draft with an `idempotency_key` and the normal checkout tender/customer fields. Stock, payments, and receipt are committed atomically. |
| `POST` | `/sync/sales` | Replay up to 50 offline sale requests using each local `client_uuid`; server price/stock are authoritative and each result is `synced` or `conflict`. |
| `GET` | `/sync/sales/{client_uuid}` | Read the persisted sync result for the authenticated user; managers can read within their shop scope. |
| `GET` | `/sales` or `/sales/{id}` | Read/filter sales. |
| `GET` | `/sales/{sale}/receipt?reprint=1` | Return the immutable finalized receipt snapshot, same sequential receipt number, with `is_reprint: true`. |
| `GET` | `/receipts` or `/receipts/{id}` | Read/filter receipt records. |
| `GET` | `/sales/{sale}/returns` | List returns for a sale. |
| `POST` | `/sales/{sale}/returns` | Sales roles; return lines from the original sale. |
| `POST` | `/sales/{sale}/refund` | Manager/admin full refund; restocks remaining units atomically and reverses the selected payment when `payment_id` is provided (or uniquely inferred). |
| `POST` | `/sales/{sale}/payments` | Add an idempotent pending settlement against an existing credit balance. |
| `POST` | `/sales/{sale}/payments/{paymentId}/confirm` | Confirm a pending payment with its own idempotency key. |
| `POST` | `/sales/{sale}/payments/{paymentId}/fail` | Mark a pending payment failed (manual terminal fallback). |
| `POST` | `/sales/{sale}/payments/{paymentId}/refund` | Manager/admin; apply a payment reversal to an already-created return using `return_id` and an idempotency key. |
| `GET` | `/payments` or `/payments/{id}` | Finance roles; read payments. |
| `POST` | `/payments` | Finance roles; manual payment body below. |
| `GET` | `/credit-customers` | Shop administrator; list customers with credit enabled. |
| `POST` | `/credit-customers/{customer}/repayments` | Shop administrator; record repayment body below. |

Capability flags are returned under `settings.capabilities`: `supports_weighed_items`, `supports_variants`, `supports_modifiers`, `supports_batch_expiry`, `supports_table_orders`, `supports_recipe_deduction`, `requires_prescription`, `allow_negative_stock`, `tax_inclusive_pricing`, and `refund_requires_manager`. Optional capabilities default off, except `supports_variants` (on, preserving the existing variants API); negative stock and manager-required refunds default off. Disabled capabilities reject matching product or sale fields. A tax category's `pricing_mode` controls its products; products without a category retain legacy tax settings, with `tax_inclusive_pricing` applying as the shop default.

Checkout body:

```json
{
  "idempotency_key": "47dc8275-a160-4cbe-a9ea-764d4ffa8420",
  "branch_id": 1,
  "shift_id": 1,
  "items": [{ "product_id": "<product-id>", "quantity": 2 }],
  "method": "cash"
}
```

Immediate checkout tender methods are `cash`, `card`, `bank_transfer`, `credit`, and `gift_card`. Use either a single `method` (optionally with `reference`) or `tenders` as an array of `{ "method", "amount_minor", "reference" }`; gift-card tenders additionally require `gift_card_code`. Tender amounts must add up to the total calculated by the API. Credit sales also need `customer_id`. M-Pesa must use the payment-intent flow below; direct unverified `mpesa` tenders are rejected. The API controls price, tax, totals, and stock deduction. If an active register exists for the branch, checkout requires that user's open `shift_id`.

Cash may include `amount_tendered_minor` (or `tenders[].amount_tendered_minor`); it must be at least the amount applied, and the response records server-calculated `change_minor`. A product tax category supplies its rate and inclusive/exclusive mode; otherwise tax uses the product's optional `tax_bps` or the shop default. Inclusive prices extract tax from the listed price; exclusive prices add tax to the net price. Sale lines snapshot the category, rate, and inclusion mode for accurate returns.

Sale items use `{ "product_id": "<product-id>", "quantity": 2 }` for two base units, or `{ "product_id": "<product-id>", "quantity": 1, "unit": "dozen" }` to sell one configured package. For an `is_weighed` product, send `{ "product_id": "<product-id>", "weight": 0.250 }` to sell 0.250 kg, or a configured package quantity and `unit`; do not combine `weight` and `unit`. Inventory is always deducted in base units, and the receipt line retains `sale_quantity` and `sale_unit` alongside the converted base `quantity` or `weight`. Package pricing is based on the product's per-base-unit `price_minor`. Optional `variant_id`, `modifiers`, `batch_number`, `expiry_date`, `prescription_reference`, `table_id`, and `recipe_deduction` fields are accepted only when their shop capability is enabled. Modifiers are selection metadata only; modifier price calculation is not part of this API yet.

Managers (`administrator`, `branch_manager`, or `store_manager`) may supply an optional order-level `discount_minor`. It cannot exceed the item subtotal, is applied before tax, and is included in the idempotency hash. Cashiers cannot submit discounts. A customer returned by the customer directory includes `loyalty_points`; checkout may supply `customer_id` and `loyalty_points_redeemed`. The API earns one point per 100 minor units of item subtotal after discounts (rounded down), and redeems one point for one minor unit before tax. Redemption requires sufficient customer points and cannot exceed the remaining item subtotal. Partial/full returns proportionally restore redeemed points and reverse earned points. If previously earned points have already been spent, a return can make the balance negative; points cannot be redeemed until future earnings bring it positive.

Managers can issue gift cards with `POST /gift-cards`:

```json
{ "idempotency_key": "47dc8275-a160-4cbe-a9ea-764d4ffa8420", "amount_minor": 5000 }
```

The response contains the randomly generated `code`, `last_four`, and initial balance. The code is only returned for the issuance request and its idempotent retry; persist it securely. Gift cards may be used in a split checkout tender:

```json
{
  "tenders": [
    { "method": "gift_card", "amount_minor": 5000, "gift_card_code": "..." },
    { "method": "cash", "amount_minor": 6600 }
  ]
}
```

The API locks and debits each gift-card balance atomically with sale creation. `GET /gift-cards` exposes balances and last four characters only; staff cannot manually post gift-card payments or reload cards through this API. A return may use `refund_method: "gift_card"` only when the original sale has exactly one gift-card tender; it credits the same card and cannot exceed its original tender amount. Cash refunds on a sale containing a gift-card tender are capped at the non-gift-card tender amount.

M-Pesa checkout uses a provider intent instead of recording an unverified `mpesa` tender:

| Method | Route | Access / purpose |
| --- | --- | --- |
| `POST` | `/sales/payment-intents` | Sales roles; send the checkout fields (`idempotency_key`, `branch_id`, optional `shift_id`, `customer_id`, `customer`, `discount_minor`, `email_receipt`, and `items`) plus `phone`. Items accept the same package `unit` as checkout. |
| `GET` | `/sales/payment-intents/{attempt}` | Owner, shop administrator, or platform admin read within selected shop scope. |
| `POST` | `/sales/payment-intents/{attempt}/reconcile` | Intent owner or shop administrator; asks Daraja for authoritative status. |
| `POST` | `/payments/mpesa/callback` | Public Daraja callback; callback contents are not trusted as settlement evidence. |

An accepted intent returns `202` with its id, `state`, amount, and expiry. It reserves the requested stock for 10 minutes. A verified successful Daraja query atomically converts the reservation into a sale and payment; provider failures release it. At expiry, the reservation is released and the intent moves to `review`; late or ambiguous confirmations remain in review and do not create a sale. Run Laravel's scheduler so `pos:reconcile-sale-payments` can reconcile pending attempts and release expired reservations. Do not retry an intent by posting the same key to `/sales/checkout`. M-Pesa intents require a KES shop and a whole-shilling total. Configure `MPESA_CALLBACK_URL` as the public HTTPS URL for `/api/v1/payments/mpesa/callback`; card processor authorization is not implemented by this M-Pesa integration.

Offline clients can persist drafts locally and replay them through `POST /sync/sales`. Send an array of complete checkout-shaped records with `client_uuid` in place of `idempotency_key`, plus `branch_id`, `items`, and payment fields. The UUID deduplicates retries. The server rechecks current active product prices, stock, shift, and permissions; it does not trust client totals or timestamps. Sync results include the authoritative sale and receipt number, or a conflict with validation details.

Returns require `idempotency_key`, the user's open `shift_id`, `refund_method`, and `items` containing original `product_id` and `quantity`; return weighed goods with `weight` instead of `quantity`. Optional fields are `reference`, `note`, and boolean `restock`. `refund_requires_manager` can require manager approval for return creation. A refund does not initiate a card or mobile-money provider transaction.

Manual payment or repayment body:

```json
{
  "branch_id": 1,
  "idempotency_key": "47dc8275-a160-4cbe-a9ea-764d4ffa8420",
  "method": "cash",
  "amount_minor": 5000,
  "reference": "optional"
}
```

Repayment is posted to `/credit-customers/{customer}/repayments`; the amount cannot exceed the current balance.
Manual M-Pesa payment/repayment records are rejected; provider settlement must come from a verified payment intent.

## Reports, audit, and subscriptions

| Method | Route | Access / purpose |
| --- | --- | --- |
| `GET` | `/dashboard`, `/reports`, `/analytics` | Finance roles; reporting summary. All three are aliases. |
| `GET` | `/audit-events` | Shop administrator sees shop events; platform administrator sees platform-admin events. Filters include `from`, `to`, `actor_id`, `action`, `branch_id`, `subject_type`, `subject_id`. |
| `GET` | `/billing/plans` | List active plans for shop users; platform admins see all. |
| `POST` | `/billing/plans` | Platform admin; `{ "name": "...", "interval_months": 1, "amount_minor": 30000, "active": true }`. |
| `PATCH` | `/billing/plans/{id}` | Platform admin; update plan fields. |
| `GET` | `/billing/subscription` | Shop administrator; current subscription status. |
| `GET` | `/billing/invoices` or `/billing/invoices/{id}` | Shop administrator; list/read invoices and attempts. |
| `POST` | `/billing/invoices` | Shop administrator; `{ "plan_id": 1, "idempotency_key": "<uuid>" }`. |
| `POST` | `/billing/invoices/{id}/cancel` | Shop administrator; cancel an eligible open invoice. |
| `POST` | `/billing/invoices/{invoice}/mpesa` | Shop administrator; `{ "idempotency_key": "<uuid>", "phone": "0712345678" }`; starts subscription STK Push when Daraja is configured. |
| `POST` | `/billing/payments/{attempt}/reconcile` | Shop administrator; refresh payment status with the provider. |
| `GET` | `/billing/reconciliation` | Platform admin; optional `shop_id` and `state` filters. |
| `POST` | `/billing/reconciliation/{attempt}/close-review` | Platform admin; `{ "provider_reference": "...", "confirmed_no_debit": true }`. |
| `POST` | `/billing/mpesa/callback` | Public provider callback; not a frontend payment endpoint. |

Report filters include `from`, `to`, `timezone`, `branch_id`, `salesperson_id`, `customer_id`, `product_id`, and `payment_method`. Use either date filters or both `from_at` and `to_at` timestamps; timestamps include seconds and a UTC offset, and the end is exclusive. Default timezone is `Africa/Nairobi`.

Dedicated summaries are also available at `GET /reports/sales/today`, `GET /reports/sales?from=YYYY-MM-DD&to=YYYY-MM-DD`, `GET /reports/products/top`, and `GET /reports/shifts/{id}`. Reports include finalized sales and confirmed payment totals only.

Subscription billing and retail M-Pesa intents require configured Daraja credentials and a reachable HTTPS callback URL. Retail checkout `method: "mpesa"` is rejected; use `POST /sales/payment-intents` to initiate STK Push and only settle after provider reconciliation.

## Rate limits and detailed behavior

- Login and password recovery: 10 requests/minute.
- Authenticated API: 180 requests/minute; analytics/report aliases: 30/minute.
- Imports: 5 requests/minute. User invitations: 10/minute.
- Subscription STK starts: 5/minute; payment reconciliation: 15/minute.
- See the backend [README](./README.md) for detailed checkout, reporting, imports, audit, and subscription behavior.
