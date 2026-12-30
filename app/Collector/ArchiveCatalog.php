<?php

namespace App\Collector;

use Generator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

final class ArchiveCatalog
{
    public const PATH = 'arquivo/catalogo.jsonl';

    public function snapshot(): void
    {
        $stream = tmpfile();
        if ($stream === false) {
            throw new RuntimeException('Não foi possível criar o catálogo.');
        }

        try {
            DB::transaction(function () use ($stream): void {
                if (DB::transactionLevel() === 1) {
                    DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                }
                $territories = DB::table('territorio')->select('dicofre', 'distrito', 'concelho', 'freguesia')
                    ->selectRaw('ST_AsEWKT(geom) AS geometria')->orderBy('dicofre')->cursor();
                foreach ($territories as $territory) {
                    $this->write($stream, ['territorio' => $territory]);
                }
                foreach (DB::table('arquivo')->lazyById(250) as $entry) {
                    $this->write($stream, ['entrada' => $entry]);
                }
                $this->write($stream, ['fim' => true]);
            });
            rewind($stream);
            if (! Storage::disk(config('leiloes.storage_disk', 'local'))->put(self::PATH, $stream)) {
                throw new RuntimeException('Não foi possível guardar o catálogo.');
            }
        } finally {
            fclose($stream);
        }
    }

    public function records(): Generator
    {
        $stream = Storage::disk(config('leiloes.storage_disk', 'local'))->readStream(self::PATH);
        if (! is_resource($stream)) {
            throw new RuntimeException('Catálogo de arquivo indisponível.');
        }
        try {
            while (($line = fgets($stream)) !== false) {
                $record = json_decode($line, flags: JSON_THROW_ON_ERROR);
                if (($record->fim ?? false) === true && fgets($stream) === false && feof($stream)) {
                    return;
                }
                if (! isset($record->territorio) && ! isset($record->entrada)) {
                    break;
                }
                yield $record;
            }
            throw new RuntimeException('Catálogo de arquivo incompleto.');
        } finally {
            fclose($stream);
        }
    }

    private function write($stream, array $record): void
    {
        $line = json_encode($record, JSON_THROW_ON_ERROR)."\n";
        if (fwrite($stream, $line) !== strlen($line)) {
            throw new RuntimeException('Não foi possível escrever no catálogo.');
        }
    }
}
