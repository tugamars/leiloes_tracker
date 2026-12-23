<?php

namespace App\Collector;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class Sweep
{
    public function __construct(
        private readonly Source $source,
        private readonly Ingest $ingest,
        private readonly Tasks $tasks,
        private readonly Signals $signals,
    ) {}

    public function start(): ?int
    {
        return DB::transaction(function (): ?int {
            DB::select("SELECT pg_advisory_xact_lock(hashtext('leiloes:varrimento'))");
            if (DB::table('varrimento')->whereNull('terminado_em')->exists()) {
                return null;
            }
            $id = DB::table('varrimento')->insertGetId(['iniciado_em' => DB::raw('clock_timestamp()')]);
            $this->tasks->enqueue('varrimento', "$id:0");

            return $id;
        });
    }

    public function page(string $key): void
    {
        [$id, $offset] = array_map('intval', explode(':', $key, 2));
        $run = DB::table('varrimento')->find($id);
        if ($run === null || $run->terminado_em !== null) {
            return;
        }
        $page = $this->source->listing($offset);
        $at = CarbonImmutable::now('UTC');
        DB::transaction(function () use ($id, $offset, $page, $at): void {
            $run = DB::table('varrimento')->where('id', $id)->lockForUpdate()->first();
            if ($run === null || $run->terminado_em !== null) {
                return;
            }
            $items = array_column($page['list'], null, 'referencia');
            $seen = DB::table('evento')->whereIn('referencia', array_keys($items))
                ->where('ultima_listagem', '>=', $run->iniciado_em)->pluck('referencia')->all();
            $items = array_values(array_diff_key($items, array_fill_keys($seen, true)));
            if ($items !== []) {
                $this->ingest->listing($items, $at);
            }
            $total = $page['pagination']['total'];
            $next = $offset + (int) config('collector.page_size');
            DB::table('varrimento')->where('id', $id)->update(['total' => $total, 'vistos' => $run->vistos + count($items)]);
            if ($next < $total) {
                $this->tasks->enqueue('varrimento', "$id:$next");

                return;
            }
            $this->finish($run, $total, $at);
        }, 3);
    }

    public function fail(string $key): void
    {
        [$id] = explode(':', $key);
        DB::table('varrimento')->where('id', $id)->whereNull('terminado_em')
            ->update(['terminado_em' => now(), 'erro' => 'pagina_falhou']);
        $this->signals->raise('varrimento', $id, 'O varrimento terminou com uma página por confirmar.');
    }

    private function finish(object $run, int $total, CarbonImmutable $at): void
    {
        $previousTotal = DB::table('varrimento')->where('id', '<', $run->id)->whereNotNull('terminado_em')
            ->whereNull('erro')->orderByDesc('id')->value('total');
        if ($previousTotal > 0 && $total < $previousTotal * 0.70) {
            $this->signals->raise('queda_listagem', 'varrimento', 'O total da listagem caiu mais de 30% face ao varrimento anterior.');
        }
        DB::table('varrimento')->where('id', $run->id)->update(['terminado_em' => $at]);

        $departures = [];
        DB::table('evento')->where('tipo_id', 1)->whereNotNull('ultima_listagem')->whereNull('saida_em')
            ->where('ultima_listagem', '<', $run->iniciado_em)->where('primeira_observacao', '<', $run->iniciado_em)
            ->whereNotIn('estado', ['encerrado', 'cancelado'])->orderBy('id')->chunkById(250, function ($events) use ($at, $run, &$departures): void {
                foreach ($events as $event) {
                    if (DB::table('evento')->where('id', $event->id)->whereNull('saida_em')
                        ->where('ultima_listagem', '<', $run->iniciado_em)->update(['saida_em' => $at])) {
                        $departures[] = $event->referencia;
                        $this->scheduleFinal($event->referencia, $at);
                    }
                }
            });
        $this->ingest->archiveDepartures($departures, $at);
    }

    public function scheduleFinal(string $reference, CarbonImmutable $anchor, int $start = 0): void
    {
        foreach (config('collector.final_checks') as $index => $seconds) {
            if ($index >= $start) {
                $this->tasks->enqueue('final', "$reference:$index", $anchor->addSeconds($seconds));
            }
        }
    }
}
