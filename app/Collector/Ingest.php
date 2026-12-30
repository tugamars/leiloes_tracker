<?php

namespace App\Collector;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class Ingest
{
    private const MAP = [
        'id' => 'id_origem', 'origem' => 'origem_id', 'verbaId' => 'verba_id',
        'modalidadeId' => 'modalidade', 'tipoId' => 'tipo_id', 'subtipoId' => 'subtipo_id', 'tipologiaId' => 'tipologia_id',
        'titulo' => 'titulo', 'descricao' => 'descricao', 'observacoes' => 'observacoes',
        'valorBase' => 'valor_base', 'valorMinimo' => 'valor_minimo', 'valorAbertura' => 'valor_abertura',
        'ivaCobrar' => 'iva_cobrar', 'ivaPercentagem' => 'iva_taxa',
        'areaUtilPrivativa' => 'area_privativa', 'areaUtilDependente' => 'area_dependente', 'areaTotal' => 'area_total',
        'moradaDistrito' => 'distrito', 'moradaConcelho' => 'concelho', 'moradaFreguesia' => 'freguesia',
        'morada' => 'rua', 'moradaNumero' => 'num_porta', 'moradaAndar' => 'andar', 'moradaCP' => 'codigo_postal',
        'iniciado' => 'iniciado', 'terminado' => 'terminado', 'cancelado' => 'cancelado', 'num_executados' => 'num_executados',
    ];

    private const TIMESTAMPS = ['dataPublicacao' => 'data_publicacao', 'dataInicio' => 'data_inicio', 'dataFim' => 'data_fim', 'dataFimInicial' => 'data_fim_inicial'];

    private const LIST_HASH = ['lanceAtual', 'dataFim', 'cancelado', 'terminado', 'iniciado', 'valorBase', 'valorMinimo', 'titulo', 'capa'];

    private const IGNORED = ['dataServidor', 'dataAtualizacao'];

    public function __construct(
        private readonly Privacy $privacy,
        private readonly Archive $archive,
        private readonly Signals $signals,
        private readonly PropertyData $properties,
        private readonly Attributes $attributes,
        private readonly PropertyLinks $links,
        private readonly Tasks $tasks,
    ) {}

    public function listing(array $items, CarbonImmutable $at, bool $schedule = true): void
    {
        $clean = [];
        foreach ($items as $item) {
            $clean[] = $this->clean($item);
        }
        $uri = $this->archive->write($clean);
        $this->restore('listagem', '*', $at, $uri, $clean, $schedule);
    }

    public function detail(array $item, CarbonImmutable $at, string $origin = 'detalhe', bool $schedule = true): object
    {
        $clean = $this->clean($item);
        $uri = $this->archive->write($clean);

        return $this->restore($origin, $clean['referencia'], $at, $uri, $clean, $schedule);
    }

    public function restore(string $origin, string $ref, CarbonImmutable $at, string $uri, array $data, bool $schedule = false): ?object
    {
        return DB::transaction(function () use ($origin, $ref, $at, $uri, $data, $schedule): ?object {
            DB::table('arquivo')->insert(['origem' => $origin, 'referencia' => $ref, 'observado_em' => $this->timestamp($at), 'uri' => $uri]);
            if ($origin === 'listagem') {
                usort($data, fn (array $a, array $b) => strcmp($a['referencia'], $b['referencia']));
                foreach ($data as $item) {
                    $this->apply($item, $at, $origin, $uri, $schedule);
                }

                return null;
            }

            return $this->apply($data, $at, $origin, $uri, $schedule);
        }, 3);
    }

    public function markUnconfirmed(string $reference, ?CarbonImmutable $at = null, ?string $archiveUri = null): void
    {
        $at ??= CarbonImmutable::now('UTC');
        $archiveUri ??= $this->archive->write(['referencia' => $reference]);
        DB::transaction(function () use ($reference, $at, $archiveUri): void {
            $query = DB::table('evento')->where('referencia', $reference)
                ->whereNotIn('estado', ['encerrado', 'cancelado', 'por_confirmar'])
                ->where('ultima_observacao', '<=', $this->timestamp($at));
            if ($query->update(['estado' => 'por_confirmar', 'resultado' => null, 'cobertura_lances' => 'parcial'])) {
                DB::table('arquivo')->insert(['origem' => 'por_confirmar', 'referencia' => $reference,
                    'observado_em' => $this->timestamp($at), 'uri' => $archiveUri]);
            }
        });
    }

