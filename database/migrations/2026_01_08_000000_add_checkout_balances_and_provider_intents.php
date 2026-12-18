<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE customers ADD COLUMN loyalty_points bigint NOT NULL DEFAULT 0;
ALTER TABLE inventory ADD COLUMN reserved_quantity integer NOT NULL DEFAULT 0
    CHECK (reserved_quantity >= 0 AND reserved_quantity <= quantity);
ALTER TABLE sales ADD COLUMN discount_minor bigint NOT NULL DEFAULT 0 CHECK (discount_minor >= 0);
ALTER TABLE sales ADD COLUMN loyalty_discount_minor bigint NOT NULL DEFAULT 0 CHECK (loyalty_discount_minor >= 0);
ALTER TABLE sales ADD COLUMN loyalty_points_earned bigint NOT NULL DEFAULT 0 CHECK (loyalty_points_earned >= 0);
ALTER TABLE sales ADD COLUMN loyalty_points_redeemed bigint NOT NULL DEFAULT 0 CHECK (loyalty_points_redeemed >= 0);
ALTER TABLE sales ADD CONSTRAINT sales_discounts_within_subtotal_check
    CHECK (discount_minor + loyalty_discount_minor <= subtotal_minor);
ALTER TABLE sales ADD CONSTRAINT sales_total_after_discounts_check
    CHECK (total_minor = subtotal_minor - discount_minor - loyalty_discount_minor + tax_minor);

ALTER TABLE payments DROP CONSTRAINT payments_method_check;
ALTER TABLE payments ADD CONSTRAINT payments_method_check
    CHECK (method IN ('cash','mpesa','card','bank_transfer','credit','gift_card'));

CREATE TABLE gift_cards (
    id bigserial PRIMARY KEY,
    shop_id bigint NOT NULL REFERENCES shops,
    code_hash char(64) NOT NULL,
    code_encrypted text NOT NULL,
    last_four char(4) NOT NULL,
    balance_minor bigint NOT NULL CHECK (balance_minor >= 0),
    created_by bigint NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (shop_id, id),
    UNIQUE (shop_id, code_hash),
    FOREIGN KEY (shop_id, created_by) REFERENCES users (shop_id, id)
);
ALTER TABLE payments ADD COLUMN gift_card_id bigint;
ALTER TABLE payments ADD CONSTRAINT payments_gift_card_fk
    FOREIGN KEY (shop_id, gift_card_id) REFERENCES gift_cards (shop_id, id);
ALTER TABLE payments ADD CONSTRAINT payments_gift_card_required_check
    CHECK ((method = 'gift_card') = (gift_card_id IS NOT NULL));
ALTER TABLE sale_returns ADD COLUMN gift_card_id bigint;
ALTER TABLE sale_returns ADD CONSTRAINT sale_returns_gift_card_fk
    FOREIGN KEY (shop_id, gift_card_id) REFERENCES gift_cards (shop_id, id);
ALTER TABLE sale_returns ADD CONSTRAINT sale_returns_gift_card_required_check
    CHECK ((refund_method = 'gift_card') = (gift_card_id IS NOT NULL));
ALTER TABLE sale_returns DROP CONSTRAINT sale_returns_refund_method_check;
ALTER TABLE sale_returns ADD CONSTRAINT sale_returns_refund_method_check
    CHECK (refund_method IN ('cash','mpesa','card','bank_transfer','credit','gift_card'));
