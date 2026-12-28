<?php

namespace App\Collector;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class Worker
{
    public function __construct(
        private readonly Tasks $tasks,
        private readonly Sweep $sweep,
        private readonly Source $source,
        private readonly Ingest $ingest,
        private readonly Media $media,
        private readonly Signals $signals,
    ) {}

    public function runOne(string $lane = 'all'): bool
    {
        if ((int) Cache::get('collector:paused', 0) > time() || ($task = $this->tasks->claim($lane)) === null) {
            return false;
        }
        try {
            $next = match ($task->tipo) {
                'varrimento' => $this->sweepPage($task->chave),
                'media' => $this->collectMedia($task->chave),
                default => $this->collectEvent($task),
            };
            $this->tasks->complete($task, $next);
        } catch (Throwable $error) {
            DB::transaction(function () use ($task, $error): void {
                if (! $this->tasks->fail($task, $error)) {
                    return;
                }
                if ($task->tipo === 'varrimento') {
                    $this->sweep->fail($task->chave);
                }
                $this->signals->raise('tarefa_falhou', "$task->tipo:$task->chave", 'Foram esgotadas as tentativas de recolha.');
            });
            if (! $error instanceof SourceFailure) {
                Log::error('Falha interna do coletor', ['tipo' => $task->tipo, 'id' => $task->id, 'excecao' => $error::class]);
            }
        }

        return true;
    }

    public function plan(): void
    {
        $now = CarbonImmutable::now('UTC');
        $this->sweep->markInterruptedCoverage($now);
        DB::table('tarefa')->where('tipo', 'media')->where('tentativas', '>=', config('collector.attempts'))
            ->where('executar_em', '<=', $now)->select('id', 'chave')->chunkById(250, function ($tasks): void {
                foreach ($tasks as $task) {
                    $this->tasks->enqueue('media', $task->chave);
                }
            });
        DB::table('evento')->where('tipo_id', 1)->whereNotIn('estado', ['encerrado', 'cancelado', 'por_confirmar'])
            ->where(function ($query) use ($now): void {
                $query->where('data_fim', '<=', $now->addHour())
                    ->orWhere('tem_ficha_completa', false)
                    ->orWhereNull('ultimo_detalhe')->orWhere('ultimo_detalhe', '<=', $now->subSeconds(config('collector.refresh_after')));
            })->chunkById(250, function ($events) use ($now): void {
                foreach ($events as $event) {
                    if (! $event->tem_ficha_completa && $event->saida_em === null) {
                        $this->tasks->enqueue('detalhe_novo', $event->referencia);
                    }
                    if ($event->data_fim && CarbonImmutable::parse($event->data_fim)->lte($now)) {
                        if ($event->ultimo_fecho === null || CarbonImmutable::parse($event->ultimo_fecho)->lt(CarbonImmutable::parse($event->data_fim))) {
                            $this->tasks->scheduleFinal($event->referencia, $now);
                        } elseif (CarbonImmutable::parse($event->ultimo_fecho)->lte($now->subDay())) {
                            $this->tasks->enqueue('final', $event->referencia.':2');
                        }
                    } elseif (in_array($this->pollType($event, $now), ['fecho', 'ultima_hora'], true)) {
                        $this->enqueuePoll($event, $now);
                    } else {
                        $this->tasks->enqueue($event->tem_ficha_completa ? 'detalhe_rotina' : 'detalhe_novo', $event->referencia);
                    }
                }
            });
    }

    private function sweepPage(string $key): null
    {
        $this->sweep->page($key);

        return null;
    }

    private function collectMedia(string $key): null
    {
        $this->media->collect((int) $key);

        return null;
    }

    private function collectEvent(object $task): ?CarbonImmutable
    {
        [$ref, $phase] = array_pad(explode(':', $task->chave, 2), 2, null);
        $final = $task->tipo === 'final';
        $closing = in_array($task->tipo, ['fecho', 'ultima_hora'], true);
        $old = DB::table('evento')->where('referencia', $ref)->first();
        $settled = $old && in_array($old->estado, ['encerrado', 'cancelado'], true);
        if ($settled && ! $final && $task->tipo !== 'detalhe_novo') {
            return null;
        }
        try {
            $item = $this->source->detail($ref, $closing || $final);
        } catch (SourceFailure $error) {
            if ($old && ! $settled && $error->unconfirmed()) {
                $this->ingest->markUnconfirmed($ref);
                $this->tasks->enqueue('final', $ref.':2', CarbonImmutable::now('UTC')->addDay());

                return $task->chave === $ref.':2' ? CarbonImmutable::now('UTC')->addDay() : null;
            }
            if ($old && ! $settled) {
                $this->ingest->markGap($ref);
            }
            throw $error;
        }
        $now = CarbonImmutable::now('UTC');
        $event = $this->ingest->detail($item, $now, $closing || $final ? 'fecho' : 'detalhe');
        if (in_array($event->estado, ['encerrado', 'cancelado'], true)) {
            if (! $settled && ! $final) {
                $this->tasks->scheduleFinal($ref, $now, $closing ? 1 : 0);
            }

            return null;
        }
        if ($event->data_fim && CarbonImmutable::parse($event->data_fim)->lte($now)) {
            $this->ingest->markUnconfirmed($ref, $now);
            if (! $final) {
                $this->tasks->scheduleFinal($ref, $now);
            }

            return null;
        }
        if ($event->saida_em !== null && $final && $phase !== '0') {
            $this->signals->raise('saida_sem_fecho', $ref, 'Evento ausente da listagem ainda aparece ativo no detalhe.', $ref);
            if ($phase === (string) array_key_last(config('collector.final_checks'))) {
                $this->ingest->markUnconfirmed($ref, $now);

                return null;
            }
        }

        return $this->enqueuePoll($event, $now, $task->tipo);
    }

    private function enqueuePoll(object $event, CarbonImmutable $now, ?string $current = null): ?CarbonImmutable
    {
        $type = $this->pollType($event, $now);
        if ($type === null) {
            return null;
        }
        $delay = $type === 'fecho' ? 10 : 60;
        $polls = DB::table('tarefa')->whereIn('tipo', ['fecho', 'ultima_hora'])
            ->where('tentativas', '<', config('collector.attempts'))->count();
        $pollBudget = (float) config('collector.closing_rps') * 0.8;
        $delay = max($delay, (int) ceil(($polls + 1) / max(0.08, $pollBudget)));
        $due = $current === null && $event->ultimo_fecho
            ? CarbonImmutable::parse($event->ultimo_fecho)->addSeconds($delay)->max($now)
            : ($current === null ? $now : $now->addSeconds($delay));
        if ($current === $type) {
            return $due;
        }
        $this->tasks->enqueue($type, $event->referencia, $due);

        return null;
    }

    private function pollType(object $event, CarbonImmutable $now): ?string
    {
        if (! $event->data_fim) {
            return null;
        }
        $end = CarbonImmutable::parse($event->data_fim);
        if ($event->estado === 'em_prorrogacao' || $end->lte($now->addMinutes(5))) {
            return 'fecho';
        }

        return $end->lte($now->addHour()) ? 'ultima_hora' : null;
    }
}
