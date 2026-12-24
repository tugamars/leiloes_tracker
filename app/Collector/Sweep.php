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
        if ($run === null || $run->terminado_em !== null || ($run->ultimo_offset !== null && $offset <= $run->ultimo_offset)) {
            return;
        }
        $page = $this->source->listing($offset);
        $at = CarbonImmutable::now('UTC');
        DB::transaction(function () use ($id, $offset, $page, $at): void {
            $run = DB::table('varrimento')->where('id', $id)->lockForUpdate()->first();
            if ($run === null || $run->terminado_em !== null || ($run->ultimo_offset !== null && $offset <= $run->ultimo_offset)) {
                return;
            }
            $references = array_unique(array_column($page['list'], 'referencia'));
            $seen = DB::table('evento')->whereIn('referencia', $references)
                ->where('ultima_listagem', '>=', $run->iniciado_em)->pluck('referencia')->all();
            $this->ingest->listing($page['list'], $at);
            $seenCount = $run->vistos + count(array_diff($references, $seen));
            $reportedTotal = $page['pagination']['total'];
            $total = max($run->total ?? 0, $reportedTotal);
            $next = $offset + (int) config('collector.page_size');
            DB::table('varrimento')->where('id', $id)->update(['total' => $total, 'vistos' => $seenCount, 'ultimo_offset' => $offset]);
            if ($next < $reportedTotal) {
                $this->tasks->enqueue('varrimento', "$id:$next");

                return;
            }
            if ($seenCount * 100 < $total * 99) {
                DB::table('varrimento')->where('id', $id)->update(['terminado_em' => $at, 'erro' => 'cobertura_insuficiente']);
                $this->signals->raise('varrimento', (string) $id, "Cobertura insuficiente: $seenCount de $total referências.");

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
                        $this->tasks->scheduleFinal($event->referencia, $at);
                    }
                }
            });
        $this->ingest->archiveDepartures($departures, $at);
    }

    public function markInterruptedCoverage(CarbonImmutable $now): void
    {
        $last = DB::table('varrimento')->whereNotNull('terminado_em')->whereNull('erro')->max('terminado_em');
        $cutoff = $now->subMinutes(15);
        if ($last !== null && CarbonImmutable::parse($last)->gte($cutoff)) {
            return;
        }

        DB::table('evento')->where('cobertura_lances', 'desde_publicacao')
            ->whereNotIn('estado', ['encerrado', 'cancelado'])
            ->where('primeira_observacao', '<', $cutoff)
            ->where('ultima_observacao', '<', $cutoff)
            ->select('id', 'referencia')->chunkById(250, function ($events) use ($now): void {
                foreach ($events as $event) {
                    $this->ingest->markGap($event->referencia, $now);
                }
            });
    }
}