CREATE TABLE gift_card_transactions (
    id bigserial PRIMARY KEY,
    shop_id bigint NOT NULL,
    gift_card_id bigint NOT NULL,
    sale_id bigint,
    return_id bigint,
    user_id bigint NOT NULL,
    kind varchar(12) NOT NULL CHECK (kind IN ('issue','redeem','return')),
    amount_minor bigint NOT NULL CHECK (amount_minor > 0),
    idempotency_key uuid,
    created_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (shop_id, gift_card_id) REFERENCES gift_cards (shop_id, id),
    FOREIGN KEY (shop_id, sale_id) REFERENCES sales (shop_id, id),
    FOREIGN KEY (shop_id, return_id) REFERENCES sale_returns (shop_id, id),
    FOREIGN KEY (shop_id, user_id) REFERENCES users (shop_id, id),
    UNIQUE (shop_id, idempotency_key),
    CHECK ((kind = 'issue') = (sale_id IS NULL)),
    CHECK ((kind = 'return') = (return_id IS NOT NULL))
);
CREATE TABLE loyalty_transactions (
    id bigserial PRIMARY KEY,
    shop_id bigint NOT NULL,
    customer_id bigint NOT NULL,
    sale_id bigint NOT NULL,
    return_id bigint,
    points bigint NOT NULL CHECK (points <> 0),
    created_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (shop_id, customer_id) REFERENCES customers (shop_id, id),
    FOREIGN KEY (shop_id, sale_id) REFERENCES sales (shop_id, id),
    FOREIGN KEY (shop_id, return_id) REFERENCES sale_returns (shop_id, id)
);
CREATE UNIQUE INDEX loyalty_sale_transaction_unique ON loyalty_transactions (shop_id, sale_id, customer_id, points) WHERE return_id IS NULL;
CREATE UNIQUE INDEX loyalty_return_transaction_unique ON loyalty_transactions (shop_id, return_id, customer_id, points) WHERE return_id IS NOT NULL;

CREATE TABLE payment_intents (
    id bigserial PRIMARY KEY,
    shop_id bigint NOT NULL,
    branch_id bigint NOT NULL,
    user_id bigint NOT NULL,
    idempotency_key uuid NOT NULL,
    request_hash char(64) NOT NULL,
    state varchar(12) NOT NULL CHECK (state IN ('starting','pending','review','failed','expired','settled')),
    amount_minor bigint NOT NULL CHECK (amount_minor > 0),
    phone varchar(12) NOT NULL,
    checkout_request_id varchar(120) UNIQUE,
    merchant_request_id varchar(120),
    provider_reference varchar(120),
    result_code varchar(24),
    checkout jsonb NOT NULL,
    reservation_released boolean NOT NULL DEFAULT false,
    checked_at timestamptz,
    expires_at timestamptz NOT NULL,
    sale_id bigint,
    created_at timestamptz NOT NULL DEFAULT now(),
    settled_at timestamptz,
    UNIQUE (shop_id, id),
    UNIQUE (shop_id, idempotency_key),
    FOREIGN KEY (shop_id, branch_id) REFERENCES branches (shop_id, id),
    FOREIGN KEY (shop_id, user_id) REFERENCES users (shop_id, id),
    FOREIGN KEY (shop_id, sale_id) REFERENCES sales (shop_id, id),
    CHECK ((state = 'settled') = (sale_id IS NOT NULL AND settled_at IS NOT NULL))
);
CREATE INDEX payment_intents_pending_idx ON payment_intents (checked_at, id) WHERE state IN ('pending','review');
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TABLE payment_intents, loyalty_transactions, gift_card_transactions;
ALTER TABLE sale_returns DROP CONSTRAINT sale_returns_refund_method_check, DROP CONSTRAINT sale_returns_gift_card_fk,
    DROP CONSTRAINT sale_returns_gift_card_required_check, DROP COLUMN gift_card_id;
ALTER TABLE payments DROP CONSTRAINT payments_gift_card_fk, DROP CONSTRAINT payments_gift_card_required_check, DROP COLUMN gift_card_id;
DROP TABLE gift_cards;
ALTER TABLE sale_returns ADD CONSTRAINT sale_returns_refund_method_check
    CHECK (refund_method IN ('cash','mpesa','card','bank_transfer','credit'));
ALTER TABLE payments DROP CONSTRAINT payments_method_check;
ALTER TABLE payments ADD CONSTRAINT payments_method_check
    CHECK (method IN ('cash','mpesa','card','bank_transfer','credit'));
ALTER TABLE sales DROP CONSTRAINT sales_discounts_within_subtotal_check, DROP CONSTRAINT sales_total_after_discounts_check;
ALTER TABLE sales DROP COLUMN loyalty_points_redeemed, DROP COLUMN loyalty_points_earned,
    DROP COLUMN loyalty_discount_minor, DROP COLUMN discount_minor;
ALTER TABLE inventory DROP COLUMN reserved_quantity;
ALTER TABLE customers DROP COLUMN loyalty_points;
SQL);
    }
};
