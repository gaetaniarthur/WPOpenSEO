(() => {
    'use strict';
    const norm = text => text.toLocaleLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    function distance(lat, lng, otherLat, otherLng) {
        const d = Math.PI / 180;
        const h = Math.sin((lat - otherLat) * d / 2) ** 2 +
            Math.cos(lat*d) * Math.cos(otherLat*d) * Math.sin((lng - otherLng)*d/2) ** 2;
        return 12742 * Math.asin(Math.sqrt(Math.min(1, h)));
    }
    function initialize(container) {
        const list = container.querySelector('.sx-unit-list');
        if (!list || container.dataset.initialized) return;
        container.dataset.initialized = '1';
        const units = [...list.children].map((el, i) => {
            const lat = parseFloat(el.dataset.lat), lng = parseFloat(el.dataset.lng);
            const known = Number.isFinite(lat) && Number.isFinite(lng);
            const control = el.querySelector('[data-sx-map]');
            if (known && control) {
                control.hidden = false;
                control.addEventListener('click', () => {
                    const frame = el.querySelector('iframe');
                    control.setAttribute('aria-expanded', frame ? 'false' : 'true');
                    control.textContent = frame ? 'Exibir mapa do OpenStreetMap' : 'Fechar mapa';
                    if (frame) { frame.remove(); return; }
                    const view = document.createElement('iframe');
                    const params = new URLSearchParams({
                        bbox: [lng-.015,lat-.01,lng+.015,lat+.01].join(','),
                        layer: 'mapnik', marker: [lat, lng].join(','),
                    });
                    view.title = 'Mapa de ' + (el.querySelector('h3')?.textContent || 'localização');
                    view.referrerPolicy = 'no-referrer';
                    view.width = '100%';
                    view.height = '300';
                    view.src = 'https://www.openstreetmap.org/export/embed.html?' + params;
                    el.append(view);
                });
            }
            return {el, lat, lng, known, i, text: norm(el.textContent)};
        });
        const tools = container.querySelector('.sx-locator-tools');
        if (!tools) return;
        tools.hidden = false;
        const query = tools.querySelector('[data-sx-query]');
        const radius = tools.querySelector('[data-sx-radius]');
        const locate = tools.querySelector('[data-sx-geo]');
        const status = tools.querySelector('[role=status]');
        let here, version = 0;
        function filter() {
            const term = norm(query.value.trim());
            let count = 0;
            for (const u of units) u.km = here && u.known ? distance(...here,u.lat,u.lng) : Infinity;
            for (const u of units.slice().sort((a,b) => a.km - b.km || a.i - b.i)) {
                const show = u.text.includes(term) && (!here || u.km <= Math.min(500,Math.max(1,Number(radius.value)))) && count < +container.dataset.limit;
                if (show) count++;
                u.el.hidden = !show;
                u.el.querySelector('.sx-distance').textContent = show && here ? u.km.toLocaleString('pt-BR', {maximumFractionDigits:1}) + ' km' : '';
                list.append(u.el);
            }
            status.textContent = count === 1 ? '1 unidade' : count + ' unidades';
        }
        locate.disabled = !navigator.geolocation || !units.some(u => u.known);
        locate.addEventListener('click', () => {
            status.textContent = 'Consultando localização…';
            const request = ++version;
            navigator.geolocation.getCurrentPosition(({coords}) => {
                if (request !== version) return;
                here = [coords.latitude, coords.longitude]; filter();
            }, () => { if (request === version) status.textContent = 'Localização indisponível. Procure pelo endereço.'; }, {timeout: 12000});
        });
        tools.querySelector('[data-sx-clear]').addEventListener('click', () => {
            version++; query.value = ''; here = null; radius.value = radius.defaultValue; filter();
        });
        query.addEventListener('input',filter);
        radius.addEventListener('input',filter);
        filter();
    }
    const start = () => document.querySelectorAll('.sx-local-directory').forEach(initialize);
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded',start);
    else start();
})();
