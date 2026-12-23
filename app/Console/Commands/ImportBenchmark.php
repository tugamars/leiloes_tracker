<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Throwable;

class ImportBenchmark extends Command
{
    protected $signature = 'archive:ine {ficheiro : CSV de medianas do INE}';

    protected $description = 'Importar referências trimestrais do INE';

    public function handle(): int
    {
        $path = $this->argument('ficheiro');
        if (! is_file($path) || ! is_readable($path)) {
            $this->error('O ficheiro indicado não está disponível.');

            return self::FAILURE;
        }

        $stream = fopen($path, 'rb');
        if ($stream === false) {
            $this->error('Não foi possível ler o ficheiro.');

            return self::FAILURE;
        }

        try {
            $header = fgetcsv($stream, escape: '');
            if (is_array($header)) {
                $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);
            }
            if ($header !== ['dicofre', 'periodo', 'tipologia', 'valor_m2', 'fonte']) {
                throw new InvalidArgumentException('Cabeçalho CSV inválido.');
            }

            $count = DB::transaction(function () use ($stream, $header): int {
                $count = 0;
                while (($row = fgetcsv($stream, escape: '')) !== false) {
                    if ($row === [null]) {
                        continue;
                    }
                    if (count($row) !== count($header)) {
                        throw new InvalidArgumentException('Número de colunas inesperado.');
                    }
                    $data = Validator::make(array_combine($header, $row), [
                        'dicofre' => 'required|regex:/^[0-9]{6}$/D',
                        'periodo' => 'required|regex:/^[0-9]{4}-T[1-4]$/D',
                        'tipologia' => 'required|string|max:255',
                        'valor_m2' => 'required|numeric|gt:0|lt:100000000',
                        'fonte' => 'required|string|starts_with:INE|max:255',
                    ])->validate();
                    DB::table('referencia_mercado')->upsert([$data], ['dicofre', 'periodo', 'tipologia', 'fonte'], ['valor_m2']);
                    $count++;
                }

                return $count;
            });
        } catch (Throwable $exception) {
            $this->error('Importação INE interrompida. Verifique o cabeçalho e a linha de dados.');

            return self::FAILURE;
        } finally {
            fclose($stream);
        }

        $this->info("$count referências processadas.");

        return self::SUCCESS;
    }
}
