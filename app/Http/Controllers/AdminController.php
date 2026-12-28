<?php

namespace App\Http\Controllers;

use App\Collector\Media;
use App\Collector\Sweep;
use App\Collector\Tasks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class AdminController extends Controller
{
    public function index(Request $request): View
    {
        $now = now();
        $sweeps = DB::table('varrimento')->latest('id')->limit(8)->get();
        $success = DB::table('varrimento')->whereNotNull('terminado_em')->whereNull('erro')->latest('id')->first();
        $previous = $success
            ? DB::table('varrimento')->where('id', '<', $success->id)->whereNotNull('terminado_em')->whereNull('erro')->latest('id')->first()
            : null;
        $requests = DB::table('pedido')->where('iniciado_em', '>=', $now->copy()->subMinutes(10))
            ->selectRaw('count(*) as total, count(*) filter (where erro is not null or http >= 400) as errors')->first();
        $backlog = DB::table('tarefa')->where('executar_em', '<=', $now);
        $tasks = (clone $backlog)->orWhereNotNull('ultimo_erro')->orderBy('prioridade')->orderBy('executar_em')->limit(30)->get();
        $closingDelay = (clone $backlog)->whereIn('tipo', ['fecho', 'ultima_hora', 'final'])
            ->selectRaw('percentile_cont(0.95) within group (order by extract(epoch from (now() - executar_em))) as delay')->value('delay');
        $alertTypes = DB::table('alerta')->whereNull('resolvido_em')->distinct()->orderBy('tipo')->pluck('tipo');
        $alertType = $request->query('tipo_alerta');
        $alertType = is_string($alertType) && $alertTypes->contains($alertType) ? $alertType : '';
        $alerts = DB::table('alerta')->whereNull('resolvido_em')
            ->when($alertType !== '', fn ($query) => $query->where('tipo', $alertType))
            ->latest('ultima_ocorrencia')->limit(30)->get();
        $examples = DB::table('alerta_exemplo')->whereIn('alerta_id', $alerts->pluck('id'))
            ->orderByDesc('observado_em')->get()->groupBy('alerta_id');
        $links = DB::table('ligacao_candidata as c')->join('evento as e', 'e.id', '=', 'c.evento_id')
            ->where('c.estado', 'pendente')->latest('c.id')->limit(30)->get(['c.*', 'e.referencia']);
        $failures = DB::table('pedido')->where(fn ($query) => $query->whereNotNull('erro')->orWhere('http', '>=', 400))
            ->latest('iniciado_em')->limit(15)->get();
        $pending = DB::table('evento')->where('estado', 'por_confirmar')
            ->whereRaw('coalesce(saida_em, data_fim, ultima_observacao) < ?', [$now->copy()->subHours(48)])->count();
        $incomplete = DB::table('evento')->where('tipo_id', 1)->whereNotNull('ultima_listagem')
            ->where('tem_ficha_completa', false)->where('primeira_observacao', '<=', $now->copy()->subMinutes(30))->count();
        $late = DB::table('evento')->where('tipo_id', 1)->whereNotNull('ultima_listagem')
            ->whereRaw("primeira_ficha_completa > primeira_observacao + interval '30 minutes'")->count();
        $metrics = [
            'backlog' => $backlog->count(), 'closing' => $closingDelay, 'pending' => $pending,
            'incomplete' => $incomplete, 'late' => $late,
            'errorRate' => $requests->total ? (100 * $requests->errors / $requests->total) : null,
            'stale' => $success && Date::parse($success->terminado_em)->lt($now->copy()->subMinutes(15)),
            'drop' => $previous?->total && $success->total < 0.7 * $previous->total,
        ];

        return view('admin.index', compact('sweeps', 'success', 'tasks', 'alerts', 'alertTypes', 'alertType', 'examples', 'links', 'failures', 'metrics'));
    }

    public function sweep(Sweep $sweep): RedirectResponse
    {
        $id = $sweep->start();

        return back()->with('status', $id ? 'Varrimento agendado.' : 'Já existe um varrimento em curso.');
    }

    public function retry(int $id, Tasks $tasks): RedirectResponse
    {
        return back()->with('status', $tasks->retry($id) ? 'Tarefa reagendada.' : 'A tarefa já não está disponível.');
    }

    public function resolve(int $id): RedirectResponse
    {
        DB::table('alerta')->where('id', $id)->whereNull('resolvido_em')->update(['resolvido_em' => now()]);

        return back()->with('status', 'Alerta marcado como resolvido.');
    }

    public function resolveSelected(Request $request): RedirectResponse
    {
        $ids = $request->validate(['alertas' => 'required|array|max:30', 'alertas.*' => 'required|integer|min:1|distinct'])['alertas'];
        $count = DB::table('alerta')->whereIn('id', $ids)->whereNull('resolvido_em')->update(['resolvido_em' => now()]);

        return back()->with('status', "$count alerta(s) marcado(s) como resolvido(s).");
    }

    public function review(Request $request, int $id): RedirectResponse
    {
        $decision = $request->validate(['decisao' => 'required|in:aceitar,rejeitar'])['decisao'];
        DB::transaction(function () use ($id, $decision): void {
            $candidate = DB::table('ligacao_candidata')->find($id);
            abort_unless($candidate, 404);
            DB::table('evento')->where('id', $candidate->evento_id)->lockForUpdate()->first();
            $candidate = DB::table('ligacao_candidata')->where('id', $id)->lockForUpdate()->first();
            abort_unless($candidate->estado === 'pendente', 409);

            if ($decision === 'aceitar') {
                $this->setLink($candidate->evento_id, $candidate->imovel_id);
            } else {
                DB::table('ligacao_candidata')->where('id', $id)->update(['estado' => 'rejeitada']);
            }
        });

        return back()->with('status', 'Revisão guardada.');
    }

    public function link(Request $request, int $id): RedirectResponse
    {
        $property = $request->validate(['imovel' => 'nullable|integer|exists:imovel,id'])['imovel'] ?? null;
        DB::transaction(function () use ($id, $property): void {
            abort_unless(DB::table('evento')->where('id', $id)->lockForUpdate()->first(), 404);
            $this->setLink($id, $property === null ? null : (int) $property);
        });

        return back()->with('status', 'Ligação atualizada.');
    }

    public function photo(Request $request, int $id, Media $media): RedirectResponse
    {
        $action = $request->validate(['acao' => 'required|in:ocultar,repor,remover'])['acao'];
        abort_unless(DB::table('media')->where('id', $id)->exists(), 404);
        if ($action === 'remover') {
            $media->remove($id);

            return back()->with('status', 'Fotografia removida.');
        }

        abort_unless($media->setHidden($id, $action === 'ocultar'), 409);
        if ($action === 'repor') {
            return back()->with('status', 'Fotografia reposta.');
        }

        return back()->with('status', 'Fotografia ocultada.');
    }

    private function setLink(int $event, ?int $property): void
    {
        DB::table('evento')->where('id', $event)->update([
            'imovel_id' => $property, 'ligacao_manual' => true,
        ]);
        DB::table('ligacao_candidata')->where('evento_id', $event)->where('estado', 'pendente')->update(['estado' => 'rejeitada']);
        if ($property !== null) {
            DB::table('ligacao_candidata')->updateOrInsert(
                ['evento_id' => $event, 'imovel_id' => $property],
                ['metodo' => 'manual', 'confianca' => 1, 'estado' => 'aceite'],
            );
        }
    }
}
