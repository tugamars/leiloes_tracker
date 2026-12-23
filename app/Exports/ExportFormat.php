<?php

namespace App\Exports;

enum ExportFormat: string
{
    case Csv = 'csv';
    case Parquet = 'parquet';
    case GeoJson = 'geojson';

    public function label(): string
    {
        return match ($this) {
            self::Csv => 'CSV',
            self::Parquet => 'Parquet',
            self::GeoJson => 'GeoJSON',
        };
    }

    public function contentType(): string
    {
        return match ($this) {
            self::Csv => 'text/csv; charset=UTF-8',
            self::Parquet => 'application/vnd.apache.parquet',
            self::GeoJson => 'application/geo+json',
        };
    }
}
