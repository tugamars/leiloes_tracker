@extends('layouts.app')
@section('title', $event->referencia)
@php use App\Support\Display; @endphp
@section('content')
<a class="back" href="{{ route('events.index') }}">← Pesquisa</a>
<header class="page-head">
    <div>
        <div class="event-top"><span class="ref">{{ $event->referencia }}</span><span class="status {{ $event->estado }}">{{ Display::STATES[$event->estado] }}</span></div>
        <h1>{{ $event->titulo ?: 'Ficha reduzida' }}</h1>
        <p>{{ implode(' · ', array_filter([$event->freguesia, $event->concelho, $event->distrito])) ?: 'Localização indisponível' }}</p>
    </div>
    <a class="button secondary" href="{{ $source }}" rel="noreferrer">Ver na fonte ↗</a>
</header>

@if(!$event->tem_ficha_completa)
    <p class="feedback">A fonte disponibilizou uma ficha reduzida. A descrição, o registo predial e as fotografias podem estar indisponíveis.</p>
@endif

<div class="metric-grid">
    @foreach(['Valor base'=>'valor_base','Abertura'=>'valor_abertura','Valor mínimo'=>'valor_minimo','Último lance observado'=>'lance_atual'] as $label => $column)
        <div class="panel metric"><span>{{ $label }}</span><strong>{{ Display::euro($event->{$column}) }}</strong></div>
    @endforeach
</div>

@include('archive.benchmark')

<div class="detail-grid">
    <section class="panel pad">
        <h2>Ficha</h2>
        <dl class="facts">
            <dt>Início</dt><dd>{{ Display::date($event->data_inicio) }}</dd>
            <dt>Fim inicial</dt><dd>{{ Display::date($event->data_fim_inicial) }}</dd>
            <dt>Fim observado</dt><dd>{{ Display::date($event->data_fim) }}</dd>
            <dt>Última observação</dt><dd>{{ Display::date($event->ultima_observacao) }}</dd>
            <dt>Área privativa</dt><dd>{{ $event->area_privativa === null ? '—' : Display::number($event->area_privativa, 2).' m²' }}</dd>
            <dt>Área total</dt><dd>{{ $event->area_total === null ? '—' : Display::number($event->area_total, 2).' m²' }}</dd>
            <dt>DICOFRE</dt><dd>{{ $event->dicofre ?: '—' }}</dd>
            <dt>Imóvel</dt><dd>@if($event->imovel_id)<a href="{{ route('properties.show', $event->imovel_id) }}">Ver histórico do imóvel #{{ $event->imovel_id }}</a>@else — @endif</dd>
        </dl>
        @can('admin')
            <form method="post" action="{{ route('admin.link', $event->id) }}" class="inline-form">
                @csrf
                <label>ID do imóvel <input type="number" min="1" name="imovel" value="{{ $event->imovel_id }}"></label>
                <button class="button secondary">Guardar ligação</button>
            </form>
            <p class="muted">Deixe o campo vazio para remover a ligação.</p>
        @endcan
    </section>
    <section class="panel pad">
        <h2>Lances observados</h2>
        <p class="muted">Cobertura {{ Display::COVERAGE[$event->cobertura_lances] }}. Podem faltar lances intermédios.</p>
        @if($lances->isNotEmpty())
            <canvas class="bid-chart" id="bid-chart" role="img" aria-label="Gráfico em degraus dos valores observados, discriminados na tabela abaixo"></canvas>
            <script type="application/json" id="bid-points">@json($lances->map(fn ($lance) => ['time' => \App\Read\EventArchive::date($lance->visto_em), 'value' => (float) $lance->valor])->values())</script>
            <div class="table-wrap">
                <table><thead><tr><th>Valor</th><th>Observado em</th><th>Submissão inferida</th></tr></thead><tbody>
                    @foreach($lances as $lance)
                        <tr><td>{{ Display::euro($lance->valor) }}</td><td>{{ Display::date($lance->visto_em, 'd/m/Y H:i:s') }}</td><td>{{ Display::date($lance->submetido_em_inferido, 'd/m/Y H:i:s') }}</td></tr>
                    @endforeach
                </tbody></table>
            </div>
        @else
            <p class="empty-inline">Sem lances observados.</p>
        @endif
    </section>
