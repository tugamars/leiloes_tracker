<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE TABLE alerta_exemplo (
            alerta_id bigint NOT NULL REFERENCES alerta(id) ON DELETE CASCADE,
            referencia text NOT NULL,
            id_origem bigint,
            observado_em timestamptz NOT NULL,
            PRIMARY KEY (alerta_id, referencia)
        )');
    }

    public function down(): void
    {
        DB::statement('DROP TABLE alerta_exemplo');
    }
};
