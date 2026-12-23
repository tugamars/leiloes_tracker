<?php

namespace App\Exports;

use Flow\Filesystem\Path;
use Flow\Filesystem\Stream\NativeLocalDestinationStream;
use Flow\Parquet\ParquetFile\Schema;
use Flow\Parquet\ParquetFile\Schema\FlatColumn;
use Flow\Parquet\Writer;
use RuntimeException;

final class DatasetWriter
{
    public function write(string $path, ExportFormat $format, iterable $rows): int
    {
        if ($format === ExportFormat::Parquet) {
            return $this->parquet($path, $rows);
        }

        $file = fopen($path, 'wb');

        if ($file === false) {
            throw new RuntimeException('Não foi possível abrir o ficheiro temporário da exportação.');
        }

        try {
            return $format === ExportFormat::Csv ? $this->csv($file, $rows) : $this->geoJson($file, $rows);
        } finally {
            fclose($file);
        }
    }

    private function csv($file, iterable $rows): int
    {
        $count = 0;
        $this->csvLine($file, array_keys(ExportDataset::COLUMNS));

        foreach ($rows as $row) {
            $this->csvLine($file, array_map(static function (mixed $value): mixed {
                if (is_string($value) && preg_match('/^(?:[\t\r\n]|\s*[=+\-@＝＋－＠])/u', $value)) {
                    return "'".$value;
                }

                return is_bool($value) ? ($value ? 'true' : 'false') : $value;
            }, $row));

            $count++;
        }

        return $count;
    }

    private function csvLine($file, array $values): void
    {
        if (fputcsv($file, $values, escape: '', eol: "\r\n") === false) {
            throw new RuntimeException('Não foi possível gravar uma linha da exportação CSV.');
        }
    }

    private function geoJson($file, iterable $rows): int
    {
        $count = 0;
        $this->text($file, '{"type":"FeatureCollection","features":[');

        foreach ($rows as $row) {
            $geometry = null;

            if ($row['longitude'] !== null && $row['latitude'] !== null) {
                $geometry = ['type' => 'Point', 'coordinates' => [$row['longitude'], $row['latitude']]];
            }

            $feature = [
                'type' => 'Feature',
                'id' => $row['referencia'],
                'geometry' => $geometry,
                'properties' => $row,
            ];
            $json = json_encode($feature, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $this->text($file, ($count ? ',' : '').$json);
            $count++;
        }

        $this->text($file, ']}');

        return $count;
    }

    private function text($file, string $text): void
    {
        if (fwrite($file, $text) !== strlen($text)) {
            throw new RuntimeException('Não foi possível gravar a exportação GeoJSON.');
        }
    }

    private function parquet(string $path, iterable $rows): int
    {
        $columns = [];

        foreach (ExportDataset::COLUMNS as $name => [$type]) {
            $columns[] = match ($type) {
                'integer' => FlatColumn::int64($name),
                'boolean' => FlatColumn::boolean($name),
                'decimal' => FlatColumn::double($name),
                default => FlatColumn::string($name),
            };
        }

        $writer = Writer::php();
        $writer->openForStream(NativeLocalDestinationStream::openBlank(Path::from($path)), Schema::with(...$columns));
        $batch = [];
        $count = 0;

        try {
            foreach ($rows as $row) {
                $batch[] = $row;
                $count++;

                if (count($batch) === 1000) {
                    $writer->writeBatch($batch);
                    $batch = [];
                }
            }

            if ($batch !== []) {
                $writer->writeBatch($batch);
            }
        } finally {
            $writer->close();
        }

        return $count;
    }
}
