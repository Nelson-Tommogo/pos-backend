<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
        ALTER TABLE users ADD CONSTRAINT users_shop_branch_id_unique UNIQUE (shop_id, branch_id, id);

        CREATE TABLE registers (
    id bigserial PRIMARY KEY,
    shop_id bigint NOT NULL REFERENCES shops,
    branch_id bigint NOT NULL,
    assigned_user_id bigint NOT NULL,
    name varchar(120) NOT NULL,
    active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (shop_id, id),
    UNIQUE (shop_id, branch_id, id),
    UNIQUE (shop_id, branch_id, name),
    FOREIGN KEY (shop_id, branch_id) REFERENCES branches (shop_id, id),
    FOREIGN KEY (shop_id, branch_id, assigned_user_id) REFERENCES users (shop_id, branch_id, id)
);
CREATE TABLE register_shifts (
    id bigserial PRIMARY KEY,
    shop_id bigint NOT NULL REFERENCES shops,
    branch_id bigint NOT NULL,
    register_id bigint NOT NULL,
    user_id bigint NOT NULL,
    open_idempotency_key uuid NOT NULL,
    close_idempotency_key uuid,
    close_request_hash char(64),
    opening_cash_minor bigint NOT NULL CHECK (opening_cash_minor >= 0),
    expected_cash_minor bigint,
    counted_cash_minor bigint,
    variance_cash_minor bigint,
    close_note varchar(255),
    opened_at timestamptz NOT NULL DEFAULT now(),
    closed_at timestamptz,
    UNIQUE (shop_id, id),
    UNIQUE (shop_id, branch_id, id),
    UNIQUE (shop_id, branch_id, id, user_id),
    UNIQUE (shop_id, open_idempotency_key),
    UNIQUE (shop_id, close_idempotency_key),
    FOREIGN KEY (shop_id, branch_id) REFERENCES branches (shop_id, id),
    FOREIGN KEY (shop_id, branch_id, register_id) REFERENCES registers (shop_id, branch_id, id),
    FOREIGN KEY (shop_id, user_id) REFERENCES users (shop_id, id),
    CHECK (
        (closed_at IS NULL AND expected_cash_minor IS NULL AND counted_cash_minor IS NULL AND variance_cash_minor IS NULL
            AND close_idempotency_key IS NULL AND close_request_hash IS NULL)
        OR
        (closed_at IS NOT NULL AND expected_cash_minor IS NOT NULL AND counted_cash_minor IS NOT NULL AND variance_cash_minor IS NOT NULL
            AND close_idempotency_key IS NOT NULL AND close_request_hash IS NOT NULL)
    )
);
CREATE UNIQUE INDEX register_shifts_one_open_per_register
    ON register_shifts (shop_id, register_id) WHERE closed_at IS NULL;

CREATE TABLE shift_cash_movements (
    id bigserial PRIMARY KEY,
    shop_id bigint NOT NULL REFERENCES shops,
    branch_id bigint NOT NULL,
    shift_id bigint NOT NULL,
    user_id bigint NOT NULL,
    direction varchar(12) NOT NULL CHECK (direction IN ('in', 'out')),
    reason varchar(24) NOT NULL CHECK (reason IN ('paid_in', 'payout', 'drop')),
    idempotency_key uuid NOT NULL,
    request_hash char(64) NOT NULL,
    amount_minor bigint NOT NULL CHECK (amount_minor > 0),
    note varchar(255) NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (shop_id, branch_id) REFERENCES branches (shop_id, id),
    FOREIGN KEY (shop_id, branch_id, shift_id, user_id) REFERENCES register_shifts (shop_id, branch_id, id, user_id),
    UNIQUE (shop_id, idempotency_key)
);
CREATE INDEX shift_cash_movements_shift_idx ON shift_cash_movements (shop_id, shift_id, id);

