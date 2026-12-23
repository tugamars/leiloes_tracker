<?php

namespace App\Collector;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Throwable;

final class Tasks
{
    private const PRIORITY = [
        'fecho' => 0, 'ultima_hora' => 1, 'final' => 2, 'varrimento' => 3,
        'detalhe_novo' => 4, 'detalhe_rotina' => 5, 'media' => 6,
    ];

    public function enqueue(string $type, string $key, ?CarbonInterface $when = null): void
    {
        DB::statement(
            'INSERT INTO tarefa (tipo, chave, prioridade, executar_em, atualizada_em)
             VALUES (?, ?, ?, ?, clock_timestamp())
             ON CONFLICT (tipo, chave) DO UPDATE SET
               executar_em = least(tarefa.executar_em, EXCLUDED.executar_em),
               tentativas = 0, ultimo_erro = NULL, atualizada_em = clock_timestamp()
             WHERE tarefa.ultimo_erro IS NULL AND tarefa.executar_em > EXCLUDED.executar_em',
            [$type, $key, self::PRIORITY[$type], $when ?? now()],
        );
    }

    public function retry(int $id): bool
    {
        return DB::transaction(function () use ($id): bool {
            DB::select("SELECT pg_advisory_xact_lock(hashtext('leiloes:varrimento'))");
            $query = DB::table('tarefa')->where('id', $id)->whereNotNull('ultimo_erro')
                ->where(fn ($query) => $query->whereNull('bloqueada_ate')->orWhere('bloqueada_ate', '<=', now()));
            $task = $query->lockForUpdate()->first();
            if ($task === null) {
                return false;
            }
            if ($task->tipo === 'varrimento') {
                [$run] = explode(':', $task->chave, 2);
                $sweep = DB::table('varrimento')->find($run);
                if ($sweep?->erro !== null) {
                    if (DB::table('varrimento')->whereNull('terminado_em')->exists()) {
                        return false;
                    }
                    DB::table('varrimento')->where('id', $run)->update(['terminado_em' => null, 'erro' => null]);
                }
            }

            DB::table('tarefa')->where('id', $id)->update(['executar_em' => now(), 'tentativas' => 0,
                'ultimo_erro' => null, 'bloqueada_ate' => null, 'atualizada_em' => DB::raw('clock_timestamp()')]);

            return true;
        });
    }

    public function claim(): ?object
    {
        return DB::transaction(function (): ?object {
            $task = DB::table('tarefa')->where('tentativas', '<', config('collector.attempts'))
                ->where('executar_em', '<=', now())
                ->where(fn ($query) => $query->whereNull('bloqueada_ate')->orWhere('bloqueada_ate', '<=', now()))
                ->orderBy('prioridade')->orderBy('executar_em')->orderBy('id')->lock('for update skip locked')->first();
            if ($task === null) {
                return null;
            }

            DB::table('tarefa')->where('id', $task->id)->update(['bloqueada_ate' => now()->addSeconds(100)]);

            return DB::table('tarefa')->find($task->id);
        });
    }

    public function complete(object $task, ?CarbonInterface $next): void
    {
        DB::transaction(function () use ($task, $next): void {
            $row = DB::table('tarefa')->where('id', $task->id)->where('bloqueada_ate', $task->bloqueada_ate)
                ->lockForUpdate()->first();
            if ($row === null) {
                return;
            }
            if ($next === null && $row->atualizada_em === $task->atualizada_em) {
                DB::table('tarefa')->where('id', $task->id)->delete();

                return;
            }
            $queued = CarbonImmutable::parse($row->executar_em);
            $due = $row->atualizada_em === $task->atualizada_em ? $next : $queued->min($next ?? $queued);
            DB::table('tarefa')->where('id', $task->id)->update(['executar_em' => $due, 'bloqueada_ate' => null,
                'tentativas' => 0, 'ultimo_erro' => null]);
        });
    }

    public function fail(object $task, Throwable $error): bool
    {
        $source = $error instanceof SourceFailure ? $error : null;
        $attempts = $task->tentativas + (int) (! in_array($source?->reason, ['pausado', 'bloqueio'], true));
        $seconds = $source?->retryAfter ?: min(300, (2 ** $attempts) + random_int(0, 3));
        $failed = $attempts >= config('collector.attempts');
        DB::table('tarefa')->where('id', $task->id)->where('bloqueada_ate', $task->bloqueada_ate)
            ->update(['executar_em' => now()->addSeconds($seconds), 'tentativas' => $attempts, 'bloqueada_ate' => null,
                'ultimo_erro' => $source?->reason ?? 'falha_interna']);

        return $failed;
    }
}
