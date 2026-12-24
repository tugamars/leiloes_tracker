<?php

namespace App\Console\Commands;

use App\Collector\ArchiveCatalog;
use App\Collector\Sweep;
use App\Collector\Worker;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class CollectDaily extends Command
{
    protected $signature = 'collector:daily';

    protected $description = 'Executar uma recolha diária e guardar o catálogo';

    public function handle(Sweep $sweep, Worker $worker, ArchiveCatalog $catalog): int
    {
        if (! config('collector.enabled') || ! config('collector.process_hmac_key') || config('leiloes.storage_disk') === 'local') {
            $this->error('Configure a recolha, a chave HMAC e armazenamento persistente.');

            return self::FAILURE;
        }

        $lock = Cache::lock('collector:daily', 1800);
        if (! $lock->get()) {
            $this->error('Já existe uma recolha diária em execução.');

            return self::FAILURE;
        }

        try {
            $deadline = microtime(true) + 24 * 60;
            $worker->plan();
            $sweep->start();
            $processed = 0;
            while (microtime(true) < $deadline && $worker->runOne()) {
                $processed++;
            }
            $catalog->snapshot();
            $this->info("Tarefas processadas: $processed.");

            $unfinished = DB::table('varrimento')->whereNull('terminado_em')->exists();
            $lastFailed = DB::table('varrimento')->orderByDesc('id')->value('erro') !== null;
            $due = DB::table('tarefa')->where('executar_em', '<=', now())
                ->where('tentativas', '<', config('collector.attempts'))->exists();
            if ($unfinished || $lastFailed || $due) {
                $this->error('A recolha ficou incompleta. Consulte as tarefas e os alertas.');

                return self::FAILURE;
            }

            return self::SUCCESS;
        } finally {
            $lock->release();
        }
    }
}
