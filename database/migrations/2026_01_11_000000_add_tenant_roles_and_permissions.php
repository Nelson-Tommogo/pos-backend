<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE users DROP CONSTRAINT IF EXISTS users_role_check;
ALTER TABLE users DROP CONSTRAINT IF EXISTS users_check;
ALTER TABLE users ADD CONSTRAINT users_platform_role_scope_check CHECK (
    role <> 'platform_admin' OR (shop_id IS NULL AND branch_id IS NULL)
);

CREATE TABLE roles (
    id bigserial PRIMARY KEY,
    shop_id bigint NOT NULL REFERENCES shops,
    role_key varchar(32) NOT NULL,
    name varchar(80) NOT NULL,
    scope varchar(12) NOT NULL CHECK (scope IN ('business', 'branch')),
    permissions jsonb NOT NULL DEFAULT '[]',
    is_system boolean NOT NULL DEFAULT false,
    created_by bigint REFERENCES users (id),
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (shop_id, id),
    UNIQUE (shop_id, role_key),
    UNIQUE (shop_id, name)
);
CREATE INDEX roles_shop_created_idx ON roles (shop_id, is_system, name);

INSERT INTO roles (shop_id, role_key, name, scope, permissions, is_system)
SELECT shop.id, role.role_key, role.name, role.scope, role.permissions::jsonb, true
FROM shops AS shop
CROSS JOIN (VALUES
    ('administrator', 'Shop administrator', 'business',
     '["sales.read","sales.read.all","sales.sync","sales.create","sales.cart.manage","sales.discount.approve","sales.price_override.approve","payments.process","payments.read","refunds.request","refunds.approve","receipts.read","products.read","products.cost.read","products.manage","tax_categories.manage","gift_cards.manage","inventory.read","inventory.manage","purchases.read","purchases.manage","suppliers.read","suppliers.manage","customers.read","customers.manage","expenses.read","expenses.manage","reports.read","shifts.read","shifts.manage","cash_movements.manage","registers.read","registers.manage","users.read","users.manage","roles.manage","settings.read","settings.manage","audit.read","shop.admin"]'),
    ('branch_manager', 'Branch manager', 'branch',
     '["sales.read","sales.read.all","sales.create","sales.cart.manage","sales.sync","payments.process","refunds.request","receipts.read","products.read","customers.read","customers.manage","inventory.read","shifts.read","shifts.manage","cash_movements.manage","registers.read","sales.discount.approve","sales.price_override.approve","refunds.approve","payments.read","products.cost.read","inventory.manage","gift_cards.manage","purchases.read","purchases.manage","suppliers.read","suppliers.manage","expenses.read","expenses.manage","reports.read","registers.manage","users.read","settings.read"]'),
    ('store_manager', 'Store manager', 'branch',
     '["sales.read","sales.read.all","sales.create","sales.cart.manage","sales.sync","payments.process","refunds.request","receipts.read","products.read","customers.read","customers.manage","inventory.read","shifts.read","shifts.manage","cash_movements.manage","registers.read","sales.discount.approve","sales.price_override.approve","refunds.approve","payments.read","products.cost.read","inventory.manage","gift_cards.manage","purchases.read","purchases.manage","suppliers.read","suppliers.manage","expenses.read","expenses.manage","reports.read","registers.manage","users.read","settings.read"]'),
    ('cashier', 'Cashier', 'branch',
     '["sales.read","sales.create","sales.cart.manage","sales.sync","payments.process","refunds.request","receipts.read","products.read","customers.read","customers.manage","inventory.read","shifts.read","shifts.manage","cash_movements.manage","registers.read"]'),
    ('teller', 'Teller', 'branch',
     '["sales.read","sales.create","sales.cart.manage","sales.sync","payments.process","refunds.request","receipts.read","products.read","customers.read","customers.manage","inventory.read","shifts.read","shifts.manage","cash_movements.manage","registers.read"]'),
    ('accountant', 'Accountant', 'branch',
     '["sales.read","sales.read.all","payments.read","products.read","products.cost.read","customers.read","expenses.read","reports.read","shifts.read","registers.read","purchases.read","suppliers.read"]'),
    ('stock_clerk', 'Stock clerk', 'branch',
     '["products.read","products.cost.read","inventory.read","inventory.manage","purchases.read","purchases.manage","suppliers.read","suppliers.manage"]')
) AS role(role_key, name, scope, permissions);

ALTER TABLE users ADD CONSTRAINT users_role_fk
    FOREIGN KEY (shop_id, role) REFERENCES roles (shop_id, role_key)
    ON UPDATE RESTRICT ON DELETE RESTRICT;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE users DROP CONSTRAINT IF EXISTS users_role_fk;
DROP TABLE roles;
ALTER TABLE users DROP CONSTRAINT IF EXISTS users_platform_role_scope_check;
ALTER TABLE users ADD CONSTRAINT users_role_check
    CHECK (role IN ('platform_admin','administrator','branch_manager','store_manager','cashier','teller','accountant','stock_clerk'));
ALTER TABLE users ADD CONSTRAINT users_check CHECK (
    (role = 'platform_admin' AND shop_id IS NULL AND branch_id IS NULL)
    OR (role = 'administrator' AND shop_id IS NOT NULL AND branch_id IS NULL)
    OR (role NOT IN ('platform_admin','administrator') AND shop_id IS NOT NULL AND branch_id IS NOT NULL)
);
SQL);
    }
};
