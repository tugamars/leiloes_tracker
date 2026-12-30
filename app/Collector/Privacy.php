<?php

namespace App\Collector;

use Normalizer;
use RuntimeException;

final class Privacy
{
    private const TEXT = [
        'titulo', 'descricao', 'observacoes', 'tipo', 'subtipo', 'tipologia', 'moradaDistrito',
        'moradaConcelho', 'moradaFreguesia', 'morada', 'moradaNumero', 'moradaAndar', 'moradaCP',
        'processoComarca', 'processoComarcaCodigo', 'processoTribunal', 'gestorTipo',
        'gestorCedula', 'cerimoniaLocal', 'cerimoniaMorada', 'matricula', 'osae360',
    ];

    private const NUMERIC = [
        'lanceAtual', 'valorBase', 'valorMinimo', 'valorAbertura', 'ivaPercentagem',
        'areaUtilPrivativa', 'areaUtilDependente', 'areaTotal', 'coordenadasLAT', 'coordenadasLON',
    ];

    private const IDS = [
        'id', 'origem', 'verbaId', 'modalidadeId', 'tipoId', 'subtipoId', 'tipologiaId',
        'lanceAtualId', 'gestorId', 'gestorTipoId', 'cerimoniaId',
    ];

    private const FLAGS = ['iniciado', 'terminado', 'cancelado', 'ivaCobrar', 'ultimos5m', 'informacaoMinima'];

    private const TIMES = ['dataPublicacao', 'dataInicio', 'dataFim', 'dataFimInicial', 'dataServidor', 'dataAtualizacao', 'cerimoniaData'];

    private const OMITTED = [
        'executados', 'gestorNome', 'gestorEmail', 'gestorTelefone', 'gestorFax', 'gestorMorada',
        'gestorHorario', 'gestorComarca', 'gestorTribunal', 'favorito', 'licitado', 'primeiraProposta',
        'infoEnviados', 'infoRespondidos', 'processoId', 'processoNumero',
    ];

    public function sanitize(array $item, bool $quarantine = false): array
    {
        $executados = $item['executados'] ?? null;
        $executados = is_string($executados) ? json_decode($executados, true) : $executados;
        $people = is_array($executados) ? array_column($executados, 'nome') : [];
        $people[] = $item['gestorNome'] ?? null;
        $names = $this->names($people);
        $safe = [];

        if (is_string($item['referencia'] ?? null) && preg_match('/^(LO|NP)[0-9]{1,30}$/D', $item['referencia'])) {
            $safe['referencia'] = $item['referencia'];
        }

        foreach (array_intersect_key($item, array_flip(self::TEXT)) as $key => $value) {
            $safe[$key] = $this->text($value, $names);
        }

        foreach (array_intersect_key($item, array_flip(self::IDS)) as $key => $value) {
            $safe[$key] = filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);
        }

        foreach (array_intersect_key($item, array_flip(self::NUMERIC)) as $key => $value) {
            $safe[$key] = is_numeric($value) && is_finite((float) $value) ? (float) $value : null;
        }

        foreach (array_intersect_key($item, array_flip(self::FLAGS)) as $key => $value) {
            $safe[$key] = is_bool($value) ? $value : null;
        }

