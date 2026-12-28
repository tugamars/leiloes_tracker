<?php

namespace App\Read;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class Statistics
{
    public const METRICS = [
        'contagem' => 'Número de eventos',
        'racio_base' => 'Rácio sobre o valor base',
        'premio_minimo' => 'Prémio sobre o mínimo',
        'preco_m2' => 'Último lance por m²',
        'taxa_sem_lance' => 'Taxa sem lance',
        'taxa_cancelamento' => 'Taxa de cancelamento',
        'prorrogacao_min' => 'Prorrogação em minutos',
        'desconto_mercado' => 'Desconto face à mediana do INE',
    ];

    public const GROUPS = [
        'distrito' => 'Distrito',
        'concelho' => 'Concelho',
        'freguesia' => 'Freguesia',
        'subtipo' => 'Subtipo',
        'tipologia' => 'Tipologia',
        'tribunal' => 'Tribunal',
        'tipo_gestor' => 'Tipo de gestor',
        'mes' => 'Mês',
        'trimestre' => 'Trimestre',
    ];

    private const QUARTER = "to_char(data_fim at time zone 'Europe/Lisbon', 'YYYY-\"T\"Q')";

    public function __construct(private EventSearch $search) {}

    public function validate(array $input): array
    {
        return Validator::make($input, [
            'metrica' => ['required', Rule::in(array_keys(self::METRICS))],
            'agrupar' => ['required', Rule::in(array_keys(self::GROUPS))],
            'modalidade' => ['required', Rule::in(array_keys(EventSearch::MODALITIES))],
            'de' => ['nullable', 'date_format:Y-m-d'],
            'ate' => ['nullable', 'date_format:Y-m-d', Rule::when(filled($input['de'] ?? null), 'after_or_equal:de')],
            'dicofre' => ['nullable', 'regex:/^(?:[0-9]{2}|[0-9]{4}|[0-9]{6})$/D'],
            'subtipo' => ['nullable', 'integer', 'between:1,2147483647'],
            'tipologia' => ['nullable', 'integer', 'between:1,2147483647'],
            'tribunal_id' => ['nullable', 'integer', 'min:1'],
        ])->validate();
    }

