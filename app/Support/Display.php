<?php

namespace App\Support;

use Illuminate\Support\Facades\Date;

final class Display
{
    public const STATES = [
        'anunciado' => 'Anunciado',
        'em_curso' => 'Em curso',
        'em_prorrogacao' => 'Em prorrogação',
        'encerrado' => 'Encerrado',
        'cancelado' => 'Cancelado',
        'por_confirmar' => 'Por confirmar',
    ];

    public const COVERAGE = [
        'desde_publicacao' => 'Desde a publicação',
        'parcial' => 'Parcial',
        'so_final' => 'Só o lance final',
    ];

    public static function date(mixed $value, string $format = 'd/m/Y H:i'): string
    {
        return $value === null ? '—' : Date::parse($value)->timezone('Europe/Lisbon')->format($format);
    }

    public static function number(mixed $value, int $decimals = 0): string
    {
        return $value === null ? '—' : number_format((float) $value, $decimals, ',', ' ');
    }

    public static function euro(mixed $value): string
    {
        return $value === null ? '—' : self::number($value, 2).' €';
    }

    public static function modality(int $id): string
    {
        return $id === 1 ? 'LO' : 'NP';
    }

    public static function metric(string $metric, mixed $value): string
    {
        if ($value === null) {
            return '—';
        }

        return match ($metric) {
            'racio_base' => self::number($value, 2).'×',
            'premio_minimo', 'taxa_cancelamento', 'taxa_sem_lance', 'desconto_mercado' => self::number(100 * $value, 1).'%',
            'preco_m2' => self::euro($value).'/m²',
            'prorrogacao_min' => self::number($value, 1).' min',
            default => self::number($value),
        };
    }
}
