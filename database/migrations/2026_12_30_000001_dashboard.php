<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE evento ADD COLUMN data_publicacao timestamptz');
        DB::statement('CREATE INDEX evento_entrada ON evento (coalesce(data_publicacao, primeira_observacao))');
        DB::statement('CREATE TABLE zona_pesquisa (
            id bigserial PRIMARY KEY, user_id bigint NOT NULL REFERENCES users ON DELETE CASCADE,
            nome varchar(80) NOT NULL, geom geometry(Polygon,4326) NOT NULL CHECK (ST_IsValid(geom)),
            UNIQUE(user_id, nome)
        )');
    }

    public function down(): void
    {
        DB::statement('DROP TABLE zona_pesquisa');
        DB::statement('ALTER TABLE evento DROP COLUMN data_publicacao');
    }
};
