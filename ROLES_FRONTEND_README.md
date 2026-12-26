# Roles and permissions — Frontend

Roles control which POS screens and actions are available to a user. This guide
covers role APIs, role assignment, and frontend permission checks. The backend
remains the authorization authority; frontend checks only control what the UI
shows.

API paths are relative to `/api/v1`. Every JSON response follows the standard
envelope documented in [API_FRONTEND_README.md](./API_FRONTEND_README.md).
Read role data from `response.data`.

## Who can manage roles?

- `platform_admin` can manage roles and users for any selected shop. Include
  `?shop_id=<shop-id>` on each shop-scoped request.
- A shop administrator can manage roles and users only within their own shop.
- All role endpoints require the `roles.manage` permission.
- Shop roles cannot create or grant `platform_admin`.
- A role editor cannot grant permissions the acting user does not have (shop
  admins and platform admins can grant any permission from the catalog).

## Role endpoints

| Method | Endpoint | Purpose |
| --- | --- | --- |
| `GET` | `/roles` | List this shop's roles and the available permission names. |
| `GET` | `/roles/{id}` | Read a role by numeric role ID. |
| `POST` | `/roles` | Create a custom role. |
| `PUT`, `PATCH` | `/roles/{id}` | Update a custom role. |
| `DELETE` | `/roles/{id}` | Delete an unused custom role. |

`GET /roles` response:

```json
{
  "data": {
    "shop_id": 12,
    "permissions": ["sales.read", "sales.create", "products.read"],
    "roles": [
      {
        "id": 8,
        "role_key": "custom_sales_associate",
        "name": "Sales associate",
        "scope": "branch",
        "permissions": ["sales.read", "sales.create"],
        "is_system": false,
        "created_at": "2026-12-26T10:00:00.000000Z",
        "updated_at": "2026-12-26T10:00:00.000000Z"
      }
    ]
  },
  "meta": { "pagination": null },
  "errors": null
}
```

The root `data.permissions` array is the complete allowed permission catalog
for this API version. Each role's `permissions` array is what that role grants.
Use these values for permission checkbox IDs; do not make a separate inferred
catalog in the frontend.

## Create and edit

Create:

```http
POST /api/v1/roles
Content-Type: application/json

{
  "name": "Sales associate",
  "scope": "branch",
  "permissions": ["sales.read", "sales.create", "products.read"]
}
```

Allowed fields:

- `name`: required on create, unique within the shop, 1–80 characters. May
  contain letters, numbers, spaces, `_`, `-`, and `.`.
- `scope`: `branch` or `business`.
- `permissions`: non-empty list of unique values from `GET /roles`.

The response is `201 Created` and includes the generated `role_key`. The server
creates keys from the name using a `custom_` prefix. Save and use the exact
returned key when assigning users; renaming the role later does not change it.

Update:

```http
PATCH /api/v1/roles/8
Content-Type: application/json

{"name":"Branch sales associate","permissions":["sales.read","sales.create"]}
```

`name`, `scope`, and `permissions` are independently optional on update. Built-in
roles cannot be edited or deleted. A role's scope cannot change while users are
assigned to it.

Delete:

```http
DELETE /api/v1/roles/8
```

Success is HTTP `200` with `data: null`. A custom role cannot be deleted while
assigned to any user; reassign its users first.

## Role scope and user assignment

Use the role's `role_key` in user create/update requests (not its numeric ID):

```http
POST /api/v1/users
Content-Type: application/json

{
  "name": "Sam Seller",
  "email": "sam@example.test",
  "password": "a-long-initial-password",
  "role": "custom_sales_associate",
  "branch_id": 4
}
```

- A `branch` role requires `branch_id`, which must belong to this shop.
- A `business` role must have no `branch_id`.
- User APIs require `users.manage`.
- Assigning a role is rejected if its permissions exceed the actor's permission
  set.

The built-in shop role keys are `administrator`, `branch_manager`,
`store_manager`, `cashier`, `teller`, `accountant`, and `stock_clerk`.
`administrator` is business-scoped; the other built-ins are branch-scoped.
Custom roles are shop-specific and cannot be shared across businesses.

