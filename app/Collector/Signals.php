<?php

namespace App\Collector;

use Illuminate\Support\Facades\DB;

final class Signals
{
    public function raise(string $type, string $key, string $detail): void
    {
        DB::statement(
            'INSERT INTO alerta (tipo, chave, detalhe, ocorrencias, primeira_ocorrencia, ultima_ocorrencia)
             VALUES (?, ?, ?, 1, now(), now())
             ON CONFLICT (tipo, chave) DO UPDATE SET
               ocorrencias = alerta.ocorrencias + 1, ultima_ocorrencia = now(),
               detalhe = EXCLUDED.detalhe, resolvido_em = NULL',
            [$type, $key, $detail],
        );
    }
}
