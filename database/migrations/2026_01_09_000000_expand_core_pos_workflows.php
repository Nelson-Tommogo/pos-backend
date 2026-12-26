<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE shops ADD COLUMN timezone varchar(64) NOT NULL DEFAULT 'Africa/Nairobi';

ALTER TABLE products ADD COLUMN tax_bps integer CHECK (tax_bps BETWEEN 0 AND 10000);
ALTER TABLE products ADD COLUMN tax_inclusive boolean NOT NULL DEFAULT false;
ALTER TABLE products ADD COLUMN unit varchar(16) NOT NULL DEFAULT 'piece' CHECK (unit IN ('piece', 'kg'));
ALTER TABLE products ADD COLUMN variants jsonb NOT NULL DEFAULT '[]';
ALTER TABLE products ADD COLUMN active boolean NOT NULL DEFAULT true;
ALTER TABLE products ADD COLUMN low_stock_threshold integer NOT NULL DEFAULT 0 CHECK (low_stock_threshold >= 0);
CREATE INDEX products_name_prefix_idx ON products (lower(name) text_pattern_ops);
CREATE INDEX products_sku_prefix_idx ON products (lower(sku) text_pattern_ops);

ALTER TABLE sales ADD COLUMN receipt_number varchar(48);
ALTER TABLE sales ADD COLUMN register_id bigint;
ALTER TABLE sales ADD COLUMN device_id varchar(120);
ALTER TABLE sales ADD COLUMN sync_status varchar(12) NOT NULL DEFAULT 'synced'
    CHECK (sync_status IN ('synced', 'pending', 'conflict'));
ALTER TABLE sales ADD COLUMN finalized_at timestamptz NOT NULL DEFAULT now();
ALTER TABLE sales ADD CONSTRAINT sales_register_fk
    FOREIGN KEY (shop_id, branch_id, register_id) REFERENCES registers (shop_id, branch_id, id);
CREATE UNIQUE INDEX sales_receipt_number_unique
    ON sales (shop_id, branch_id, receipt_number) WHERE receipt_number IS NOT NULL;

CREATE TABLE receipt_counters (
    shop_id bigint NOT NULL REFERENCES shops,
    branch_id bigint NOT NULL,
    receipt_date date NOT NULL,
    next_number bigint NOT NULL CHECK (next_number > 0),
    PRIMARY KEY (shop_id, branch_id, receipt_date),
    FOREIGN KEY (shop_id, branch_id) REFERENCES branches (shop_id, id)
);

CREATE TABLE sale_carts (
    id bigserial PRIMARY KEY,
    shop_id bigint NOT NULL REFERENCES shops,
    branch_id bigint NOT NULL,
    register_id bigint,
    device_id varchar(120),
    user_id bigint NOT NULL,
    client_uuid uuid NOT NULL,
    request_hash char(64) NOT NULL,
    state varchar(12) NOT NULL DEFAULT 'draft' CHECK (state IN ('draft', 'completed', 'conflict')),
    items jsonb NOT NULL DEFAULT '[]',
    discount_minor bigint NOT NULL DEFAULT 0 CHECK (discount_minor >= 0),
    approved_prices jsonb NOT NULL DEFAULT '{}',
    price_approved_by bigint,
    price_approved_at timestamptz,
    completion_key uuid,
    completion_hash char(64),
    sale_id bigint,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (shop_id, id),
    UNIQUE (shop_id, client_uuid),
    UNIQUE (shop_id, sale_id),
    FOREIGN KEY (shop_id, branch_id) REFERENCES branches (shop_id, id),
    FOREIGN KEY (shop_id, branch_id, register_id) REFERENCES registers (shop_id, branch_id, id),
    FOREIGN KEY (shop_id, user_id) REFERENCES users (shop_id, id),
    FOREIGN KEY (shop_id, price_approved_by) REFERENCES users (shop_id, id),
    FOREIGN KEY (shop_id, branch_id, sale_id) REFERENCES sales (shop_id, branch_id, id),
    CHECK ((state = 'completed') = (sale_id IS NOT NULL AND completion_key IS NOT NULL AND completion_hash IS NOT NULL)),
    CHECK ((price_approved_by IS NULL) = (price_approved_at IS NULL))
);
CREATE INDEX sale_carts_open_user_idx ON sale_carts (shop_id, user_id, updated_at) WHERE state = 'draft';

CREATE UNIQUE INDEX register_shifts_one_open_per_cashier
    ON register_shifts (shop_id, user_id) WHERE closed_at IS NULL;

ALTER TABLE payments ADD COLUMN status varchar(12) NOT NULL DEFAULT 'confirmed'
    CHECK (status IN ('pending', 'confirmed', 'refunded', 'failed'));
ALTER TABLE payments ADD COLUMN amount_tendered_minor bigint;
ALTER TABLE payments ADD COLUMN change_minor bigint NOT NULL DEFAULT 0 CHECK (change_minor >= 0);
ALTER TABLE payments ADD COLUMN confirmed_at timestamptz;
ALTER TABLE payments ADD COLUMN refunded_minor bigint NOT NULL DEFAULT 0
    CHECK (refunded_minor >= 0 AND refunded_minor <= amount_minor);
ALTER TABLE payments ADD CONSTRAINT payments_tendered_amount_check
    CHECK (amount_tendered_minor IS NULL OR amount_tendered_minor >= amount_minor);
UPDATE payments SET confirmed_at = created_at WHERE status = 'confirmed';
ALTER TABLE payments ADD CONSTRAINT payments_confirmation_timestamp_check
    CHECK (status NOT IN ('confirmed', 'refunded') OR confirmed_at IS NOT NULL);
