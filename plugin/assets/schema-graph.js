(() => {
    const kinds = {
        text: ['Texto', () => ''],
        number: ['Número', () => 0],
        boolean: ['Verdadeiro ou falso', () => false],
        object: ['Grupo de propriedades', () => ({})],
        list: ['Lista', () => []],
        reference: ['Referência por @id', () => ({ '@id': '' })],
        null: ['Nulo', () => null],
    };
    const propertyName = /^(?:@(?:type|id|value|language|list)|[A-Za-z][A-Za-z0-9_]*)$/;
    const context = new Set(['https://schema.org', 'https://schema.org/', 'http://schema.org']);

    function element(tag, text = '', attributes = {}) {
        const node = document.createElement(tag);
        node.textContent = text;
        for (const [key, value] of Object.entries(attributes)) {
            node.setAttribute(key, value);
        }
        return node;
    }

    function button(label, action, attributes) {
        const node = element('button', label, { type: 'button', class: 'button', ...attributes });
        node.addEventListener('click', action);
        return node;
    }

    function checkTree(value, depth, budget) {
        if (depth > 22 || --budget.remaining < 0
            || (typeof value === 'number' && (!Number.isFinite(value) || (Number.isInteger(value) && !Number.isSafeInteger(value))))) {
            throw new Error('Use o JSON-LD para editar um grafo muito profundo, grande ou com números de alta precisão.');
        }
        if (value && typeof value === 'object') {
            for (const child of Object.values(value)) {
                checkTree(child, depth + 1, budget);
            }
        }
    }

    function asNodes(value) {
        if (value && !Array.isArray(value) && Object.hasOwn(value, '@context') && !context.has(value['@context'])) {
            throw new Error('O editor aceita apenas o contexto Schema.org.');
        }
        const nodes = Array.isArray(value) ? value : (value?.['@graph'] ?? [value]);
        if (!Array.isArray(nodes) || nodes.length > 100
            || nodes.some(node => !node || Array.isArray(node) || typeof node !== 'object')) {
            throw new Error('Informe até 100 objetos Schema.org.');
        }
        checkTree(nodes, 0, { remaining: 12000 });
        return nodes;
    }

    function mount(editor) {
        const source = editor.querySelector('textarea');
        const extra = source.id === 'schema-extra' || source.dataset.property === 'extra';
        const faq = editor.dataset.faq === 'true';
        const fullEditor = editor.classList.contains('seo-graph') && !extra;
        const sourcePanel = editor.querySelector('[data-graph-source]');
        const visual = editor.querySelector('[data-graph-visual]');
        const tree = editor.querySelector('[data-graph-nodes]');
        const status = editor.querySelector('[data-graph-status]');
        const loadButton = editor.querySelector('[data-graph-load]');
        const importPanel = editor.querySelector('[data-graph-import]');
        const urlPanel = editor.querySelector('[data-graph-url-import]');
        let nodes = [];
        let unsynced = false;
        const past = [], future = [];
        let lastField, lastTime = 0;
        function remember() {
            if (!fullEditor) return;
            const field = document.activeElement;
            const typed = field?.matches('textarea, input[type="number"]');
            const now = Date.now();
            if (!typed || lastField !== field || now - lastTime > 600) {
                past.push(source.value);
                if (past.length > 30) past.shift();
            }
            lastTime = now;
            lastField = field;
            future.length = 0;
        }
        function restore(from, to) {
            if (!editable() || !from.length) return;
            to.push(source.value);
            source.value = from.pop();
            lastField = null;
            load();
            source.dispatchEvent(new CustomEvent('csgs-graph-change', {bubbles:true}));
            refreshHistory();
        }
        const undo = button('Desfazer no grafo', () => restore(past,future));
        const redo = button('Refazer no grafo', () => restore(future,past));
        function refreshHistory() {
            undo.disabled = unsynced || !past.length;
            redo.disabled = unsynced || !future.length;
        }
        if (fullEditor) {
            const history = element('div','',{class:'seo-graph-history'});
            history.append(undo,redo);
            visual.append(history);
            refreshHistory();
            editor.addEventListener('keydown', event => {
                if (!(event.ctrlKey || event.metaKey) || event.altKey || event.target.matches('input,textarea,select')) return;
                const key = event.key.toLowerCase();
                if (!['z','y'].includes(key)) return;
                event.preventDefault();
                event.stopPropagation();
                if (key === 'y' || event.shiftKey) restore(future,past);
                else restore(past,future);
            });
        }

        function load() {
            try {
                nodes = source.value.trim() ? asNodes(JSON.parse(source.value)) : (extra ? [{}] : []);
                if (extra && nodes.length !== 1) {
                    throw new Error('Use somente um grupo de propriedades adicionais.');
                }
                unsynced = false;
                visual.hidden = false;
                status.textContent = '';
                render();
                return true;
            } catch (error) {
                unsynced = true;
                status.textContent = error instanceof SyntaxError ? 'O JSON-LD contém erro de sintaxe.' : error.message;
                return false;
            }
        }

        function write() {
            remember();
            refreshHistory();
            source.value = extra && !Object.keys(nodes[0]).length ? '' : nodes.length ? JSON.stringify(nodes, null, 2) : '';
            source.dispatchEvent(new CustomEvent('csgs-graph-change', {bubbles: true}));
            status.textContent = '';
        }

        function editable() {
            return !unsynced && !source.disabled;
        }

        function assign(object, key, value) {
            Object.defineProperty(object, key, { value, enumerable: true, configurable: true, writable: true });
        }

        function scalar(value, update, label) {
            if (value === null) {
                return element('span', 'Nulo');
            }
            if (typeof value === 'boolean') {
                const select = element('select', '', { 'aria-label': label });
                select.append(element('option', 'Verdadeiro', { value: 'true' }), element('option', 'Falso', { value: 'false' }));
                select.value = String(value);
                select.addEventListener('change', () => update(select.value === 'true'));
                return select;
            }
            const numeric = typeof value === 'number';
            const input = numeric ? element('input', '', { type: 'number', step: 'any', required: '' }) : element('textarea', '', { rows: '1' });
            input.setAttribute('aria-label', label);
            input.value = String(value);
            input.addEventListener('input', () => {
                if (numeric) {
                    const number = input.valueAsNumber;
                    const invalid = !Number.isFinite(number) || (Number.isInteger(number) && !Number.isSafeInteger(number));
                    input.setCustomValidity(invalid ? 'Informe um número com precisão suportada.' : '');
                    if (invalid) {
                        return;
                    }
                }
                update(numeric ? input.valueAsNumber : input.value);
            });
            return input;
        }

        function addControl(container, values, rebuild, faq) {
            const list = Array.isArray(values);
            const controls = element('div', '', { class: 'csgs-graph-controls' });
            if (faq) {
                if (list) {
                    controls.append(button('Adicionar pergunta', () => {
                        if (!editable() || values.length >= 100) return;
                        values.push({ '@type': 'Question', name: '', url: '', image: '',
                            acceptedAnswer: { '@type': 'Answer', text: '' } });
                        write();
                        rebuild();
                        const group = container.querySelector(':scope > .csgs-graph-row:nth-last-child(2) > details');
                        if (group) group.open = true;
                    }));
                    container.append(controls);
                }
                return;
            }
            const key = element('input', '', { type: 'text', placeholder: 'Ex. offers', 'aria-label': 'Nome da nova propriedade' });
            const kind = element('select', '', { 'aria-label': 'Tipo do novo valor' });
            for (const [id, [label]] of Object.entries(kinds)) {
                kind.append(element('option', label, { value: id }));
            }
            const add = () => {
                if (!editable()) {
                    return;
                }
                if (!list && (!propertyName.test(key.value.trim()) || Object.hasOwn(values, key.value.trim()))) {
                    status.textContent = 'Informe uma propriedade válida que ainda não exista neste grupo.';
                    key.focus();
                    return;
                }
                const value = kinds[kind.value][1]();
                if (list) {
                    values.push(value);
                } else {
                    assign(values, key.value.trim(), value);
                }
                write();
                status.textContent = '';
                rebuild();
                if (editor.classList.contains('seo-graph')) {
                    const row = Array.from(container.querySelectorAll(':scope > .csgs-graph-row')).at(-1);
                    const group = row?.querySelector('details');
                    if (group) group.open = true;
                    else row?.querySelector(':scope > textarea, :scope > input, :scope > select')?.focus();
                }
            };
            if (!list) {
                controls.append(key);
                key.addEventListener('keydown', event => {
                    if (event.key === 'Enter') {
                        event.preventDefault();
                        add();
                    }
                });
            }
            if (fullEditor && !list) {
                const tools = element('div', '', { class: 'seo-graph-tools' });
                const open = (type) => {
                    controls.hidden = false;
                    kind.value = type;
                    key.focus();
                };
                tools.append(button('Adicionar propriedade', () => open('text'), { 'aria-label': 'Adicionar propriedade' }),
                    button('Adicionar propriedade de grupo', () => open('object'), { 'aria-label': 'Adicionar propriedade de grupo' }));
                controls.append(kind, button('Inserir', add), button('Cancelar', () => {
                    key.value = '';
                    controls.hidden = true;
                    status.textContent = '';
                    const toolbar = container.closest('details.seo-inline-group')?.parentElement.querySelector(':scope > .csgs-graph-controls > .seo-group-tools');
                    (toolbar || tools).firstChild.focus();
                }));
                controls.hidden = true;
                container.prepend(tools, controls);
                return;
            }
            controls.append(kind, button(list ? 'Adicionar item' : 'Adicionar propriedade', add));
            if (!list && editor.classList.contains('seo-graph')) {
                controls.append(button('Adicionar grupo', () => {
                    kind.value = 'object';
                    add();
                }));
            }
            container.append(controls);
        }

        function children(container, values, depth, faq) {
            const actions = container.querySelector(':scope > .seo-group-actions');
            container.replaceChildren();
            if (actions && !editor.dataset.converted) container.append(actions);
            const list = Array.isArray(values);
            const rebuild = () => children(container, values, depth, faq);
            for (const [key, value] of Object.entries(values)) {
                const label = list ? 'Item ' + (Number(key) + 1) : key;
                const row = element('div', '', { class: 'csgs-graph-row' });
                const header = element('div', '', { class: 'csgs-graph-controls' });
                if (list) {
                    header.append(element('span', label));
                } else {
                    const name = element('input', '', { value: key, 'aria-label': 'Propriedade ' + key });
                    name.addEventListener('change', () => {
                        const replacement = name.value.trim();
                        if (replacement === key) {
                            return;
                        }
                        if (!editable() || !propertyName.test(replacement) || Object.hasOwn(values, replacement)) {
                            name.value = key;
                            status.textContent = 'Informe uma propriedade válida que ainda não exista neste grupo.';
                            return;
                        }
                        assign(values, replacement, values[key]);
                        delete values[key];
                        write();
                        rebuild();
                    });
                    header.append(name);
                }
                if (list) {
                    const index = Number(key);
                    const move = target => {
                        if (!editable()) return;
                        [values[target], values[index]] = [values[index], values[target]];
                        write();
                        rebuild();
                    };
                    if (index > 0) header.append(button('Subir item', () => move(index - 1)));
                    if (index + 1 < values.length) header.append(button('Descer item', () => move(index + 1)));
                }
                header.append(button('Duplicar', () => {
                    if (!editable()) return;
                    if (list) {
                        if (faq && values.length >= 100) {
                            status.textContent = 'O limite é de 100 perguntas.';
                            return;
                        }
                        values.splice(Number(key) + 1, 0, structuredClone(values[key]));
                        write();
                        rebuild();
                        return;
                    }
                    const existing = header.querySelector('[data-copy-name]');
                    if (existing) {
                        existing.focus();
                        return;
                    }
                    const controls = element('div', '', {class: 'csgs-graph-controls'});
                    const next = element('input', '', {'data-copy-name': '', 'aria-label': 'Nome da cópia de ' + key, placeholder: 'Nova propriedade'});
                    const duplicate = () => {
                        if (!editable()) return;
                        const name = next.value.trim();
                        if (!propertyName.test(name) || Object.hasOwn(values, name)) {
                            next.setCustomValidity('Escolha uma propriedade válida e diferente.');
                            next.reportValidity();
                            return;
                        }
                        assign(values, name, structuredClone(values[key]));
                        write();
                        rebuild();
                    };
                    next.addEventListener('input', () => next.setCustomValidity(''));
                    next.addEventListener('keydown', event => {
                        if (event.key === 'Enter') {
                            event.preventDefault();
                            duplicate();
                        } else if (event.key === 'Escape') {
                            event.preventDefault();
                            event.stopPropagation();
                            controls.remove();
                            header.querySelector('[aria-label^="Duplicar "]')?.focus();
                        }
                    });
                    controls.append(next, button('Criar cópia', duplicate), button('Cancelar', () => controls.remove()));
                    header.append(controls);
                    next.focus();
                }, { 'aria-label': 'Duplicar ' + label }));
                header.append(button('Remover', () => {
                    if (!editable()) {
                        return;
                    }
                    if (list) {
                        values.splice(Number(key), 1);
                    } else {
                        delete values[key];
                    }
                    write();
                    rebuild();
                }, { 'aria-label': 'Remover ' + label }));
                if (faq && !list && key === '@type') row.hidden = true;
                if (fullEditor) {
                    const copy = header.querySelector('[aria-label^="Duplicar "]');
                    const remove = header.querySelector('[aria-label^="Remover "]');
                    for (const control of [copy, remove]) {
                        control.title = control.getAttribute('aria-label');
                        control.classList.add(control === copy ? 'seo-copy' : 'seo-remove');
                    }
                    if (!list && key === '@type' && editor.dataset.faq) row.hidden = true;
                    if (!list && (key === '@type' || faq)) {
                        copy.remove();
                        remove.remove();
                        header.firstChild.readOnly = true;
                    }
                }
                row.append(header);
                if (value !== null && typeof value === 'object') {
                    const group = element('details');
                    const nested = element('div');
                    group.append(element('summary', Array.isArray(value) ? 'Itens da lista' : 'Propriedades do grupo'), nested);
                    const populate = () => {
                        if (group.open && !nested.hasChildNodes()) children(nested, value, depth + 1, faq);
                    };
                    if (fullEditor && !faq && !Array.isArray(value) && depth < 20) {
                        const copy = header.querySelector('.seo-copy');
                        const remove = header.querySelector('.seo-remove');
                        const actions = element('div', '', {class: 'seo-group-tools'});
                        const open = index => {
                            group.open = true;
                            populate();
                            nested.querySelector(':scope > .seo-graph-tools')?.children[index]?.click();
                        };
                        actions.append(button('Adicionar propriedade', () => open(0), {'aria-label':'Adicionar propriedade em ' + label}),
                            button('Adicionar propriedade de grupo', () => open(1), {'aria-label':'Adicionar grupo em ' + label}));
                        if (copy && remove) {
                            copy.textContent = 'Duplicar grupo';
                            remove.textContent = 'Excluir';
                            actions.append(copy, remove);
                        }
                        header.append(actions);
                        group.classList.add('seo-inline-group');
                    }
                    group.addEventListener('toggle', populate);
                    group.addEventListener('csgs-expand', populate);
                    if (fullEditor && (depth < 3 || (faq && depth === 3)) && Object.keys(values).length <= 24 && Object.keys(value).length <= 24) {
                        group.open = true;
                    }
                    row.append(group);
                } else {
                    row.append(scalar(value, updated => {
                        if (editable()) {
                            assign(values, key, updated);
                            write();
                        }
                    }, 'Valor de ' + label));
                }
                container.append(row);
                if (fullEditor && depth === 1 && nodes.length === 1 && values['@type'] === 'Service') {
                    if (key === 'description' && editor.dataset.shortcode) {
                        const preview = element('div', '', { class: 'csgs-graph-row seo-graph-code' });
                        const code = element('input', '', { readonly: '', value: editor.dataset.shortcode, 'aria-label': 'Shortcode deste serviço' });
                        code.addEventListener('click', () => code.select());
                        preview.append(element('span', 'Shortcode'), code,
                            element('small', 'Use este shortcode no widget Shortcode do Elementor para exibir o serviço no conteúdo. A referência vale apenas para esta página e será publicada ao salvar o documento.'));
                        container.append(preview);
                    }
                    if (key === 'serviceType') row.append(element('small', 'Informe o tipo de serviço oferecido.'));
                }
            }
            if (depth < 21) {
                addControl(container, values, rebuild, faq);
            }
            if (actions && editor.dataset.converted) container.append(actions);
        }

        function render() {
            tree.replaceChildren();
            nodes.forEach((node, index) => {
                const heading = element('legend', fullEditor && typeof node['@type'] === 'string'
                    ? node['@type'] : 'Nó ' + (index + 1));
                const box = element('fieldset', '', { class: 'csgs-graph-node' });
                const fields = element('div');
                const toggle = button('Recolher', () => {
                    fields.hidden = !fields.hidden;
                    toggle.textContent = fields.hidden ? 'Expandir' : 'Recolher';
                    toggle.setAttribute('aria-expanded', String(!fields.hidden));
                }, { 'aria-expanded': 'true' });
                heading.append(toggle);
                box.append(heading);
                if (!extra && !faq) box.append(button('Duplicar nó', () => {
                    if (!editable() || nodes.length >= 100) {
                        status.textContent = 'Revise o JSON ou o limite de 100 nós.';
                        return;
                    }
                    const copy = structuredClone(node);
                    delete copy['@id'];
                    nodes.splice(index + 1, 0, copy);
                    write();
                    render();
                }), button('Remover nó', () => {
                    if (editable()) {
                        nodes.splice(index, 1);
                        write();
                        render();
                    }
                }));
                if (fullEditor) {
                    heading.append(...box.querySelectorAll(':scope > button'));
                }
                box.append(fields);
                children(fields, node, 1, faq && node['@type'] === 'FAQPage');
                if (fullEditor) {
                    const groups = fields.getElementsByTagName('details');
                    const actions = element('div', '', { class: 'seo-group-actions' });
                    actions.append(button('Expandir grupos', () => {
                        // The collection grows as each lazy group renders its children.
                        for (const group of groups) {
                            group.open = true;
                            group.dispatchEvent(new Event('csgs-expand'));
                        }
                    }), button('Recolher grupos', () => {
                        for (const group of groups) group.open = false;
                    }));
                    if (editor.dataset.converted && nodes.length === 1) {
                        const secondary = element('div', '', { class: 'seo-node-actions' });
                        const [collapse, duplicate, remove] = heading.querySelectorAll('button');
                        secondary.append(collapse, duplicate);
                        remove.textContent = 'Excluir';
                        remove.classList.add('seo-delete-node');
                        remove.setAttribute('aria-label', 'Excluir nó');
                        box.append(secondary);
                        fields.append(actions);
                    } else fields.prepend(actions);
                }
                tree.append(box);
            });
        }

        editor.querySelector('[data-graph-add]').addEventListener('click', () => {
            if (!editable()) {
                return;
            }
            if (nodes.length >= 100) {
                status.textContent = 'O limite é de 100 nós.';
                return;
            }
            nodes.push({ '@type': 'Thing', name: '' });
            write();
            render();
            tree.lastElementChild.querySelector('[aria-label="Valor de @type"]').focus();
        });
        source.addEventListener('input', () => {
            unsynced = true;
            visual.hidden = true;
            status.textContent = 'Carregue o JSON-LD para continuar no editor visual.';
        });
        loadButton.hidden = false;
        loadButton.addEventListener('click', () => {
            const changed = unsynced;
            if (load() && changed && fullEditor) {
                past.length = future.length = 0;
                lastField = null;
                refreshHistory();
            }
        });
        if (!importPanel && !urlPanel) {
            editor.querySelector('[data-graph-add]').hidden = extra || faq;
            sourcePanel.open = !load();
            visual.hidden = unsynced;
            return;
        }
        importPanel.hidden = false;
        importPanel.querySelector('[data-graph-extract]').addEventListener('click', () => {
            if (source.disabled) {
                return;
            }
            try {
                const input = importPanel.querySelector('[data-graph-html]').value;
                if (new TextEncoder().encode(input).length > 1048576) {
                    throw new Error('Cole até 1 MiB de HTML.');
                }
                const html = document.createElement('template');
                html.innerHTML = input;
                const scripts = [...html.content.querySelectorAll('script[type="application/ld+json" i]:not([src])')];
                const imported = asNodes(scripts.flatMap(script => asNodes(JSON.parse(script.textContent))));
                if (!imported.length || imported.some(node => !node['@type'])) {
                    throw new Error('O HTML precisa conter nós JSON-LD com @type.');
                }
                const json = JSON.stringify(imported, null, 2);
                if (new TextEncoder().encode(json).length > 262144) {
                    throw new Error('O JSON-LD extraído ultrapassa 256 KiB.');
                }
                source.value = json;
                source.dispatchEvent(new CustomEvent('csgs-graph-change', {bubbles: true}));
                load();
                status.textContent = imported.length + ' nó(s) carregado(s). Revise o grafo antes de salvar.';
            } catch (error) {
                status.textContent = error instanceof SyntaxError ? 'Um script JSON-LD contém erro de sintaxe.' : error.message;
            }
        });
        const urlField = urlPanel.querySelector('[data-graph-url]');
        const urlStatus = urlPanel.querySelector('[data-graph-url-status]');
        const fetchButton = urlPanel.querySelector('[data-graph-fetch]');
        const preview = urlPanel.querySelector('[data-graph-url-preview]');
        const previewList = urlPanel.querySelector('[data-graph-url-nodes]');
        let candidates = [];
        urlPanel.hidden = false;
        fetchButton.addEventListener('click', async () => {
            if (source.disabled) {
                return;
            }
            if (!urlField.value.trim()) {
                urlStatus.textContent = 'Informe a URL pública.';
                urlField.focus();
                return;
            }
            fetchButton.disabled = true;
            preview.hidden = true;
            previewList.replaceChildren();
            candidates = [];
            urlStatus.textContent = 'Buscando Schema na origem…';
            try {
                const body = new URLSearchParams({
                    action: 'csgs_seo_schema_url_preview',
                    url: urlField.value,
                    post_id: urlPanel.dataset.postId,
                    nonce: urlPanel.dataset.nonce,
                });
                const response = await fetch(window.ajaxurl, { method: 'POST', body, credentials: 'same-origin' });
                const result = await response.json();
                if (!response.ok || !result.success || !Array.isArray(result.data?.nodes)) {
                    throw new Error(result.data?.message || 'Não foi possível buscar o Schema.');
                }
                candidates = result.data.nodes;
                for (const node of candidates) {
                    const line = element('li');
                    const label = element('label');
                    const checkbox = element('input', '', { type: 'checkbox' });
                    checkbox.checked = node.selected;
                    const show = element('details');
                    show.append(element('summary', 'Ver JSON-LD'), element('pre', node.json));
                    label.append(checkbox, ' ' + node.label);
                    line.append(label, show);
                    previewList.append(line);
                }
                preview.hidden = false;
                urlStatus.textContent = candidates.length + ' nó(s) encontrado(s).'
                    + (result.data.skipped ? ' ' + result.data.skipped + ' script(s) incompatível(is) ignorado(s).' : '');
            } catch (error) {
                urlStatus.textContent = error instanceof SyntaxError ? 'A resposta do WordPress não pôde ser lida.' : error.message;
            } finally {
                fetchButton.disabled = false;
            }
        });
        urlPanel.querySelector('[data-graph-url-use]').addEventListener('click', () => {
            if (source.disabled) {
                return;
            }
            const selected = candidates.filter((_node, index) => previewList.children[index].querySelector('input').checked);
            if (!selected.length) {
                urlStatus.textContent = 'Selecione pelo menos um nó.';
                return;
            }
            source.value = '[' + selected.map(node => node.json).join(',\n') + ']';
            source.dispatchEvent(new CustomEvent('csgs-graph-change', {bubbles: true}));
            sourcePanel.open = true;
            if (load()) {
                status.textContent = selected.length + ' nó(s) carregado(s). Revise o grafo antes de salvar.';
            }
        });
        if (extra) {
            editor.querySelector('[data-graph-add]').hidden = true;
            importPanel.hidden = true;
            urlPanel.hidden = true;
        }
        if (load()) {
            sourcePanel.open = false;
        }
    }
    document.querySelectorAll('[data-csgs-graph]').forEach(mount);
    window.csgsMountSchemaGraph = mount;
})();
