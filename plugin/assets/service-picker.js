(() => {
    for (const editor of document.querySelectorAll('[data-csgs-services]')) {
        const panel = editor.querySelector('[data-csgs-picker]');
        const search = panel.querySelector('input');
        const find = panel.querySelector('[data-find-service]');
        const select = panel.querySelector('select');
        const add = panel.querySelector('[data-add-service]');
        const status = panel.querySelector('[data-picker-status]');
        const list = editor.querySelector('textarea');
        panel.hidden = false;

        find.addEventListener('click', async () => {
            const query = search.value.trim();
            if (!query) {
                search.focus();
                return;
            }
            find.disabled = select.disabled = add.disabled = true;
            select.replaceChildren();
            status.textContent = 'Buscando…';
            try {
                const response = await fetch(editor.dataset.endpoint, {
                    method: 'POST',
                    credentials: 'same-origin',
                    body: new URLSearchParams({
                        action: 'csgs_seo_search_services',
                        post_id: editor.dataset.post,
                        _ajax_nonce: editor.dataset.nonce,
                        query,
                    }),
                });
                const { data, success } = await response.json();
                if (!response.ok || !success) {
                    throw new Error();
                }
                for (const { id, title } of data) {
                    select.add(new Option(`${title} (#${id})`, id));
                }
                select.disabled = add.disabled = data.length === 0;
                status.textContent = data.length ? 'Selecione um resultado.' : 'Nenhum conteúdo encontrado.';
            } catch {
                status.textContent = 'A busca falhou. Tente novamente.';
            } finally {
                find.disabled = false;
            }
        });
        search.addEventListener('keydown', event => {
            if (event.key === 'Enter') {
                event.preventDefault();
                find.click();
            }
        });
        add.addEventListener('click', () => {
            const id = select.value;
            const lines = list.value.split(/\r?\n/).filter(line => line.trim());
            if (lines.some(line => line.split('|')[0].trim() === id)) {
                status.textContent = 'O conteúdo já está na lista.';
            } else if (id && lines.length < 100) {
                list.value = [...lines, id].join('\n');
                list.dispatchEvent(new Event('input', { bubbles: true }));
                status.textContent = 'Conteúdo adicionado à lista.';
            } else {
                status.textContent = 'A lista aceita até 100 conteúdos.';
            }
        });
    }
    for (const picker of document.querySelectorAll('[data-csgs-model-picker]')) {
        const panel = picker.querySelector('[data-model-controls]');
        const select = panel.querySelector('select');
        const status = panel.querySelector('[data-model-status]');
        const ids = picker.querySelector('input');
        panel.hidden = false;
        panel.querySelector('[data-add-model]').addEventListener('click', () => {
            if (!select.value) {
                select.focus();
                return;
            }
            const selected = ids.value.trim().split(/[\s,]+/).filter(Boolean);
            if (selected.includes(select.value) || selected.length >= 50) {
                status.textContent = selected.includes(select.value) ? 'O modelo já está na lista.' : 'A lista aceita até 50 modelos.';
                return;
            }
            ids.value = [...selected, select.value].join(', ');
            ids.dispatchEvent(new Event('input', { bubbles: true }));
            status.textContent = 'Modelo adicionado.';
        });
    }
})();
