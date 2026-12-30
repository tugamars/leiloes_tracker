<?php

namespace App\Read;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class Market
{
    public const PRICE = 'coalesce(lance_atual, valor_base)';

    public const ACTIVE = ['anunciado', 'em_curso', 'em_prorrogacao'];

    public const EXCLUDED_SUBTYPES = [
        'loja', 'garagem / arrumos', 'armazém / indústria',
        'terreno construção', 'escritório', 'rústico',
    ];

    public static function estimate(): string
    {
        return 'round('.EventSearch::area().' * mercado.valor_m2, 2)';
    }

    public static function discount(): string
    {
        return '(100 * (1 - '.self::PRICE.' / nullif('.self::estimate().', 0)))';
    }

    public static function urban(Builder $query): void
    {
        $query->whereNotExists(fn ($codes) => $codes->from('codigo as excluded')
            ->where('excluded.dominio', 'subtipo')->whereColumn('excluded.id', 'evento.subtipo_id')
            ->whereIn(DB::raw("lower(trim(regexp_replace(excluded.texto, '\\s*/\\s*', ' / ', 'g')))"), self::EXCLUDED_SUBTYPES));

        $articles = DB::table('registo_predial as r')->join('artigo_matricial as a', 'a.registo_predial_id', '=', 'r.id')
            ->whereColumn('r.evento_id', 'evento.id')->whereRaw("nullif(trim(a.tipo),'') is not null");
        $urban = (clone $articles)->whereRaw("lower(trim(a.tipo)) in ('urbana','urbano','u')");
        $query->where(fn ($q) => $q->whereExists($urban)->orWhere(fn ($fallback) => $fallback
            ->whereNotExists($articles)->whereExists(fn ($codes) => $codes->from('codigo')
            ->where('dominio', 'subtipo')->whereColumn('codigo.id', 'evento.subtipo_id')
            ->whereIn(DB::raw('lower(trim(texto))'), ['moradia', 'apartamento', 'habitação', 'urbano', 'prédio urbano']))));
    }

    public static function comparable(Builder $query): void
    {
        $query->whereRaw(EventSearch::area().' > 0')->whereNotExists(fn ($q) => $q->from('atributo')
            ->whereColumn('evento_id', 'evento.id')->whereIn('chave', ['quota_parte', 'lote']));
    }

    public static function join(Builder $query): void
    {
        self::urban($query);
        $type = 'lower(trim(t.texto))';
        $bucket = "case when $type in ('t0','t1') then 'T0 ou T1'
            when $type ~ '^t([4-9]|[1-9][0-9]+)$' then 'T4 ou mais' end";
        $end = "data_fim at time zone 'Europe/Lisbon'";
        $reference = DB::table('referencia_mercado as m')
            ->leftJoin('codigo as t', fn ($j) => $j->where('t.dominio', 'tipologia')->on('t.id', '=', 'evento.tipologia_id'))
            ->select('m.valor_m2', 'm.periodo', 'm.dicofre as zona', 'm.tipologia as classe', 'm.fonte')
            ->whereRaw('m.dicofre in (evento.dicofre::text, left(evento.dicofre, 4), left(evento.dicofre, 2))')
            ->whereRaw("case when evento.estado in ('anunciado','em_curso','em_prorrogacao') then periodo <= ?
                else periodo between to_char(($end) - interval '1 year', 'YYYY-\"T\"Q') and to_char($end, 'YYYY-\"T\"Q') end",
                [now('Europe/Lisbon')->isoFormat('YYYY-[T]Q')])
            ->where('fonte', 'ilike', 'INE%')->where('valor_m2', '>', 0)
            ->whereRaw("(lower(m.tipologia) = $type or m.tipologia in ('total', $bucket))")
            ->orderByRaw("length(m.dicofre) desc, (m.tipologia <> 'total') desc, (lower(m.tipologia) = $type) desc nulls last, periodo desc, fonte")
            ->limit(1);
        $query->joinLateral($reference, 'mercado')->selectRaw('mercado.periodo as periodo_ine');
    }
}
