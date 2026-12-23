<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(file_get_contents(database_path('sql/archive.sql')));
        DB::unprepared(file_get_contents(database_path('sql/analytics.sql')));
    }

    public function down(): void
    {
        DB::unprepared('DROP SCHEMA leiloes CASCADE');
    }
};
