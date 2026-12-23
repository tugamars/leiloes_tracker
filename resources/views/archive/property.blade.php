@extends('layouts.app')
@section('title', 'Histórico do imóvel')
@php use App\Support\Display; @endphp
@section('content')
<a class="back" href="{{ route('events.index') }}">← Pesquisa</a>
<header class="page-head">
    <div><h1>Imóvel #{{ $property->id }}</h1><p>DICOFRE {{ $property->dicofre ?? '—' }} · Ligação {{ str_replace('_', ' ', $property->metodo_ligacao ?? 'por confirmar') }} · Confiança {{ $property->confianca === null ? '—' : Display::number($property->confianca * 100).'%' }}</p></div>
</header>
<section class="panel pad">
    <h2>Linha temporal</h2>
    <div class="table-wrap">
        <table>
            <thead><tr><th>Evento</th><th>Estado</th><th>Fim</th><th>Valor base</th><th>Variação da base</th><th>Último lance observado</th></tr></thead>
            <tbody>
                @foreach($events as $event)
                    <tr>
                        <td><a href="{{ route('events.show', $event->referencia) }}">{{ $event->referencia }}</a>
                            @if($event->quota)<span class="muted"> · Quota {{ $event->quota }}</span>@endif
                            @if($event->lote)<span class="muted"> · Lote</span>@endif
                        </td>
                        <td>{{ Display::STATES[$event->estado] }}</td><td>{{ Display::date($event->data_fim) }}</td>
                        <td>{{ Display::euro($event->valor_base) }}</td>
                        <td>{{ $event->variacao_base === null ? '—' : Display::number($event->variacao_base, 1).'%' }}</td>
                        <td>{{ Display::euro($event->lance_atual) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</section>
@endsection
