@extends('layouts.app')
@section('title', 'Pesquisa')
@php use App\Support\Display; @endphp
@section('content')
<header class="page-head">
    <div><h1>Pesquisa de leilões</h1><p>Consulte eventos imobiliários ativos e históricos do e-Leilões.</p></div>
    @if(Route::has('exports.index'))
        <a class="button secondary" href="{{ route('exports.index', \Illuminate\Support\Arr::except($filters, ['cursor'])) }}">Exportar pesquisa</a>
    @endif
</header>

<form action="{{ route('events.index') }}" method="get" class="panel filter-panel" id="pesquisa">
    <div class="search-fields">
        <label class="wide">Pesquisar <input type="search" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Título ou descrição"></label>
        <label>Modalidade
            <select name="modalidade"><option value="">Todas</option>
                <option value="LO" @selected(($filters['modalidade'] ?? '') === 'LO')>Leilão eletrónico</option>
                <option value="NP" @selected(($filters['modalidade'] ?? '') === 'NP')>Negociação particular</option>
            </select>
        </label>
        <label>Estado
            <select name="estado"><option value="">Todos</option>
                @foreach(Display::STATES as $value => $label)
                    <option value="{{ $value }}" @selected(($filters['estado'] ?? '') === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <button class="button search-button" type="submit">Pesquisar</button>
    </div>
    <details @if(count(array_filter(\Illuminate\Support\Arr::except($filters, ['q','modalidade','estado','cursor','limite','ordem']))) > 0) open @endif>
        <summary>Mais filtros</summary>
        <div class="form-grid advanced">
            <label>DICOFRE <input name="dicofre" value="{{ $filters['dicofre'] ?? '' }}" inputmode="numeric" pattern="[0-9]{2}([0-9]{2}){0,2}" placeholder="2, 4 ou 6 dígitos"></label>
            @foreach(['subtipo' => 'Subtipo', 'tipologia' => 'Tipologia'] as $name => $label)
                <label>{{ $label }} <select name="{{ $name }}"><option value="">Todos</option>
                    @foreach($codes->get($name, collect()) as $code)
                        <option value="{{ $code->id }}" @selected(($filters[$name] ?? '') == $code->id)>{{ $code->texto }}</option>
                    @endforeach
                </select></label>
            @endforeach
            <label>Tribunal <select name="tribunal_id"><option value="">Todos</option>
                @foreach($courts as $court)<option value="{{ $court->id }}" @selected((string)($filters['tribunal_id'] ?? '') === (string)$court->id)>{{ $court->nome }}</option>@endforeach
            </select></label>
            @foreach([ 'area_min'=>'Área mínima (m²)', 'area_max'=>'Área máxima (m²)'] as $name => $label)
                <label>{{ $label }} <input name="{{ $name }}" type="number" min="0" step="0.01" value="{{ $filters[$name] ?? '' }}"></label>
            @endforeach
            <label>Fim a partir de <input name="fim_de" type="date" value="{{ $filters['fim_de'] ?? '' }}"></label>
            <label>Fim até <input name="fim_ate" type="date" value="{{ $filters['fim_ate'] ?? '' }}"></label>
            <label>Ordenação <select name="ordem">
                @foreach(['-data_fim'=>'Fim mais recente', 'data_fim'=>'Fim mais antigo', '-valor_base'=>'Base mais alta', 'valor_base'=>'Base mais baixa'] as $value => $label)
                    <option value="{{ $value }}" @selected(($filters['ordem'] ?? '-data_fim') === $value)>{{ $label }}</option>
                @endforeach
            </select></label>
            <label>Área do mapa <input name="bbox" value="{{ $filters['bbox'] ?? '' }}" placeholder="Oeste, sul, este, norte"></label>
        </div>
        <div class="form-grid advanced prices">
            @foreach(['valor_base'=>'Valor base (€)', 'lance'=>'Proposta mais alta (€)', 'preco_m2'=>'Preço por m² (€)'] as $name => $label)
                @php
                    $low = $filters[$name.'_min'] ?? 0;
                    $high = $filters[$name.'_max'] ?? null;
                    $cap = max($name === 'preco_m2' ? 10000 : 1000000, $low * 2, ($high ?? 0) * 2);
                @endphp
                <fieldset class="price-range">
                    <legend>{{ $label }}</legend>
                    <output></output>
                    <div class="track">
                        <input type="range" min="0" max="{{ $cap }}" step="any" value="{{ $low }}" aria-label="{{ $label }} mínimo">
                        <input type="range" min="0" max="{{ $cap }}" step="any" value="{{ $high ?? $cap }}" aria-label="{{ $label }} máximo">
                    </div>
                    <input type="hidden" name="{{ $name }}_min" value="{{ $filters[$name.'_min'] ?? '' }}">
                    <input type="hidden" name="{{ $name }}_max" value="{{ $high }}">
                    <button class="scale" type="button">Duplicar escala</button>
                </fieldset>
            @endforeach
            <label>Desconto mínimo INE (%) <input name="desconto_min" type="number" min="0" max="100" step="0.01" value="{{ $filters['desconto_min'] ?? '' }}" placeholder="Ex. 20"></label>
        </div>
        <p class="muted">O preço por m² e o desconto usam o último lance ou, na sua ausência, o valor base.</p>
        <a class="clear-filters" href="{{ route('events.index') }}">Limpar filtros</a>
    </details>
    @if($zones->isNotEmpty())
        <div class="zone-list"><strong>Minhas zonas</strong>
            @foreach($zones as $zone)
                <label><input type="checkbox" name="zonas[]" value="{{ $zone->id }}" @checked(in_array($zone->id, $filters['zonas'] ?? []))> {{ $zone->nome }}</label>
            @endforeach
        </div>
    @endif
</form>

<div class="search-results">
    <section class="panel results" aria-labelledby="results-heading">
        <div class="section-head"><h2 id="results-heading">Eventos</h2><span class="muted">{{ $events->count() }} nesta página</span></div>
        @forelse($events as $event)
            <article class="event-row" data-event="{{ $event->referencia }}">
                <div class="event-top"><span class="ref">{{ $event->referencia }}</span><span class="status {{ $event->estado }}">{{ Display::STATES[$event->estado] }}</span></div>
                <h3><a href="{{ route('events.show', $event->referencia) }}">{{ $event->titulo ?: 'Ficha reduzida' }}</a></h3>
                <p class="muted">{{ implode(' · ', array_filter([$event->freguesia, $event->concelho, $event->distrito])) ?: 'Localização indisponível' }}</p>
                <dl class="event-data">
                    <div><dt>Valor base</dt><dd>{{ Display::euro($event->valor_base) }}</dd></div>
                    <div><dt>Último lance observado</dt><dd>{{ Display::euro($event->lance_atual) }}</dd></div>
                    <div><dt>Fim</dt><dd>{{ Display::date($event->data_fim) }}</dd></div>
                </dl>
            </article>
        @empty
            <div class="empty"><h3>Sem resultados</h3><p>Os filtros selecionados não devolveram eventos.</p><a href="{{ route('events.index') }}">Limpar filtros</a></div>
        @endforelse
        @if($events->previousPageUrl() || $events->nextPageUrl())
            <nav class="pagination" aria-label="Páginas de resultados">
                @if($events->previousPageUrl())<a href="{{ $events->previousPageUrl() }}">← Anterior</a>@endif
                @if($events->nextPageUrl())<a href="{{ $events->nextPageUrl() }}">Seguinte →</a>@endif
            </nav>
        @endif
    </section>
    <section class="panel map-panel" aria-labelledby="map-heading">
        <div class="section-head"><h2 id="map-heading">Mapa</h2><span class="muted">{{ $points->count() }} com coordenadas</span></div>
        <script type="application/json" id="zones">@json($zones, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)</script>
        <div class="map-actions" id="zone-tools" data-url="{{ route('zones.store') }}" data-token="{{ csrf_token() }}">
            <button type="button" class="button small" id="draw">Desenhar zona</button>
            @if($zones->isNotEmpty())
                <select id="edit-zone" aria-label="Editar zona"><option value="">Editar zona guardada…</option>
                    @foreach($zones as $zone)<option value="{{ $zone->id }}">{{ $zone->nome }}</option>@endforeach
                </select>
            @endif
            <div id="editor" hidden>
                <p>Clique no mapa para adicionar pontos. Arraste os vértices para ajustar.</p>
                <input id="zone-name" maxlength="80" placeholder="Nome da zona" aria-label="Nome da zona">
                <button class="button small" id="save">Guardar</button>
                <button class="button small secondary" id="undo">Retirar ponto</button>
                <button class="button small secondary" id="cancel">Cancelar</button>
                <button class="button small secondary" id="remove">Apagar zona</button>
                <p role="alert" id="zone-error"></p>
            </div>
        </div>
        <div id="mapa" class="map" aria-label="Mapa dos eventos desta página" data-tiles="{{ config('leiloes.tile_url') }}"></div>
        <script type="application/json" id="map-points">@json($points, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)</script>
        <div class="map-actions">
            <button type="button" class="button secondary" data-use-map hidden>Pesquisar nesta área</button>
            @if($points->isEmpty())<span class="muted">Sem pontos a mostrar nesta página.</span>@endif
        </div>
    </section>
</div>
@endsection
