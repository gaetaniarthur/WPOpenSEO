const schemaType = document.getElementById('schema-type');
if (schemaType) {
    const panels = document.querySelectorAll('[data-csgs-schema-types]');
    const conversion = document.getElementById('csgs-preset-conversion');
    const preview = conversion.querySelector('[data-csgs-conversion-preview]');
    const apply = conversion.querySelector('[data-csgs-conversion-apply]');
    const status = conversion.querySelector('[data-csgs-conversion-status]');
    const aliases = {
        step: ['recipeInstructions'],
        recipeInstructions: ['step'],
        totalTime: ['duration', 'timeRequired'],
        duration: ['totalTime', 'timeRequired'],
        timeRequired: ['duration', 'totalTime'],
    };
    let previousType = schemaType.value;
    let sourceType = previousType;
    let copies = [];
    const extra = document.getElementById('schema-extra');
    const advanced = new Map();

    const showFields = () => {
        for (const panel of panels) {
            const visible = panel.dataset.csgsSchemaTypes.split(',').includes(schemaType.value);
            panel.hidden = !visible;
            for (const field of panel.querySelectorAll('input, select, textarea')) {
                field.disabled = !visible;
            }
        }
    };

    function fields(type) {
        const result = new Map();
        for (const panel of panels) {
            if (!panel.dataset.csgsSchemaTypes.split(',').includes(type)) {
                continue;
            }
            for (const field of panel.querySelectorAll('input[name], select[name], textarea[name]')) {
                const match = field.name.match(/^csgs_schema_model(?:\[preset\]\[[A-Za-z]+\])?\[([A-Za-z_][A-Za-z_0-9]*)\](\[\])?$/);
                if (match) {
                    const key = match[1];
                    result.set(key, [...(result.get(key) || []), field]);
                }
            }
        }
        return result;
    }

    function heading(fields, key) {
        return fields[0].labels?.[0]?.textContent.trim() || key;
    }

    function showList(heading, labels) {
        if (!labels.length) {
            return;
        }
        const title = document.createElement('p');
        title.textContent = heading;
        const list = document.createElement('ul');
        list.className = 'ul-disc';
        for (const label of [...new Set(labels)]) {
            const item = document.createElement('li');
            item.textContent = label;
            list.append(item);
        }
        preview.append(title, list);
    }

    function review() {
        conversion.hidden = sourceType === schemaType.value || [sourceType, schemaType.value].includes('custom_graph');
        copies = [];
        preview.replaceChildren();
        if (conversion.hidden) {
            return;
        }
        const visible = document.createElement('p');
        const from = [...schemaType.options].find(option => option.value === sourceType);
        visible.textContent = (from?.textContent || sourceType) + ' → ' + schemaType.selectedOptions[0].textContent
            + '. O modelo é atualizado ao salvar.';
        preview.append(visible);
        const destination = fields(schemaType.value);
        const transferable = [];
        const retained = [];
        const skipped = [];
        for (const [key, origin] of fields(sourceType)) {
            if (key === 'extra') {
                const saved = advanced.get(sourceType) || '[{}]';
                if (saved.replace(/\s+/g, '') !== '[{}]') {
                    (extra.value === saved && destination.has(key) ? retained : skipped).push('Propriedades avançadas do preset');
                }
                continue;
            }
            if (!origin.some(field => field.value.trim() !== '')) {
                continue;
            }
            const candidate = [key, ...(aliases[key] || [])].find(name => destination.has(name));
            const target = destination.get(candidate) || [];
            const label = heading(origin, key);
            if (origin.length !== target.length) {
                skipped.push(label);
                continue;
            }
            origin.forEach((field, index) => {
                const next = target[index];
                const value = field.value;
                if (value.trim() === '') {
                    return;
                }
                if (candidate === 'recipeInstructions' && value.startsWith('@steps:')
                    && document.getElementById('schema-recipe-instructionMode')?.value === 'single') {
                    skipped.push(label);
                    return;
                }
                const optionAllowed = next.tagName !== 'SELECT' || [...next.options].some(option => option.value === value);
                if (!optionAllowed || (next.value.trim() !== '' && next.value !== value)) {
                    skipped.push(label);
                } else if (next.value === value) {
                    retained.push(heading(target, candidate));
                } else {
                    copies.push([next, value]);
                    transferable.push(heading(target, candidate));
                }
            });
        }
        showList('Campos que serão preenchidos', transferable);
        showList('Campos já preenchidos com o mesmo valor', retained);
        showList('Campos que ficam fora da conversão', skipped);
        apply.disabled = copies.length === 0;
    }

    schemaType.addEventListener('change', () => {
        sourceType = previousType;
        previousType = schemaType.value;
        if (extra) {
            advanced.set(sourceType, extra.value);
            extra.value = advanced.get(previousType) || '[{}]';
            const panel = extra.closest('[data-csgs-graph]');
            panel.querySelector('[data-graph-load]').click();
            if (panel.querySelector('[data-graph-status]').textContent) {
                panel.querySelector('[data-graph-source]').open = true;
                panel.querySelector('[data-graph-visual]').hidden = true;
            }
        }
        status.textContent = '';
        showFields();
        review();
    });
    apply.addEventListener('click', () => {
        const count = copies.length;
        for (const [field, value] of copies) {
            field.value = value;
        }
        review();
        status.textContent = count + ' campo(s) preenchido(s). Revise o modelo antes de salvar.';
        schemaType.form.dispatchEvent(new Event('csgs-converted'));
    });
    for (const panel of panels) {
        panel.addEventListener('input', () => {
            if (!conversion.hidden) {
                status.textContent = '';
                review();
            }
        });
    }
    // Preserve the native submission field and keep multiline instructions editable after conversion.
    function multilineSteps(source, mode) {
        if (!source) return;
        const group = document.createElement('div');
        source.after(group);
        const help = document.getElementById(source.id + '-help');
        let saved = null;
        let plain = null;
        function render() {
            group.replaceChildren();
            source.hidden = false;
            if (help) help.hidden = false;
            if (!source.value.startsWith('@steps:') || mode?.value === 'single') return;
            let parts;
            try {
                parts = JSON.parse(source.value.slice(7));
            } catch {
                return;
            }
            if (!Array.isArray(parts) || !parts.length || !parts.every(part => typeof part === 'string')) return;
            source.hidden = true;
            if (help) help.hidden = true;
            const sync = () => {
                source.value = '@steps:' + JSON.stringify(parts);
                source.dispatchEvent(new Event('input', {bubbles: true}));
            };
            parts.forEach((part, i) => {
                const label = document.createElement('label');
                label.textContent = 'Etapa ' + (i + 1) + ' · Instrução ou Nome | Instrução';
                const input = document.createElement('textarea');
                input.className = 'large-text';
                input.rows = 3;
                input.disabled = source.disabled;
                input.value = part;
                input.addEventListener('input', () => {
                    parts[i] = input.value;
                    sync();
                });
                label.append(input);
                group.append(label);
            });
            const action = (text, click) => {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'button';
                button.textContent = text;
                button.onclick = () => {
                    click();
                    sync();
                    render();
                    group.querySelector('label:last-of-type textarea').focus();
                };
                group.append(button);
            };
            if (parts.length < 50) action('Adicionar etapa', () => parts.push(''));
            if (parts.length > 1) action('Remover última etapa', () => parts.pop());
        }
        mode?.addEventListener('change', () => {
            if (mode.value === 'single' && source.hidden) {
                saved = source.value;
                plain = JSON.parse(saved.slice(7)).map(line => line.slice(line.indexOf('|') + 1).trim()).join('\n');
                source.value = plain;
            } else if (saved && mode.value !== 'single') {
                if (source.value === plain) source.value = saved;
                saved = null;
            }
            render();
        });
        schemaType.form.addEventListener('csgs-converted', render);
        render();
    }
    multilineSteps(document.getElementById('schema-howto-step'));
    multilineSteps(document.getElementById('schema-recipe-recipeInstructions'), document.getElementById('schema-recipe-instructionMode'));
    showFields();
}