    public function calculate(array $filters): array
    {
        $metric = $filters['metrica'];
        $group = $filters['agrupar'];
        if ($metric === 'prorrogacao_min' && $filters['modalidade'] !== 'LO') {
            return [];
        }

        $samples = $this->search->query($filters + [
            'fim_de' => $filters['de'] ?? null,
            'fim_ate' => $filters['ate'] ?? null,
        ]);
        if (in_array($group, ['distrito', 'concelho', 'freguesia', 'subtipo', 'tipologia'], true)
            || isset($filters['dicofre']) || isset($filters['subtipo']) || isset($filters['tipologia'])) {
            $samples->where('tem_ficha_completa', true);
        }

        $this->group($samples, $group);
        $this->metric($samples, $metric);
        $query = DB::query()->fromSub($samples, 'amostra')->whereNotNull('grupo')->whereNotNull('medida')
            ->selectRaw('grupo, count(*) as n')
            ->groupBy('grupo')->havingRaw('count(*) >= 5')->orderBy('grupo');

        if ($metric === 'contagem') {
            $query->selectRaw('count(*) as valor, null as q1, null as q3');
        } elseif (in_array($metric, ['taxa_sem_lance', 'taxa_cancelamento'], true)) {
            $query->selectRaw('avg(medida) as valor, null as q1, null as q3');
        } else {
            $query->selectRaw('
                percentile_cont(0.50) within group (order by medida) as valor,
                percentile_cont(0.25) within group (order by medida) as q1,
                percentile_cont(0.75) within group (order by medida) as q3
            ');
        }

        if (in_array($metric, ['preco_m2', 'desconto_mercado'], true)) {
            $query->selectRaw('count(*) filter (where area_total_usada) as n_area_total');
        }

        if ($metric === 'desconto_mercado') {
            $query->selectRaw('min(periodo_ine) as ine_de, max(periodo_ine) as ine_ate');
        }

        return $query->get()->map(fn (object $row) => [
            'grupo' => $row->grupo,
            'n' => (int) $row->n,
            'valor' => (float) $row->valor,
            'q1' => $row->q1 === null ? null : (float) $row->q1,
            'q3' => $row->q3 === null ? null : (float) $row->q3,
            ...(isset($row->n_area_total) ? ['n_area_total' => (int) $row->n_area_total] : []),
            ...(isset($row->ine_de) ? ['ine_de' => $row->ine_de, 'ine_ate' => $row->ine_ate] : []),
        ])->all();
    }

    public function period(): object
    {
        $range = $this->search->query()
            ->selectRaw('min(primeira_observacao) as de, max(ultima_observacao) as ate')->first();

        return (object) ['de' => EventArchive::date($range->de), 'ate' => EventArchive::date($range->ate)];
    }

    private function group(Builder $query, string $group): void
    {
        if (in_array($group, ['subtipo', 'tipologia'], true)) {
            $query->leftJoin('codigo as categoria', fn ($join) => $join
                ->on('categoria.id', '=', "evento.{$group}_id")->where('categoria.dominio', $group));
            $expression = "coalesce(nullif(categoria.texto, ''), evento.{$group}_id::text)";
        } else {
            if ($group === 'tribunal') {
                $query->leftJoin('tribunal', 'tribunal.id', '=', 'evento.tribunal_id');
            } elseif ($group === 'tipo_gestor') {
                $query->leftJoin('gestor', 'gestor.id', '=', 'evento.gestor_id');
            }
            $expression = match ($group) {
                'distrito' => "nullif(distrito, '')",
                'concelho' => "case when nullif(concelho, '') is not null then concat_ws(' / ', nullif(distrito, ''), concelho) end",
                'freguesia' => "case when nullif(freguesia, '') is not null then concat_ws(' / ', nullif(distrito, ''), nullif(concelho, ''), freguesia) end",
                'tribunal' => "nullif(concat_ws(' / ', tribunal.nome, nullif(tribunal.comarca, '')), '')",
                'tipo_gestor' => "coalesce(nullif(gestor.tipo, ''), gestor.tipo_id::text)",
                'mes' => "to_char(data_fim at time zone 'Europe/Lisbon', 'YYYY-MM')",
                'trimestre' => self::QUARTER,
            };
        }

        $query->selectRaw("$expression as grupo");
    }

    private function metric(Builder $query, string $metric): void
    {
        $area = EventSearch::area();
        $price = "lance_atual / nullif($area, 0)";

        if ($metric === 'taxa_cancelamento') {
            $query->whereIn('estado', ['encerrado', 'cancelado']);
        } elseif ($metric !== 'contagem') {
            $query->where('estado', 'encerrado');
        }

        if (in_array($metric, ['preco_m2', 'desconto_mercado'], true)) {
            $query->whereRaw("$area > 0")->whereNotExists(fn ($attributes) => $attributes->from('atributo')
                ->whereColumn('atributo.evento_id', 'evento.id')->whereIn('chave', ['quota_parte', 'lote']));
            $query->selectRaw('coalesce(area_privativa, 0) <= 0 as area_total_usada');
        }

        if ($metric === 'desconto_mercado') {
            $this->marketBenchmark($query);
        }

        $expression = match ($metric) {
            'contagem' => '1',
            'racio_base' => 'lance_atual / nullif(valor_base, 0)',
            'premio_minimo' => 'lance_atual / nullif(valor_minimo, 0) - 1',
            'preco_m2' => $price,
            'taxa_sem_lance' => '(lance_atual is null)::int',
            'taxa_cancelamento' => "(estado = 'cancelado')::int",
            'prorrogacao_min' => 'case when data_fim is not null and data_fim_inicial is not null then greatest(0, extract(epoch from (data_fim - data_fim_inicial)) / 60) end',
            'desconto_mercado' => "1 - ($price) / mercado.valor_m2",
        };

        $query->selectRaw("$expression as medida");
    }

    public function eventBenchmark(object $event): ?object
    {
        if (! $event->tem_ficha_completa || ! $event->dicofre) {
            return null;
        }

        $query = $this->search->query()->where('evento.id', $event->id);
        $active = in_array($event->estado, ['anunciado', 'em_curso', 'em_prorrogacao'], true);
        $this->marketBenchmark($query, $active);

        return $query->selectRaw('mercado.valor_m2, mercado.zona, mercado.classe, mercado.fonte')->first();
    }

    private function marketBenchmark(Builder $query, bool $active = false): void
    {
        $type = 'lower(trim(tipologia_mercado.texto))';
        $bucket = "case when $type in ('t0','t1') then 'T0 ou T1'
            when $type ~ '^t([4-9]|[1-9][0-9]+)$' then 'T4 ou mais' end";
        $oldest = "to_char((data_fim at time zone 'Europe/Lisbon') - interval '1 year', 'YYYY-\"T\"Q')";
        $query->join('codigo as subtipo_mercado', fn ($join) => $join
            ->on('subtipo_mercado.id', '=', 'evento.subtipo_id')->where('subtipo_mercado.dominio', 'subtipo'))
            ->leftJoin('codigo as tipologia_mercado', fn ($join) => $join
                ->on('tipologia_mercado.id', '=', 'evento.tipologia_id')->where('tipologia_mercado.dominio', 'tipologia'))
            ->whereIn(DB::raw('lower(subtipo_mercado.texto)'), ['moradia', 'apartamento', 'habitação'])
            ->where('tem_ficha_completa', true)
            ->selectRaw('mercado.periodo as periodo_ine')
            ->joinLateral(DB::table('referencia_mercado')->select('valor_m2', 'periodo', 'dicofre as zona', 'tipologia as classe', 'fonte')
                ->whereRaw('dicofre in (evento.dicofre, left(evento.dicofre, 4), left(evento.dicofre, 2))')
                ->when($active,
                    fn ($q) => $q->where('periodo', '<=', now('Europe/Lisbon')->isoFormat('YYYY-[T]Q')),
                    fn ($q) => $q->whereRaw("periodo between $oldest and ".self::QUARTER))
                ->where('fonte', 'ilike', 'INE%')
                ->where('valor_m2', '>', 0)
                ->whereRaw("(lower(tipologia) = $type or tipologia in ('total', $bucket))")
                ->orderByRaw("periodo desc, length(dicofre) desc, (tipologia <> 'total') desc, (lower(tipologia) = $type) desc, fonte asc")
                ->limit(1), 'mercado');
    }
}
