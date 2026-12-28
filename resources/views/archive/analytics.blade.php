@extends('layouts.app')
@section('title', 'Análise')
@php
    use App\Read\Statistics;
    use App\Support\Display;
    $metric = $filters['metrica'];
    $ranked = collect($results)->sortByDesc('valor')->take(8);
    $scale = $ranked->max(fn ($row) => abs($row['valor'])) ?: 1;
@endphp
@section('content')
<header class="page-head">
    <div><h1>Análise de leilões</h1><p>Indicadores do arquivo por modalidade, território e período.</p></div>
</header>
<form class="panel filter-panel" action="{{ route('analytics') }}">
    <div class="form-grid">
        <label>Modalidade <select name="modalidade">
            <option value="LO" @selected($filters['modalidade'] === 'LO')>Leilão eletrónico</option>
            <option value="NP" @selected($filters['modalidade'] === 'NP')>Negociação particular</option>
        </select></label>
        <label>Indicador <select name="metrica">
            @foreach(Statistics::METRICS as $value => $label)<option value="{{ $value }}" @selected($metric === $value)>{{ $label }}</option>@endforeach
        </select></label>
        <label>Agrupar por <select name="agrupar">
            @foreach(Statistics::GROUPS as $value => $label)<option value="{{ $value }}" @selected($filters['agrupar'] === $value)>{{ $label }}</option>@endforeach
        </select></label>
        <label>Desde <input type="date" name="de" value="{{ $filters['de'] ?? '' }}"></label>
        <label>Até <input type="date" name="ate" value="{{ $filters['ate'] ?? '' }}"></label>
        <label>DICOFRE <input name="dicofre" value="{{ $filters['dicofre'] ?? '' }}" inputmode="numeric" pattern="[0-9]{2}([0-9]{2}){0,2}"></label>
        <button class="button search-button">Aplicar</button>
    </div>
</form>

<div class="metric-grid analytics-metrics">
    <div class="panel metric"><span>Grupos publicados</span><strong>{{ Display::number(count($results)) }}</strong></div>
    <div class="panel metric"><span>Eventos nesses grupos</span><strong>{{ Display::number(array_sum(array_column($results, 'n'))) }}</strong></div>
    <div class="panel metric"><span>Período observado</span><strong class="metric-date">{{ Display::date($period->de, 'd/m/Y') }} a {{ Display::date($period->ate, 'd/m/Y') }}</strong></div>
</div>

<section class="panel pad">
    <div class="section-head embedded"><h2>{{ Statistics::METRICS[$metric] }}</h2><span class="status">{{ $filters['modalidade'] }}</span></div>
    @if($metric === 'desconto_mercado')
        <p>Mediana das vendas nos 12 meses anteriores ao fim do trimestre de referência. Usa-se o trimestre do leilão ou o mais recente disponível até quatro trimestres antes. Dá-se prioridade à freguesia e depois à tipologia.</p>
        @if($results)
            <p>Trimestres do INE usados nos grupos publicados: {{ min(array_column($results, 'ine_de')) }} a {{ max(array_column($results, 'ine_ate')) }}.</p>
        @else
            <p>São necessárias habitações com leilão encerrado, lance, área, código territorial e mediana do INE compatível.</p>
        @endif
    @endif
    @if($ranked->isEmpty())
        <div class="empty"><h3>Sem grupos com dados suficientes</h3><p>São necessários pelo menos cinco casos por grupo. Experimente outro período ou agrupamento.</p></div>
    @else
        <div class="bars" aria-hidden="true">
            @foreach($ranked as $row)
                <div class="bar"><span>{{ $row['grupo'] }}</span><div class="bar-track"><i class="{{ $row['valor'] < 0 ? 'negative' : '' }}" style="width: {{ 100 * abs($row['valor']) / $scale }}%"></i></div><strong>{{ Display::metric($metric, $row['valor']) }}</strong></div>
            @endforeach
        </div>
        <div class="table-wrap">
            <table><thead><tr><th>Grupo</th><th>Casos</th><th>Valor</th><th>1.º quartil</th><th>3.º quartil</th>@if(in_array($metric, ['preco_m2', 'desconto_mercado']))<th>Casos com área total</th>@endif</tr></thead>
                <tbody>@foreach($results as $row)
                    <tr><td>{{ $row['grupo'] }}</td><td>{{ Display::number($row['n']) }}</td><td>{{ Display::metric($metric, $row['valor']) }}</td><td>{{ Display::metric($metric, $row['q1']) }}</td><td>{{ Display::metric($metric, $row['q3']) }}</td>@if(in_array($metric, ['preco_m2', 'desconto_mercado']))<td>{{ Display::number($row['n_area_total'] ?? null) }}</td>@endif</tr>
                @endforeach</tbody>
            </table>
        </div>
    @endif
</section>
<p class="muted notes">A série começa com a recolha. Os lances intermédios podem faltar. O resultado observado não confirma a venda e o valor base pode diferir do valor de mercado. O indicador por m² usa a área privativa e, na sua ausência, a área total.</p>
@endsection