        foreach (array_intersect_key($item, array_flip(self::TIMES)) as $key => $value) {
            $safe[$key] = is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})?$/D', $value)
                ? $value : null;
        }

        if (is_array($executados)) {
            $safe['num_executados'] = min(count($executados), 32767);
        }

        if (! $quarantine && is_string($item['processoNumero'] ?? null) && trim($item['processoNumero']) !== '') {
            $key = config('collector.process_hmac_key');
            if (! is_string($key) || $key === '') {
                throw new RuntimeException('Defina PROCESS_HMAC_KEY antes da recolha.');
            }
            $process = preg_replace('/\s+/u', '', mb_strtoupper($item['processoNumero']));
            $safe['processo_hmac'] = hash_hmac('sha256', $process, $key);
        }

        if (array_key_exists('capa', $item)) {
            $safe['capa'] = $this->path($item['capa']);
        }

        foreach (['fotos', 'descPredial', 'onus', 'anexos', 'visitas'] as $key) {
            if (is_array($item[$key] ?? null)) {
                $safe[$key] = $this->collection($key, $item[$key], $names);
            }
        }
        foreach (array_diff(array_keys($item), $this->knownFields()) as $key) {
            if ($this->safeUnknownKey($key) && is_bool($item[$key])) {
                $safe['campos_extra'][$key] = $item[$key];
            }
        }

        return $safe;
    }

    public function unknown(array $item): array
    {
        return array_map(
            fn ($key) => $this->safeUnknownKey($key) ? $key : hash('sha256', (string) $key),
            array_diff(array_keys($item), $this->knownFields()),
        );
    }

    private function knownFields(): array
    {
        return [
            ...self::TEXT, ...self::NUMERIC, ...self::IDS, ...self::FLAGS, ...self::TIMES, ...self::OMITTED,
            'referencia', 'capa', 'fotos', 'descPredial', 'onus', 'anexos', 'visitas',
        ];
    }

    private function safeUnknownKey(mixed $key): bool
    {
        return is_string($key) && preg_match('/^[a-zA-Z][a-zA-Z_]{1,60}$/D', $key) &&
            ! preg_match('/nome|email|telefone|nif|morada|contacto|pessoa|executad|gestor|token|sessao|senha|processo|identifica|nascimento/i', $key);
    }

    public function path(mixed $value): ?string
    {
        return is_string($value) && preg_match('~^files/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+\.(?:jpe?g|png|webp|gif)$~iD', $value)
            ? $value : null;
    }

    private function collection(string $key, array $items, array $names): array
    {
        $result = [];
        foreach ($items as $item) {
            if ($key === 'fotos' && is_array($item) && ($path = $this->path($item['image'] ?? null))) {
                $result[] = ['image' => $path, 'thumbnail' => $this->path($item['thumbnail'] ?? null),
                    'legenda' => $this->text($item['legenda'] ?? null, $names)];
            } elseif ($key === 'descPredial' && is_array($item)) {
                $registered = $this->record($item, $names);
                $registered['id'] = filter_var($item['id'] ?? null, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);
                $registered['artigos'] = [];
                foreach ((array) ($item['artigos'] ?? []) as $article) {
                    if (is_array($article)) {
                        $registered['artigos'][] = $this->record($article, $names);
                    }
                }
                $result[] = $registered;
            } elseif (in_array($key, ['onus', 'anexos', 'visitas'], true)) {
                $fields = is_array($item) ? array_intersect_key($item, array_flip(['titulo', 'descricao', 'observacoes', 'legenda'])) : ['descricao' => $item];
                $clean = array_filter(array_map(fn ($value) => $this->text($value, $names), $fields));
                if ($clean !== []) {
                    $result[] = $clean;
                }
            }
        }

        return $result;
    }

    private function record(array $item, array $names): array
    {
        return array_map(
            fn ($value) => $this->text($value, $names),
            array_intersect_key($item, array_flip(['numero', 'fracao', 'tipo', 'distritoDesc', 'concelhoDesc', 'freguesiaDesc'])),
        );
    }

    private function names(array $people): array
    {
        $patterns = [];
        foreach ($people as $person) {
            if (! is_string($person)) {
                continue;
            }
            $person = trim($this->fold($person));
            if (mb_strlen($person) >= 3 && mb_strlen($person) <= 200) {
                $patterns[] = preg_replace('/\s+/u', '\\s+', preg_quote($person, '~'));
            }
        }

        return $patterns;
    }

    private function fold(string $value): string
    {
        return preg_replace('/\p{Mn}+/u', '', Normalizer::normalize($value, Normalizer::FORM_D) ?: $value) ?? $value;
    }

    private function text(mixed $value, array $names): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        $value = trim(strip_tags(html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $value = str_replace("\0", '', $value);
        if ($value === '') {
            return null;
        }

        if ($names !== []) {
            preg_match_all('/\X/u', $value, $characters, PREG_OFFSET_CAPTURE);
            $folded = '';
            $offsets = [];
            foreach ($characters[0] as [$character, $offset]) {
                $plain = $this->fold($character);
                $offsets[strlen($folded)] = $offset;
                $folded .= $plain;
            }
            $offsets[strlen($folded)] = strlen($value);
            preg_match_all('~(?<![\p{L}\p{N}])(?:'.implode('|', $names).')(?![\p{L}\p{N}])~iu', $folded, $matches, PREG_OFFSET_CAPTURE);
            foreach (array_reverse($matches[0]) as [$name, $start]) {
                if (isset($offsets[$start], $offsets[$start + strlen($name)])) {
                    $value = substr_replace($value, '[nome]', $offsets[$start], $offsets[$start + strlen($name)] - $offsets[$start]);
                }
            }
        }
        $value = preg_replace('/[\w.+-]+@[\w-]+(?:\.[\w-]+)+/u', '[email]', $value);
        $value = preg_replace('/\bNIF\s*[:º.º-]*\s*\d(?:[ .-]?\d){8}\b/iu', 'NIF [nif]', $value);
        $value = preg_replace_callback('/(?<!\d)(?<!\d[.,])\d{9}(?!\d|[.,]\d)/u', function (array $match): string {
            $digits = str_split($match[0]);
            $sum = 0;
            foreach (array_slice($digits, 0, 8) as $index => $digit) {
                $sum += (9 - $index) * (int) $digit;
            }

            return ((11 - $sum % 11) % 11) % 10 === (int) $digits[8] ? '[nif]' : $match[0];
        }, $value);

        return preg_replace('/(?<!\d)(?<!\d[.,])(?:\+351[ .-]?)?[29]\d{2}[ -]?\d{3}[ -]?\d{3}(?!\d|[.,]\d)/u', '[telefone]', $value);
    }
}
