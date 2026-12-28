<?php

namespace App\Collector;

use Illuminate\Support\Facades\DB;

final class PropertyData
{
    public function __construct(private readonly Signals $signals) {}

    public function coordinates(array $data, string $reference): array
    {
        $lat = $data['coordenadasLAT'] ?? null;
        $lon = $data['coordenadasLON'] ?? null;
        $inside = false;
        if (is_numeric($lat) && is_numeric($lon)) {
            foreach ([[36.9, 42.2, -9.6, -6.1], [30.0, 33.3, -17.5, -15.7], [36.8, 40.1, -31.4, -24.6]] as [$south, $north, $west, $east]) {
                $inside = $inside || ($lat >= $south && $lat <= $north && $lon >= $west && $lon <= $east);
            }
        }
        if (! $inside) {
            $this->signals->raise('coordenadas', $reference, 'Coordenadas vazias ou fora dos limites de Portugal.', $reference, $data['id'] ?? null);

            return ['latitude' => null, 'longitude' => null, 'geom' => null];
        }

        return ['latitude' => $lat, 'longitude' => $lon, 'geom' => DB::raw(sprintf(
            'ST_SetSRID(ST_MakePoint(%.8F, %.8F), 4326)::geography', $lon, $lat,
        ))];
    }

    public function registry(int $id, array $records): array
    {
        DB::table('registo_predial')->where('evento_id', $id)->delete();
        $codes = [];
        $articleCodes = [];
        $count = 0;
        foreach ($records as $record) {
            $code = $this->dicofre($record);
            $codes[] = $code;
            $registry = DB::table('registo_predial')->insertGetId(['evento_id' => $id,
                'id_origem' => $record['id'] ?? null, 'numero' => $record['numero'] ?? null,
                'fracao' => $record['fracao'] ?? null, 'dicofre' => $code]);
            foreach ($record['artigos'] ?? [] as $article) {
                if (! isset($article['numero'])) {
                    continue;
                }
                $articleCode = $this->dicofre($article);
                $articleCodes[] = $articleCode;
                $count++;
                DB::table('artigo_matricial')->insert(['registo_predial_id' => $registry, 'numero' => $article['numero'],
                    'tipo' => $article['tipo'] ?? null, 'fracao' => $article['fracao'] ?? null, 'dicofre' => $articleCode]);
            }
        }

        return [array_values(array_unique(array_filter($codes))), $count, array_values(array_unique(array_filter($articleCodes)))];
    }

    public function territory(object $event, array $codes, array $articleCodes = []): void
    {
        $byNames = null;
        if ($event->distrito && $event->concelho && $event->freguesia) {
            $byNames = DB::table('territorio')->whereRaw('lower(distrito) = lower(?) and lower(concelho) = lower(?) and lower(freguesia) = lower(?)',
                [$event->distrito, $event->concelho, $event->freguesia])->value('dicofre');
        }
        $byPoint = $event->geom ? DB::table('territorio')->whereRaw('ST_Covers(geom, (?::geography)::geometry)', [$event->geom])->value('dicofre') : null;
        $preferredCodes = $articleCodes ?: $codes;
        $distinct = array_unique(array_filter([...$preferredCodes, $byNames, $byPoint]));
        if (count($distinct) > 1) {
            $this->signals->raise('territorio', $event->referencia, 'Divergência entre códigos de freguesia, nomes ou ponto.', $event->referencia, $event->id_origem);
        }
        $code = $preferredCodes[0] ?? $byNames ?? $byPoint;
        if ($code !== null) {
            if (DB::table('territorio')->exists() && ! DB::table('territorio')->where('dicofre', $code)->exists()) {
                $this->signals->raise('territorio', $event->referencia, 'Código de freguesia ausente da CAOP importada.', $event->referencia, $event->id_origem);
            }
            DB::table('evento')->where('id', $event->id)->update(['dicofre' => $code]);
        }
    }

    private function dicofre(array $record): ?string
    {
        $code = '';
        foreach (['distritoDesc', 'concelhoDesc', 'freguesiaDesc'] as $name) {
            if (! preg_match('/^(\d{2})\s*(?:-|$)/', $record[$name] ?? '', $match)) {
                return null;
            }
            $code .= $match[1];
        }

        return $code;
    }
}
