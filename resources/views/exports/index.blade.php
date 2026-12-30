@extends('layouts.app')

@section('title', 'Exportações')

@php use App\Support\Display; @endphp

@section('content')
    <header class="page-head">
        <div><h1>Exportações</h1><p>Descarregue eventos e o respetivo dicionário de dados.</p></div>
    </header>

    <section class="panel filter-panel" aria-labelledby="create-export">
        <h2 id="create-export">Nova exportação</h2>
        <form action="{{ route('exports.store') }}" method="POST" class="stack">
            @csrf
            @foreach(\App\Read\EventSearch::FACETS as $facet => $column)
                @foreach($filters[$facet] ?? [] as $value)
                    <input type="hidden" name="filtros[{{ $facet }}][]" value="{{ $value }}">
                @endforeach
            @endforeach
            @foreach($filters['zonas'] ?? [] as $zone)
                <input type="hidden" name="filtros[zonas][]" value="{{ $zone }}">
            @endforeach
            @if(!empty($filters['zonas']))<p>Zonas da pesquisa selecionadas · {{ count($filters['zonas']) }}</p>@endif
            <label for="formato">Formato</label>
            <select id="formato" name="formato" required>
                @foreach ($formats as $format)
                    <option value="{{ $format->value }}" @selected(old('formato') === $format->value)>{{ $format->label() }}</option>
                @endforeach
            </select>

            @php
                $fields = [
                    'q' => ['Texto', 'search'],
                    'modalidade' => ['Modalidade', ['LO' => 'Leilão eletrónico', 'NP' => 'Negociação particular']],
                    'estado' => ['Estado', Display::STATES],
                    'dicofre' => ['DICOFRE', 'text'],
                    'subtipo' => ['Código de subtipo', 'number'],
                    'tipologia' => ['Código de tipologia', 'number'],
                    'valor_base_min' => ['Valor base mínimo (€)', 'number'],
                    'valor_base_max' => ['Valor base máximo (€)', 'number'],
                    'lance_min' => ['Lance mínimo (€)', 'number'],
                    'lance_max' => ['Lance máximo (€)', 'number'],
                    'preco_m2_min' => ['Mínimo (€/m²)', 'number'],
                    'preco_m2_max' => ['Máximo (€/m²)', 'number'],
                    'desconto_min' => ['Desconto mínimo (%)', 'number'],
                    'area_min' => ['Área mínima (m²)', 'number'],
                    'area_max' => ['Área máxima (m²)', 'number'],
                    'fim_de' => ['Fim a partir de', 'date'],
                    'fim_ate' => ['Fim até', 'date'],
                    'tribunal_id' => ['Código do tribunal', 'number'],
                    'bbox' => ['Limites do mapa (oeste,sul,este,norte)', 'text'],
                ];
            @endphp
            <details @if (array_filter($filters) || $errors->any()) open @endif>
                <summary>Filtros dos eventos</summary>
                <div class="form-grid advanced">
                    @foreach ($fields as $field => [$label, $type])
                        @php($current = old("filtros.$field", $filters[$field] ?? ''))
                        <label for="export-{{ $field }}">
                            {{ $label }}
                            @if (is_array($type))
                                <select id="export-{{ $field }}" name="filtros[{{ $field }}]">
                                    <option value="">Todos</option>
                                    @foreach ($type as $value => $option)
                                        <option value="{{ $value }}" @selected($current === $value)>{{ $option }}</option>
                                    @endforeach
                                </select>
                            @else
                                @php($decimal = str_contains($field, '_min') || str_contains($field, '_max'))
                                <input id="export-{{ $field }}" type="{{ $type }}" name="filtros[{{ $field }}]" value="{{ is_scalar($current) ? $current : '' }}"
                                    @if ($type === 'number') min="{{ $decimal ? '0' : '1' }}" step="{{ $decimal ? '0.01' : '1' }}" @endif>
                            @endif
                        </label>
                    @endforeach
                </div>
            </details>

            <button type="submit" class="button">Pedir exportação</button>
        </form>
    </section>

    <section class="panel filter-panel" aria-labelledby="export-history">
        <h2 id="export-history">Histórico de pedidos</h2>
        @if ($exports->isEmpty())
            <p>Ainda não existem pedidos de exportação.</p>
        @else
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr><th scope="col">Pedido</th><th scope="col">Formato</th><th scope="col">Estado</th><th scope="col">Ficheiros</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($exports as $export)
                            <tr>
                                <td><time datetime="{{ $export->created_at->toIso8601String() }}">{{ $export->created_at->copy()->tz('Europe/Lisbon')->format('d/m/Y H:i') }}</time></td>
                                <td>{{ $export->formato->label() }}</td>
                                <td>{{ ['pendente' => 'Em processamento', 'pronta' => 'Disponível', 'falhou' => 'Falhou'][$export->estado] }}</td>
                                <td>
                                    @if ($export->estado === 'pronta')
                                        <a href="{{ route('exports.download', $export->id) }}">Descarregar {{ $export->formato->label() }}</a>
                                        <a href="{{ route('exports.manifest', $export->id) }}">Dicionário</a>
                                    @else
                                        —
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($exports->contains('estado', 'pendente'))
                <a class="button secondary" href="{{ request()->fullUrl() }}#export-history">Atualizar histórico</a>
            @endif
            @if ($exports->hasPages())
                <nav aria-label="Paginação das exportações" class="pagination">
                    @if ($exports->previousPageUrl()) <a href="{{ $exports->previousPageUrl() }}">Anterior</a> @endif
                    @if ($exports->nextPageUrl()) <a href="{{ $exports->nextPageUrl() }}">Seguinte</a> @endif
                </nav>
            @endif
        @endif
    </section>
@endsection
