(() => {
    'use strict';
    const form = document.getElementById('sx-setup');
    if (!form) return;
    const boxes = Array.from(form.querySelectorAll('input[name="active[]"]'));
    const field = name => form.elements.namedItem(name);
    const requires = input => input.dataset.requires.split(' ').filter(Boolean);
    const selected = () => boxes.filter(box => box.checked).map(box => box.value);
    const notice = document.createElement('p');
    notice.setAttribute('aria-live', 'polite');
    form.prepend(notice);
    const draft = 'sx-setup-' + field('revision').value + '-' + field('profile').value;
    const fields = ['name', 'type', 'logo'];
    const setup = !!field('setup');
    if (setup) {
        try {
            const saved = JSON.parse(sessionStorage.getItem(draft));
            if (saved && Array.isArray(saved.active)) {
                boxes.forEach(box => { box.checked = saved.active.includes(box.value); });
                fields.forEach(k => { if (typeof saved[k] === 'string') field(k).value = saved[k]; });
                notice.textContent = 'Rascunho recuperado nesta aba. Confira os dados antes de concluir.';
            }
        } catch (ignore) { /* Storage is optional. */ }
    }
    form.addEventListener('input', e => {
        if (boxes.includes(e.target)) {
            const changed = e.target;
            boxes.forEach(box => {
                if (changed.checked && requires(changed).includes(box.value)) box.checked = true;
                if (!changed.checked && requires(box).includes(changed.value)) box.checked = false;
            });
            notice.textContent = selected().length + ' módulos selecionados. As dependências foram ajustadas.';
        }
        if (!setup) return;
        const values = {active: selected()};
        fields.forEach(k => { values[k] = field(k).value; });
        try { sessionStorage.setItem(draft, JSON.stringify(values)); } catch (ignore) {}
    });
    form.addEventListener('submit', () => {
        try { sessionStorage.removeItem(draft); } catch (ignore) {}
    });
})();
