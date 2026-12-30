@extends('layouts.app')
@section('title', 'Dashboard')
@php use App\Support\Display; @endphp
@section('content')
<header class="page-head">
    <div><h1>Oportunidades</h1><p>Imóveis urbanos por ordem de desconto face à mediana residencial do INE.</p></div>
    <a class="button" href="{{ route('events.index') }}">Pesquisar imóveis</a>
</header>
<form method="get" action="{{ route('dashboard') }}" class="panel filter-panel">
    <h2>Filtrar oportunidades</h2>
    @include('archive.facets')
    <div class="map-actions">
        <button class="button" type="submit">Aplicar filtros</button>
        <a class="button secondary" href="{{ route('dashboard') }}">Limpar filtros</a>
    </div>
</form>
<div class="deal-grid">
@foreach([['Novos nos últimos 7 dias', $weekly], ['A terminar em 48 horas', $closing], ['Sem área disponível', $missing]] as [$title, $items])
    <section class="panel results">
        <div class="section-head"><h2>{{ $title }}</h2></div>
        @if($items === $missing)<p class="pad muted">Entradas recentes ou a terminar em 48 horas, sem área para calcular o desconto.</p>@endif
        @forelse($items as $item)
            <article class="event-row">
                <div class="event-top"><span class="ref">{{ $item->referencia }}</span>
                    @isset($item->desconto)<strong class="status">{{ Display::number($item->desconto, 1) }}% abaixo</strong>@endisset
                </div>
                <h3><a href="{{ route('events.show', $item->referencia) }}">{{ $item->titulo ?: $item->referencia }}</a></h3>
                <p class="muted">{{ implode(' · ', array_filter([$item->freguesia, $item->concelho, $item->distrito])) }}</p>
                <p>{{ $item->lance_atual === null ? 'Valor base' : 'Lance atual' }} <strong>{{ Display::euro($item->lance_atual ?? $item->valor_base) }}</strong></p>
                @isset($item->estimativa)
                    <p>Estimativa INE <strong>{{ Display::euro($item->estimativa) }}</strong></p>
                    <small class="muted">{{ $item->periodo_ine }} · DICOFRE {{ $item->zona }} · {{ $item->classe }}</small>
                @endisset
                @if($items === $weekly)
                    <p>{{ $item->data_publicacao ? 'Publicado' : 'Detetado' }} · {{ Display::date($item->data_publicacao ?? $item->primeira_observacao) }}</p>
                @endif
                <p>Fim · {{ Display::date($item->data_fim) }}</p>
            </article>
        @empty
            <p class="empty">Sem imóveis nestas condições.</p>
        @endforelse
        @if($items->hasPages())
            <nav class="pagination" aria-label="{{ $title }}">
                @if($items->previousPageUrl())<a href="{{ $items->previousPageUrl() }}">← Anterior</a>@endif
                @if($items->nextPageUrl())<a href="{{ $items->nextPageUrl() }}">Seguinte →</a>@endif
            </nav>
        @endif
    </section>
@endforeach
</div>
@endsection
