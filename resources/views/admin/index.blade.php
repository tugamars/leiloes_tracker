@extends('layouts.app')
@section('title', 'Administração')
@php use App\Support\Display; @endphp
@section('content')
<header class="page-head">
    <div><h1>Administração</h1><p>Recolha, qualidade dos dados e revisão de ligações.</p></div>
    <form method="post" action="{{ route('admin.sweep') }}">@csrf <button class="button">Agendar varrimento</button></form>
</header>

<div class="metric-grid">
    <div class="panel metric"><span>Último varrimento completo</span><strong class="metric-date">{{ Display::date($success?->terminado_em) }}</strong>
        @if($metrics['stale'])<span class="warning">Há mais de 15 minutos</span>@endif
        @if($metrics['drop'])<span class="warning">Total da fonte desceu mais de 30%</span>@endif
    </div>
    <div class="panel metric"><span>Tarefas a executar</span><strong>{{ Display::number($metrics['backlog']) }}</strong>
        <span class="{{ $metrics['closing'] > 15 ? 'warning' : 'muted' }}">Atraso p95 nos fechos {{ $metrics['closing'] === null ? '—' : Display::number($metrics['closing'], 1).' s' }}</span>
    </div>
    <div class="panel metric"><span>Erros nos últimos 10 min</span><strong class="{{ $metrics['errorRate'] > 5 ? 'warning' : '' }}">{{ $metrics['errorRate'] === null ? '—' : Display::number($metrics['errorRate'], 1).'%' }}</strong></div>
    <div class="panel metric"><span>Por confirmar há mais de 48 h</span><strong class="{{ $metrics['pending'] > 20 ? 'warning' : '' }}">{{ Display::number($metrics['pending']) }}</strong></div>
    <div class="panel metric"><span>Sem ficha completa após 30 min</span><strong class="{{ $metrics['incomplete'] > 0 ? 'warning' : '' }}">{{ Display::number($metrics['incomplete']) }}</strong>
        <span>{{ Display::number($metrics['late']) }} fichas recolhidas após o prazo</span>
    </div>
</div>

<section class="panel pad" id="alertas">
    <h2>Alertas em aberto</h2>
    @if($alertTypes->isNotEmpty())
        <form method="get" action="{{ route('admin.index') }}#alertas" class="alert-filter">
            <label for="alert-type">Tipo</label>
            <select id="alert-type" name="tipo_alerta">
                <option value="">Todos os tipos</option>
                @foreach($alertTypes as $type)<option value="{{ $type }}" @selected($alertType === $type)>{{ $type }}</option>@endforeach
            </select>
            <button class="button secondary small" type="submit">Filtrar</button>
        </form>
    @endif
    @if($alerts->isEmpty())<p class="empty-inline">Sem alertas pendentes.</p>@else
        <form id="resolve-selected-alerts" class="alert-selection" method="post" action="{{ route('admin.resolve-selected') }}">@csrf
            <label><input type="checkbox" id="select-all-alerts"> Selecionar todos os alertas visíveis</label>
            <button class="button secondary small" type="submit">Resolver selecionados</button>
        </form>
        <div class="table-wrap">
            <table><thead><tr><th>Selecionar</th><th>Tipo</th><th>Chave</th><th>Detalhe</th><th>Ocorrências</th><th>Exemplos na fonte</th><th>Última ocorrência</th><th>Ação</th></tr></thead><tbody>
                @foreach($alerts as $alert)
                    <tr><td><input type="checkbox" name="alertas[]" value="{{ $alert->id }}" form="resolve-selected-alerts" aria-label="Selecionar alerta {{ $alert->chave }}"></td><td>{{ $alert->tipo }}</td><td>{{ $alert->chave }}</td><td>{{ $alert->detalhe }}</td><td>{{ $alert->ocorrencias }}</td>
                        <td>@forelse($examples->get($alert->id, collect()) as $example)
                            <a href="{{ \App\Read\EventArchive::sourceUrl($example->referencia) }}" rel="noreferrer">{{ $example->referencia }}</a>@if($example->id_origem !== null) (ID {{ $example->id_origem }})@endif<br>
                        @empty — @endforelse</td><td>{{ Display::date($alert->ultima_ocorrencia) }}</td>
                        <td><form method="post" action="{{ route('admin.resolve', $alert->id) }}">@csrf <button class="button secondary small">Resolver</button></form></td></tr>
                @endforeach
            </tbody></table>
        </div>
        <script>
            (() => {
                const all = document.getElementById('select-all-alerts');
                const items = [...document.querySelectorAll('input[name="alertas[]"][form="resolve-selected-alerts"]')];
                all.addEventListener('change', () => items.forEach(item => item.checked = all.checked));
                items.forEach(item => item.addEventListener('change', () => {
                    const selected = items.filter(input => input.checked).length;
                    all.checked = selected === items.length;
                    all.indeterminate = selected > 0 && selected < items.length;
                }));
            })();
        </script>
    @endif
