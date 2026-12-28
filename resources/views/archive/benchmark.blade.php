@php use App\Support\Display; @endphp
<section class="panel pad">
    <div class="section-head embedded">
        <h2>Avaliação de mercado — INE</h2>
        @if($benchmark)<span class="status">{{ $benchmark->periodo_ine }}</span>@endif
    </div>
    @if(!$benchmark)
        <p class="muted">Sem referência residencial do INE compatível com os dados deste imóvel e o período do leilão.</p>
    @else
        @php
            [$level, $name] = match (strlen($benchmark->zona)) {
                6 => ['Freguesia', $event->freguesia],
                4 => ['Concelho', $event->concelho],
                default => ['Distrito', $event->distrito],
            };
        @endphp
        <p><strong>{{ Display::euro($benchmark->valor_m2) }}/m²</strong> · {{ $level }} de {{ $name ?: $benchmark->zona }} · {{ $benchmark->classe === 'total' ? 'Todas as tipologias' : $benchmark->classe }}</p>
        @if($estimate > 0)
            @php
                $prices = array_filter(['Estimativa' => $estimate, 'Valor base' => $event->valor_base,
                    'Valor mínimo' => $event->valor_minimo, 'Último lance' => $event->lance_atual], fn ($price) => $price !== null);
                $scale = max($prices);
            @endphp
            <p>Estimativa para {{ Display::number($area, 2) }} m² de área {{ $event->area_privativa > 0 ? 'privativa' : 'total' }}</p>
            <div class="bars">
                @foreach($prices as $label => $price)
                    <div class="bar">
                        <span>{{ $label }}</span>
                        <div class="bar-track" aria-hidden="true"><i @class(['negative' => $price > $estimate]) style="width: {{ 100 * $price / $scale }}%"></i></div>
                        <strong>{{ Display::euro($price) }}</strong>
                    </div>
                @endforeach
            </div>
            @if($event->lance_atual !== null)
                @php $delta = round($estimate - $event->lance_atual, 2); @endphp
                @if($delta == 0)
                    <p>O último lance coincide com a estimativa.</p>
                @else
                    <p>O último lance está <strong>{{ Display::number(100 * abs($delta) / $estimate, 2) }}% {{ $delta > 0 ? 'abaixo' : 'acima' }}</strong> da estimativa ({{ Display::euro(abs($delta)) }} de diferença).</p>
                @endif
            @endif
            <p class="muted">A estimativa não considera a conservação, a ocupação ou outras características do imóvel.</p>
        @else
            <p class="muted">Não calculamos a estimativa para lotes, quotas ou imóveis sem área válida.</p>
        @endif
        <small class="muted">{{ $benchmark->fonte }} · Mediana das vendas nos 12 meses até ao fim do trimestre indicado.</small>
    @endif
</section>