</div>

@php
    $extra = json_decode($event->extra, true) ?? [];
    $cerimoniaData = \App\Collector\EventTime::parse($extra['cerimoniaData'] ?? null);
@endphp

@if($cerimoniaData || !empty($extra['cerimoniaLocal']) || !empty($extra['cerimoniaMorada']))
    <section class="panel pad">
        <h2>Cerimónia de encerramento</h2>
        <dl class="facts">
            @if($cerimoniaData)<dt>Data</dt><dd>{{ Display::date($cerimoniaData) }}</dd>@endif
            @if(!empty($extra['cerimoniaLocal']))<dt>Local</dt><dd>{{ $extra['cerimoniaLocal'] }}</dd>@endif
            @if(!empty($extra['cerimoniaMorada']))<dt>Morada</dt><dd>{{ $extra['cerimoniaMorada'] }}</dd>@endif
        </dl>
    </section>
@endif

@if($event->descricao || $event->observacoes || $attributes->isNotEmpty())
    <section class="panel pad">
        <h2>Descrição</h2>
        @if($event->descricao)<p class="preline">{{ $event->descricao }}</p>@endif
        @if($event->observacoes)<p class="preline">{{ $event->observacoes }}</p>@endif
        @if($attributes->isNotEmpty())
            <dl class="facts">
                @foreach($attributes as $attribute)
                    <dt>{{ ucfirst(str_replace('_', ' ', $attribute->chave)) }}</dt>
                    <dd>{{ $attribute->valor }} · {{ Display::number($attribute->confianca * 100) }}%</dd>
                @endforeach
            </dl>
        @endif
    </section>
@endif

@if($photos->isNotEmpty() || (auth()->user()->can('admin') && $media->isNotEmpty()))
    <section class="panel pad">
        <h2>Fotografias</h2>
        <div class="gallery">
            @foreach(auth()->user()->can('admin') ? $media : $photos as $photo)
                <figure>
                    @if($photo->removido_em)
                        <p class="empty-inline">Fotografia ocultada</p>
                    @elseif($photo->ficheiro_uri)
                        <a href="{{ route('photos.show', $photo->id) }}"><img loading="lazy" src="{{ route('photos.show', $photo->id) }}" alt="{{ $photo->legenda ?: 'Fotografia do imóvel '.($loop->iteration) }}"></a>
                    @else
                        <p class="empty-inline">Ficheiro indisponível</p>
                    @endif
                    @if($photo->legenda)<figcaption>{{ $photo->legenda }}</figcaption>@endif
                    @can('admin')
                        <form method="post" action="{{ route('admin.photo', $photo->id) }}">
                            @csrf
                            @if(!$photo->removido_em || $photo->ficheiro_uri)
                                <button class="button secondary small" name="acao" value="{{ $photo->removido_em ? 'repor' : 'ocultar' }}">{{ $photo->removido_em ? 'Repor' : 'Ocultar' }}</button>
                            @endif
                            @if($photo->removido_em && $photo->ficheiro_uri)
                                <button class="button secondary small" name="acao" value="remover">Remover ficheiro</button>
                            @endif
                        </form>
                    @endcan
                </figure>
            @endforeach
        </div>
    </section>
@endif

<div class="detail-grid">
    <section class="panel pad">
        <h2>Registo predial</h2>
        @forelse($registry as $record)
            <div class="list-line">
                <strong>{{ $record->numero ?? 'Registo' }}</strong><span> · {{ $record->dicofre ?? 'DICOFRE indisponível' }}</span>
                @foreach($articles->get($record->id, collect()) as $article)
                    <p class="muted">Artigo {{ $article->numero }} {{ $article->tipo }}</p>
                @endforeach
            </div>
        @empty
            <p class="empty-inline">Sem registos recolhidos.</p>
        @endforelse
    </section>
    <section class="panel pad">
        <h2>Versões</h2>
        @forelse($versions as $version)
            <details class="list-line">
                <summary>{{ Display::date($version->observado_em, 'd/m/Y H:i:s') }}</summary>
                @if($version->diff)<pre class="code">{{ json_encode($version->diff, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>@endif
            </details>
        @empty
            <p class="empty-inline">Sem versões de detalhe.</p>
        @endforelse
    </section>
</div>
@endsection