CREATE TABLE sale_returns (
    id bigserial PRIMARY KEY,
    shop_id bigint NOT NULL REFERENCES shops,
    branch_id bigint NOT NULL,
    sale_id bigint NOT NULL,
    user_id bigint NOT NULL,
    shift_id bigint NOT NULL,
    idempotency_key uuid NOT NULL,
    request_hash char(64) NOT NULL,
    subtotal_minor bigint NOT NULL CHECK (subtotal_minor >= 0),
    tax_minor bigint NOT NULL CHECK (tax_minor >= 0),
    total_minor bigint NOT NULL CHECK (total_minor = subtotal_minor + tax_minor),
    refund_method varchar(20) NOT NULL CHECK (refund_method IN ('cash', 'mpesa', 'card', 'bank_transfer', 'credit')),
    reference varchar(160),
    restocked boolean NOT NULL DEFAULT false,
    note varchar(255),
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (shop_id, id),
    UNIQUE (shop_id, branch_id, id),
    UNIQUE (shop_id, idempotency_key),
    FOREIGN KEY (shop_id, branch_id) REFERENCES branches (shop_id, id),
    FOREIGN KEY (shop_id, branch_id, sale_id) REFERENCES sales (shop_id, branch_id, id),
    FOREIGN KEY (shop_id, user_id) REFERENCES users (shop_id, id),
    FOREIGN KEY (shop_id, branch_id, shift_id, user_id) REFERENCES register_shifts (shop_id, branch_id, id, user_id)
);
CREATE INDEX sale_returns_sale_idx ON sale_returns (shop_id, sale_id, id);

CREATE TABLE sale_return_items (
    id bigserial PRIMARY KEY,
    shop_id bigint NOT NULL,
    branch_id bigint NOT NULL,
    return_id bigint NOT NULL,
    sale_id bigint NOT NULL,
    product_id bigint NOT NULL,
    quantity integer NOT NULL CHECK (quantity > 0),
    unit_price_minor bigint NOT NULL CHECK (unit_price_minor >= 0),
    unit_cost_minor bigint NOT NULL CHECK (unit_cost_minor >= 0),
    subtotal_minor bigint NOT NULL CHECK (subtotal_minor >= 0),
    tax_minor bigint NOT NULL CHECK (tax_minor >= 0),
    FOREIGN KEY (shop_id, branch_id, return_id) REFERENCES sale_returns (shop_id, branch_id, id),
    FOREIGN KEY (shop_id, branch_id, sale_id) REFERENCES sales (shop_id, branch_id, id),
    FOREIGN KEY (shop_id, product_id) REFERENCES products (shop_id, id),
    UNIQUE (shop_id, return_id, product_id)
);
CREATE INDEX sale_return_items_sale_product_idx ON sale_return_items (shop_id, sale_id, product_id);

ALTER TABLE sales ADD COLUMN shift_id bigint;
ALTER TABLE sales ADD CONSTRAINT sales_shift_fk FOREIGN KEY (shop_id, branch_id, shift_id, user_id) REFERENCES register_shifts (shop_id, branch_id, id, user_id);
ALTER TABLE payments ADD COLUMN shift_id bigint;
ALTER TABLE payments ADD CONSTRAINT payments_shift_fk FOREIGN KEY (shop_id, branch_id, shift_id, user_id) REFERENCES register_shifts (shop_id, branch_id, id, user_id);
CREATE INDEX payments_shift_tender_idx ON payments (shop_id, shift_id, method, kind);
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP INDEX payments_shift_tender_idx;
ALTER TABLE payments DROP CONSTRAINT payments_shift_fk, DROP COLUMN shift_id;
ALTER TABLE sales DROP CONSTRAINT sales_shift_fk, DROP COLUMN shift_id;
DROP TABLE sale_return_items, sale_returns, shift_cash_movements, register_shifts, registers;
ALTER TABLE users DROP CONSTRAINT users_shop_branch_id_unique;
SQL);
    }
};
