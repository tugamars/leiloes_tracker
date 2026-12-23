<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exportacoes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('owner', 72);
            $table->string('formato', 10);
            $table->string('estado', 10)->default('pendente');
            $table->jsonb('filtros');
            $table->jsonb('manifesto')->nullable();
            $table->string('ficheiro')->nullable();
            $table->timestampsTz();
            $table->index(['owner', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exportacoes');
    }
};
