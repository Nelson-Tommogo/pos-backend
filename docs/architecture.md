# Northstar POS architecture

## Product and operating assumptions

Northstar is a multi-tenant, **online-first retail POS**. A shop can operate multiple branches, registers, and shifts. Nuxt provides register and back-office interfaces; Laravel exposes the versioned API; PostgreSQL is the authoritative business ledger. The current deployment target is a VPS, not a distributed cloud platform.

The register requires a working connection to the API and PostgreSQL for checkout. It is not an offline POS: a browser cache or queued request must never be treated as a completed sale. If offline checkout becomes a product requirement, design and test a separate device-local journal, unique device operation IDs, stock/payment limits, replay ordering, and conflict resolution before enabling it.

Use a **modular monolith** first. Sales, tenders, returns, inventory, customer credit, and shifts need shared PostgreSQL transactions. Keep modules separated by domain contracts and ownership, but do not split them into independently deployed services until measured scale or team boundaries justify the cost.

## System context and deployment

```mermaid
flowchart LR
    U[Cashiers and managers] -->|HTTPS| RP[Reverse proxy and TLS]
    RP --> WEB[Nuxt register and back office]
    WEB -->|Versioned JSON API| API[Laravel modular monolith]
    API --> PG[(PostgreSQL: business ledger)]
    API --> CACHE[Shared cache and rate limits]
    API --> Q[(Durable queue and outbox)]
    WORKER[Queue workers and scheduler] --> Q
    WORKER --> EXT[Daraja, SMTP, fiscal provider]
    EXT -->|Authenticated callbacks| RP
    RP --> API
    PG --> BACKUP[Encrypted off-site backups]
    API --> OBS[Logs, metrics, alerts]
    WORKER --> OBS
    PG --> OBS
```

The reverse proxy terminates HTTPS and forwards only to the application. Do not expose PostgreSQL, queue administration, or debug endpoints publicly. For a single VPS, run the web process, queue worker, and scheduler under a process supervisor; keep PostgreSQL data and backups outside the application release directory. Store credentials outside source control and restrict access to deployment and backup credentials.

For more than one web or worker process, use shared cache/rate-limit storage and a durable shared queue. PostgreSQL may remain the source of truth; size database connections across web, workers, scheduler, and administration tools, and introduce PgBouncer only after connection behavior is measured. A single VPS remains a single failure domain: document recovery objectives, monitor disk and database health, and rehearse restoring to a separate host before claiming high availability.

## Domain boundaries and ownership

