<?php

namespace App\Read;

use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class EventArchive
{
    private const PUBLIC_CHANGES = [
        'modalidadeId', 'tipoId', 'tipo', 'subtipoId', 'subtipo', 'tipologiaId', 'tipologia',
        'titulo', 'descricao', 'observacoes', 'dataInicio', 'dataFimInicial', 'dataFim',
        'valorBase', 'valorAbertura', 'valorMinimo', 'lanceAtual', 'iniciado', 'terminado',
        'cancelado', 'moradaDistrito', 'moradaConcelho', 'moradaFreguesia', 'areaUtilPrivativa',
        'areaUtilDependente', 'areaTotal',
    ];

    public function event(string $reference): object
    {
        return DB::table('evento')->where('tipo_id', 1)->where('referencia', $reference)->first() ?? abort(404);
    }

    public function lances(int $eventId): Collection
    {
        return DB::table('lance')->where('evento_id', $eventId)->orderBy('visto_em')->orderBy('id')->get();
    }

    public function versions(int $eventId): Collection
    {
        return DB::table('versao')->where('evento_id', $eventId)
            ->orderByDesc('observado_em')->orderByDesc('id')
            ->get(['observado_em', 'diff'])
            ->map(function (object $version): object {
                $version->diff = Arr::only(json_decode($version->diff, true) ?? [], self::PUBLIC_CHANGES);

                return $version;
            });
    }

    public function property(int $id): object
    {
        return DB::table('imovel')->where('id', $id)
            ->whereExists(fn ($events) => $events->from('evento')
                ->whereColumn('evento.imovel_id', 'imovel.id')
                ->where('evento.tipo_id', 1))
            ->first() ?? abort(404);
    }

    public function propertyEvents(int $id): Collection
    {
        return DB::table('evento')->where('tipo_id', 1)->where('imovel_id', $id)
            ->orderByRaw('data_inicio asc nulls last')->orderBy('id')->get();
    }

    public function present(object $event): array
    {
        return [
            'referencia' => $event->referencia,
            'modalidade' => array_search((int) $event->modalidade, EventSearch::MODALITIES, true),
            'estado' => $event->estado,
            'resultado' => $event->resultado,
            'titulo' => $event->titulo,
            'descricao' => $event->descricao,
            'valor_base' => self::number($event->valor_base),
            'valor_abertura' => self::number($event->valor_abertura),
            'valor_minimo' => self::number($event->valor_minimo),
            'lance_atual' => self::number($event->lance_atual),
            'data_inicio' => self::date($event->data_inicio),
            'data_fim_inicial' => self::date($event->data_fim_inicial),
            'data_fim' => self::date($event->data_fim),
            'ultima_observacao' => self::date($event->ultima_observacao),
            'dicofre' => $event->dicofre,
            'distrito' => $event->distrito,
            'concelho' => $event->concelho,
            'freguesia' => $event->freguesia,
            'latitude' => self::number($event->latitude),
            'longitude' => self::number($event->longitude),
            'area_privativa' => self::number($event->area_privativa),
            'area_total' => self::number($event->area_total),
            'imovel_id' => $event->imovel_id === null ? null : (int) $event->imovel_id,
            'tem_ficha_completa' => (bool) $event->tem_ficha_completa,
            'url_fonte' => self::sourceUrl($event->referencia),
        ];
    }

    public static function sourceUrl(string $reference): string
    {
        return 'https://www.e-leiloes.pt/evento/'.rawurlencode($reference);
    }

    public static function date(?string $date): ?string
    {
        return $date === null ? null : CarbonImmutable::parse($date, 'UTC')->setTimezone('Europe/Lisbon')->toIso8601String();
    }

    private static function number(mixed $value): ?float
    {
        return $value === null ? null : (float) $value;
    }
}
