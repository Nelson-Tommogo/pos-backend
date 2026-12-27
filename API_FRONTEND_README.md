# POS API — Frontend Guide

This is the frontend endpoint guide for the POS API: authentication, response
handling, shop selection, and the registered endpoint families used by the
frontend. All paths below are relative to `/api/v1`; generic resource routes
are listed once with their supported resource names.

The JSON response envelope is a breaking change for clients that previously
read endpoint fields directly. Update clients to read the payload from `data`
and pagination from `meta.pagination`.

- For request bodies, field rules, and complete workflow details, use
  [API_README.md](./API_README.md).
- For role administration and permission behavior, use
  [ROLES_FRONTEND_README.md](./ROLES_FRONTEND_README.md).

## 1. Connect and authenticate

Set the API base URL in frontend configuration. For local development:

```text
http://127.0.0.1:8000/api/v1
```

Send `Accept: application/json` on requests. Authenticated requests also send
`Authorization: Bearer <token>`. Send `Content-Type: application/json` for JSON
bodies; when uploading `FormData`, let the browser create the multipart header.

| Method | Endpoint | Purpose |
| --- | --- | --- |
| `POST` | `/auth/login` | Sign in; response data contains `user` and `token`. |
| `POST` | `/auth/forgot-password` | Request a password reset; always returns a generic accepted response. |
| `POST` | `/auth/reset-password` | Set a new password with the emailed reset token. |
| `GET` | `/me` | Get the authenticated user and shop/branch/role identifiers. |
| `POST` | `/auth/logout` | Revoke the current bearer token. |

Only one bearer session is valid per user: a successful login on another device
revokes the earlier token. Tokens are revoked after 60 minutes without an
authenticated request and expire after 12 hours total. Clear the stored token
after logout or any `401`, then require the user to sign in again. `/me` does not
return the effective permission array; do not infer custom-role permissions
from a role key. See [Roles frontend guide](./ROLES_FRONTEND_README.md).

## 2. One response shape for JSON APIs

Every frontend-facing JSON response under `/api/v1` uses this shape. The two
M-Pesa callback routes keep their provider-defined body. HTTP status codes
remain meaningful and should still be checked.

### Successful response

```json
{
  "data": { "id": "tthsyr95737563kisabc", "name": "Tea" },
  "meta": { "pagination": null },
  "errors": null
}
```

Use the `data` value as the endpoint result. Its inner shape is endpoint
specific (object, array, or `null`).

### Collection response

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

Collection `data` is always the current page's array. Pagination fields are in
`meta.pagination`; simple-paginated collections may omit `last_page` and
`total`, and provide `next_page_url` / `prev_page_url` instead. Set `page` in
the query string to request another page.

### Error response

```json
{
  "data": null,
  "meta": null,
  "errors": {
    "status": 422,
    "code": "validation_error",
    "message": "The given data was invalid.",
    "details": {
      "email": ["The email field is required."]
    }
  }
}
```

`errors.details` is `null` when the error has no field details. Common `code`
values: `unauthenticated`, `forbidden`, `not_found`, `conflict`,
`validation_error`, `rate_limited`, and `server_error`. The HTTP status and
`errors.status` are the same.

### Empty success

Logout, deletes, and other formerly body-less success operations return HTTP
`200` with:

```json
{ "data": null, "meta": { "pagination": null }, "errors": null }
```

Provider-specific M-Pesa callbacks are intentionally not wrapped because they
require the provider's callback response contract. Browser CORS `OPTIONS`
preflight responses are also unchanged. CSV template downloads remain file
responses and are not JSON envelopes.

## 3. Small fetch helper

The helper returns the full envelope so callers retain pagination metadata.

```js
const API_BASE = import.meta.env.NUXT_PUBLIC_API_BASE
  ?? "http://127.0.0.1:8000/api/v1";

export async function api(path, { token, body, headers: suppliedHeaders, ...options } = {}) {
  const headers = new Headers(suppliedHeaders);
  headers.set("Accept", "application/json");

  if (token) headers.set("Authorization", `Bearer ${token}`);

  const isForm = body instanceof FormData;
  if (body !== undefined && !isForm) {
    headers.set("Content-Type", "application/json");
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

const login = await api("/auth/login", {
  method: "POST",
  body: { email: "cashier@example.test", password: "..." },
});
const token = login.data.token;
const currentUser = await api("/me", { token });
const productPage = await api("/products?page=1", { token });
```

For a paginated response, render `result.data` and use
`result.meta.pagination` to build page controls. On a `401`, clear the session
and send the user to sign-in. On a `403`, show an access-denied state; do not
retry as another role.

## 4. Shop selection and data isolation

