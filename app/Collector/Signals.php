<?php

namespace App\Collector;

use Illuminate\Support\Facades\DB;

final class Signals
{
    public function raise(string $type, string $key, string $detail, ?string $reference = null, ?int $sourceId = null): void
    {
        DB::transaction(function () use ($type, $key, $detail, $reference, $sourceId): void {
            $alert = DB::selectOne(
                'INSERT INTO alerta (tipo, chave, detalhe, ocorrencias, primeira_ocorrencia, ultima_ocorrencia)
             VALUES (?, ?, ?, 1, now(), now())
             ON CONFLICT (tipo, chave) DO UPDATE SET
               ocorrencias = alerta.ocorrencias + 1, ultima_ocorrencia = now(),
               detalhe = EXCLUDED.detalhe, resolvido_em = NULL
             RETURNING id',
                [$type, $key, $detail],
            );
            if ($reference === null || ! preg_match('/^(LO|NP)[0-9]{1,30}$/D', $reference)) {
                return;
            }
            DB::statement('INSERT INTO alerta_exemplo (alerta_id, referencia, id_origem, observado_em)
                VALUES (?, ?, ?, clock_timestamp())
                ON CONFLICT (alerta_id, referencia) DO UPDATE SET
                    id_origem = COALESCE(EXCLUDED.id_origem, alerta_exemplo.id_origem), observado_em = EXCLUDED.observado_em',
                [$alert->id, $reference, $sourceId]);
            DB::statement('DELETE FROM alerta_exemplo WHERE alerta_id = ? AND referencia IN
                (SELECT referencia FROM alerta_exemplo WHERE alerta_id = ? ORDER BY observado_em DESC, referencia DESC OFFSET 10)',
                [$alert->id, $alert->id]);
        });
    }
}
