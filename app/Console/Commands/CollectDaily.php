<?php

namespace App\Console\Commands;

use App\Collector\ArchiveCatalog;
use App\Collector\Sweep;
use App\Collector\Worker;
use App\Collector\Signals;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class CollectDaily extends Command
{
    protected $signature = 'collector:daily';

    protected $description = 'Executar uma recolha diária e guardar o catálogo';

    public function handle(Sweep $sweep, Worker $worker, ArchiveCatalog $catalog, Signals $signals): int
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
            Cache::put('collector:daily-running', true, 1800);
            $deadline = microtime(true) + 24 * 60;
            $worker->plan();
            $sweep->start();
            $processed = 0;
            while (microtime(true) < $deadline) {
                if ($worker->runOne('events')) {
                    $processed++;
                    continue;
                }
                $active = DB::table('tarefa')->where('tipo', '!=', 'media')->where('executar_em', '<=', now())
                    ->where('tentativas', '<', config('collector.attempts'))->exists();
                if (! $active) {
                    break;
                }
                usleep(300_000);
            }
            $catalog->snapshot();
            $this->info("Tarefas processadas: $processed.");

            $unfinished = DB::table('varrimento')->whereNull('terminado_em')->exists();
            $lastFailed = DB::table('varrimento')->orderByDesc('id')->value('erro') !== null;
            $due = DB::table('tarefa')->where('tipo', '!=', 'media')->where('executar_em', '<=', now())->exists();
            $media = DB::table('tarefa')->where('tipo', 'media')->where('executar_em', '<=', now());
            $mediaCount = (clone $media)->count();
            $mediaFailed = DB::table('tarefa')->where('tipo', 'media')->where('tentativas', '>=', config('collector.attempts'))->count();
            $oldest = (clone $media)->min('executar_em');
            $this->info("Fotografias pendentes: $mediaCount. Falhadas: $mediaFailed. Mais antiga: ".($oldest ?? '—').'.');
            if ($mediaFailed > 0 || $mediaCount >= config('collector.media_backlog_limit') ||
                ($oldest && \Illuminate\Support\Carbon::parse($oldest)->lte(now()->subHours(config('collector.media_backlog_hours'))))) {
                $signals->raise('atraso_media', 'fila', "Fotografias pendentes: $mediaCount. Falhadas: $mediaFailed. Mais antiga: ".($oldest ?? '—').'.');
            }
            if ($unfinished || $lastFailed || $due) {
                $this->error('A recolha ficou incompleta. Consulte as tarefas e os alertas.');

                return self::FAILURE;
            }

            return self::SUCCESS;
        } finally {
            Cache::forget('collector:daily-running');
            $lock->release();
        }
    }
}