Normal shop users are always scoped to their signed-in business. Never use a
client-supplied shop ID to switch tenant.

The global `platform_admin` can access all shops without selecting a shop:

1. Collection reads return records across all shops by default. Records include
   their opaque `shop_id` so the frontend can label/group them.
2. Add `shop_id=<shop-id>` only when creating a top-level shop-owned record
   that has no existing parent record or branch from which the shop can be
   determined. Use an opaque shop ID returned by `GET /shops`.
3. For a read or mutation targeting an existing record, use its opaque record
   ID; the backend resolves its shop automatically. For example:

   ```http
   GET /api/v1/customers
   Authorization: Bearer <token>
   Accept: application/json
   ```

Platform admins can optionally pass `shop_id` to narrow a collection read or
select a shop for a create. Missing `shop_id` on a create that requires a
target shop returns `422`; ordinary collection reads no longer require it.
Shop users remain scoped to their signed-in business, and their supplied
`shop_id` cannot switch tenants. Platform admin accounts cannot be created
through the shop role editor.

Branch staff are also scoped to their assigned branch for operational records.
Use IDs returned by the API; do not treat an ID as authorization to access the
record.

### Reported endpoint errors

| Reported path | Current backend behavior |
| --- | --- |
| `/customers`, `/branches`, `/inventory`, `/inventory/movements`, `/sales`, `/settings`, `/receipt-settings`, `/products`, `/gift-cards` | These routes exist. Platform-admin collection reads return records across shops by default; optionally pass `?shop_id=<opaque-shop-id>` to narrow the results. An empty collection returns `200` with `data: []`. |
| `/movements` | Not a route. Use `/inventory/movements?shop_id=<id>`. |
| `/rewards`, `/program` | No rewards or loyalty-program routes are registered. Customer loyalty points are included in customer and sales workflows; there is no separate rewards/program API. |
| `/promotions`, `/channels`, `/payment-providers` | No such routes are registered. Do not call these paths until those features are added to the backend. |

A `404` from a route that does exist usually means the requested record does
not exist, or a related branch/product/record ID is invalid. Use opaque
IDs returned by API responses. A `422` can indicate a missing or invalid body
field, including a missing target `shop_id` on a top-level create; inspect
`errors.details` rather than treating every `422` as a role problem.

### Opaque IDs

All API entity identifiers and foreign-key identifiers are 20-character,
lowercase alphanumeric strings (for example, `tthsyr95737563kisabc`). The
database continues to use numeric keys internally; do not parse, increment,
or construct API IDs. Treat every ID as an opaque string in route parameters,
query parameters, and request bodies. IDs are stable once issued.

## 5. Endpoint map

The API separates endpoint groups by POS screen and workflow. The route table
below catalogs the frontend-facing routes; linked details in
[API_README.md](./API_README.md) are the source for exact request fields and
business rules.