    public function markGap(string $reference, ?CarbonImmutable $at = null, ?string $archiveUri = null): void
    {
        $at ??= CarbonImmutable::now('UTC');
        $archiveUri ??= $this->archive->write(['referencia' => $reference]);
        DB::transaction(function () use ($reference, $at, $archiveUri): void {
            $changed = DB::table('evento')->where('referencia', $reference)->where('cobertura_lances', 'desde_publicacao')
                ->where('ultima_observacao', '<=', $this->timestamp($at))->update(['cobertura_lances' => 'parcial']);
            if ($changed) {
                DB::table('arquivo')->insert(['origem' => 'falha_cobertura', 'referencia' => $reference,
                    'observado_em' => $this->timestamp($at), 'uri' => $archiveUri]);
            }
        });
    }

    public function archiveDepartures(array $references, CarbonImmutable $at, ?string $archiveUri = null): void
    {
        if ($references === []) {
            return;
        }
        $uri = $archiveUri ?? $this->archive->write($references);
        DB::transaction(function () use ($references, $at, $uri, $archiveUri): void {
            if ($archiveUri !== null) {
                foreach (array_chunk($references, 250) as $chunk) {
                    DB::table('evento')->whereIn('referencia', $chunk)->whereNull('saida_em')
                        ->where('ultima_listagem', '<=', $this->timestamp($at))->update(['saida_em' => $this->timestamp($at)]);
                }
            }
            DB::table('arquivo')->insert(['origem' => 'saidas', 'referencia' => '*',
                'observado_em' => $this->timestamp($at), 'uri' => $uri]);
        });
    }

    private function clean(array $item): array
    {
        $data = $this->privacy->sanitize($item);
        foreach ($this->privacy->unknown($item) as $field) {
            $this->signals->raise('campo_desconhecido', $field, 'Campo da fonte pendente de revisão.', $data['referencia'] ?? null, $data['id'] ?? null);
        }

        return $this->archive->canonical($data);
    }

