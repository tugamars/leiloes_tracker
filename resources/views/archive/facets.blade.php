<div class="form-grid advanced property-facets">
    @foreach(['distritos' => 'Distritos', 'concelhos' => 'Concelhos', 'subtipos' => 'Subtipos', 'tipologias' => 'Tipologias'] as $name => $label)
        @php
            $legacy = ['subtipos' => 'subtipo', 'tipologias' => 'tipologia'][$name] ?? null;
            $selected = $filters[$name] ?? ($legacy && isset($filters[$legacy]) ? [$filters[$legacy]] : []);
            $selected = array_map('strval', $selected);
        @endphp
        <label>{{ $label }}
            <select name="{{ $name }}[]" multiple size="5" aria-label="{{ $label }}">
                @foreach($facets[$name] as $value => $text)
                    <option value="{{ $value }}" @selected(in_array((string) $value, $selected, true))>{{ $text }}</option>
                @endforeach
            </select>
        </label>
    @endforeach
</div>
<p class="muted facet-hint">Selecione várias opções com Ctrl ou Cmd. Sem seleção, são incluídas todas as opções.</p>
