<?php

namespace Tests\Unit;

use App\Exports\DatasetWriter;
use App\Exports\ExportDataset;
use App\Exports\ExportFormat;
use Flow\Parquet\Reader;
use PHPUnit\Framework\TestCase;

class ExportWriterTest extends TestCase
{
    public function test_it_writes_readable_csv_parquet_and_geojson_with_nullable_values(): void
    {
        $columns = array_keys(ExportDataset::COLUMNS);
        $event = array_replace(array_fill_keys($columns, null), [
            'referencia' => 'LO123',
            'modalidade' => 1,
            'titulo' => '=1+2',
            'valor_base' => '1234.56',
            'latitude' => '38.7223',
            'longitude' => '-9.1393',
            'tem_ficha_completa' => true,
        ]);
        $row = ExportDataset::row((object) $event);
        $noCoordinates = array_replace($row, ['referencia' => 'LO124', 'latitude' => null, 'longitude' => null]);
        $writer = new DatasetWriter;
        $path = tempnam(sys_get_temp_dir(), 'leiloes-test-');
        self::assertIsString($path);

        try {
            self::assertSame(1, $writer->write($path, ExportFormat::Csv, [$row]));
            $stream = fopen($path, 'rb');
            self::assertIsResource($stream);
            try {
                self::assertSame($columns, fgetcsv($stream, escape: ''));
                $csv = array_combine($columns, fgetcsv($stream, escape: ''));
                self::assertSame("'=1+2", $csv['titulo']);
                self::assertSame('', $csv['lance_atual']);
                self::assertSame('true', $csv['tem_ficha_completa']);
            } finally {
                fclose($stream);
            }

            self::assertSame(2, $writer->write($path, ExportFormat::GeoJson, [$row, $noCoordinates]));
            $geoJson = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('FeatureCollection', $geoJson['type']);
            self::assertSame([-9.1393, 38.7223], $geoJson['features'][0]['geometry']['coordinates']);
            self::assertNull($geoJson['features'][1]['geometry']);

            self::assertSame(1, $writer->write($path, ExportFormat::Parquet, [$row]));
            $parquet = Reader::php()->read($path);
            try {
                self::assertSame($row, iterator_to_array($parquet->values(), false)[0]);
            } finally {
                $parquet->close();
            }
        } finally {
            unlink($path);
        }
    }

    public function test_empty_parquet_preserves_the_dataset_schema(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'leiloes-test-');
        self::assertIsString($path);

        try {
            self::assertSame(0, (new DatasetWriter)->write($path, ExportFormat::Parquet, []));
            $parquet = Reader::php()->read($path);
            try {
                self::assertSame([], iterator_to_array($parquet->values()));
            } finally {
                $parquet->close();
            }
        } finally {
            unlink($path);
        }
    }
}
