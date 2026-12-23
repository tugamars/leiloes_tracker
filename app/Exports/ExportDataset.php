<?php

namespace App\Exports;

use Carbon\CarbonImmutable;

final class ExportDataset
{
    /** @var array<string, array{string, string}> */
    public const COLUMNS = [
        'referencia' => ['text', 'Referência pública do evento.'],
        'modalidade' => ['text', 'LO, leilão eletrónico, ou NP, negociação particular.'],
        'estado' => ['text', 'Estado confirmado ou por confirmar.'],
        'resultado' => ['text', 'Posição do último lance face ao valor mínimo no encerramento.'],
        'titulo' => ['text', 'Título da ficha.'],
        'distrito' => ['text', 'Distrito ou ilha.'],
        'concelho' => ['text', 'Concelho.'],
        'freguesia' => ['text', 'Freguesia.'],
        'dicofre' => ['text', 'Código administrativo de seis algarismos.'],
        'subtipo_id' => ['integer', 'Código de subtipo da fonte.'],
        'tipologia_id' => ['integer', 'Código de tipologia da fonte.'],
        'valor_base' => ['decimal', 'Valor base em euros.'],
        'valor_abertura' => ['decimal', 'Valor de abertura em euros.'],
        'valor_minimo' => ['decimal', 'Valor mínimo em euros.'],
        'lance_atual' => ['decimal', 'Último lance observado em euros.'],
        'area_privativa' => ['decimal', 'Área privativa em metros quadrados.'],
        'area_total' => ['decimal', 'Área total em metros quadrados.'],
        'data_inicio' => ['datetime', 'Início do evento em ISO 8601.'],
        'data_fim_inicial' => ['datetime', 'Fim inicialmente previsto em ISO 8601.'],
        'data_fim' => ['datetime', 'Fim em vigor na fonte em ISO 8601.'],
        'ultima_observacao' => ['datetime', 'Última observação em ISO 8601.'],
        'tem_ficha_completa' => ['boolean', 'Indica que foi recolhida uma ficha completa.'],
        'cobertura_lances' => ['text', 'Desde a publicação, parcial ou apenas lance final.'],
        'latitude' => ['decimal', 'Latitude em graus decimais, WGS 84.'],
        'longitude' => ['decimal', 'Longitude em graus decimais, WGS 84.'],
    ];

    public static function row(object $event): array
    {
        $row = [];

        foreach (self::COLUMNS as $column => [$type]) {
            $value = $column === 'modalidade' ? ((int) $event->modalidade === 1 ? 'LO' : 'NP') : $event->{$column};
            $row[$column] = $value === null ? null : match ($type) {
                'integer' => (int) $value,
                'boolean' => (bool) $value,
                'decimal' => (float) $value,
                'datetime' => CarbonImmutable::parse($value)->tz('Europe/Lisbon')->toIso8601String(),
                default => (string) $value,
            };
        }

        return $row;
    }

    public static function manifest(ExportRequest $export, CarbonImmutable $extractedAt, int $count): array
    {
        $columns = [];

        foreach (self::COLUMNS as $name => [$type, $description]) {
            $columns[$name] = ['tipo' => $type, 'descricao' => $description];
        }

        return [
            'versao' => 1,
            'formato' => $export->formato->value,
            'extraido_em' => $extractedAt->toIso8601String(),
            'eventos' => $count,
            'filtros' => (object) $export->filtros,
            'colunas' => $columns,
            'ausente' => 'Campo vazio no CSV e null no Parquet e GeoJSON.',
            'observacoes' => match ($export->formato) {
                ExportFormat::Csv => 'Alguns textos têm um apóstrofo inicial de proteção ao abrir em folhas de cálculo.',
                ExportFormat::Parquet => 'Valores numéricos decimais em DOUBLE e datas em texto ISO 8601.',
                ExportFormat::GeoJson => 'As coordenadas WGS 84 seguem a ordem longitude, latitude. Eventos sem coordenadas têm geometria nula.',
            },
        ];
    }
}
