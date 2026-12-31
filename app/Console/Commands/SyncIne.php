<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use JsonMachine\RecursiveItems;
use RuntimeException;
use Throwable;

class SyncIne extends Command
{
    protected $signature = 'archive:ine-sync {--dry-run}';

    protected $description = 'Sincronizar as medianas de venda por território e tipologia do INE';

    public function handle(): int
    {
        $status = self::SUCCESS;
        foreach (['0012234', '0012241'] as $id) {
            try {
                $this->sync($id);
            } catch (Throwable $e) {
                report($e);
                $this->error("INE $id: ".$e->getMessage());
                $status = self::FAILURE;
            }
        }

        return $status;
    }

    private function sync(string $id): void
    {
        $client = Http::connectTimeout(10)->timeout(120)->retry(3, 3000);
        if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')) {
            $client->withOptions(['curl' => [CURLOPT_SSL_OPTIONS => CURLSSLOPT_NATIVE_CA]]);
        }
        $stream = $client
            ->get('https://www.ine.pt/ine/json_indicador/pindica.jsp', [
                'op' => 2, 'varcd' => $id, 'Dim1' => 'T', 'lang' => 'PT',
            ])->throw()->resource();
        rewind($stream);

        $source = "INE $id NUTS2024";
        $count = 0;
        $write = ! $this->option('dry-run');
        $process = function () use ($stream, $source, $id, $write, &$count) {
            $data = $this->quarters($stream, $id);
            foreach ($data as $label => $observations) {
                if (! preg_match('/^([1-4])\.º Trimestre de (\d{4})$/u', $label, $match)) {
                    throw new RuntimeException("Período desconhecido: $label");
                }
                $period = "$match[2]-T$match[1]";
                $rows = [];
                foreach ($observations as $item) {
                    $item = iterator_to_array($item);
                    if (! preg_match('/^[A-Z0-9]{3}(\d{4}|\d{6})$/D', $item['geocod'], $geo)
                        || ! is_numeric($item['valor'] ?? null) || $item['valor'] <= 0) {
                        continue;
                    }
                    $type = $id === '0012234'
                        ? ($item['dim_3_t'] === 'Total' ? 'total' : null)
                        : match ($item['dim_3']) {
                            '1' => 'T0 ou T1', '2' => 'T2', '3' => 'T3', '4' => 'T4 ou mais', 'T' => null,
                        };
                    if ($type !== null) {
                        $rows[] = ['dicofre' => $geo[1], 'periodo' => $period, 'tipologia' => $type,
                            'valor_m2' => $item['valor'], 'fonte' => $source];
                    }
                }
                if (! $rows) {
                    throw new RuntimeException("Sem valores válidos em $period.");
                }
                $count += count($rows);
                if ($write) {
                    DB::table('referencia_mercado')->where('fonte', $source)->where('periodo', $period)->delete();
                    foreach (array_chunk($rows, 500) as $batch) {
                        DB::table('referencia_mercado')->insert($batch);
                    }
                }
            }
            return $data->getReturn();
        };
        $latest = $write ? DB::transaction($process) : $process();
        $this->info("$source: $count referências até $latest");
    }

    private function quarters($stream, string $id): \Generator
    {
        $metadata = [];
        $periods = [];
        foreach (RecursiveItems::fromStream($stream, ['pointer' => '/0']) as $key => $value) {
            if ($key === 'Dados' && $value instanceof RecursiveItems) {
                foreach ($value as $label => $observations) {
                    $periods[$label] = true;
                    yield $label => $observations;
                }
            } elseif ($key === 'IndicadorCod' || $key === 'UltimoPref') {
                $metadata[$key] = $value;
            }
        }
        if (($metadata['IndicadorCod'] ?? null) !== $id || ! isset($periods[$metadata['UltimoPref'] ?? ''])) {
            throw new RuntimeException('Resposta incompleta do INE.');
        }

        return $metadata['UltimoPref'];
    }
}
