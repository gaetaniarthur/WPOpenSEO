(() => {
    const choices = document.getElementById('csgs-schema-choices');
    if (!choices) return;
    const { types, taxonomies, posts, terms, authors, archives } = JSON.parse(choices.textContent);
    const schemaType = document.getElementById('schema-type');
    const useRules = document.getElementById('schema-use-rules');
    const preview = document.querySelector('.csgs-preview');
    const result = preview.querySelector('pre');
    const status = preview.querySelector('[role=status]');
    const submit = preview.querySelector('[data-preview-model]');
    const form = submit.form;
    let revision = 0;

    function invalidate() {
        revision++;
        result.hidden = true;
        status.textContent = '';
    }
    for (const event of ['input', 'change', 'csgs-graph-change', 'csgs-converted']) form.addEventListener(event, invalidate);

    function make(tag, label, className) {
        const control = document.createElement(tag);
        if (label) control.textContent = label;
        if (className) control.className = className;
        return control;
    }

    function button(label, action) {
        const control = make('button', label, 'button');
        control.type = 'button';
        control.addEventListener('click', action);
        return control;
    }

    function field(row, label, control) {
        const wrap = make('label', label);
        wrap.append(control);
        row.append(wrap);
        return control;
    }

    function select(row, label, options, current, update, multiple = false) {
        const input = field(row, label, make('select'));
        input.multiple = multiple;
        const selected = [current].flat().map(String);
        const values = new Map(Object.entries(options));
        for (const id of selected) {
            if (id && !values.has(id)) values.set(id, 'Valor existente · ' + id);
        }
        for (const [value, text] of values) {
            input.add(new Option(text, value, false, selected.includes(value)));
        }
        input.addEventListener('change', () => update(multiple
            ? [...input.selectedOptions].map(option => Number(option.value)) : input.value));
        return input;
    }

    function text(row, label, current, update) {
        const input = field(row, label, make('input'));
        input.type = 'text';
        input.value = current || '';
        input.addEventListener('input', () => update(input.value.trim()));
        return input;
    }

    function rulesEditor(source, insertion) {
        if (!source) return;
        const editor = make('div', '', 'csgs-rules');
        const rows = make('div');
        const notice = make('p');
        notice.setAttribute('role', 'status');
        const raw = make('details');
        raw.append(make('summary', 'Editar JSON'));
        source.before(editor, raw);
        raw.append(source);
        let rules = [];

        function save(rebuild = false) {
            source.value = JSON.stringify(rules, null, 2);
            if (source.id === 'schema-rules') {
                useRules.checked = true;
                toggleFields();
            }
            invalidate();
            if (rebuild) render();
        }

        function visibility(row, rule) {
            select(row, 'Ação', {include: 'Incluir', exclude: 'Excluir'}, rule.condition, value => {
                rule.condition = value;
                save();
            });
            const contexts = {general: 'Todo o site', singular: 'Conteúdo'};
            if (!schemaType || schemaType.value === 'custom_graph') contexts.archive = 'Arquivo ou busca';
            select(row, 'Contexto', contexts, rule.category, value => {
                Object.assign(rule, {category: value, type: 'all', value: 0, postTaxonomy: ''});
                save(true);
            });
            if (rule.category === 'general') return;
            const singular = rule.category === 'singular';
            select(row, 'Tipo', {all: 'Todos', ...(singular ? types : archives)}, rule.type, value => {
                Object.assign(rule, {type: value, value: 0, postTaxonomy: ''});
                save(true);
            });
            if (rule.type === 'all') return;
            if (singular && taxonomies[rule.type]) {
                select(row, 'Selecionar por', {'': 'Conteúdo', ...taxonomies[rule.type]}, rule.postTaxonomy || '', value => {
                    Object.assign(rule, {postTaxonomy: value, value: 0});
                    save(true);
                });
            }
            const targets = singular ? (rule.postTaxonomy ? terms[rule.postTaxonomy] : posts[rule.type])
                : (rule.type === 'author' ? authors : terms[rule.type]);
            if (targets || singular) {
                const options = singular && rule.postTaxonomy ? {'0': 'Selecione um termo'} : {'0': 'Todos'};
                select(row, 'Destino', {...options, ...targets}, rule.value || 0, value => {
                    rule.value = Number(value);
                    save();
                });
            }
        }

        function placement(row, rule) {
            const input = text(row, 'Tipo de destino', rule.type, value => {
                rule.type = value;
                authorSelect.parentElement.hidden = value !== 'ProfilePage';
                if (value !== 'ProfilePage') {
                    rule.authors = [];
                    authorSelect.selectedIndex = -1;
                }
                save();
            });
            input.setAttribute('list', 'csgs-schema-targets');
            const authorSelect = select(row, 'Autores (vazio inclui todos)', authors, rule.authors || [], ids => {
                rule.authors = ids;
                save();
            }, true);
            authorSelect.parentElement.hidden = rule.type !== 'ProfilePage';
            text(row, 'Propriedade (vazia mescla campos)', rule.property, value => {
                if (value) rule.property = value;
                else delete rule.property;
                save();
            }).setAttribute('list', 'csgs-schema-properties');
        }

        function render() {
            rows.replaceChildren();
            rules.forEach((rule, index) => {
                const row = make('div', '', 'csgs-rule');
                if (insertion) placement(row, rule);
                else visibility(row, rule);
                row.append(button('Duplicar', () => {
                    rules.splice(index + 1, 0, structuredClone(rule));
                    save(true);
                }), button('Remover', () => {
                    rules.splice(index, 1);
                    save(true);
                }));
                rows.append(row);
            });
        }

        function load() {
            try {
                const parsed = JSON.parse(source.value);
                if (!Array.isArray(parsed) || parsed.some(item => !item || typeof item !== 'object' || Array.isArray(item))) {
                    throw new Error();
                }
                rules = parsed;
                render();
                editor.hidden = false;
                notice.textContent = '';
            } catch {
                editor.hidden = true;
                raw.open = true;
                notice.textContent = 'Confira o JSON para reabrir as regras visuais.';
            }
        }
        editor.append(rows, button(insertion ? 'Adicionar inserção' : 'Adicionar condição', () => {
            rules.push(insertion ? {type: 'WebPage', authors: []}
                : {condition: 'include', category: 'singular', type: 'all', value: 0, postTaxonomy: ''});
            save(true);
        }));
        raw.after(notice);
        source.addEventListener('input', () => {
            if (source.id === 'schema-rules') {
                useRules.checked = true;
                toggleFields();
            }
            load();
        });
        schemaType?.addEventListener('change', load);
        load();
    }

    function toggleFields() {
        if (!useRules) return;
        for (const id of ['schema-scope', 'schema-include', 'schema-include_terms', 'schema-archive-context']) {
            const input = document.getElementById(id);
            if (input) input.closest('tr').hidden = useRules.checked;
        }
    }
    useRules?.addEventListener('change', toggleFields);
    toggleFields();
    const lists = {
        'csgs-schema-targets': ['WebPage', 'WebSite', 'ProfilePage', 'Article', 'BlogPosting', 'NewsArticle', 'Product', 'Service', 'Organization', 'LocalBusiness', 'Person', 'CollectionPage', 'FAQPage', 'HowTo'],
        'csgs-schema-properties': ['subjectOf', 'about', 'mentions', 'hasPart', 'provider', 'author', 'offers', 'mainEntity', 'review', 'video'],
    };
    for (const [id, values] of Object.entries(lists)) {
        const list = make('datalist');
        list.id = id;
        for (const value of values) list.append(new Option(value, value));
        form.append(list);
    }
    document.getElementById('schema-insert-type')?.setAttribute('list', 'csgs-schema-targets');
    document.getElementById('schema-insert-property')?.setAttribute('list', 'csgs-schema-properties');
    for (const id of ['schema-imported-rules', 'schema-rules', 'schema-imported-insertions', 'schema-placements']) {
        rulesEditor(document.getElementById(id), id.includes('insertions') || id === 'schema-placements');
    }

    for (const field of form.querySelectorAll('[id$="-cssSelector"]')) {
        const toggle = document.getElementById(field.id.replace('cssSelector', 'speakable'));
        function check() {
            field.setCustomValidity('');
            if (toggle.value !== 'enable') return;
            const selectors = field.value.trim().split(/\r?\n/).filter(value => value.trim());
            if (!selectors.length || selectors.some(value => !CSS.supports('selector(' + value.trim() + ')'))) {
                field.setCustomValidity('Informe um seletor CSS válido por linha.');
            }
        }
        toggle.addEventListener('change', check);
        form.addEventListener('csgs-converted', check);
        field.addEventListener('input', check);
        check();
    }

    submit.addEventListener('click', async () => {
        for (const field of form.querySelectorAll('[name^="csgs_schema_model["]')) {
            if (!field.reportValidity()) return;
        }
        const body = new FormData();
        for (const [name, value] of new FormData(form)) {
            if (name.startsWith('csgs_schema_model[')) body.append(name, value);
        }
        body.set('post_id', submit.dataset.previewModel);
        body.set('action', 'csgs_seo_schema_preview');
        body.set('target', document.getElementById('csgs-preview-target').value);
        body.set('nonce', form.elements.csgs_schema_nonce.value);
        const requested = revision;
        submit.disabled = true;
        result.hidden = true;
        status.textContent = 'Validando o modelo…';
        try {
            const response = await fetch(window.ajaxurl, {method: 'POST', body});
            const {success, data} = await response.json();
            if (requested !== revision) return;
            if (!success) throw new Error(data.message);
            const messages = ['Estrutura validada localmente.'];
            messages.push(...(data.warnings || []));
            if (!data.enabled) messages.push('O modelo ou a publicação de Schema está desativado.');
            if (!data.applies) messages.push(data.inserting ? 'Inserção condicionada à existência do nó de destino.' : 'Simulação fora das condições de exibição.');
            status.textContent = messages.join(' ');
            result.textContent = JSON.stringify(data.graph, null, 2);
            result.hidden = false;
        } catch (error) {
            if (requested === revision) status.textContent = error.message;
        } finally {
            submit.disabled = false;
        }
    });
})();
