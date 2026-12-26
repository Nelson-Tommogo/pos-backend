<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE shop_settings (
    shop_id bigint PRIMARY KEY REFERENCES shops,
    supports_weighed_items boolean NOT NULL DEFAULT false,
    supports_variants boolean NOT NULL DEFAULT true,
    supports_modifiers boolean NOT NULL DEFAULT false,
    supports_batch_expiry boolean NOT NULL DEFAULT false,
    supports_table_orders boolean NOT NULL DEFAULT false,
    supports_recipe_deduction boolean NOT NULL DEFAULT false,
    requires_prescription boolean NOT NULL DEFAULT false,
    allow_negative_stock boolean NOT NULL DEFAULT false,
    tax_inclusive_pricing boolean NOT NULL DEFAULT false,
    refund_requires_manager boolean NOT NULL DEFAULT false,
    receipt_footer_text varchar(500),
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now()
);

INSERT INTO shop_settings (shop_id) SELECT id FROM shops;

CREATE TABLE tax_categories (
    id bigserial PRIMARY KEY,
    shop_id bigint NOT NULL REFERENCES shops,
    name varchar(120) NOT NULL,
    rate_bps integer NOT NULL CHECK (rate_bps BETWEEN 0 AND 10000),
    pricing_mode varchar(12) NOT NULL CHECK (pricing_mode IN ('inclusive', 'exclusive')),
    active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (shop_id, id),
    UNIQUE (shop_id, name)
);

ALTER TABLE products DROP CONSTRAINT IF EXISTS products_unit_check;
ALTER TABLE products ADD CONSTRAINT products_unit_check CHECK (unit IN ('piece', 'kg', 'm', 'litre'));
ALTER TABLE products ADD COLUMN is_weighed boolean NOT NULL DEFAULT false;
ALTER TABLE products ADD COLUMN track_stock boolean NOT NULL DEFAULT true;
ALTER TABLE products ADD COLUMN tax_category_id bigint;
ALTER TABLE products ADD COLUMN modifiers jsonb NOT NULL DEFAULT '[]';
ALTER TABLE products ADD COLUMN batch_number varchar(120);
ALTER TABLE products ADD COLUMN expiry_date date;
ALTER TABLE products ADD COLUMN requires_prescription boolean NOT NULL DEFAULT false;
ALTER TABLE products ADD CONSTRAINT products_tax_category_fk
    FOREIGN KEY (shop_id, tax_category_id) REFERENCES tax_categories (shop_id, id);
CREATE INDEX products_tax_category_idx ON products (shop_id, tax_category_id);

ALTER TABLE inventory DROP CONSTRAINT IF EXISTS inventory_quantity_check;
ALTER TABLE inventory DROP CONSTRAINT IF EXISTS inventory_reserved_quantity_check;
ALTER TABLE inventory ALTER COLUMN quantity TYPE numeric(14,3) USING quantity::numeric;
ALTER TABLE inventory ALTER COLUMN quantity SET DEFAULT 0;
ALTER TABLE inventory ALTER COLUMN reorder_level TYPE numeric(14,3) USING reorder_level::numeric;
ALTER TABLE inventory ALTER COLUMN reorder_level SET DEFAULT 0;
ALTER TABLE inventory ALTER COLUMN reserved_quantity TYPE numeric(14,3) USING reserved_quantity::numeric;
ALTER TABLE inventory ALTER COLUMN reserved_quantity SET DEFAULT 0;
ALTER TABLE inventory ADD CONSTRAINT inventory_reserved_quantity_check CHECK (reserved_quantity >= 0);

ALTER TABLE stock_movements ALTER COLUMN delta TYPE numeric(14,3) USING delta::numeric;
ALTER TABLE sale_return_items DROP CONSTRAINT IF EXISTS sale_return_items_quantity_check;
ALTER TABLE sale_return_items ALTER COLUMN quantity TYPE numeric(14,3) USING quantity::numeric;
ALTER TABLE sale_return_items ADD CONSTRAINT sale_return_items_quantity_check CHECK (quantity > 0);
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE stock_movements ALTER COLUMN delta TYPE integer USING round(delta)::integer;
ALTER TABLE sale_return_items DROP CONSTRAINT IF EXISTS sale_return_items_quantity_check;
ALTER TABLE sale_return_items ALTER COLUMN quantity TYPE integer USING round(quantity)::integer;
ALTER TABLE sale_return_items ADD CONSTRAINT sale_return_items_quantity_check CHECK (quantity > 0);
ALTER TABLE inventory DROP CONSTRAINT IF EXISTS inventory_quantity_check;
ALTER TABLE inventory DROP CONSTRAINT IF EXISTS inventory_reserved_quantity_check;
ALTER TABLE inventory ALTER COLUMN quantity TYPE integer USING round(quantity)::integer;
ALTER TABLE inventory ALTER COLUMN reorder_level TYPE integer USING round(reorder_level)::integer;
ALTER TABLE inventory ALTER COLUMN reserved_quantity TYPE integer USING round(reserved_quantity)::integer;
ALTER TABLE inventory ADD CONSTRAINT inventory_quantity_check CHECK (quantity >= 0) NOT VALID;
ALTER TABLE inventory ADD CONSTRAINT inventory_reserved_quantity_check CHECK (reserved_quantity >= 0) NOT VALID;
ALTER TABLE products DROP CONSTRAINT IF EXISTS products_tax_category_fk;
DROP INDEX IF EXISTS products_tax_category_idx;
ALTER TABLE products DROP COLUMN requires_prescription;
ALTER TABLE products DROP COLUMN expiry_date;
ALTER TABLE products DROP COLUMN batch_number;
ALTER TABLE products DROP COLUMN modifiers;
ALTER TABLE products DROP COLUMN tax_category_id;
ALTER TABLE products DROP COLUMN track_stock;
ALTER TABLE products DROP COLUMN is_weighed;
ALTER TABLE products DROP CONSTRAINT IF EXISTS products_unit_check;
ALTER TABLE products ADD CONSTRAINT products_unit_check CHECK (unit IN ('piece', 'kg'));
DROP TABLE tax_categories;
DROP TABLE shop_settings;
SQL);
    }
};
