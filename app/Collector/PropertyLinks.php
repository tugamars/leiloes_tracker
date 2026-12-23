<?php

namespace App\Collector;

use Illuminate\Support\Facades\DB;

final class PropertyLinks
{
    public function connect(int $eventId): void
    {
        DB::select("SELECT pg_advisory_xact_lock(hashtext('leiloes:ligacoes'))");
        $event = DB::table('evento')->find($eventId);
        if ($event->imovel_id !== null || $event->ligacao_manual || ! $event->tem_ficha_completa || (int) $event->tipo_id !== 1) {
            return;
        }

        [$candidates, $method, $confidence] = $this->matches($eventId);
        if (count($candidates) === 1 && $confidence >= 0.80) {
            DB::table('evento')->where('id', $eventId)->whereNull('imovel_id')->update(['imovel_id' => $candidates[0]]);
            DB::table('imovel')->where('id', $candidates[0])->where('metodo_ligacao', 'ficha_individual')
                ->update(['metodo_ligacao' => $method, 'confianca' => $confidence]);

            return;
        }

        $id = DB::table('imovel')->insertGetId([
            'dicofre' => $event->dicofre, 'geom' => $event->geom, 'metodo_ligacao' => 'ficha_individual',
        ]);
        DB::table('evento')->where('id', $eventId)->whereNull('imovel_id')->update(['imovel_id' => $id]);
        foreach ($candidates as $candidate) {
            DB::table('ligacao_candidata')->insertOrIgnore(['evento_id' => $eventId, 'imovel_id' => $candidate,
                'metodo' => $method, 'confianca' => $confidence, 'estado' => 'pendente']);
        }
    }

    private function matches(int $event): array
    {
        $lote = DB::table('atributo')->where('evento_id', $event)->where('chave', 'lote')->exists();
        if ($lote) {
            return [[], 'individual', 0];
        }
        $rules = [
            ['artigo_matricial', 0.95, "SELECT DISTINCT e.imovel_id FROM registo_predial r
              JOIN artigo_matricial a ON a.registo_predial_id = r.id
              JOIN artigo_matricial b ON b.dicofre = a.dicofre AND b.numero = a.numero
                 AND b.fracao IS NOT DISTINCT FROM a.fracao AND b.tipo IS NOT DISTINCT FROM a.tipo
              JOIN registo_predial s ON s.id = b.registo_predial_id
              JOIN evento e ON e.id = s.evento_id WHERE r.evento_id = ? AND e.id <> r.evento_id AND e.imovel_id IS NOT NULL
                 AND NOT EXISTS (SELECT 1 FROM atributo t WHERE t.evento_id=e.id AND t.chave='lote')"],
            ['registo_predial', 0.90, "SELECT DISTINCT e.imovel_id FROM registo_predial r
              JOIN registo_predial s ON s.dicofre = r.dicofre AND s.numero = r.numero AND s.fracao IS NOT DISTINCT FROM r.fracao
              JOIN evento e ON e.id = s.evento_id WHERE r.evento_id = ? AND e.id <> r.evento_id AND e.imovel_id IS NOT NULL
                 AND NOT EXISTS (SELECT 1 FROM atributo t WHERE t.evento_id=e.id AND t.chave='lote')"],
            ['processo', 0.75, 'SELECT DISTINCT e.imovel_id FROM evento r
              JOIN evento e ON e.processo_hmac = r.processo_hmac AND e.tipologia_id = r.tipologia_id
                 AND r.area_privativa > 0 AND e.area_privativa BETWEEN r.area_privativa * 0.99 AND r.area_privativa * 1.01
              WHERE r.id = ? AND e.id <> r.id AND e.imovel_id IS NOT NULL'],
            ['geografia', 0.50, 'SELECT DISTINCT e.imovel_id FROM evento r
              JOIN evento e ON ST_DWithin(e.geom, r.geom, 30)
                 AND r.area_privativa > 0 AND e.area_privativa BETWEEN r.area_privativa * 0.95 AND r.area_privativa * 1.05
                 AND similarity(e.titulo, r.titulo) >= 0.4
              WHERE r.id = ? AND e.id <> r.id AND e.imovel_id IS NOT NULL'],
        ];
        foreach ($rules as [$method, $confidence, $query]) {
            $ids = array_column(DB::select($query.' LIMIT 20', [$event]), 'imovel_id');
            if ($ids !== []) {
                return [$ids, $method, $confidence];
            }
        }

        return [[], 'individual', 0];
    }
}