    private function apply(array $data, CarbonImmutable $at, string $origin, string $uri, bool $schedule): object
    {
        $ref = $data['referencia'];
        $listed = $origin === 'listagem';
        $reduced = ($data['informacaoMinima'] ?? false) === true;
        $full = ! $listed && ! $reduced;
        DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ["evento:$ref"]);
        $old = DB::table('evento')->select('*')->selectRaw("encode(hash_listagem, 'hex') AS listagem_hex, encode(hash_detalhe, 'hex') AS detalhe_hex")
            ->where('referencia', $ref)->lockForUpdate()->first();
        $stamp = $this->timestamp($at);
        if ($old && CarbonImmutable::parse($old->ultima_observacao)->gt($at)) {
            $amount = $data['lanceAtual'] ?? 0;
            $this->recordBid((int) $old->id, $data, [
                'lance_atual' => $amount > 0 ? $this->money($amount) : null,
                'modalidade' => $data['modalidadeId'],
                'data_fim' => ($end = EventTime::parse($data['dataFim'] ?? null)) ? $this->timestamp($end) : null,
            ], null, $stamp, $origin);
            if ($listed) {
                DB::table('evento')->where('id', $old->id)->where(fn ($query) => $query->whereNull('ultima_listagem')->orWhere('ultima_listagem', '<', $stamp))->update(['ultima_listagem' => $stamp]);

                return $old;
            }
            $payload = array_diff_key($data, array_flip(self::IGNORED));
            $hash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
            $this->version((int) $old->id, $payload, $hash, $uri, $stamp, $data['dataServidor'] ?? null);
            if ($full && ! $old->tem_ficha_completa) {
                $fields = $this->fields($data, $old, false);
                $fields = array_filter($fields, fn ($value, $key) => $value !== null && ($old->{$key} ?? null) === null, ARRAY_FILTER_USE_BOTH);
                DB::table('evento')->where('id', $old->id)->update([
                    ...$fields, 'tem_ficha_completa' => true, 'primeira_ficha_completa' => $stamp,
                ]);
                $this->recordProperty((int) $old->id, $data);
                $this->recordMedia((int) $old->id, $data, $schedule);
            }

            return DB::table('evento')->find($old->id);
        }
        $fields = $this->fields($data, $old, $reduced);
        if ($listed && ! isset($fields['tipo_id']) && $old?->tipo_id === null) {
            $fields['tipo_id'] = 1;
        }
        $fields['ultima_observacao'] = $stamp;
        $fields['tem_ficha_completa'] = $full || ($old?->tem_ficha_completa ?? false);
        if ($full && ! $old?->tem_ficha_completa) {
            $fields['primeira_ficha_completa'] = $stamp;
        }
        $fields['cobertura_lances'] = $old?->cobertura_lances ?? ($reduced ? 'so_final' : ($fields['lance_atual'] === null ? 'desde_publicacao' : 'parcial'));
        if (! $reduced && $fields['cobertura_lances'] === 'so_final') {
            $fields['cobertura_lances'] = 'parcial';
        }
        if ($listed && $old?->ultima_listagem && CarbonImmutable::parse($old->ultima_listagem)->lt($at->subMinutes(15))) {
            $fields['cobertura_lances'] = 'parcial';
        }
        $fields['estado'] = $this->state($data, $fields, $old);
        $fields['resultado'] = $this->outcome($fields, $old);
        if ($listed) {
            $fields['ultima_listagem'] = $stamp;
            if (! in_array($fields['estado'], ['encerrado', 'cancelado'], true)) {
                $fields['saida_em'] = null;
            }
        } else {
            $fields['ultimo_detalhe'] = $stamp;
            if ($origin === 'fecho') {
                $fields['ultimo_fecho'] = $stamp;
            }
        }
        $payload = $listed ? array_intersect_key($data, array_flip(self::LIST_HASH)) : array_diff_key($data, array_flip(self::IGNORED));
        $hash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        $changed = $hash !== ($listed ? $old?->listagem_hex : $old?->detalhe_hex);
        $fields[$listed ? 'hash_listagem' : 'hash_detalhe'] = $this->binary($hash);

        if ($old) {
            DB::table('evento')->where('id', $old->id)->update($fields);
            $id = (int) $old->id;
        } else {
            $id = DB::table('evento')->insertGetId([...$fields, 'referencia' => $ref, 'primeira_observacao' => $stamp]);
        }
        $this->recordBid($id, $data, $fields, $old, $stamp, $origin);
        if ($listed && $old?->data_fim && isset($fields['data_fim']) &&
            ! CarbonImmutable::parse($old->data_fim)->equalTo(CarbonImmutable::parse($fields['data_fim']))) {
            $diff = ['dataFim' => ['anterior' => $old->data_fim, 'atual' => $fields['data_fim']]];
            DB::table('versao')->insert(['evento_id' => $id, 'observado_em' => $stamp, 'hash' => $this->binary($hash),
                'diff' => json_encode($diff, JSON_THROW_ON_ERROR), 'bruto_uri' => $uri, 'parser_versao' => '1', 'origem' => 'listagem']);
        }
        if ($full && ($changed || ! $old?->tem_ficha_completa)) {
            $this->recordProperty($id, $data);
        }
        if (! $listed && $changed) {
            $this->version($id, $payload, $hash, $uri, $stamp, $data['dataServidor'] ?? null);
            $this->checkLoValues($data);
        }
        if (! $reduced && ($changed || $full)) {
            $this->recordMedia($id, $data, $schedule);
        }
        if ($schedule && $listed && ($changed || ! $fields['tem_ficha_completa'])) {
            $this->tasks->enqueue('detalhe_novo', $ref);
        }
        if ($schedule && $listed && in_array($fields['estado'], ['encerrado', 'cancelado'], true) &&
            ! in_array($old?->estado, ['encerrado', 'cancelado'], true)) {
            $this->tasks->scheduleFinal($ref, $at);
        }

