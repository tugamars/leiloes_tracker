<?php

namespace App\Read;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EventSearch
{
    public const STATES = ['anunciado', 'em_curso', 'em_prorrogacao', 'encerrado', 'cancelado', 'por_confirmar'];

    public const MODALITIES = ['LO' => 1, 'NP' => 2];

    public const FACETS = [
        'distritos' => 'distrito', 'concelhos' => 'concelho',
        'subtipos' => 'subtipo_id', 'tipologias' => 'tipologia_id',
    ];

    public function facetOptions(): array
    {
        return [
            'distritos' => DB::table('evento')->where('tipo_id', 1)->whereNotNull('distrito')->distinct()->orderBy('distrito')->pluck('distrito', 'distrito'),
            'concelhos' => DB::table('evento')->where('tipo_id', 1)->whereNotNull('concelho')->distinct()->orderBy('concelho')->pluck('concelho', 'concelho'),
            'subtipos' => DB::table('codigo')->where('dominio', 'subtipo')->whereNotNull('texto')->orderBy('texto')->pluck('texto', 'id'),
            'tipologias' => DB::table('codigo')->where('dominio', 'tipologia')->whereNotNull('texto')->orderBy('texto')->pluck('texto', 'id'),
        ];
    }

    public function facetRules(): array
    {
        $rules = [];
        foreach (self::FACETS as $name => $column) {
            $rules[$name] = 'sometimes|array|list|max:100';
            $rules[$name.'.*'] = in_array($name, ['subtipos', 'tipologias'], true)
                ? 'required|integer|between:1,2147483647|distinct'
                : 'required|string|max:200|distinct';
        }

        return $rules;
    }

    public function validate(array $input): array
    {
        return Validator::make($input, $this->facetRules() + [
            'q' => ['nullable', 'string', 'max:200'],
            'modalidade' => ['nullable', Rule::in(array_keys(self::MODALITIES))],
            'estado' => ['nullable', Rule::in(self::STATES)],
            'dicofre' => ['nullable', 'regex:/^(?:[0-9]{2}|[0-9]{4}|[0-9]{6})$/D'],
            'subtipo' => ['nullable', 'integer', 'between:1,2147483647'],
            'tipologia' => ['nullable', 'integer', 'between:1,2147483647'],
            'tribunal_id' => ['nullable', 'integer', 'min:1'],
            'valor_base_min' => ['nullable', 'numeric', 'between:0,999999999999.99'],
            'valor_base_max' => ['nullable', 'numeric', 'between:0,999999999999.99'],
            'lance_min' => 'nullable|numeric|between:0,999999999999.99',
            'lance_max' => 'nullable|numeric|between:0,999999999999.99',
            'preco_m2_min' => 'nullable|numeric|min:0',
            'preco_m2_max' => 'nullable|numeric|min:0',
            'desconto_min' => 'nullable|numeric|between:0,100',
            'zonas' => 'sometimes|bail|array|list|max:100',
            'zonas.*' => ['bail', 'required', 'integer', 'min:1', 'distinct', Rule::exists('zona_pesquisa', 'id')->where('user_id', auth()->id())],
            'area_min' => ['nullable', 'numeric', 'between:0,999999999999.99'],
            'area_max' => ['nullable', 'numeric', 'between:0,999999999999.99'],
            'fim_de' => ['nullable', 'date_format:Y-m-d'],
            'fim_ate' => ['nullable', 'date_format:Y-m-d'],
            'bbox' => ['bail', 'nullable', 'string', 'max:100', $this->validateBounds(...)],
            'ordem' => ['nullable', Rule::in(['data_fim', '-data_fim', 'valor_base', '-valor_base'])],
            'cursor' => ['nullable', 'string', 'max:512'],
            'limite' => ['nullable', 'integer', 'between:1,100'],
        ])->after(function ($validation) use ($input): void {
            foreach ([['valor_base_min', 'valor_base_max'], ['area_min', 'area_max'], ['lance_min', 'lance_max'], ['preco_m2_min', 'preco_m2_max'], ['fim_de', 'fim_ate']] as [$min, $max]) {
                if ($validation->errors()->missing($min) && $validation->errors()->missing($max)
                    && isset($input[$min], $input[$max]) && $input[$min] > $input[$max]) {
                    $validation->errors()->add($max, 'O limite superior tem de ser igual ou superior ao limite inferior.');
                }
            }
        })->validate();
    }