| Domain | Current foundation | Modern POS target and invariants |
| --- | --- | --- |
| Identity and tenancy | Platform and shop administrators, branch roles, Sanctum tokens, password setup/reset, tenant-scoped queries and append-only business audit | Least-privilege permission matrix, register/device revocation, branch membership if staff work at multiple branches, retention controls, and security-event monitoring separate from business audit. |
| Catalog, tax, and pricing | Shop products, SKU/barcode, category/variant, unit price/cost, shop currency and tax setting | Relational product/variant/unit records, effective-dated tax and price rules, controlled price overrides, discounts/promotions, and immutable checkout snapshots. A posted receipt must not change when the catalog changes. |
| Register and shift | Named branch registers, assigned operator, one open shift per register, opening float, cash movements and closeout variance | Controlled register lifecycle, suspended carts, receipt sequencing, supervisor approval for material exceptions, and closeout of cash expected versus counted. Every till movement has an operator, reason, timestamp, and shift. |
| Sales and returns | Atomic checkout, idempotency, single or split recorded tenders, receipt snapshots, quantity-capped returns and explicit refund records | Explicit draft/posted/void/returned lifecycle, relational immutable sale lines, discounts and tax allocations, linked credit notes, cumulative return caps, and compensation instead of editing posted financial facts. |
| Inventory and purchasing | Branch balances, stock movements, transfers, full purchase-order receiving | Stock counts with approval, partial receipts, supplier returns, in-transit transfer states, reservation policy for asynchronous tenders, cost layers/valuation policy, and reconciliation of balances to the movement ledger. |
| Payments and receivables | Recorded tender rows, manual payments, credit limits and repayments; subscription Daraja integration is separate | Separate retail payment attempts from posted tenders. Provider state machine, signed/deduplicated webhook inbox, timeout reconciliation, refunds/reversals, settlement matching, receivable allocation/aging, and accounting exports. A recorded M-Pesa/card tender is not proof of provider settlement. |
| Customer and supplier | Shop-scoped directories and sale-time customer snapshot | Consent and retention policy, customer statements, supplier terms, and payable/receivable allocations when the supporting invoice ledgers exist. |
| Fiscal documents | Browser-printable receipt data and branding | Provider-neutral fiscal invoice/credit-note adapter, durable submission state, idempotent retries, provider IDs, exception review and audit. Validate current KRA eTIMS obligations and the provider certification path before production integration. [KRA eTIMS](https://www.kra.go.ke/online-services/etims) |
| Reporting | Date/branch sales and tenders, cashier totals, product ranking, returns, expenses, credit flows and current stock | Reconciled net sales, tax, refunds, tender and settlement variance, stock valuation, aged receivables, comparison periods, exports, and clear freshness/source definitions. |
| Register devices | Browser camera scanning, browser printing, online API writes | Pair/revoke devices, printer health/configuration, and optional local print bridge. Device identity is separate from staff identity. Offline operation remains out of scope until designed explicitly. |

## Application modules

Keep the Laravel application in one deployable unit, with explicit ownership:

- **Identity and access:** accounts, tokens, tenant/branch authorization, permission checks.
- **Catalog and configuration:** products, units, prices, taxes, customers, suppliers, receipt settings.
- **Register:** registers, shifts, cash movements, suspended sales, receipt numbering.
- **Sales:** checkout orchestration and immutable receipt facts; coordinates inventory, tender allocation, and receivables in a single transaction for synchronous tenders.
- **Inventory and procurement:** balances are projections of stock movements; purchasing and transfers post movements through domain operations, not direct quantity edits.
- **Finance:** tenders, payment attempts, refunds, customer receivables, expenses, settlements and exports.
- **Integrations:** Daraja, email, fiscal providers, callback inbox, outbox dispatch and reconciliation.
- **Reporting and audit:** read models with explicit accounting definitions, business audit records, and operational telemetry.

Controllers validate and authorize at the boundary, then call domain services. Avoid embedding money, tax, stock, or payment state transitions in controllers. Keep provider clients behind interfaces and never make an external HTTP call while holding a database transaction or row lock.

## Transactional invariants and data model

1. **Tenant boundaries:** derive shop and branch scope from the authenticated actor and authorized register. Apply tenant scope to every read and write. Use composite foreign keys for tenant/branch relationships where applicable. A route identifier is never proof of access.
2. **Posted facts are immutable:** retain sale, return, tender, stock, and audit history. Correct mistakes with linked voids, refunds, credit notes, or adjustment movements containing actor, reason, and timestamp.
3. **Money and time:** store amounts as integer minor units with currency on the financial fact. Use decimal-free arithmetic and tested tax/discount allocation rules. Persist UTC instants; store each branch's IANA business timezone and use explicit half-open business-day boundaries for reports and shifts.
4. **Checkout atomicity:** validate the request and price snapshot, lock inventory rows in stable product order, verify stock, post sale lines/tenders/movements/credit effects, and record audit/outbox facts in one PostgreSQL transaction. Return the committed sale only after commit. Enforce idempotency with a unique key scoped to tenant and operation; identical retries return the original result, changed payloads conflict.
5. **Stock integrity:** movements are the ledger; quantity balances are transactionally maintained projections. Prevent negative stock unless a shop policy explicitly permits it. Reconcile balances from movements and keep purchase cost separate from sale-time cost.
6. **Returns:** lock the original sale before checking cumulative returned quantities. Calculate line-level price and tax from the immutable original facts. Record refund disposition separately from provider execution. Restock only when explicitly accepted as sellable; capture returned cost for margin correction.
7. **Shift integrity:** serialize shift open/close and cash operations against the shift row. Expected cash equals opening float plus cash receipts and paid-ins less cash refunds, payouts and drops. Do not count electronic tenders as till cash. A closed shift cannot accept more operations; variance must be stored and reviewable.
8. **Asynchronous tenders:** first persist a payment attempt and idempotency key, then call the provider outside the transaction. Only a verified provider result can transition an attempt and finalize an asynchronous sale/reservation. Deduplicate callbacks by provider event/reference, authenticate them, tolerate duplicates/out-of-order delivery, and reconcile ambiguous timeouts before retrying or releasing stock.
9. **Concurrency:** acquire locks in a documented order (shop or operation key, sale/shift, customer, then sorted inventory rows) and use bounded retries only for retryable database concurrency failures. Return explicit conflicts for stale state or reused keys with changed payloads.

Prefer relational sale and return line tables for core quantities and monetary facts; JSON is appropriate for bounded, immutable presentation snapshots or provider payloads after secret/PII filtering. Do not make JSON snapshots the only source for frequently queried accounting dimensions. Migrate existing receipt snapshots additively, verify every backfilled amount against the original, then switch reads/writes before retiring the legacy representation.

## Provider and background-work contract

Keep retail tenders separate from subscription billing. Subscription M-Pesa prompts do not constitute retail payment processing. For each provider integration, define the state machine, authentication/signature scheme, idempotency key scope, provider reference uniqueness, timeout policy, callback inbox, reconciliation job, refund behavior, and operator exception workflow before enabling live money movement.

Write an outbox event in the same PostgreSQL transaction as the business change. Workers claim durable work, retry with bounded exponential backoff, and expose terminal failures for review. Consumers must be idempotent. Laravel after-commit dispatch can wake a worker, but a database outbox is the recovery mechanism if dispatch or the VPS fails after commit. Do not promise exactly-once delivery; design for at-least-once delivery with deduplication.

## Security, audit, and privacy

- Require HTTPS, secure proxy headers, strict production configuration, and narrowly allowed frontend origins. Keep debug and exception details disabled in production.
- Use least-privilege PostgreSQL roles: separate migration/schema ownership from runtime access. Restrict network access and apply connection, statement, and idle-transaction limits.
- Enforce authorization server-side on each resource and mutation; rate-limit authentication, callbacks, imports, and expensive reports. Use shared limiter/cache storage in multi-process or multi-host deployments.
- Keep secrets, bearer tokens, passwords, full card data, and raw provider credentials out of logs, audit metadata, and backups shared outside the operator boundary. Apply least-privilege access, encryption in transit/at rest where supported, retention, and restore-access controls to PII and backups.
- Commit business audit events with the mutation, recording actor, role, subject, branch, action, and minimal safe details. Audit is not a substitute for application/security logs, metrics, alerts, or PostgreSQL logs. Restrict audit-table ownership so the runtime role cannot alter its append-only controls.

## Operations and service objectives

Before live trading, define acceptable recovery point/time objectives with the shop owner. At minimum:

- Schedule encrypted PostgreSQL backups off the VPS, retain multiple recovery points, and rehearse point-in-time or full restore to a separate instance.
- Supervise and restart web, queue, and scheduler processes. Deploy migrations as a controlled release step; check readiness after deployment and restart long-lived workers.
- Monitor API latency/error rate, checkout conflicts/failures, PostgreSQL connections/locks/disk/replication if present, queue age/failures, backup age, and provider/fiscal reconciliation exceptions. Alert a human on actionable failures.
- Keep an authenticated liveness endpoint and a readiness check that verifies required dependencies without leaking credentials or database details.
- Document incident response for payment ambiguity, missing receipts, stock mismatch, failed fiscal submission, lost VPS, compromised credentials, and restore/failover.
- Load-test representative branch and shop reports before adding projections. If a single PostgreSQL primary becomes the bottleneck, use measurements to choose indexes, query changes, connection pooling, read replicas, or asynchronous projections.

## Analytics contract

`GET /api/v1/analytics`, `/reports`, and `/dashboard` currently share one finance-authorized response. Maintain explicit definitions:

| Metric | Definition |
| --- | --- |
| Gross sales | Posted sale totals including tax, before returns. |
| Returns | Posted return totals, tax, quantities, and refund method in the return's business period. |
| Net sales | Gross sales less posted returns; do not silently net provider settlement timing into sales. |
| Gross profit estimate | Pre-tax sales less sale-time cost, adjusted for returned pre-tax value and cost only for explicitly restocked items. |
| Tender mix | Posted sale tender allocations by method. Credit tender is a receivable, not cash collected. |
| Till cash | Shift opening float plus cash tender/repayment receipts and paid-ins less cash refunds, payouts, and drops. |
| Provider settlement | Reconciled provider/bank settlement facts and fees, reported separately from tender totals. |
| Current stock | Current branch balance and low-stock threshold, independent of the report's sales period. |

Reports must state currency, timezone, inclusive/exclusive boundaries, filters, and whether values are source-ledger totals or asynchronously refreshed projections. Reconcile report totals to posted sales, returns, tender, expense, and stock records. Add indexes or projections only after measuring representative workloads and publishing a freshness watermark.

## Inventory alerts, reporting, and product media

Inventory changes compare the locked pre-change balance and reorder level with the committed result. A transition from above to at/below threshold queues one notification; replenishment above threshold rearms the next crossing. The alert is delivered to shop administrators and stock-authorized users assigned to the affected branch, not to users who only have sales or finance access. Do not send repeatedly while a balance remains low.

The scheduler queues one daily report per eligible user and business date. Delivery records make scheduler retries idempotent. Administrators receive shop-wide data; branch users receive only their branch. Stock clerks receive inventory remaining, low-stock details, and purchase activity; accountants receive sales and purchase activity, and managers receive all sections. Queue workers deliver the reports asynchronously, so delivery is not a substitute for checking queue age and failures.

Product images are validated JPEG, PNG, or WebP files up to 5 MB and stored under shop/product-specific paths on the VPS public disk. Database records retain only the storage path; API responses expose a URL. Require the public storage symlink and include both PostgreSQL and `storage/app/public` in backup/restore drills. Keep uploads role-gated and tenant-scoped, and use managed object storage only when a future multi-host deployment requires shared media.

## Delivery order

1. Complete testable register, split-tender, return, inventory, and authorization invariants; run PostgreSQL integration and concurrency tests.
2. Replace JSON-only line accounting with relational sale/return lines through a verified additive migration; add receipt numbering, discounts, supervisor approvals, and voids.
3. Add asynchronous retail payment attempts, authenticated callback inbox, settlement matching, and provider refunds. Keep all provider work sandboxed until failure/retry/reconciliation cases pass.
4. Add stock counts, partial purchasing/receiving, supplier returns, inventory valuation, receivable allocations/aging, and reconciled report dimensions.
5. Wire Nuxt register and back-office workflows to the API, use stable idempotency keys, verify physical receipt printing, and run accessibility/device testing.
6. Harden and rehearse VPS release, queue supervision, secret handling, backup/restore, monitoring, and incident response. Enable fiscal integration only after provider and regulatory requirements are confirmed.
