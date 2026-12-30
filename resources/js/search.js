for (const field of document.querySelectorAll('.price-range')) {
    const [low, high, min, max] = field.querySelectorAll('input');
    const format = new Intl.NumberFormat('pt-PT', { maximumFractionDigits: 2 });
    function update(event) {
        const cap = Number(high.max);
        if (event) {
            const thumb = event.target;
            const unit = cap / 1000;
            thumb.value = Math.round(thumb.value / unit) * unit;
            if (+low.value > +high.value) thumb.value = thumb === low ? high.value : low.value;
            min.value = +low.value ? low.value : '';
            max.value = +high.value === cap ? '' : high.value;
        }
        low.style.zIndex = +high.value < cap / 2 ? 2 : 1;
        field.querySelector('output').textContent = format.format(low.value) + ' – ' +
            (max.value ? format.format(high.value) : 'Sem limite');
        field.style.setProperty('--from', low.value / cap * 100 + '%');
        field.style.setProperty('--to', high.value / cap * 100 + '%');
    }
    field.querySelector('button').onclick = () => {
        low.max = high.max = Number(high.max) * 2;
        if (!max.value) high.value = high.max;
        update();
    };
    field.oninput = update;
    update();
}

export function zoneEditor(map, L) {
    const el = id => document.getElementById(id);
    const tools = el('zone-tools');
    const zones = JSON.parse(el('zones').textContent);
    const boxes = [...document.querySelectorAll('[name="zonas[]"]')];
    const selected = L.featureGroup().addTo(map);
    const draft = L.layerGroup().addTo(map);
    const chooser = el('edit-zone');
    let current, points = [];
    function showSelected() {
        selected.clearLayers();
        for (const zone of zones) {
            if (boxes.some(box => box.checked && +box.value === zone.id)) {
                L.geoJSON(JSON.parse(zone.shape), { interactive: false, color: '#21624e' }).addTo(selected);
            }
        }
        if (selected.getBounds().isValid()) map.fitBounds(selected.getBounds(), { padding: [20, 20], maxZoom: 15 });
    }
    boxes.forEach(box => box.onchange = showSelected);
    showSelected();

    function render() {
        draft.clearLayers();
        const polygon = L.polygon(points, { color: '#b46412', interactive: false }).addTo(draft);
        points.forEach((point, i) => {
            const marker = L.marker(point, { draggable: true, icon: L.divIcon({ className: 'vertex', iconSize: [16, 16] }) }).addTo(draft);
            marker.on('drag', () => {
                points[i] = marker.getLatLng();
                polygon.setLatLngs(points);
            });
        });
        el('save').disabled = points.length < 3;
    }
    function start(zone) {
        current = zone;
        selected.clearLayers();
        el('editor').hidden = false;
        el('remove').hidden = !zone;
        el('zone-error').textContent = '';
        el('zone-name').value = zone?.nome ?? '';
        if (chooser) chooser.value = zone?.id ?? '';
        points = zone ? JSON.parse(zone.shape).coordinates[0].slice(0, -1).map(([x,y]) => L.latLng(y,x)) : [];
        if (zone) map.fitBounds(points, { padding: [30,30] });
        render();
    }
    el('draw').onclick = () => start();
    el('cancel').onclick = () => {
        el('editor').hidden = true;
        if (chooser) chooser.value = '';
        draft.clearLayers();
        showSelected();
    };
    if (chooser) chooser.onchange = () => chooser.value ? start(zones.find(z => z.id === +chooser.value)) : el('cancel').click();
    map.on('click', e => {
        if (el('editor').hidden) return;
        points.push(e.latlng);
        render();
    });
    el('undo').onclick = () => { points.pop(); render(); };
    async function send(method) {
        const id = current?.id;
        el('save').disabled = el('remove').disabled = true;
        try {
            const response = await fetch(tools.dataset.url + (id ? '/' + id : ''), {
                method,
                headers: { 'X-CSRF-TOKEN': tools.dataset.token, 'Content-Type': 'application/json', Accept: 'application/json' },
                body: JSON.stringify({ nome: el('zone-name').value, points: points.map(p => [p.lng, p.lat]) }),
            });
            const result = await response.json();
            if (!response.ok) throw Error(result.message || 'Não foi possível guardar a zona.');
            const params = new URLSearchParams(new FormData(el('pesquisa')));
            for (const [key,value] of [...params]) if (!value) params.delete(key);
            params.delete('zonas[]', String(result.id));
            if (method !== 'DELETE') params.append('zonas[]', result.id);
            location.search = params;
        } catch (error) {
            el('zone-error').textContent = error.message;
            el('remove').disabled = false;
            render();
        }
    }
    el('save').onclick = () => send(current ? 'PUT' : 'POST');
    el('remove').onclick = () => { if (confirm('Apagar esta zona?')) send('DELETE'); };
}
