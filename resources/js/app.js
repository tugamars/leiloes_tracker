import '../css/app.css';
import { zoneEditor } from './search';

const mapContainer = document.querySelector('#mapa');
if (mapContainer) {
    import('leaflet').then(({ default: L }) => {
        const points = JSON.parse(document.querySelector('#map-points').textContent);
        const map = L.map(mapContainer, { scrollWheelZoom: false }).setView([39.6, -8.0], 6);
        if (mapContainer.dataset.tiles) {
            L.tileLayer(mapContainer.dataset.tiles, {
                maxZoom: 19,
                attribution: '© <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',
            }).addTo(map);
        }

        const markers = new Map();
        points.forEach(({ ref, title, lat, lon, url }) => {
            const link = document.createElement('a');
            link.textContent = title;
            link.href = url;

            const row = Array.from(document.querySelectorAll('[data-event]')).find((event) => event.dataset.event === ref);
            const marker = L.marker([lat, lon], {
                title: title,
                icon: L.divIcon({ className: 'map-dot', iconSize: [18, 18] }),
            }).addTo(map).bindPopup(link);
            markers.set(ref, marker);
            marker.on('popupopen', () => row?.classList.add('active'));
            marker.on('popupclose', () => row?.classList.remove('active'));
        });
        if (points.length > 0) {
            map.fitBounds(points.map(({ lat, lon }) => [lat, lon]), { maxZoom: 13, padding: [30, 30] });
        }

        document.querySelectorAll('[data-event]').forEach((row) => {
            const marker = markers.get(row.dataset.event);
            row.addEventListener('mouseenter', () => marker?.getElement()?.classList.add('active'));
            row.addEventListener('mouseleave', () => marker?.getElement()?.classList.remove('active'));
            row.addEventListener('focusin', () => marker?.getElement()?.classList.add('active'));
            row.addEventListener('focusout', () => marker?.getElement()?.classList.remove('active'));
        });

        zoneEditor(map, L);
        const button = document.querySelector('[data-use-map]');
        button.hidden = false;
        button.addEventListener('click', () => {
            const bounds = map.getBounds();
            const form = document.querySelector('#pesquisa');
            form.elements.bbox.value = [
                Math.max(-180, bounds.getWest()), Math.max(-90, bounds.getSouth()),
                Math.min(180, bounds.getEast()), Math.min(90, bounds.getNorth()),
            ].map((coordinate) => coordinate.toFixed(5)).join(',');
            form.requestSubmit();
        });
    });
}

const canvas = document.querySelector('#bid-chart');
if (canvas) {
    const points = JSON.parse(document.querySelector('#bid-points').textContent)
        .map(({ time, value }) => ({ timestamp: Date.parse(time), value }));
    const context = canvas.getContext('2d');
    const euro = new Intl.NumberFormat('pt-PT', {
        style: 'currency', currency: 'EUR', maximumFractionDigits: 0,
    });
    const dates = new Intl.DateTimeFormat('pt-PT', {
        day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit', timeZone: 'Europe/Lisbon',
    });

    new ResizeObserver(() => {
        const width = canvas.clientWidth;
        const height = canvas.clientHeight;
        const ratio = window.devicePixelRatio || 1;
        canvas.width = width * ratio;
        canvas.height = height * ratio;
        context.scale(ratio, ratio);
        context.font = '12px system-ui';
        const low = Math.min(...points.map(({ value }) => value));
        const high = Math.max(...points.map(({ value }) => value));
        const start = points[0].timestamp;
        const end = points.at(-1).timestamp;
        const left = Math.max(context.measureText(euro.format(high)).width, context.measureText(euro.format(low)).width) + 10;
        const plotWidth = Math.max(1, width - left - 12);
        const plotHeight = height - 44;
        const x = (timestamp) => start === end ? left + plotWidth / 2 : left + plotWidth * (timestamp - start) / (end - start);
        const y = (value) => high === low ? 12 + plotHeight / 2 : 12 + plotHeight * (high - value) / (high - low);

        context.fillStyle = '#546962';
        context.strokeStyle = '#dce5dc';
        for (const value of new Set([low, high])) {
            context.fillText(euro.format(value), 0, y(value) + 4);
            context.beginPath();
            context.moveTo(left, y(value));
            context.lineTo(width - 12, y(value));
            context.stroke();
        }
        context.fillText(dates.format(start), left, height - 5);
        if (start !== end) {
            const endLabel = dates.format(end);
            const textWidth = context.measureText(endLabel).width;
            if (width - 12 - textWidth > left + context.measureText(dates.format(start)).width) {
                context.fillText(endLabel, width - 12 - textWidth, height - 5);
            }
        }

        context.strokeStyle = '#21624e';
        context.fillStyle = '#21624e';
        context.lineWidth = 2.5;
        context.beginPath();
        context.moveTo(x(start), y(points[0].value));
        points.slice(1).forEach(({ timestamp, value }, index) => {
            context.lineTo(x(timestamp), y(points[index].value));
            context.lineTo(x(timestamp), y(value));
        });
        context.stroke();
        points.forEach(({ timestamp, value }) => {
            context.beginPath();
            context.arc(x(timestamp), y(value), 3, 0, 2 * Math.PI);
            context.fill();
        });
    }).observe(canvas);
}