## Permission reference

The endpoint's catalog is authoritative. These brief meanings are intended for
UI labels:

| Permission | Meaning |
| --- | --- |
| `sales.read` | Read allowed sales. |
| `sales.read.all` | Read other users' sales within current tenant/branch scope. |
| `sales.sync` | Read offline sale synchronization status. |
| `sales.create` | Create and complete sales. |
| `sales.cart.manage` | Create/edit draft carts. |
| `sales.discount.approve` | Apply an approved discount. |
| `sales.price_override.approve` | Approve a price override. |
| `payments.process` | Process or reconcile sale payments. |
| `payments.read` | Read payments. |
| `refunds.request` | Submit a return/refund request. |
| `refunds.approve` | Approve a refund/payment reversal. |
| `receipts.read` | Read receipts. |
| `products.read` | Search/read products. |
| `products.cost.read` | View product costs. |
| `products.manage` | Create/update products and product images. |
| `tax_categories.manage` | Create tax categories. |
| `gift_cards.manage` | Issue gift cards. |
| `inventory.read` | Read inventory balances. |
| `inventory.manage` | Adjust and configure inventory. |
| `purchases.read` | Read purchase orders. |
| `purchases.manage` | Create/edit/receive purchase orders. |
| `suppliers.read` | Read suppliers. |
| `suppliers.manage` | Create/update suppliers. |
| `customers.read` | Read customers. |
| `customers.manage` | Create/update customer records. |
| `expenses.read` | Read expenses. |
| `expenses.manage` | Create/update expenses. |
| `reports.read` | Read shop and shift reports. |
| `shifts.read` | Read shifts. |
| `shifts.manage` | Open and close register shifts. |
| `cash_movements.manage` | Record shift cash movements. |
| `registers.read` | Read registers. |
| `registers.manage` | Create/update/assign registers. |
| `users.read` | Read team members. |
| `users.manage` | Create/update users and role assignments. |
| `roles.manage` | Read and manage shop roles. |
| `settings.read` | Read shop settings. |
| `settings.manage` | Update settings and capabilities. |
| `audit.read` | Read audit history. |
| `shop.admin` | Shop administrator capability; grants all shop permissions. |

`*.manage` grants the matching `*.read` permission for products, inventory,
purchases, suppliers, customers, expenses, registers, users, and settings. Do
not infer unrelated permissions from a similar name.

## Frontend permission checks

`GET /me` returns user identity and role/shop/branch fields, but does not
currently return effective permissions. `GET /roles` returns the shop-wide role
catalog and is available only to users with `roles.manage`; it is not an
endpoint for an ordinary user's own permission lookup.

When the authenticated response includes a permission array in a future API
revision, the UI may use it for visibility checks. Until then, role keys can
drive broad navigation presets for built-in roles, but custom-role screens
cannot be accurately permission-filtered from `role_key` alone. In all cases,
let the API response decide whether an operation is authorized.

```js
export function hasPermission(user, permission) {
  return user?.role === "platform_admin"
    || user?.permissions?.includes("shop.admin")
    || user?.permissions?.includes(permission);
}
```

This helper is a UX convenience, not a security check.

## Errors to show in the role editor

All errors use the common envelope:

```json
{
  "data": null,
  "meta": null,
  "errors": {
    "status": 422,
    "status": 422,
    "code": "validation_error",
    "message": "The given data was invalid.",
    "details": { "permissions.0": ["The selected permissions.0 is invalid."] }
  }
}
```

| HTTP status | Meaning |
| --- | --- |
| `401` | Sign-in is missing or expired. |
| `403` | Actor cannot manage roles or tried to change a built-in role. |
| `404` | Role ID is not in the active shop. |
| `409` | A role could not be deleted because it is assigned to users. |
| `422` | Invalid field, duplicate generated key/name, invalid scope, or permission escalation. |

Role create/update/delete actions are audited by the backend.
