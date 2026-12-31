<?php

use App\Collector\Archive;
use App\Collector\ArchiveCatalog;
use App\Collector\Ingest;
use App\Collector\Media;
use App\Collector\Source;
use App\Collector\SourceFailure;
use App\Collector\Sweep;
use App\Collector\Worker;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('collector:sweep', function (Sweep $sweep): int {
    $id = $sweep->start();
    $this->info($id === null ? 'Já existe um varrimento em curso.' : "Varrimento $id agendado.");

    return 0;
})->purpose('Agendar um varrimento completo.');

Artisan::command('collector:plan', function (Worker $worker): int {
    $worker->plan();

    return 0;
})->purpose('Agendar detalhes de rotina e consultas de fecho.');

Artisan::command('collector:work {--once} {--max-time=3600} {--lane=all}', function (Worker $worker): int {
    $lane = $this->option('lane');
    if (! in_array($lane, ['all', 'events', 'media'], true)) {
        $this->error('Indique all, events ou media em --lane.');

        return 1;
    }
    if ($this->option('once')) {
        if (! Cache::has('collector:daily-running')) {
            $worker->runOne($lane);
        }

        return 0;
    }
    $until = microtime(true) + max(1, (int) $this->option('max-time'));
    while (microtime(true) < $until) {
        if (Cache::has('collector:daily-running')) {
            sleep(2);
        } elseif (! $worker->runOne($lane)) {
            usleep(300_000);
        }
    }

    return 0;
})->purpose('Executar tarefas da fila de recolha.');

Artisan::command('collector:detail {referencia}', function (Source $source, Ingest $ingest): int {
    try {
        $item = $source->detail($this->argument('referencia'), false);
        $event = $ingest->detail($item, CarbonImmutable::now('UTC'));
        $this->info("{$event->referencia} · {$event->estado}");

        return 0;
    } catch (SourceFailure $error) {
        $this->error('Pedido sem confirmação: '.$error->reason);

        return 1;
    }
})->purpose('Consultar uma referência conhecida.');

Artisan::command('collector:fixtures', function (Ingest $ingest): int {
    if (app()->isProduction()) {
        $this->error('A importação de demonstração exige um ambiente de desenvolvimento.');

        return 1;
    }
    if (! config('collector.process_hmac_key')) {
        config(['collector.process_hmac_key' => bin2hex(random_bytes(32))]);
    }
    $read = fn (string $file) => json_decode(file_get_contents(base_path("spec/fixtures/$file.json")), true, flags: JSON_THROW_ON_ERROR);
    $at = CarbonImmutable::now('UTC');
    $ingest->listing($read('list-page')['list'], $at, schedule: false);
    foreach (['detail-active', 'detail-ended'] as $name) {
        $ingest->detail($read($name)['item'], $at, schedule: false);
    }
    $this->info('Amostras importadas.');

    return 0;
})->purpose('Importar as amostras anonimizadas sem consultar a fonte.');

Artisan::command('collector:catalog', function (ArchiveCatalog $catalog): void {
    $catalog->snapshot();
})->purpose('Guardar o catálogo de recuperação no disco do arquivo.');

Artisan::command('collector:replay {--catalog : Ler apenas o catálogo e os objetos do arquivo}', function (Archive $archive, ArchiveCatalog $catalog, Ingest $ingest, Media $media): int {
    $url = config('collector.replay_db_url');
    if (! $url) {
        $this->error('Defina COLLECTOR_REPLAY_DB_URL para uma base de dados de destino já migrada e vazia.');

        return 1;
    }
    $default = DB::getDefaultConnection();
    $source = DB::connection($default);
    config(['database.connections.collector_replay' => [...config("database.connections.$default"), 'url' => $url]]);
    $target = DB::connection('collector_replay');
    $offline = $this->option('catalog');
    if ($target->table('evento')->exists() || $target->table('arquivo')->exists() ||
        (! $offline && $target->selectOne('SELECT current_database() AS name')->name === $source->selectOne('SELECT current_database() AS name')->name)) {
        $this->error('Use uma base de destino vazia com um nome distinto.');

        return 1;
    }
    $count = 0;
    $records = $offline ? $catalog->records() : $source->table('arquivo')->lazyById(250)->map(fn ($entry) => (object) ['entrada' => $entry]);
    $target->transaction(function () use ($records, $archive, $ingest, $media, $default, $target, $offline, $source, &$count): void {
        $target->select("SELECT pg_advisory_xact_lock(hashtext('leiloes:replay'))");
        if ($target->table('evento')->exists() || $target->table('arquivo')->exists()) {
            throw new RuntimeException('A base de destino já contém dados.');
        }
        if (! $offline) {
            foreach ($source->table('territorio')->selectRaw('dicofre, distrito, concelho, freguesia, ST_AsEWKT(geom) AS geometria')->orderBy('dicofre')->cursor() as $territory) {
                $target->statement('INSERT INTO territorio VALUES (?, ?, ?, ?, ST_GeomFromEWKT(?)) ON CONFLICT (dicofre) DO NOTHING', array_values((array) $territory));
            }
        }
        foreach ($records as $record) {
            if (isset($record->territorio)) {
                $target->statement('INSERT INTO territorio VALUES (?, ?, ?, ?, ST_GeomFromEWKT(?)) ON CONFLICT (dicofre) DO NOTHING', array_values((array) $record->territorio));

                continue;
            }
            $entry = $record->entrada;
            $data = $archive->read($entry->uri);
            DB::setDefaultConnection('collector_replay');
            try {
                $at = CarbonImmutable::parse($entry->observado_em);
                match ($entry->origem) {
                    'por_confirmar' => $ingest->markUnconfirmed($entry->referencia, $at, $entry->uri),
                    'falha_cobertura' => $ingest->markGap($entry->referencia, $at, $entry->uri),
                    'saidas' => $ingest->archiveDepartures($data, $at, $entry->uri),
                    'media', 'media_removida', 'media_ocultada', 'media_reposta' => $media->restore($entry->origem, $entry->referencia, $entry->observado_em, $entry->uri, $data),
                    default => $ingest->restore($entry->origem, $entry->referencia, $at, $entry->uri, $data),
                };
            } finally {
                DB::setDefaultConnection($default);
            }
            $count++;
        }
    });
    $this->info("$count entradas processadas.");

    return 0;
})->purpose('Reprocessar o arquivo num PostgreSQL secundário.');

Schedule::command('archive:ine-sync')->dailyAt('04:15')->withoutOverlapping(60)->onOneServer();

if (config('collector.enabled')) {
    Schedule::command('collector:daily')->dailyAt('02:00')->onOneServer();
}