        return DB::table('evento')->find($id);
    }

    private function checkLoValues(array $data): void
    {
        if ($data['modalidadeId'] !== 1 || ($data['valorBase'] ?? 0) <= 0) {
            return;
        }
        foreach (['valorAbertura' => 0.50, 'valorMinimo' => 0.85] as $field => $ratio) {
            if (isset($data[$field]) && abs($data[$field] - round($data['valorBase'] * $ratio, 2)) >= 0.01) {
                $this->signals->raise('valor_lo', $data['referencia'].':'.$field, 'Valor observado diferente da regra de referência LO.', $data['referencia'], $data['id'] ?? null);
            }
        }
    }

    private function fields(array $data, ?object $old, bool $reduced): array
    {
        $fields = [];
        foreach (array_intersect_key($data, self::MAP) as $key => $value) {
            if (! $reduced || $value !== null) {
                $column = self::MAP[$key];
                $fields[$column] = $value;
            }
        }
        foreach (self::TIMESTAMPS as $key => $field) {
            $time = EventTime::parse($data[$key] ?? null);
            if ($time !== null) {
                $fields[$field] = $this->timestamp($time);
            }
        }
        $value = $data['lanceAtual'] ?? null;
        $fields['lance_atual'] = $value > 0 ? $this->money($value) : null;
        if (array_key_exists('lanceAtualId', $data) || $fields['lance_atual'] !== $this->money($old?->lance_atual)) {
            $fields['lance_id_origem'] = $data['lanceAtualId'] ?? null;
        }
        if (isset($data['processo_hmac'])) {
            $fields['processo_hmac'] = $this->binary($data['processo_hmac']);
        }
        $extra = $old ? json_decode($old->extra, true, flags: JSON_THROW_ON_ERROR) : [];
        $extra = array_replace($extra, array_intersect_key($data, array_flip([
            'cerimoniaId', 'cerimoniaData', 'cerimoniaLocal', 'cerimoniaMorada', 'ultimos5m', 'matricula', 'osae360', 'onus', 'anexos', 'visitas',
        ])));
        if (isset($data['campos_extra'])) {
            $extra['campos_extra'] = array_replace($extra['campos_extra'] ?? [], $data['campos_extra']);
        }
        $fields['extra'] = json_encode((object) $extra, JSON_THROW_ON_ERROR);

        return [...$fields, ...$this->relationships($data, $old)];
    }

    private function relationships(array $data, ?object $old): array
    {
        $fields = [];
        foreach (['tipo', 'subtipo', 'tipologia'] as $domain) {
            if (! isset($data[$domain.'Id'])) {
                continue;
            }
            $id = $data[$domain.'Id'];
            if (isset($data[$domain])) {
                DB::table('codigo')->upsert([['dominio' => $domain, 'id' => $id, 'texto' => $data[$domain]]], ['dominio', 'id'], ['texto']);
                DB::table('alerta')->where('tipo', 'codigo_desconhecido')->where('chave', "$domain:$id")
                    ->whereNull('resolvido_em')->update(['resolvido_em' => now()]);
            } elseif (! DB::table('codigo')->where('dominio', $domain)->where('id', $id)->exists()) {
                $this->signals->raise('codigo_desconhecido', "$domain:$id", 'Código sem descrição disponível.', $data['referencia'], $data['id'] ?? null);
            }
        }
        if (isset($data['processoTribunal'])) {
            $key = ['nome' => $data['processoTribunal'], 'comarca_codigo' => $data['processoComarcaCodigo'] ?? null];
            DB::table('tribunal')->upsert([[...$key, 'comarca' => $data['processoComarca'] ?? null]],
                ['nome', 'comarca_codigo'], ['comarca']);
            $fields['tribunal_id'] = DB::table('tribunal')->where($key)->value('id');
        }
        if (($data['gestorId'] ?? 0) > 0) {
            $manager = ['id_origem' => $data['gestorId']];
            foreach (['gestorTipoId' => 'tipo_id', 'gestorTipo' => 'tipo', 'gestorCedula' => 'cedula'] as $key => $column) {
                if (isset($data[$key])) {
                    $manager[$column] = $data[$key];
                }
            }
            DB::table('gestor')->upsert([$manager], ['id_origem'], array_keys($manager));
            $fields['gestor_id'] = DB::table('gestor')->where('id_origem', $data['gestorId'])->value('id');
        }
        if (array_key_exists('coordenadasLAT', $data) || array_key_exists('coordenadasLON', $data)) {
            $fields += $this->properties->coordinates($data, $data['referencia']);
        }
        if ($old === null && ! isset($fields['tipo_id']) && ! ($data['informacaoMinima'] ?? false) && isset($data['moradaConcelho'])) {
            $fields['tipo_id'] = 1;
        }

        return $fields;
    }

    private function state(array $data, array $fields, ?object $old): string
    {
        $end = $fields['data_fim'] ?? $old?->data_fim;
        $initial = $fields['data_fim_inicial'] ?? $old?->data_fim_inicial;
        $extended = $initial !== null && $end !== null && CarbonImmutable::parse($end)->gt(CarbonImmutable::parse($initial));
        $state = match (true) {
            ($data['cancelado'] ?? false) === true => 'cancelado',
            ($data['terminado'] ?? false) === true => 'encerrado',
            $fields['modalidade'] === 1 && $extended => 'em_prorrogacao',
            ($data['iniciado'] ?? false) === true => 'em_curso',
            default => 'anunciado',
        };
        if (in_array($old?->estado, ['encerrado', 'cancelado'], true) && $old->estado !== $state) {
            $this->signals->raise('regressao_estado', $data['referencia'], "Estado alterado de {$old->estado} para $state.", $data['referencia'], $data['id'] ?? null);
        }

        return $state;
    }

    private function outcome(array $fields, ?object $old): ?string
    {
        if ($fields['estado'] !== 'encerrado') {
            return null;
        }
        $minimum = $fields['valor_minimo'] ?? $old?->valor_minimo;

        return match (true) {
            $fields['lance_atual'] === null => 'sem_lance',
            $minimum === null => 'desconhecido',
            $fields['lance_atual'] < $minimum => 'abaixo_minimo',
            default => 'igual_ou_acima_minimo',
        };
    }

    private function recordBid(int $id, array $data, array $fields, ?object $old, string $stamp, string $origin): void
    {
        $amount = $fields['lance_atual'];
        $previousAmount = $this->money($old?->lance_atual);
        $bidId = $data['lanceAtualId'] ?? null;
        if ($amount === null || $amount === $previousAmount) {
            return;
        }
        if ($previousAmount !== null && $amount < $previousAmount) {
            $this->signals->raise('lance_inferior', $data['referencia'], 'O último lance observado diminuiu.', $data['referencia'], $data['id'] ?? null);
        }
        if (DB::table('lance')->where('evento_id', $id)->where('valor', $amount)->exists()) {
            return;
        }
        $end = $fields['data_fim'] ?? $old?->data_fim;
        $previousEnd = $old?->data_fim ?? $fields['data_fim_inicial'] ?? null;
        $extended = $fields['modalidade'] === 1 && $end !== null && $previousEnd !== null &&
            CarbonImmutable::parse($end)->gt(CarbonImmutable::parse($previousEnd));
        DB::table('lance')->insert(['evento_id' => $id, 'valor' => $amount, 'lance_id_origem' => $bidId,
            'visto_antes_em' => $old?->ultima_observacao, 'visto_em' => $stamp, 'data_fim' => $end,
            'submetido_em_inferido' => $extended ? $this->timestamp(CarbonImmutable::parse($end)->subMinutes(5)) : null,
            'origem' => $origin]);
    }

    private function version(int $id, array $payload, string $hash, string $uri, string $stamp, ?string $observed): void
    {
        $previousVersion = DB::table('versao')->where('evento_id', $id)->where('origem', 'detalhe')->where('observado_em', '<=', $stamp)
            ->select('bruto_uri')->selectRaw("encode(hash, 'hex') AS hex")
            ->orderByDesc('observado_em')->orderByDesc('id')->first();
        if ($previousVersion?->hex === $hash) {
            return;
        }
        $previousUri = $previousVersion?->bruto_uri;
        $previous = $previousUri ? array_diff_key($this->archive->read($previousUri), array_flip(self::IGNORED)) : [];
        $diff = [];
        $changes = ($payload['informacaoMinima'] ?? false) ? $payload : $payload + $previous;
        foreach (array_keys($changes) as $name) {
            $before = $previous[$name] ?? null;
            $after = $payload[$name] ?? null;
            if ($before != $after || ($before === null) !== ($after === null)) {
                $diff[$name] = ['anterior' => $before, 'atual' => $after];
            }
        }
        $server = EventTime::parse($observed);
        DB::table('versao')->insert(['evento_id' => $id, 'observado_em' => $stamp, 'data_servidor' => $server ? $this->timestamp($server) : null,
            'hash' => $this->binary($hash), 'diff' => json_encode((object) $diff, JSON_THROW_ON_ERROR), 'bruto_uri' => $uri, 'parser_versao' => '1']);
    }

    private function recordProperty(int $id, array $data): void
    {
        $codes = [];
        $articleCodes = [];
        $count = 0;
        if (array_key_exists('descPredial', $data)) {
            [$codes, $count, $articleCodes] = $this->properties->registry($id, $data['descPredial']);
        } else {
            $codes = DB::table('registo_predial')->where('evento_id', $id)->whereNotNull('dicofre')->pluck('dicofre')->all();
            $articleCodes = DB::table('artigo_matricial')->join('registo_predial', 'registo_predial.id', '=', 'artigo_matricial.registo_predial_id')
                ->where('registo_predial.evento_id', $id)->whereNotNull('artigo_matricial.dicofre')->pluck('artigo_matricial.dicofre')->all();
        }
        $this->properties->territory(DB::table('evento')->find($id), $codes, $articleCodes);
        $this->attributes->extract($id, $data, count($data['descPredial'] ?? []), $count);
        foreach (['onus' => 'onus', 'anexos' => 'anexo', 'visitas' => 'visita'] as $name => $table) {
            if (! array_key_exists($name, $data)) {
                continue;
            }
            DB::table($table)->where('evento_id', $id)->delete();
            foreach ($data[$name] as $entry) {
                DB::table($table)->insert(['evento_id' => $id, 'bruto' => json_encode($entry, JSON_THROW_ON_ERROR)]);
            }
        }
        $this->links->connect($id);
    }

    private function recordMedia(int $id, array $data, bool $schedule): void
    {
        $photos = $data['fotos'] ?? [];
        if (! empty($data['capa']) && ! in_array($data['capa'], array_column($photos, 'image'), true)) {
            array_unshift($photos, ['image' => $data['capa'], 'thumbnail' => null, 'legenda' => null]);
        }
        foreach ($photos as $index => $photo) {
            $key = ['evento_id' => $id, 'caminho' => $photo['image']];
            $row = [...$key, 'miniatura' => $photo['thumbnail'], 'legenda' => $photo['legenda'], 'ordem' => $index];
            if (array_key_exists('fotos', $data)) {
                DB::table('media')->upsert([$row], ['evento_id', 'caminho'], ['miniatura', 'legenda', 'ordem']);
            } else {
                DB::table('media')->insertOrIgnore($row);
            }
            if ($schedule) {
                $media = DB::table('media')->where($key)->whereNull('ficheiro_uri')->whereNull('removido_em')->value('id');
                if ($media !== null) {
                    $this->tasks->enqueue('media', (string) $media);
                }
            }
        }
    }

    private function money(mixed $value): ?string
    {
        return $value === null ? null : number_format((float) $value, 2, '.', '');
    }

    private function binary(string $hex): object
    {
        if (! preg_match('/^[a-f0-9]{64}$/D', $hex)) {
            throw new \InvalidArgumentException('Identificador de arquivo inválido.');
        }

        return DB::raw("decode('$hex','hex')");
    }

    private function timestamp(CarbonImmutable $time): string
    {
        return $time->utc()->format('Y-m-d H:i:s.uP');
    }
}
