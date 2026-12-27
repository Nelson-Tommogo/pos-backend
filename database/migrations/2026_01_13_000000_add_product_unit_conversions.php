<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared("ALTER TABLE products ADD COLUMN unit_conversions jsonb NOT NULL DEFAULT '{}'::jsonb");
    }

    public function down(): void
    {
        DB::unprepared('ALTER TABLE products DROP COLUMN unit_conversions');
    }
};