</section>

<section class="panel pad">
    <h2>Fila de recolha</h2>
    @if($tasks->isEmpty())<p class="empty-inline">Sem tarefas vencidas ou com falha.</p>@else
        <div class="table-wrap">
            <table><thead><tr><th>Tarefa</th><th>Chave</th><th>Prioridade</th><th>Agendada para</th><th>Tentativas</th><th>Último erro</th><th>Ação</th></tr></thead><tbody>
                @foreach($tasks as $task)
                    <tr><td>{{ $task->tipo }}</td><td>{{ $task->chave }}</td><td>{{ $task->prioridade }}</td><td>{{ Display::date($task->executar_em) }}</td><td>{{ $task->tentativas }}</td><td>{{ $task->ultimo_erro ?? '—' }}</td>
                        <td>@if($task->ultimo_erro)<form method="post" action="{{ route('admin.retry', $task->id) }}">@csrf <button class="button secondary small">Repetir</button></form>@else — @endif</td></tr>
                @endforeach
            </tbody></table>
        </div>
    @endif
</section>

<div class="detail-grid">
    <section class="panel pad">
        <h2>Varrimentos recentes</h2>
        @if($sweeps->isEmpty())<p class="empty-inline">Sem varrimentos registados.</p>@else
            <div class="table-wrap">
                <table><thead><tr><th>Início</th><th>Vistos</th><th>Estado</th></tr></thead><tbody>
                    @foreach($sweeps as $sweep)
                        <tr><td>{{ Display::date($sweep->iniciado_em) }}</td><td>{{ $sweep->vistos }} / {{ $sweep->total ?? '—' }}</td><td>{{ $sweep->erro ?? ($sweep->terminado_em ? 'Concluído' : 'Em curso') }}</td></tr>
                    @endforeach
                </tbody></table>
            </div>
        @endif
    </section>
    <section class="panel pad">
        <h2>Falhas recentes</h2>
        @if($failures->isEmpty())<p class="empty-inline">Sem falhas de pedidos registadas.</p>@else
            <div class="table-wrap">
                <table><thead><tr><th>Instante</th><th>HTTP</th><th>Detalhe</th></tr></thead><tbody>
                    @foreach($failures as $failure)
                        <tr><td>{{ Display::date($failure->iniciado_em) }}</td><td>{{ $failure->http ?? '—' }}</td><td>{{ $failure->erro ?? '—' }}</td></tr>
                    @endforeach
                </tbody></table>
            </div>
        @endif
    </section>
</div>

<section class="panel pad">
    <h2>Ligações a rever</h2>
    @if($links->isEmpty())<p class="empty-inline">Sem ligações pendentes.</p>@else
        <div class="table-wrap">
            <table><thead><tr><th>Evento</th><th>Imóvel</th><th>Método</th><th>Confiança</th><th>Decisão</th></tr></thead><tbody>
                @foreach($links as $link)
                    <tr><td><a href="{{ route('events.show', $link->referencia) }}">{{ $link->referencia }}</a></td><td><a href="{{ route('properties.show', $link->imovel_id) }}">#{{ $link->imovel_id }}</a></td>
                        <td>{{ str_replace('_', ' ', $link->metodo) }}</td><td>{{ Display::number($link->confianca * 100) }}%</td>
                        <td><form method="post" action="{{ route('admin.review', $link->id) }}" class="actions">@csrf
                            <button class="button small" name="decisao" value="aceitar">Aceitar</button>
                            <button class="button secondary small" name="decisao" value="rejeitar">Rejeitar</button>
                        </form></td></tr>
                @endforeach
            </tbody></table>
        </div>
    @endif
</section>
@endsection