    public function query(array $filters = [], ?int $owner = null): Builder
    {
        $query = DB::table('evento')->where('tipo_id', 1);

        foreach (self::FACETS as $name => $column) {
            if (! empty($filters[$name])) {
                $query->whereIn($column, $filters[$name]);
            }
        }

        foreach (['estado' => 'estado', 'subtipo' => 'subtipo_id', 'tipologia' => 'tipologia_id', 'tribunal_id' => 'tribunal_id'] as $filter => $column) {
            if (isset($filters[$filter])) {
                $query->where($column, $filters[$filter]);
            }
        }

        if (isset($filters['modalidade'])) {
            $query->where('modalidade', self::MODALITIES[$filters['modalidade']]);
        }

        if (isset($filters['dicofre'])) {
            $query->where('dicofre', 'like', $filters['dicofre'].'%');
        }

        if (filled($filters['q'] ?? null)) {
            $words = addcslashes(trim($filters['q']), '\\%_');
            $query->whereRaw("(coalesce(titulo, '') || ' ' || coalesce(descricao, '')) ILIKE ?", ['%'.$words.'%']);
        }

        if (! empty($filters['zonas'])) {
            $query->whereExists(fn ($q) => $q->from('zona_pesquisa')
                ->where('user_id', $owner ?? auth()->id())->whereIn('id', $filters['zonas'])
                ->whereRaw('ST_Covers(geom, ST_SetSRID(ST_MakePoint(evento.longitude, evento.latitude), 4326))'));
        }
        if (isset($filters['desconto_min'])) {
            $query->select('evento.*');
            Market::join($query);
            Market::comparable($query);
            $query->whereRaw(Market::discount().' >= ?', [$filters['desconto_min']]);
        }
        $price = Market::PRICE.' / '.self::area();
        $ranges = [
            'lance_min' => ['lance_atual', '>='],
            'lance_max' => ['lance_atual', '<='],
            'preco_m2_min' => [$price, '>='],
            'preco_m2_max' => [$price, '<='],
            'valor_base_min' => ['valor_base', '>='],
            'valor_base_max' => ['valor_base', '<='],
            'area_min' => [self::area(), '>='],
            'area_max' => [self::area(), '<='],
        ];
        foreach ($ranges as $filter => [$column, $operator]) {
            if (isset($filters[$filter])) {
                $query->whereRaw("$column $operator ?", [(float) $filters[$filter]]);
            }
        }

        self::dates($query, $filters['fim_de'] ?? null, $filters['fim_ate'] ?? null);

        if (isset($filters['bbox'])) {
            [$west, $south, $east, $north] = array_map(floatval(...), explode(',', $filters['bbox']));
            $query->whereBetween('longitude', [$west, $east])->whereBetween('latitude', [$south, $north]);
        }

        return $query;
    }

    public function page(array $filters): CursorPaginator
    {
        $order = $filters['ordem'] ?? '-data_fim';
        $column = in_array($order, ['valor_base', '-valor_base'], true) ? 'valor_base' : 'data_fim';
        $descending = str_starts_with($order, '-');
        $perPage = (int) ($filters['limite'] ?? 25);
        $cursor = $this->readCursor($filters['cursor'] ?? null, $column);
        $backwards = $cursor?->pointsToPreviousItems() ?? false;
        $direction = ($descending !== $backwards) ? 'desc' : 'asc';
        $nulls = $backwards ? 'first' : 'last';

        $query = $this->query($filters)
            ->orderByRaw("$column $direction nulls $nulls")
            ->orderBy('id', $direction);

        if ($cursor !== null) {
            $this->applyCursor($query, $cursor, $column, $direction, $backwards);
        }

        return new CursorPaginator($query->limit($perPage + 1)->get(), $perPage, $cursor, [
            'path' => Paginator::resolveCurrentPath(),
            'parameters' => [$column, 'id'],
            'cursorName' => 'cursor',
        ]);
    }

    public static function area(): string
    {
        return '(case when area_privativa > 0 then area_privativa when area_total > 0 then area_total end)';
    }

    public static function dates(Builder $query, ?string $start, ?string $end): void
    {
        if ($start !== null) {
            $query->where('data_fim', '>=', CarbonImmutable::parse($start, 'Europe/Lisbon')->toIso8601String());
        }

        if ($end !== null) {
            $query->where('data_fim', '<', CarbonImmutable::parse($end, 'Europe/Lisbon')->addDay()->toIso8601String());
        }
    }

    private function validateBounds(string $attribute, string $value, Closure $fail): void
    {
        $parts = array_map('trim', explode(',', $value));
        if (count($parts) !== 4 || count(array_filter($parts, is_numeric(...))) !== 4) {
            $fail('Indique quatro coordenadas no formato oeste,sul,este,norte.');

            return;
        }

        [$west, $south, $east, $north] = array_map(floatval(...), $parts);
        if ($west < -180 || $east > 180 || $south < -90 || $north > 90 || $west >= $east || $south >= $north) {
            $fail('Os limites do mapa são inválidos.');
        }
    }

    private function readCursor(?string $encoded, string $column): ?Cursor
    {
        if ($encoded === null) {
            return null;
        }

        $data = json_decode(base64_decode(strtr($encoded, '-_', '+/'), true) ?: '{}', true);
        if (! is_array($data)
            || ! array_key_exists($column, $data)
            || ! is_bool($data['_pointsToNextItems'] ?? null)
            || filter_var($data['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false
            || ! $this->validCursorValue($column, $data[$column])) {
            throw ValidationException::withMessages(['cursor' => 'O cursor de paginação é inválido.']);
        }

        return new Cursor([$column => $data[$column], 'id' => $data['id']], $data['_pointsToNextItems']);
    }

    private function validCursorValue(string $column, mixed $value): bool
    {
        if ($value === null) {
            return true;
        }

        if ($column === 'valor_base') {
            return is_numeric($value) && preg_match('/^-?[0-9]{1,12}(?:\.[0-9]{1,2})?$/D', (string) $value) === 1;
        }

        $format = '/^(\d{4})-(\d{2})-(\d{2}) (?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d{1,6})?(?:[+-](?:0\d|1[0-5])(?::[0-5]\d)?)?$/D';
        if (! is_string($value) || ! preg_match($format, $value, $date)) {
            return false;
        }

        return checkdate((int) $date[2], (int) $date[3], (int) $date[1]);
    }

    private function applyCursor(Builder $query, Cursor $cursor, string $column, string $direction, bool $backwards): void
    {
        $value = $cursor->parameter($column);
        $id = $cursor->parameter('id');
        $operator = $direction === 'asc' ? '>' : '<';

        $query->where(function (Builder $next) use ($column, $value, $operator, $id, $backwards): void {
            $next->where(fn (Builder $tie) => $tie->where($column, $value)->where('id', $operator, $id));

            if ($value !== null) {
                $next->orWhere($column, $operator, $value);
                if (! $backwards) {
                    $next->orWhereNull($column);
                }
            } elseif ($backwards) {
                $next->orWhereNotNull($column);
            }
        });
    }
}
