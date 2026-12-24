<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE varrimento ADD COLUMN ultimo_offset integer');
        DB::statement("ALTER TABLE versao ADD COLUMN origem text NOT NULL DEFAULT 'detalhe'");
        DB::statement('ALTER TABLE evento ADD COLUMN primeira_ficha_completa timestamptz');
        DB::statement('CREATE INDEX lance_evento_valor ON lance (evento_id, valor)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX lance_evento_valor');
        DB::statement('ALTER TABLE versao DROP COLUMN origem');
        DB::statement('ALTER TABLE evento DROP COLUMN primeira_ficha_completa');
        DB::statement('ALTER TABLE varrimento DROP COLUMN ultimo_offset');
    }
};