All endpoints below are relative to `/api/v1`. Except for authentication
endpoints and provider callbacks, the routes require a bearer token. Platform
admins read across all shops by default; see
[shop selection and data isolation](#4-shop-selection-and-data-isolation) for
when creates need `shop_id`.

### Shop setup, users, roles, and settings

| Method | Endpoint | Frontend use |
| --- | --- | --- |
| `GET` / `POST` | `/shops` | Platform business selector / create business and owner. |
| `POST` | `/shops/{shop}/administrators` | Platform admin adds a shop administrator. |
| `GET`, `PUT`, `PATCH` | `/settings` | Read/update shop settings and capability flags. |
| `GET`, `POST`, `PUT`, `PATCH`, `DELETE` | `/roles`, `/roles/{id}` | Role editor; details in [role guide](./ROLES_FRONTEND_README.md). |
| `GET`, `POST` | `/tax-categories` | List or create shop tax categories. |
| `GET`, `PATCH` | `/receipt-settings` | Read or update receipt design. |
| `POST`, `DELETE` | `/receipt-settings/logo` | Upload or remove receipt logo. |
| `PATCH` | `/preferences` | Update the current user's preferences. |
| `GET` | `/team`, `/team/{id}`, `/users`, `/users/{id}` | List/read team members. |
| `POST`, `PATCH` | `/users`, `/users/{id}` | Create or update user and role assignment. |
| `POST` | `/users/invitations` | Invite a staff member to set up an account. |

User create/invitation requests require `name`, `email`, and `role`, plus
`branch_id` for branch-scoped roles; they do not require a password. The
backend generates a random temporary credential and queues a one-time
password-setup email. The recipient chooses their password from that link.
The users import template also omits passwords. Production delivery requires
configured SMTP and a running `mail` queue worker.

### Catalog and directories

`{resource}` is `branches`, `customers`, `products`, `suppliers`, or `expenses`.

| Method | Endpoint | Frontend use |
| --- | --- | --- |
| `GET` | `/{resource}`, `/{resource}/{id}` | Browse/search or read a directory record. |
| `POST` | `/{resource}` | Create a directory record. |
| `PATCH` | `/{resource}/{id}` | Update a directory record. |
| `PUT`, `PATCH` | `/products/{id}` | Update product details. |
| `GET` | `/products/lookup?barcode={barcode}` | Exact barcode scan lookup. |
| `GET` | `/products/search?q={prefix}` | Fast product name/SKU prefix search. |
| `GET` | `/{resource}/template` | Download template for `products`, `users`, `customers`, or `suppliers` (file response, not enveloped). |
| `POST` | `/{resource}/import` | Import `products`, `users`, `customers`, or `suppliers` via multipart `file`. |
| `POST`, `DELETE` | `/products/{id}/image` | Upload/remove product image. |

Product output includes calculated stock fields; stock is branch-specific.
Capability flags in settings govern weighed goods, variants, modifiers, batch
expiry, and other optional product/sale fields.

Products may define package-to-base-unit multipliers using
`unit_conversions`, for example `{"dozen":12,"case":24}` on a product whose
base `unit` is `piece`. Purchases accept `unit` and convert received stock into
base units; `cost_minor` is per selected purchase unit. Checkout accepts
`quantity` plus an optional configured `unit`; prices remain per base unit and
sale responses include the selected `sale_quantity`/`sale_unit` plus converted
base `quantity` (or `weight` for weighed stock). For weighed products, send
either `weight` in kilograms or a package `quantity` with `unit`, not both.

### Inventory and purchasing

| Method | Endpoint | Frontend use |
| --- | --- | --- |
| `GET` | `/inventory` | Browse inventory; optional `branch_id`, `product_id`, `low_stock`. |
| `GET` | `/inventory/{branch}/{product}` | Read one branch/product quantity. |
| `PUT` | `/inventory/{branch}/{product}` | Set reorder level. |
| `GET` | `/inventory/movements` | Review stock movement audit history. |
| `POST` | `/inventory/adjustments` | Record an inventory adjustment. |
| `POST` | `/inventory/transfers` | Transfer inventory between branches. |
| `GET`, `POST` | `/purchases`, `/purchases/{id}` | Browse/create purchase orders. |
| `PATCH` | `/purchases/{id}` | Edit an unreceived order. |
| `POST` | `/purchases/{id}/receive` | Receive order and update stock. |

### Registers and shifts

| Method | Endpoint | Frontend use |
| --- | --- | --- |
| `GET`, `POST` | `/registers` | Browse/create registers. |
| `PATCH` | `/registers/{register}` | Update register assignment/details. |
| `POST` | `/registers/{register}/shifts` | Open a shift with starting float and idempotency key. |
| `GET` | `/shifts/current` | Get the signed-in user's active shift. |
| `GET` | `/shifts/{shift}` | Read shift detail. |
| `GET` | `/shifts/{shift}/report` | Read reconciliation and payment summary. |
| `POST` | `/shifts/{shift}/cash-movements` | Record paid-in, payout, or cash drop. |
| `POST` | `/shifts/{shift}/close` | Close shift with counted cash. |

### Sales, checkout, receipts, and returns

| Method | Endpoint | Frontend use |
| --- | --- | --- |
| `POST` | `/sales` | Create an editable local-first cart using `client_uuid`. |
| `PATCH` | `/sales/{sale}` | Replace items on a draft cart. |
| `POST` | `/sales/{sale}/discount` | Apply an approved manual discount. |
| `POST` | `/sales/{sale}/override-price` | Apply manager-approved line price. |
| `POST` | `/sales/{sale}/complete` | Finalize a draft sale idempotently. |
| `POST` | `/sales/checkout` | Create and complete a sale in one operation. |
| `POST` | `/sync/sales` | Replay queued offline sales; returns synced/conflict results. |
| `GET` | `/sync/sales/{client_uuid}` | Read the caller's sync result. |
| `GET` | `/sales`, `/sales/{id}` | Search/list sales or read one sale. |
| `GET` | `/receipts`, `/receipts/{id}` | Search/list receipts or read a receipt. |
| `GET` | `/sales/{sale}/receipt` | Read receipt snapshot; `?reprint=1` marks a reprint. |
| `GET`, `POST` | `/sales/{sale}/returns` | List/create returns against original lines. |
| `POST` | `/sales/{sale}/refund` | Full refund of eligible remaining lines. |

The server calculates price, taxes, discounts, totals, change, receipt number,
and stock changes. Do not send or rely on client-computed totals. Checkout and
sync bodies, capability validation, weighed item units, tender methods, and
idempotency behavior are described in [API_README.md](./API_README.md).

### Payments and stored value

| Method | Endpoint | Frontend use |
| --- | --- | --- |
| `GET` | `/payments`, `/payments/{id}` | Browse/read payments. |
| `POST` | `/payments` | Record an eligible manual payment. |
| `POST` | `/sales/{sale}/payments` | Create a pending payment on a sale. |
| `POST` | `/sales/{sale}/payments/{paymentId}/confirm` | Confirm a payment idempotently. |
| `POST` | `/sales/{sale}/payments/{paymentId}/fail` | Mark pending payment failed (manual fallback). |
| `POST` | `/sales/{sale}/payments/{paymentId}/refund` | Record a payment reversal for a return. |
| `POST` | `/sales/payment-intents` | Start verified M-Pesa checkout. |
| `GET` | `/sales/payment-intents/{attempt}` | Read own payment intent. |
| `POST` | `/sales/payment-intents/{attempt}/reconcile` | Reconcile provider status. |
| `GET`, `POST` | `/gift-cards` | Browse/issue gift cards. |
| `GET` | `/credit-customers` | List customers with enabled credit. |
| `POST` | `/credit-customers/{customer}/repayments` | Record a credit repayment. |

M-Pesa callback URLs are provider-to-server integrations; the frontend must use
the payment-intent routes instead.

### Authentication and provider callbacks

| Method | Endpoint | Frontend use |
| --- | --- | --- |
| `POST` | `/auth/login` | Public login; returns the user and bearer token. |
| `POST` | `/auth/forgot-password` | Public password-reset request. |
| `POST` | `/auth/reset-password` | Public password reset with the emailed token. |
| `GET` | `/me` | Return the authenticated user's profile and scope. |
| `POST` | `/auth/logout` | Revoke the current bearer token. |
| `POST` | `/billing/mpesa/callback` | Daraja provider callback; not called by the frontend. |
| `POST` | `/payments/mpesa/callback` | Daraja POS-payment callback; not called by the frontend. |

### Reports, audit, and subscriptions

| Method | Endpoint | Frontend use |
| --- | --- | --- |
| `GET` | `/reports/sales/today` | Today's finalized sales and payment totals. |
| `GET` | `/reports/sales?from={date}&to={date}` | Sales for a date range. |
| `GET` | `/reports/products/top` | Top-selling products. |
| `GET` | `/reports/shifts/{shift}` | Shift reconciliation report. |
| `GET` | `/dashboard`, `/reports`, `/analytics` | Dashboard/report summary (aliases). |
| `GET` | `/audit-events` | Review privileged activity where permitted. |
| `GET` | `/billing/plans` | Browse subscription plans. |
| `POST`, `PATCH` | `/billing/plans`, `/billing/plans/{id}` | Platform plan administration. |
| `GET` | `/billing/subscription` | Read shop subscription status. |
| `GET`, `POST` | `/billing/invoices`, `/billing/invoices/{id}` | Read/create invoices. |
| `POST` | `/billing/invoices/{id}/cancel` | Cancel eligible invoice. |
| `POST` | `/billing/invoices/{invoice}/mpesa` | Start subscription payment. |
| `POST` | `/billing/payments/{attempt}/reconcile` | Reconcile subscription payment. |
| `GET` | `/billing/reconciliation` | Platform payment reconciliation queue. |
| `POST` | `/billing/reconciliation/{attempt}/close-review` | Close a platform review case. |

Reports include finalized records only and respect shop/branch permissions.
Filter syntax and definitions are in [API_README.md](./API_README.md).

## 6. Access and UI behavior

Treat `401` as an expired/missing login and `403` as an authorization boundary.
Hide controls based on the user's assigned role/known permissions only as a UX
convenience; the server decides every request. Shop admins manage their own
business, branch staff stay within their branch, and `platform_admin` can read
across all shops and manage records by opaque ID.

The backend records audit events for role changes and other privileged actions.
The frontend should not create duplicate audit events.

## 7. Other frontend-specific notes

- Money: integer minor units, e.g. KES 125.50 is `12550`.
- Timestamps: server-generated timestamps are authoritative; do not use device
  timestamps to reconcile offline sales.
- Idempotency: reuse the same UUID when retrying the same sale, payment, shift,
  or refund operation; do not reuse it for different input.
- Offline mode: persist the local sale queue across app restarts, then replay
  through `POST /sync/sales`. Server prices, stock, and receipt numbering win.
- Provider callback responses, CORS preflight responses, and file downloads
  are the intentional non-envelope exceptions for `/api/v1`.
