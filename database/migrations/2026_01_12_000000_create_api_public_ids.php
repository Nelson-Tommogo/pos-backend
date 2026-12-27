<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE api_public_ids (
    entity_type varchar(64) NOT NULL,
    entity_id bigint NOT NULL,
    public_id varchar(24) NOT NULL UNIQUE,
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (entity_type, entity_id)
);
SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE api_public_ids');
    }
};