ALTER TABLE payments ADD CONSTRAINT payments_shop_id_unique UNIQUE (shop_id, id);

ALTER TABLE sale_returns ADD COLUMN payment_id bigint;
ALTER TABLE sale_returns ADD CONSTRAINT sale_returns_payment_fk
    FOREIGN KEY (shop_id, payment_id) REFERENCES payments (shop_id, id);

CREATE TABLE sale_payment_requests (
    id bigserial PRIMARY KEY,
    shop_id bigint NOT NULL REFERENCES shops,
    sale_id bigint NOT NULL,
    payment_id bigint NOT NULL,
    user_id bigint NOT NULL,
    idempotency_key uuid NOT NULL,
    request_hash char(64) NOT NULL,
    confirmation_key uuid,
    confirmation_hash char(64),
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (shop_id, idempotency_key),
    UNIQUE (shop_id, confirmation_key),
    FOREIGN KEY (shop_id, sale_id) REFERENCES sales (shop_id, id),
    FOREIGN KEY (shop_id, payment_id) REFERENCES payments (shop_id, id),
    FOREIGN KEY (shop_id, user_id) REFERENCES users (shop_id, id),
    CHECK ((confirmation_key IS NULL) = (confirmation_hash IS NULL))
);

CREATE TABLE sale_payment_refund_requests (
    id bigserial PRIMARY KEY,
    shop_id bigint NOT NULL REFERENCES shops,
    sale_id bigint NOT NULL,
    payment_id bigint NOT NULL,
    return_id bigint NOT NULL,
    user_id bigint NOT NULL,
    idempotency_key uuid NOT NULL,
    request_hash char(64) NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (shop_id, idempotency_key),
    UNIQUE (shop_id, return_id),
    FOREIGN KEY (shop_id, sale_id) REFERENCES sales (shop_id, id),
    FOREIGN KEY (shop_id, payment_id) REFERENCES payments (shop_id, id),
    FOREIGN KEY (shop_id, return_id) REFERENCES sale_returns (shop_id, id),
    FOREIGN KEY (shop_id, user_id) REFERENCES users (shop_id, id)
);

CREATE TABLE offline_sale_syncs (
    id bigserial PRIMARY KEY,
    shop_id bigint NOT NULL REFERENCES shops,
    client_uuid uuid NOT NULL,
    user_id bigint NOT NULL,
    branch_id bigint NOT NULL,
    request_hash char(64) NOT NULL,
    sync_status varchar(12) NOT NULL CHECK (sync_status IN ('synced', 'conflict')),
    sale_id bigint,
    response jsonb,
    errors jsonb,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (shop_id, client_uuid),
    FOREIGN KEY (shop_id, user_id) REFERENCES users (shop_id, id),
    FOREIGN KEY (shop_id, sale_id) REFERENCES sales (shop_id, id),
    CHECK (
        (sync_status = 'synced' AND sale_id IS NOT NULL AND response IS NOT NULL AND errors IS NULL)
        OR
        (sync_status = 'conflict' AND sale_id IS NULL AND response IS NULL AND errors IS NOT NULL)
    )
);
CREATE INDEX offline_sale_syncs_user_idx ON offline_sale_syncs (shop_id, user_id, updated_at);

UPDATE sales AS sale
SET receipt_number = numbered.receipt_number
FROM (
    SELECT id, branch_id,
        to_char(created_at AT TIME ZONE 'Africa/Nairobi', 'YYYYMMDD') || '-' ||
        lpad(row_number() OVER (
            PARTITION BY shop_id, branch_id, (created_at AT TIME ZONE 'Africa/Nairobi')::date
            ORDER BY id
        )::text, 6, '0') AS receipt_number
    FROM sales
) AS numbered
WHERE numbered.id = sale.id;
ALTER TABLE sales ALTER COLUMN receipt_number SET NOT NULL;

INSERT INTO receipt_counters (shop_id, branch_id, receipt_date, next_number)
SELECT shop_id, branch_id, (created_at AT TIME ZONE 'Africa/Nairobi')::date, count(*) + 1
FROM sales
GROUP BY shop_id, branch_id, (created_at AT TIME ZONE 'Africa/Nairobi')::date;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TABLE sale_payment_requests;
DROP TABLE sale_payment_refund_requests;
DROP TABLE offline_sale_syncs;
ALTER TABLE sale_returns DROP CONSTRAINT sale_returns_payment_fk, DROP COLUMN payment_id;
ALTER TABLE payments DROP CONSTRAINT payments_shop_id_unique, DROP CONSTRAINT payments_tendered_amount_check,
    DROP CONSTRAINT payments_confirmation_timestamp_check,
    DROP COLUMN refunded_minor, DROP COLUMN confirmed_at, DROP COLUMN change_minor, DROP COLUMN amount_tendered_minor,
    DROP COLUMN status;
DROP INDEX register_shifts_one_open_per_cashier;
DROP TABLE sale_carts, receipt_counters;
DROP INDEX sales_receipt_number_unique;
ALTER TABLE sales DROP CONSTRAINT sales_register_fk, DROP COLUMN finalized_at, DROP COLUMN sync_status,
    DROP COLUMN device_id, DROP COLUMN register_id, DROP COLUMN receipt_number;
DROP INDEX products_sku_prefix_idx;
DROP INDEX products_name_prefix_idx;
ALTER TABLE products DROP COLUMN low_stock_threshold, DROP COLUMN active, DROP COLUMN variants,
    DROP COLUMN unit, DROP COLUMN tax_inclusive, DROP COLUMN tax_bps;
ALTER TABLE shops DROP COLUMN timezone;
SQL);
    }
};
