document.addEventListener('DOMContentLoaded', () => {
    const panel = document.querySelector('#csgs-seo-editor-panel');
    if (!panel) return;
    const form = panel.querySelector('form');
    const defaults = JSON.parse(panel.dataset.defaults);
    const dark = window.matchMedia('(prefers-color-scheme: dark)');
    const theme = () => {
        const mode = window.elementor?.settings?.editorPreferences?.model?.get('ui_theme') || defaults.theme;
        panel.classList.toggle('seo-dark', mode === 'dark' || (mode === 'auto' && dark.matches));
    };
    theme();
    dark.addEventListener('change', theme);
    panel.addEventListener('csgs:opened', theme);
    const field = (name) => form.elements['csgs_seo[' + name + ']'];
    const find = (selector) => panel.querySelector(selector);
    const all = (selector) => [...panel.querySelectorAll(selector)];
    const make = (tag, text = '', cls = '') => {
        const node = document.createElement(tag);
        node.className = cls;
        node.textContent = text;
        return node;
    };
    const button = (text, action, label = text) => {
        const el = make('button', text);
        el.type = 'button';
        el.setAttribute('aria-label', label);
        el.title = label;
        el.addEventListener('click', action);
        return el;
    };
    const change = (el, value) => {
        el.value = value;
        el.dispatchEvent(new Event('input', { bubbles: true }));
    };
    async function request(action, values) {
        const payload = new URLSearchParams({ action, ...values });
        for (const key of ['post_id', 'csgs_seo_nonce', 'csgs_seo[title]']) payload.set(key, form.elements[key].value);
        const res = await fetch(form.getAttribute('action'), {
            method: 'POST',
            body: payload,
            credentials: 'same-origin',
        });
        const result = await res.json();
        if (!res.ok || !result.success) throw Error(result.data?.message || 'Reabra o editor para renovar a sessão.');
        return result.data;
    }

    // Rank Math Free 1.0.283 • bundled icon font, GPL-3.0-or-later.
    const icons = {
        general: 0xea60,
        advanced: 0xed1f,
        schema: 0xec66,
        social: 0xec76,
        mobile: 0xea2e,
        desktop: 0xea67,
        edit: 0xec78,
        eye: 0xeba4,
        trash: 0xeaba,
        library: 0xeb97,
        import: 0xea5a,
        add: 0xeb9f,
        Article: 0xed4d,
        Book: 0xec73,
        Course: 0xec70,
        Dataset: 0xecf8,
        Event: 0xea43,
        FAQPage: 0xebbd,
        ClaimReview: 0xebf7,
        HowTo: 0xebbc,
        JobPosting: 0xed3a,
        Movie: 0xedc1,
        Music: 0xebc8,
        Person: 0xf3d8,
        Product: 0xed73,
        Recipe: 0xec3b,
        SoftwareApplication: 0xea9a,
        Service: 0xec66,
        search: 0xeaab,
        info: 0xebb4,
        facebook: 0,
    };
    function icon(key) {
        const el = make('i', String.fromCodePoint(icons[key] || icons.library), 'seo-symbol');
        el.setAttribute('aria-hidden', 'true');
        return el;
    }
    function action(key, label, handler, visible = true) {
        const el = button('', handler, label);
        el.append(icon(key));
        if (visible) el.append(label);
        return el;
    }
    for (const tab of all('[data-seo-tab],[data-snippet-tab],[data-preview-mode]')) {
        const key = tab.dataset.seoTab || tab.dataset.snippetTab || tab.dataset.previewMode;
        const label = key === 'schema' ? 'Dado estruturado (Schema)' : tab.textContent;
        tab.title = label;
        if (!tab.hasAttribute('aria-label')) tab.setAttribute('aria-label', label);
        tab.replaceChildren(icon(key), make('span', label));
    }
    function keyboardTabs(container, selector) {
        container.addEventListener('keydown', (event) => {
            const tabs = [...container.querySelectorAll(selector)];
            const index = tabs.indexOf(event.target);
            if (index < 0 || !['ArrowRight', 'ArrowLeft', 'Home', 'End'].includes(event.key)) return;
            event.preventDefault();
            event.stopPropagation();
            const next =
                event.key === 'Home'
                    ? 0
                    : event.key === 'End'
                      ? tabs.length - 1
                      : (index + (event.key === 'ArrowRight' ? 1 : -1) + tabs.length) % tabs.length;
            tabs[next].focus();
            tabs[next].click();
        });
    }
    keyboardTabs(panel, '[data-seo-tab]');
    keyboardTabs(panel, '[data-snippet-tab]');
    keyboardTabs(panel, '[data-preview-mode]');
    const score = find('[data-csgs-score]');
    const run = find('[data-score-run]');
    const scoreLine = make('div', 'Pré-visualizar', 'seo-preview-label');
    const badge = make('strong', '— / 100');
    scoreLine.append(badge);
    find('[data-seo-section=general]').prepend(scoreLine);
    const tests = make('div', '', 'seo-tests');
    score.before(tests);
    const keywords = field('focus_keyword');
    const tokens = () =>
        keywords.value
            .split(',')
            .map((x) => x.trim())
            .filter(Boolean);
    const box = make('div', '', 'seo-keywords');
    const list = make('div');
    const entry = make('input');
    entry.placeholder = 'Exemplo: SEO Maxxing';
    entry.setAttribute('aria-label', 'Adicionar palavra-chave');
    entry.autocomplete = 'off';
    keywords.hidden = true;
    keywords.after(box);
    box.append(list, entry);
    const label = keywords.closest('tr').querySelector('label');
    label.htmlFor = entry.id = 'seo-keyword-entry';
    function openTrends() {
        const dialog = make('dialog', '', 'csgs-seo-editor-dialog seo-trends');
        dialog.setAttribute('aria-label', 'Google Trends');
        const header = make('header');
        header.append(
            make('h2', 'Google Trends'),
            button('', () => dialog.close(), 'Fechar tendências'),
        );
        const sidebar = make('section'),
            right = make('section'),
            terms = make('div');
        const termInputs = tokens().slice(0, 5);
        const formField = (title, element) => {
            const label = make('label', title);
            label.append(element);
            sidebar.append(label);
            return element;
        };
        sidebar.append(make('h3', 'Comparar até cinco termos'), terms);
        const region = formField('Região', make('select'));
        for (const [code, title] of [
            ['BR', 'Brasil'],
            ['', 'Mundo'],
            ['PT', 'Portugal'],
            ['US', 'Estados Unidos'],
        ])
            region.add(new Option(title, code));
        const period = formField('Período', make('select'));
        for (const [code, title] of [
            ['today 12-m', 'Últimos 12 meses'],
            ['today 3-m', 'Últimos 90 dias'],
            ['today 5-y', 'Últimos 5 anos'],
            ['all', 'Desde 2004'],
        ])
            period.add(new Option(title, code));
        const link = make('a', 'Abrir no Google Trends ↗');
        link.target = '_blank';
        link.rel = 'noopener noreferrer';
        const update = () => {
            const selected = [...new Set(termInputs.map((s) => s.trim()).filter(Boolean))];
            if (!selected.length) return link.removeAttribute('href');
            const url = new URL('https://trends.google.com/trends/explore');
            url.search = new URLSearchParams({
                q: selected.join(','),
                date: period.value,
                geo: region.value,
                hl: 'pt-BR',
            });
            link.href = url.href;
        };
        for (let i = 0; i < 5; i++) {
            const input = make('input');
            input.value = termInputs[i] || '';
            input.placeholder = 'Termo ' + (i + 1);
            input.setAttribute('aria-label', input.placeholder);
            input.oninput = () => {
                termInputs[i] = input.value;
                update();
            };
            terms.append(input);
        }
        region.onchange = period.onchange = update;
        update();
        sidebar.append(
            link,
            make(
                'small',
                'A consulta usa os termos e as opções escolhidas. As palavras-chave da página permanecem intactas.',
            ),
        );
        const upload = make('input');
        upload.type = 'file';
        upload.accept = '.csv,text/csv';
        upload.setAttribute('aria-label', 'Importar CSV de interesse ao longo do tempo');
        const result = make('div');
        result.setAttribute('aria-live', 'polite');
        right.append(
            make('h3', 'Interesse ao longo do tempo'),
            make(
                'p',
                'Exporte o CSV desse gráfico no Google Trends e selecione o arquivo para comparar os valores de 0 a 100. O gráfico usa os termos e o período do arquivo.',
            ),
            upload,
            result,
        );
        upload.onchange = async () => {
            const file = upload.files[0];
            if (!file) return;
            result.replaceChildren();
            try {
                if (file.size > 2000000) throw Error();
                const lines = (await file.text())
                    .replace(/^\uFEFF/, '')
                    .split(/\r?\n/)
                    .filter((s) => s.trim());
                if (file !== upload.files[0]) return;
                const start = lines.findIndex((s) =>
                    /^"?(?:Semana|Dia|Mês|Data|Hora|Week|Day|Month|Date|Time)"?[,;]/i.test(s),
                );
                if (start < 0) throw Error();
                const sep = lines[start].match(/[,;]/)[0];
                const split = (line) => {
                    let quoted = false,
                        row = [''];
                    for (const c of line) {
                        if (c === '"') quoted = !quoted;
                        else if (c === sep && !quoted) row.push('');
                        else row[row.length - 1] += c;
                    }
                    if (quoted) throw Error();
                    return row.map((s) => s.trim());
                };
                const names = split(lines[start]).slice(1);
                const rows = lines.slice(start + 1).map(split);
                if (
                    !names.length ||
                    names.length > 5 ||
                    rows.length < 2 ||
                    rows.length > 10000 ||
                    rows.some(
                        (row) =>
                            row.length !== names.length + 1 ||
                            !/^\d{4}-\d\d/.test(row[0]) ||
                            row.slice(1).some((v) => !/^(?:<1|100|[0-9]{1,2})$/.test(v)),
                    )
                )
                    throw Error();
                const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
                svg.setAttribute('viewBox', '0 0 510 224');
                svg.setAttribute('role', 'img');
                svg.setAttribute('aria-label', 'Interesse relativo entre ' + rows[0][0] + ' e ' + rows.at(-1)[0]);
                const line = (points, color) => {
                    const path = document.createElementNS(svg.namespaceURI, 'polyline');
                    path.setAttribute('points', points);
                    path.setAttribute('stroke', color);
                    path.setAttribute('stroke-width', '2');
                    path.setAttribute('fill', 'none');
                    svg.append(path);
                };
                for (const y of [12, 62, 112, 162, 212]) line('5,' + y + ' 505,' + y, 'var(--csgs-line)');
                result.append(svg, make('p', rows[0][0] + ' — ' + rows.at(-1)[0]));
                names.forEach((name, i) => {
                    const color = ['#5387ed', '#db5555', '#b78400', '#a56adb', '#1593ab'][i];
                    const values = rows.map((row) => (row[i + 1] === '<1' ? 0.5 : Number(row[i + 1])));
                    line(
                        values.map((v, j) => 5 + (500 * j) / (rows.length - 1) + ',' + (212 - 2 * v)).join(' '),
                        color,
                    );
                    const legend = make('p', name + ' · pico ' + Math.max(...values).toLocaleString('pt-BR'));
                    legend.style.borderLeft = '4px solid ' + color;
                    legend.style.paddingLeft = '8px';
                    result.append(legend);
                });
                if (rows.some((r) => r.includes('<1')))
                    result.append(make('small', 'Valores abaixo de 1 foram estimados em 0,5.'));
            } catch {
                result.textContent = 'Confira o CSV de interesse ao longo do tempo com até cinco termos e 2 MB.';
            }
        };
        dialog.append(header, sidebar, right);
        panel.append(dialog);
        const controls = make('div');
        sidebar.append(controls);
        window.SeoMaxxingTrends?.attach({
            config: panel.querySelector('.sx-elementor-trends'), controls, root: right, region, period, link,
            inputs: [...terms.querySelectorAll('input')], modal: true,
        });
        dialog.onkeydown = (event) => {
            event.stopPropagation();
            if (event.key === 'Escape') {
                event.preventDefault();
                dialog.close();
            }
        };
        dialog.onclose = () => {
            dialog.remove();
            trends.focus();
        };
        dialog.showModal();
    }
    const trends = button('↗', openTrends, 'Comparar termos no Google Trends');
    label.after(trends);
    const help = keywords.parentElement.querySelector('.csgs-seo-help');
    if (help) {
        help.classList.add('seo-help');
        label.after(help);
    }
    let rows = [],
        labels,
        selected = 0,
        timer,
        watching,
        opened = false,
        again = false;
    const tone = (value) => (value >= 81 ? 'good' : value >= 51 ? 'fair' : 'poor');
    function chips() {
        list.replaceChildren();
        const terms = tokens();
        terms.forEach((term, index) => {
            const chip = make('span', '', 'seo-chip');
            const result = rows[index];
            chip.dataset.tone = tone(result?.score || 0);
            chip.classList.toggle('chosen', index === selected);
            const pick = button(
                (index ? '' : '★ ') + term,
                () => {
                    selected = index;
                    chips();
                    showTests();
                    list.children[index]?.firstChild.focus();
                },
                term,
            );
            pick.title = term + (result ? ' · ' + result.score + '/100' : '');
            pick.setAttribute('aria-pressed', String(index === selected));
            pick.setAttribute('aria-keyshortcuts', 'Alt+ArrowLeft Alt+ArrowRight Delete');
            pick.addEventListener('keydown', (event) => {
                const rest = tokens();
                let target = index;
                if (event.key === 'Delete') {
                    rest.splice(index, 1);
                    target = Math.min(index, rest.length - 1);
                } else if (event.altKey && ['ArrowLeft', 'ArrowRight'].includes(event.key)) {
                    target += event.key === 'ArrowLeft' ? -1 : 1;
                    if (target < 0 || target >= rest.length) return;
                    rest.splice(index, 1);
                    rest.splice(target, 0, term);
                } else return;
                event.preventDefault();
                event.stopPropagation();
                change(keywords, rest.join(','));
                (list.children[target]?.firstChild || entry).focus();
            });
            chip.append(pick);
            if (index)
                chip.append(
                    button(
                        '☆',
                        () => {
                            const rest = tokens();
                            rest.splice(index, 1);
                            change(keywords, [term, ...rest].join(','));
                        },
                        'Tornar principal ' + term,
                    ),
                );
            chip.append(
                button(
                    '×',
                    () => {
                        const rest = tokens();
                        rest.splice(index, 1);
                        change(keywords, rest.join(','));
                        entry.focus();
                    },
                    'Remover ' + term,
                ),
            );
            list.append(chip);
        });
        trends.disabled = !terms.length;
    }
    const commit = () => {
        const terms = entry.value
            .split(',')
            .map((x) => x.trim())
            .filter(Boolean);
        if (!terms.length) return;
        entry.value = '';
        const next = tokens();
        const unique = new Set(next.map((term) => term.normalize().toLocaleLowerCase('pt-BR')));
        for (const term of terms) {
            const key = term.normalize().toLocaleLowerCase('pt-BR');
            if (!unique.has(key)) next.push(term);
            unique.add(key);
        }
        if (next.length !== tokens().length) change(keywords, next.join(','));
    };
    entry.addEventListener('blur', commit);
    entry.addEventListener('keydown', (e) => {
        if (e.isComposing) return;
        if (['Enter', ','].includes(e.key)) {
            e.preventDefault();
            commit();
        } else if (e.key === 'Backspace' && !entry.value) {
            const terms = tokens();
            entry.value = terms.pop() || '';
            change(keywords, terms.join(','));
            e.preventDefault();
        }
    });
    entry.addEventListener('input', () => {
        if (entry.value.includes(',')) commit();
    });
    keywords.addEventListener('input', () => {
        selected = 0;
        rows = [];
        chips();
    });
    chips();

    function check(text, checked, onChange) {
        const label = make('label');
        const toggle = make('input');
        toggle.type = 'checkbox';
        toggle.checked = checked;
        toggle.addEventListener('change', () => onChange(toggle.checked));
        label.append(toggle, document.createTextNode(' ' + text));
        return label;
    }
    const pillar = field('pillar');
    pillar.closest('tr').hidden = true;
    const pillarBox = check('Este post é um conteúdo pilar (principal)', pillar.value === '1', (value) =>
        change(pillar, value ? '1' : '0'),
    );
    pillarBox.className = 'seo-pillar';
    const guide = make(
        'p',
        'Com o foco no termo, use Alt + ← ou → para mover e Delete para remover.',
        'seo-term-guide',
    );
    const pillarHelp = make('span', '', 'csgs-seo-help');
    const hint = make('span', 'Marque páginas centrais do site que devem receber links internos.', 'csgs-seo-tooltip');
    hint.id = 'seo-pillar-hint';
    hint.setAttribute('role', 'tooltip');
    const info = button('?', () => {}, 'O que é conteúdo pilar?');
    info.setAttribute('aria-describedby', hint.id);
    pillarHelp.append(info, hint);
    tests.before(guide, pillarBox, pillarHelp);

    const groups = {
        'SEO básico': [
            'keywordInTitle',
            'keywordInMetaDescription',
            'keywordInPermalink',
            'keywordIn10Percent',
            'keywordInContent',
            'lengthContent',
        ],
        Adicional: [
            'keywordInSubheadings',
            'keywordInImageAlt',
            'keywordDensity',
            'lengthPermalink',
            'linksHasExternals',
            'linksNotAllExternals',
            'linksHasInternal',
            'keywordNotUsed',
            'hasProductSchema',
            'isReviewEnabled',
        ],
        'Legibilidade do título': ['titleStartWithKeyword', 'titleSentiment', 'titleHasPowerWords', 'titleHasNumber'],
        'Legibilidade do conteúdo': ['contentHasTOC', 'contentHasShortParagraphs', 'contentHasAssets'],
    };
    const messages = {
        keywordInTitle: [
            'Excelente! Você está usando a palavra-chave de foco no título SEO.',
            'Adicione a palavra-chave de foco ao título SEO.',
        ],
        keywordInMetaDescription: [
            'Palavra-chave de foco usada na meta descrição de SEO.',
            'Inclua a palavra-chave de foco na meta descrição.',
        ],
        keywordInPermalink: [
            'Palavra-chave de foco encontrada na URL.',
            'A palavra-chave de foco não foi encontrada na URL.',
        ],
        keywordIn10Percent: [
            'A palavra-chave de foco aparece nos primeiros 10% do conteúdo.',
            'Use a palavra-chave no início do conteúdo.',
        ],
        keywordInContent: ['Palavra-chave de foco encontrada no conteúdo.', 'Use a palavra-chave de foco no conteúdo.'],
        lengthContent: [
            'O conteúdo alcançou a pontuação de extensão.',
            'Amplie o conteúdo com informações relevantes.',
        ],
        keywordInSubheadings: ['Palavra-chave encontrada nos subtítulos.', 'Inclua a palavra-chave em um subtítulo.'],
        keywordInImageAlt: [
            'Palavra-chave encontrada no texto alternativo.',
            'Use a palavra-chave no texto alternativo de uma imagem pertinente.',
        ],
        keywordDensity: [
            'A densidade da palavra-chave está adequada.',
            'Revise a frequência da palavra-chave no texto.',
        ],
        lengthPermalink: ['A URL está concisa.', 'Considere encurtar a URL.'],
        linksHasExternals: ['Foram encontrados links externos.', 'Inclua links para fontes externas relevantes.'],
        linksNotAllExternals: ['Há um link externo seguido.', 'Confira se algum link externo pode ser seguido.'],
        linksHasInternal: ['Foram encontrados links internos.', 'Adicione links para outras páginas do site.'],
        keywordNotUsed: ['Esta palavra-chave é inédita no site.', 'Esta palavra-chave já foi usada em outro conteúdo.'],
        hasProductSchema: ['Dados estruturados de produto encontrados.', 'Adicione os dados estruturados do produto.'],
        isReviewEnabled: ['As avaliações estão habilitadas.', 'Habilite as avaliações do produto.'],
        titleStartWithKeyword: [
            'A palavra-chave aparece no início do título.',
            'Aproxime a palavra-chave do início do título.',
        ],
        titleSentiment: [
            'O título expressa um sentimento.',
            'O título não expressa um sentimento positivo ou negativo.',
        ],
        titleHasPowerWords: ['O título contém uma palavra de impacto.', 'Considere uma palavra de impacto no título.'],
        titleHasNumber: ['O título contém um número.', 'O título não contém números.'],
        contentHasTOC: ['Índice de conteúdo encontrado.', 'Considere adicionar um índice de conteúdo.'],
        contentHasShortParagraphs: [
            'Os parágrafos são curtos.',
            'Divida os parágrafos longos para facilitar a leitura.',
        ],
        contentHasAssets: ['O conteúdo inclui mídia.', 'Enriqueça o conteúdo com imagens ou vídeos.'],
    };
    function showTests() {
        const row = rows[selected];
        const previous = [...tests.children].map((x) => x.open);
        tests.replaceChildren();
        badge.textContent = (row?.score ?? '—') + ' / 100';
        badge.dataset.tone = tone(row?.score || 0);
        if (!row) return;
        for (const [name, keys] of Object.entries(groups)) {
            const applicable = keys.filter((key) => row.tests[key]);
            if (!applicable.length) continue;
            const group = make('details');
            group.open = previous[tests.children.length] ?? !tests.children.length;
            const header = make('summary', name);
            const failures = applicable.filter((key) => !row.tests[key].passed).length;
            const count = make(
                'span',
                failures ? '× ' + failures + (failures === 1 ? ' Erro' : ' Erros') : '✓ Tudo certo',
            );
            count.dataset.tone = failures ? 'poor' : 'good';
            header.append(count);
            group.append(header);
            for (const key of applicable) {
                const test = row.tests[key];
                const item = make('p', messages[key]?.[test.passed ? 0 : 1] || labels[key]);
                const mark = make('b', test.passed ? '✓' : '×');
                mark.dataset.tone = test.passed ? 'good' : 'poor';
                item.prepend(mark);
                const hint = make(
                    'span',
                    test.maximum ? test.earned + '/' + test.maximum : test.passed ? 'Sim' : 'Não',
                );
                const detail = make('span', '', 'csgs-seo-help');
                const info = button('?', () => {}, labels[key]);
                hint.className = 'csgs-seo-tooltip';
                hint.textContent = labels[key] + ' · ' + hint.textContent;
                hint.id = 'seo-test-' + key;
                hint.setAttribute('role', 'tooltip');
                info.setAttribute('aria-describedby', hint.id);
                detail.append(info, hint);
                item.append(detail);
                group.append(item);
            }
            tests.append(group);
        }
    }
    function schedule() {
        clearTimeout(timer);
        if (!opened) return;
        timer = setTimeout(() => {
            if (run.disabled) {
                again = true;
                return;
            }
            rows = [];
            showTests();
            if (tokens().length) run.click();
            else {
                find('[data-score-status]').textContent = '';
                chips();
            }
        }, 420);
    }
    score.addEventListener('csgs:score', (event) => {
        if (event.detail.rows.map((row) => row.keyword).join(',') !== tokens().join(',')) return;
        ({ rows, labels } = event.detail);
        chips();
        showTests();
    });
    score.addEventListener('csgs:analysis-end', () => {
        if (again) {
            again = false;
            schedule();
        }
    });
    form.addEventListener('input', (e) => {
        if (e.target !== entry && e.target.name) schedule();
    });
    panel.addEventListener('csgs:opened', () => {
        opened = true;
        schedule();
        const frame = document.getElementById('elementor-preview-iframe');
        const observe = () => {
            watching?.disconnect();
            const root = frame?.contentDocument?.querySelector('[data-elementor-id="' + score.dataset.post + '"]');
            if (!root) return;
            watching = new MutationObserver(schedule);
            watching.observe(root, {
                childList: true,
                characterData: true,
                subtree: true,
                attributes: true,
                attributeFilter: ['src', 'alt', 'href'],
            });
            schedule();
        };
        if (frame && !watching) {
            frame.addEventListener('load', observe);
            observe();
            window.elementor?.settings?.page?.model?.on('change:post_title change:post_featured_image', () => {
                panel.dispatchEvent(new Event('csgs:refresh'));
                schedule();
            });
        }
    });

    const snippet = find('#csgs-seo-elementor-snippet');
    const modes = find('[data-preview-mode]').parentElement;
    const modeLabel = make('strong', 'Pré-visualizar');
    modes.prepend(modeLabel);
    const search = make('div', '', 'seo-search');
    const query = make('div');
    search.append(query, make('p', 'Tudo     Imagens     Vídeos     Notícias     Mapas     Mais'));
    modes.after(search);
    modes.addEventListener('click', () => {
        modeLabel.textContent =
            snippet.dataset.mode === 'mobile' ? 'Pré-visualizar em dispositivos móveis' : 'Pré-visualizar';
    });
    const vars = JSON.parse(panel.dataset.variables);
    find('[data-close-snippet]').setAttribute('aria-label', 'Fechar');
    const tips = {
        title: 'Isso é o que irá aparecer na primeira linha quando este post for mostrado nos resultados da pesquisa.',
        permalink: 'Este é o URL exclusivo da sua página, exibido abaixo do título do post nos resultados da pesquisa.',
        description: 'Esta descrição pode aparecer abaixo do título nos resultados da pesquisa.',
    };
    const ctx = make('canvas').getContext('2d');
    for (const output of all('[data-counter]')) {
        const key = output.dataset.counter;
        const control = document.getElementById(output.getAttribute('for'));
        const row = control.closest('tr');
        const tip = row.querySelector('.description');
        if (tip && !control.readOnly) tip.textContent = tips[key];
        const empty = output.closest('tr');
        row.querySelector('th').append(output);
        empty.remove();
        if (key === 'permalink') continue;
        const menu = make('select', '', 'seo-vars');
        menu.setAttribute('aria-label', 'Inserir variável em ' + (key === 'title' ? 'título' : 'descrição'));
        menu.add(new Option('⌄', ''));
        for (const token of Object.keys(vars)) menu.add(new Option(token, token));
        menu.onchange = () => {
            if (!menu.value) return;
            control.setRangeText(menu.value, control.selectionStart, control.selectionEnd, 'end');
            menu.value = '';
            control.focus();
            control.dispatchEvent(new Event('input', { bubbles: true }));
        };
        control.after(menu);
    }
    panel.addEventListener('csgs:preview', ({ detail }) => {
        const term = tokens()[0];
        if (term) {
            for (const el of all('[data-preview=title],[data-preview=description]')) {
                const text = el.textContent;
                const start = text.toLocaleLowerCase().indexOf(term.toLocaleLowerCase());
                if (start >= 0)
                    el.replaceChildren(
                        text.slice(0, start),
                        make('strong', text.slice(start, start + term.length)),
                        text.slice(start + term.length),
                    );
            }
        }
        query.replaceChildren(icon('search'), tokens()[0] || detail.title);
        for (const output of all('[data-counter]')) {
            const key = output.dataset.counter;
            const limit = key === 'title' ? 580 : key === 'description' ? 920 : 0;
            ctx.font = (key === 'title' ? '20px' : '14px') + ' Arial';
            const width = Math.round(ctx.measureText(detail[key]).width);
            output.dataset.width = limit ? ' (' + width + 'px / ' + limit + 'px)' : '';
            const ratio = limit ? width / limit : [...detail[key]].length / Number(output.dataset.limit);
            output.style.setProperty('--fill', Math.min(100, Math.round(100 * ratio)) + '%');
            output.classList.toggle('over', ratio > 1);
        }
    });
    const social = find('[data-snippet-section=social]');
    const networks = make('div', '', 'seo-networks');
    social.prepend(networks);
    for (const card of social.querySelectorAll('[data-social-network]')) {
        const author = make('div', '', 'seo-social-author');
        author.append(make('b', vars['%name%'] || vars['%sitename%'] || 'Autor'), make('small', 'Agora'));
        card.prepend(author);
    }
    social
        .querySelector('fieldset')
        .before(
            make(
                'p',
                'Personalize o título, a descrição e as imagens de sua publicação usadas ao compartilhar no Facebook e no Twitter.',
                'seo-social-note',
            ),
        );
    const fb = field('social_image').closest('tr');
    const tw = field('twitter_image').closest('tr');
    const fbTitle = field('social_title').closest('tr');
    fbTitle.before(fb);
    field('twitter_title').closest('tr').before(tw);
    fb.parentNode.append(field('og_type').closest('tr'));
    for (const row of [fb, tw]) {
        row.classList.add('seo-image-row');
        const select = row.querySelector('[data-csgs-image-field]');
        if (!select) continue;
        select.textContent = 'Adicionar imagem';
        const manual = button(
            'URL',
            () => {
                row.classList.toggle('manual');
                if (row.classList.contains('manual')) row.querySelector('input').focus();
            },
            'Editar URL da imagem',
        );
        const note = make('small', 'Envie uma imagem de pelo menos 600x315px. O tamanho recomendado é de 1200x630px.');
        row.querySelector('td').prepend(select, manual, note);
        row.classList.add('has-media');
    }
    panel.addEventListener('csgs:preview', ({ detail }) => {
        for (const key of ['social_title', 'social_description', 'twitter_title', 'twitter_description'])
            field(key).placeholder = detail[key] || '';
    });
    keyboardTabs(networks, 'button');
    function network(key) {
        for (const card of social.querySelectorAll('[data-social-network]'))
            card.hidden = card.dataset.socialNetwork !== key;
        for (const row of social.querySelectorAll('tr')) {
            const name = row.querySelector('[name]')?.name || '';
            row.hidden = (name.includes('twitter_') || name.includes('[card]')) !== (key === 'twitter');
        }
        for (const tab of networks.children) tab.setAttribute('aria-pressed', String(tab.dataset.key === key));
    }
    for (const [key, name] of [
        ['social', 'Facebook'],
        ['twitter', '𝕏 Twitter'],
    ]) {
        const tab = button(name, () => network(key));
        if (key === 'social') tab.prepend(make('b', 'f '));
        tab.dataset.key = key;
        networks.append(tab);
    }
    network('social');
    const advanced = find('[data-seo-section=advanced]');
    const table = advanced.querySelector('table');
    const robots = make('div', '', 'seo-robots');
    const limits = make('div', '', 'seo-limits');
    table.before(make('h4', 'Meta robots'), robots, make('h4', 'Meta robots avançado'), limits);
    const inherited = defaults.robots || {};
    const directives = [
        ['index', 'Indexar', 'index', 'noindex'],
        ['index', 'Não indexar', 'noindex', 'index'],
        ['follow', 'Não seguir (nofollow)', 'nofollow', 'follow'],
        ['noarchive', 'Não arquivar', '1', '0'],
        ['noimageindex', 'Não indexar imagens', '1', '0'],
        ['nosnippet', 'Sem fragmento de código (snippet)', '1', '0'],
    ];
    function sync() {
        directives.forEach(([name, , on], i) => {
            robots.children[i].firstChild.checked =
                (field(name).value || inherited[name] || (name === 'index' ? 'index' : '')) === on;
        });
    }
    for (const [name, text, on, off] of directives) {
        field(name).closest('tr').hidden = true;
        const label = check(text, false, (value) => {
            change(field(name), value ? on : off);
            sync();
        });
        const info = make('span', '?', 'seo-info');
        info.title = document.getElementById(field(name).id + '-help')?.textContent || text;
        label.append(info);
        robots.append(label);
    }
    sync();
    for (const [name, text] of [
        ['max-snippet', 'Fragmento de código (snippet) máximo'],
        ['max-video-preview', 'Pré-visualização máxima de vídeo'],
        ['max-image-preview', 'Pré-visualização máxima de imagem'],
    ]) {
        const el = field(name);
        el.closest('tr').hidden = true;
        const row = make('div');
        const fallback = inherited[name] ?? (el.type === 'number' ? '-1' : 'large');
        if (el.type === 'number') {
            el.placeholder = fallback;
            el.min = '-1';
        } else el.options[0].text = [...el.options].find((x) => x.value === fallback)?.text || 'Padrão';
        const enabled = check(text, !!(el.value || fallback), (active) => {
            el.disabled = !active;
            change(el, active ? fallback : '');
        });
        const info = make('span', '?', 'seo-info');
        info.title = document.getElementById(el.id + '-help')?.textContent || text;
        enabled.append(info);
        row.append(enabled, el);
        limits.append(row);
    }
    const reset = button('Restaurar padrões', () => {
        for (const [name] of directives) field(name).value = '';
        for (const row of limits.children) {
            row.firstChild.firstChild.checked = true;
            row.lastChild.disabled = false;
            row.lastChild.value = '';
        }
        sync();
        form.dispatchEvent(new Event('input', { bubbles: true }));
        schedule();
    });
    limits.after(reset);
    const canonical = field('canonical');
    const canonicalHelp = canonical.parentElement.querySelector('.csgs-seo-help');
    if (canonicalHelp) canonical.closest('tr').querySelector('th').append(canonicalHelp);
    field('canonical').placeholder = defaults.permalink;
    const redirect = find('[data-redirect]');
    if (redirect) {
        const toggle = redirect.querySelector('input');
        const code = redirect.querySelector('select');
        const dest = redirect.querySelector('[type=text]');
        const save = redirect.querySelector('button');
        const update = () => {
            redirect.querySelector('div').hidden = !toggle.checked;
            dest.parentNode.hidden = Number(code.value) >= 400;
        };
        update();
        redirect.oninput = () => {
            update();
            save.hidden = false;
        };
        save.onclick = async () => {
            const status = redirect.querySelector('[role=status]');
            save.disabled = true;
            try {
                const result = await request('csgs_seo_editor_redirect', {
                    token: redirect.dataset.token,
                    code: code.value,
                    active: toggle.checked ? '1' : '',
                    destination: dest.value,
                });
                redirect.dataset.token = result.token;
                status.textContent = 'Regra salva.';
                save.hidden = true;
            } catch (e) {
                status.textContent = e.message;
            } finally {
                save.disabled = false;
            }
        };
    }

    panel.addEventListener('csgs:restored', () => {
        sync();
        for (const row of limits.children) {
            row.firstChild.firstChild.checked = true;
            row.lastChild.disabled = false;
        }
        pillarBox.firstChild.checked = pillar.value === '1';
        selected = 0;
        rows = [];
        chips();
        schedule();
    });
    const models = find('[data-editor-models]');
    if (!models) return;
    const config = JSON.parse(models.dataset.editorModels);
    const state = models.querySelector('input');
    const initial = JSON.parse(state.value);
    let local = { ...initial.local };
    let removed = new Set(initial.removed);
    panel.addEventListener('csgs:restored', (event) => {
        const value = JSON.parse(state.value);
        local = { ...value.local };
        removed = new Set(value.removed);
        draw();
        if (primary) primary.value = event.detail[primary.name] || '0';
    });
    const primary = find('#schema-primary-model');
    const builder = make('dialog', '', 'seo-builder csgs-seo-editor-dialog');
    builder.setAttribute('aria-labelledby', 'seo-builder-heading');
    panel.append(builder);
    const cards = make('div');
    const generate = button('Gerador de dados estruturados (schema)', () => library());
    generate.className = 'csgs-seo-editor-primary';
    const intro = make(
        'p',
        'Configure a marcação de dados estruturados (schema) para suas páginas. Os mecanismos de pesquisa usam dados estruturados para exibir resultados avançados nas SERPs. ',
    );
    const more = make('a', 'Saiba mais.');
    more.href = 'https://developers.google.com/search/docs/appearance/structured-data/intro-structured-data?hl=pt-br';
    more.target = '_blank';
    more.rel = 'noopener noreferrer';
    intro.append(more);
    models.append(intro, cards, generate);
    const assigned = () =>
        Object.entries({ ...config.inherited, ...local }).filter(([key]) => !removed.has(Number(key)));
    function modelRow(key, model, full) {
        const id = Number(key);
        const row = make('div', '', 'seo-model');
        row.dataset.modelType = model.type;
        if (
            full &&
            model.type !== 'FAQPage' &&
            primary &&
            [...primary.options].some((option) => Number(option.value) === id)
        ) {
            const radio = make('input');
            radio.type = 'radio';
            radio.name = 'seo-primary';
            radio.checked = Number(primary.value) === id;
            radio.setAttribute('aria-label', 'Entidade principal ' + model.type);
            radio.onchange = () => change(primary, String(id));
            row.append(radio);
        }
        row.append(
            icon(model.type),
            make(
                'span',
                model.origin
                    ? model.origin.type + ' · JSON-LD'
                    : model.type === 'custom_graph'
                      ? 'Schema personalizado'
                      : model.type,
            ),
            action('edit', full ? 'Editar' : 'Editar nesta página', () => edit(id, model), full),
            action('eye', full ? 'Prévia' : 'Visualizar JSON-LD', () => edit(id, model, true), full),
            action(
                'trash',
                full ? 'Remover' : 'Remover desta página',
                () => {
                    if (id > 0) removed.add(id);
                    else delete local[id];
                    if (Number(primary?.value) === id) change(primary, '0');
                    commitModels();
                    if (full) library();
                },
                full,
            ),
        );
        return row;
    }
    function draw() {
        const items = assigned();
        cards.replaceChildren();
        if (!items.length && config.suggestService)
            cards.append(button('Preencher Serviço', () => edit(null, {
                type: 'Service', values: { name: config.postTitle || '' },
            })));
        if (items.length) cards.append(make('h4', 'Schema em uso'));
        if (primary) {
            for (const [key, model] of Object.entries(config.inherited)) {
                if (model.type !== 'FAQPage' && ![...primary.options].some(o => o.value === key))
                    primary.add(new Option(model.type + ' · #' + key, key));
            }
            for (const option of [...primary.options])
                if (Number(option.value) < 0 && (!local[option.value] || local[option.value].type === 'FAQPage'))
                    option.remove();
            for (const [key, model] of Object.entries(local)) {
                if (model.type === 'FAQPage') continue;
                const option = [...primary.options].find((o) => o.value === key);
                const name = model.type + ' · página ' + -key;
                if (option) option.text = name;
                else primary.add(new Option(name, key));
            }
        }
        for (const [key, model] of items) cards.append(modelRow(key, model, false));
        for (const id of removed)
            cards.append(
                button('Restaurar modelo #' + id, () => {
                    const copies = Object.keys(local).filter(k => local[k].imported?.id === id);
                    if (copies.length && !window.confirm('Remover a exceção desta página e voltar ao modelo original?')) return;
                    for (const key of copies) {
                        if (primary?.value === key) change(primary, config.inherited[id] ? String(id) : '0');
                        delete local[key];
                    }
                    removed.delete(id);
                    commitModels();
                }),
            );
    }
    function commitModels() {
        change(state, JSON.stringify({ local, removed: [...removed] }));
        draw();
    }
    function shell(title, tabs) {
        const header = make('header');
        const heading = make('h2', title);
        heading.id = 'seo-builder-heading';
        header.append(
            heading,
            button('×', () => builder.close(), 'Fechar'),
        );
        const nav = make('nav', '', 'seo-builder-tabs');
        const viewport = make('div', '', 'seo-builder-scroll');
        const body = make('div', '', 'seo-builder-body');
        const footer = make('footer');
        for (const [key, text, click] of tabs) {
            const tab = key ? action(key, text, click) : button(text, click);
            tab.onclick = () => {
                for (const el of nav.children) el.setAttribute('aria-pressed', String(el === tab));
            };
            nav.append(tab);
        }
        keyboardTabs(nav, 'button');
        const help = make('details', '', 'seo-builder-help');
        const summary = make('summary');
        summary.append(make('span', '', 'dashicons dashicons-info'));
        summary.setAttribute('aria-label', 'Ajuda sobre Schema');
        help.append(
            summary,
            make(
                'p',
                'Use um modelo para editar uma cópia nesta página. Salve o documento para publicar. Salvar como modelo cria uma cópia reutilizável sem aplicá-la a outros conteúdos.',
            ),
        );
        viewport.append(nav, body);
        builder.replaceChildren(header, viewport, help, footer);
        if (!builder.open) builder.showModal();
        return { nav, body, footer };
    }
    const libraryRequest = (operation, params = {}) => request('csgs_seo_editor_library', { operation, ...params });
    function library(start = 0) {
        const { nav, body } = shell('Gerador de dados estruturados (schema)', [
            ['library', 'Modelos de dado estruturado (schema)', catalog],
            ['import', 'Importar', importer],
            ['add', 'Schema personalizado', () => edit(null, { type: 'custom_graph', values: {} })],
        ]);
        function catalog() {
            body.replaceChildren();
            nav.parentElement.scrollTop = 0;
            if (assigned().length) {
                body.append(make('h3', 'Schema em uso'));
                for (const [key, model] of assigned()) body.append(modelRow(key, model, true));
            }
            const filters = make('div', '', 'seo-filters');
            const search = make('input');
            search.type = 'search';
            search.placeholder = 'Pesquisar…';
            search.setAttribute('aria-label', 'Pesquisar modelos');
            const grid = make('div', '', 'seo-catalog');
            const clean = (s) => s.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();
            const display = (items) => {
                grid.replaceChildren();
                for (const { name, data } of items) {
                    if (!clean([name, data.type, config.types[data.type]].join(' ')).includes(clean(search.value)))
                        continue;
                    const use = button('', () => {
                        const original = data.imported?.id;
                        const existing = original && Object.entries(local).find(([, m]) => m.imported?.id === original);
                        if (existing) edit(Number(existing[0]), existing[1]);
                        else edit(original && config.inherited[original] ? original : null, data);
                    }, 'Usar ' + name);
                    use.dataset.preset = data.type;
                    use.append(icon(data.type), make('span', name), icon('add'), 'Usar');
                    grid.append(use);
                }
                if (!grid.children.length) grid.append(make('p', 'Nenhum modelo encontrado.'));
            };
            const order = [
                'Article',
                'Book',
                'Course',
                'Dataset',
                'Event',
                'FAQPage',
                'ClaimReview',
                'HowTo',
                'JobPosting',
                'Movie',
                'Music',
                'Person',
                'Product',
                'Recipe',
                'Restaurant',
                'Service',
                'SoftwareApplication',
                'VideoObject',
            ];
            const presets = [
                ...order,
                ...Object.keys(config.types).filter((k) => k !== 'custom_graph' && !order.includes(k)),
            ]
                .filter((k) => config.types[k])
                .map((type) => ({
                    name:
                        {
                            FAQPage: 'FAQ',
                            ClaimReview: 'FactCheck',
                            JobPosting: 'Job Posting',
                            SoftwareApplication: 'Software',
                            VideoObject: 'Video',
                            combined: 'Serviço e FAQ',
                        }[type] || type,
                    data: { type, values: {} },
                }));
            let items = presets;
            for (const [i, name] of ['Catálogo de dados estruturados (schema)', 'Seus modelos'].entries()) {
                const label = make('label');
                const radio = make('input');
                radio.name = 'seo-library';
                radio.type = 'radio';
                radio.checked = !i;
                radio.onchange = async () => {
                    grid.textContent = 'Carregando…';
                    try {
                        const entries = i ? await libraryRequest('list') : presets;
                        if (radio.checked) {
                            items = entries;
                            display(items);
                        }
                    } catch (e) {
                        if (radio.checked) grid.textContent = e.message;
                    }
                };
                label.append(radio, name);
                filters.append(label);
            }
            search.oninput = () => display(items);
            filters.append(search);
            body.append(make('h3', 'Tipos de dados estruturados (schemas) disponíveis'), filters, grid);
            display(items);
            if (document.activeElement === document.body) search.focus();
        }
        function importer() {
            body.replaceChildren();
            nav.parentElement.scrollTop = 0;
            const format = make('select');
            for (const [key, name] of Object.entries({
                url: 'URL / Página on-line',
                json: 'Código JSON-LD',
                html: 'Código HTML',
            }))
                format.add(new Option(name, key));
            const formLabel = make('label', 'Importar código de Schema de');
            formLabel.append(format);
            const source = make('label');
            const output = make('div', '', 'seo-import-result');
            output.setAttribute('role', 'status');
            const submit = button('Importar', async () => {
                const input = source.lastChild;
                if (!input.value.trim()) {
                    input.focus();
                    return;
                }
                submit.disabled = true;
                output.textContent = 'Lendo dados…';
                try {
                    const data = await libraryRequest(format.value, { source: input.value });
                    if (!input.isConnected) return;
                    output.replaceChildren(make('p', 'Selecione os dados que deseja importar.'));
                    const checks = data.nodes.map((item) => {
                        const label = check(item.label, item.selected, () => {});
                        output.append(label);
                        return label.firstChild;
                    });
                    const use = button('Usar selecionados', () => {
                        const graph = data.nodes.filter((_, i) => checks[i].checked).map((n) => JSON.parse(n.json));
                        if (!graph.length) {
                            output.firstChild.textContent = 'Selecione pelo menos um item.';
                            return;
                        }
                        edit(null, { type: 'custom_graph', values: { json: JSON.stringify(graph, null, 2) } });
                    });
                    use.className = 'csgs-seo-editor-primary';
                    output.append(use);
                } catch (e) {
                    output.textContent = e.message;
                } finally {
                    submit.disabled = false;
                }
            });
            submit.className = 'csgs-seo-editor-primary';
            format.onchange = () => {
                const url = format.value === 'url';
                const input = make(url ? 'input' : 'textarea');
                input.placeholder = url ? 'https://' : 'Cole o código aqui';
                if (url) input.type = 'url';
                source.replaceChildren(url ? 'URL da página' : 'Código', input);
                output.replaceChildren();
            };
            format.onchange();
            body.append(formLabel, source, submit, output);
        }
        nav.children[start].click();
    }
    function edit(id, model, previewOnly = false) {
        const { nav, body, footer } = shell('Construtor de dados estruturados (schema)', [
            [
                null,
                'Editar',
                () => {
                    body.replaceChildren(fields);
                    nav.parentElement.scrollTop = 0;
                },
            ],
            [null, 'Validação do código', () => validate('preview')],
        ]);
        let key = id;
        // Never recycle a deleted shortcode's ID for another model.
        if (!(key < 0))
            do {
                key = -((crypto.getRandomValues(new Uint32Array(1))[0] % 2147483647) + 1);
            } while (local[key]);
        const fields = make('div', '', 'seo-fields');
        const type = make('select');
        type.setAttribute('aria-label', 'Tipo de Schema');
        for (const key of Object.keys(config.types))
            type.add(new Option(key === 'FAQPage' ? 'FAQ' : key === 'combined' ? 'Serviço e FAQ' : key, key));
        const imported = model.imported;
        const projected = imported && model.type !== 'custom_graph';
        if (imported) {
            if (!config.types[model.type]) type.add(new Option(model.type, model.type));
            type.disabled = true;
        }
        type.value = model.type;
        const controls = make('div', '', 'seo-properties');
        const error = make('p', '', 'seo-builder-error');
        error.setAttribute('role', 'alert');
        let advanced = false;
        let faqTree = false;
        let conversion = model.type === 'custom_graph' && model.origin ? { original: model.origin } : null;
        const drafts = new Map([[model.type, { ...model.values }]]);
        const capture = () =>
            Object.fromEntries(
                [...controls.querySelectorAll('[data-property]')].map((el) => [
                    el.dataset.property,
                    el.dataset.omit === 'true' ? '' : el.value,
                ]),
            );
        let current = type.value;
        const draft = () => ({
            type: current,
            values: { ...drafts.get(current), ...capture() },
            ...(imported ? { imported } : {}),
            ...(current === 'custom_graph' && conversion ? { origin: conversion.original } : {}),
        });
        function serviceOffer() {
            const values = drafts.get(current) || {};
            let graph;
            try {
                graph = values.extra?.trim() ? JSON.parse(values.extra) : [{}];
            } catch {
                return;
            }
            // Keep lists, references and other offer types under the advanced editor's control.
            if (
                !Array.isArray(graph) ||
                graph.length !== 1 ||
                !graph[0] ||
                Array.isArray(graph[0]) ||
                typeof graph[0] !== 'object'
            )
                return;
            const offer = graph[0].offers ?? { '@type': 'Offer' };
            if (
                offer['@type'] !== 'Offer' ||
                ['price', 'priceCurrency'].some(
                    (key) => key in offer && !['string', 'number'].includes(typeof offer[key]),
                )
            )
                return;
            const group = make('section', '', 'seo-offer');
            group.append(make('h4', 'Oferta'));
            for (const [key, label] of [
                ['price', 'Preço'],
                ['priceCurrency', 'Moeda'],
            ]) {
                const row = make('label', label);
                const input = make('input');
                input.dataset.offer = key;
                input.value = offer[key] ?? '';
                input.placeholder = key === 'price' ? '0.00' : 'BRL';
                input.oninput = () => {
                    const text = input.value.trim();
                    if (text)
                        offer[key] =
                            key === 'priceCurrency' ? text.toUpperCase() : text.replace(/^(\d+),(\d+)$/, '$1.$2');
                    else delete offer[key];
                    if (Object.keys(offer).length > 1) graph[0].offers = offer;
                    else delete graph[0].offers;
                    values.extra = Object.keys(graph[0]).length ? JSON.stringify(graph, null, 2) : '';
                    drafts.set(current, values);
                };
                row.append(input);
                group.append(row);
            }
            controls.append(group);
        }
        function render() {
            controls.replaceChildren();
            type.querySelector('option[value=custom_graph]').textContent = 'Schema personalizado';
            error.textContent = '';
            if (projected) {
                const label = advanced ? 'Editor simples' : 'Editor avançado';
                advancedButton.textContent = advancedButton.title = label;
                advancedButton.setAttribute('aria-label', label);
                advancedButton.hidden = false;
                if (!advanced) {
                    window.csgsImportedSchema.mount(controls, current, drafts.get(current).json, make, button);
                    return;
                }
            }
            const definitions = { ...config.fields[current] };
            if (['Service', 'combined'].includes(current))
                Object.assign(definitions, {
                    name: ['Título', 'text'],
                    description: ['Descrição', 'textarea'],
                    shortcode: [
                        'Shortcode',
                        'readonly',
                        'Use este shortcode no widget Shortcode do Elementor para exibir os dados estruturados no conteúdo da página. As alterações serão publicadas quando você salvar o documento.',
                    ],
                    service_type: ['Tipo de serviço', 'text'],
                    area: ['Área atendida', 'text'],
                });
            if (current === 'FAQPage') {
                definitions.name = ['Nome', 'text'];
                definitions.shortcode = [
                    'Shortcode',
                    'readonly',
                    'Insira este shortcode no Elementor para mostrar as perguntas nesta página. Também é possível usar [csgs_seo_faq].',
                ];
            }
            if (['FAQPage', 'combined'].includes(current))
                Object.assign(definitions, {
                    answersJson: ['Respostas estruturadas', 'textarea'],
                    faqUrls: ['Links', 'textarea'],
                    faqImages: ['Imagens', 'textarea'],
                    questions: ['Perguntas, uma por linha', 'textarea'],
                    answers: [
                        'Respostas, uma por linha',
                        'textarea',
                        'Exiba as perguntas no conteúdo com [csgs_seo_faq].',
                    ],
                });
            if (!['custom_graph', 'Article', 'BlogPosting', 'NewsArticle'].includes(current))
                definitions.shortcode ??= ['Shortcode', 'readonly', 'Use no widget Shortcode do Elementor.'];
            if (['Course', 'Event', 'HowTo'].includes(current)) {
                definitions.name = [current === 'HowTo' ? 'Nome' : 'Título', 'text'];
                definitions.description = ['Descrição', 'textarea'];
                definitions.shortcode = [
                    'Shortcode',
                    'readonly',
                    current === 'HowTo'
                        ? 'Use este shortcode no Elementor para mostrar o passo a passo no conteúdo. Ele funciona apenas nesta página.'
                        : 'Insira este shortcode no widget Shortcode do Elementor para exibir os dados estruturados da página. Confira se as informações da avaliação estão visíveis no conteúdo antes de publicar.',
                ];
            }
            if (advanced && !['FAQPage', 'custom_graph'].includes(current))
                definitions.extra = ['Propriedades adicionais', 'textarea'];
            const visibleFields = projected ? { json: ['Modelo importado', 'textarea'] } :
                faqTree ? { json: ['Perguntas e respostas', 'textarea'] } : definitions;
            for (const [name, [title, format, help]] of Object.entries(visibleFields)) {
                const label = make('label', title);
                const input = make(
                    typeof format === 'object'
                        ? 'select'
                        : ['selectors', 'textarea'].includes(format)
                          ? 'textarea'
                          : 'input',
                );
                if (input.tagName === 'SELECT') {
                    input.add(new Option('Selecione', ''));
                    for (const [value, option] of Object.entries(format)) input.add(new Option(option, value));
                }
                if (format === 'readonly') {
                    input.readOnly = true;
                    input.value = '[csgs_seo_schema id="' + key + '"]';
                    input.onclick = () => input.select();
                } else {
                    input.dataset.property = name;
                    input.value = drafts.get(current)?.[name] ?? '';
                    if (['date', 'time'].includes(format)) input.type = format;
                    if (current === 'FAQPage' && name === 'name') input.placeholder = '%seo_title%';
                    if (
                        ['Service', 'HowTo', 'Course', 'Event'].includes(current) &&
                        ['name', 'description'].includes(name)
                    ) {
                        input.placeholder = name === 'name' ? '%seo_title%' : '%seo_description%';
                    }
                }
                if (name === 'extra' || (name === 'json' && (current === 'custom_graph' || faqTree || projected))) {
                    const editor = make('section', '', 'seo-graph');
                    const part = (el, key) => {
                        el.setAttribute('data-graph-' + key, '');
                        return el;
                    };
                    const visual = part(make('div'), 'visual');
                    const raw = part(make('details'), 'source');
                    const status = part(make('p'), 'status');
                    status.setAttribute('role', 'status');
                    input.setAttribute('aria-label', title + ' em JSON-LD');
                    visual.append(
                        part(make('div'), 'nodes'),
                        part(
                            button('Adicionar nó', () => {}),
                            'add',
                        ),
                    );
                    raw.append(
                        make('summary', 'Editar JSON-LD'),
                        input,
                        part(
                            button('Carregar JSON-LD', () => {}),
                            'load',
                        ),
                    );
                    editor.append(make('h4', title), visual, raw, status);
                    controls.append(editor);
                    if (name === 'json' && conversion) editor.dataset.converted = 'true';
                    editor.dataset.shortcode = '[csgs_seo_schema id="' + key + '"]';
                    if (faqTree) {
                        editor.dataset.faq = 'true';
                        delete input.dataset.property;
                        input.dataset.faqSource = '';
                        input.value = window.csgsFaqTree.encode(drafts.get(current), current === 'combined');
                    }
                    window.csgsMountSchemaGraph(editor);
                    if (name === 'json' && !faqTree) {
                        const first = editor.querySelector('[aria-label="Valor de @type"]');
                        if (first && first.value) type.selectedOptions[0].textContent = first.value;
                    }
                    continue;
                }
                label.append(input);
                if (help) label.append(make('small', help));
                controls.append(label);
            }
            if (projected) return;
            if (!faqTree) window.csgsPresetGroups(controls, current, make, button);
            if (!faqTree && !advanced && ['Service', 'combined'].includes(current)) serviceOffer();
            if (!faqTree && !['FAQPage', 'custom_graph'].includes(current)) {
                extras.textContent = advanced ? 'Voltar aos campos do modelo' : 'Propriedades adicionais';
                extras.setAttribute('aria-expanded', String(advanced));
                extras.setAttribute('aria-label', extras.textContent);
                extras.title = extras.textContent;
                if (advanced) controls.querySelector('.seo-graph').before(extras);
                else controls.append(extras);
            }
            advancedButton.classList.toggle('seo-return-preset', current === 'custom_graph' && !!conversion);
            advancedButton.hidden = current === 'custom_graph' && !conversion;
            advancedButton.textContent =
                faqTree || (current === 'custom_graph' && conversion) ? 'Editor simples' : 'Editor avançado';
            advancedButton.setAttribute('aria-label', advancedButton.textContent);
            advancedButton.title = advancedButton.textContent;
        }
        type.onchange = () => {
            if (current === 'custom_graph' && conversion) {
                const target = type.value;
                type.value = current;
                if (target === conversion.original.type) return validate('return');
                if (!window.confirm('Trocar de tipo e descartar a conversão em andamento?')) return;
                conversion = null;
                drafts.delete(current);
                current = target;
                type.value = target;
                advanced = false;
                render();
                return;
            }
            if (faqTree && !validGraph()) {
                type.value = current;
                return;
            }
            faqTree = false;
            drafts.set(current, draft().values);
            current = type.value;
            advanced = false;
            render();
        };
        fields.append(type, controls);
        const validGraph = () => {
            const badField = controls.querySelector('[data-import-field]:invalid');
            if (badField) {
                for (let el = badField.parentElement; el && el !== controls; el = el.parentElement)
                    if (el.tagName === 'DETAILS') el.open = true;
                badField.reportValidity();
                return false;
            }
            if (faqTree) {
                try {
                    drafts.set(
                        current,
                        window.csgsFaqTree.decode(
                            controls.querySelector('[data-faq-source]').value,
                            current === 'combined' ? drafts.get(current) : null,
                        ),
                    );
                } catch (problem) {
                    error.textContent =
                        problem instanceof SyntaxError ? 'Confira a sintaxe do JSON da FAQ.' : problem.message;
                    return false;
                }
            }
            for (const source of controls.querySelectorAll('label[hidden] [data-property]')) {
                const limit = ['questions', 'answers', 'answersJson', 'faqUrls', 'faqImages'].includes(
                    source.dataset.property,
                )
                    ? 20000
                    : 5000;
                if (new TextEncoder().encode(source.value).length > limit) {
                    error.textContent = 'Reduza o conteúdo do grupo para evitar o corte dos dados.';
                    return false;
                }
            }
            for (const row of controls.querySelectorAll('[data-repeat] fieldset')) {
                const parts = [...row.querySelectorAll('[data-part]')];
                if (!parts.some((el) => el.value.trim())) continue;
                const missing = parts.find(
                    (el) => ['question', 'answer', 'text'].includes(el.dataset.part) && !el.value.trim(),
                );
                if (missing) {
                    error.textContent =
                        missing.dataset.part === 'text'
                            ? 'Informe a instrução de cada etapa.'
                            : 'Informe uma pergunta e uma resposta em cada grupo.';
                    missing.focus();
                    return false;
                }
                if (
                    row.closest('[data-repeat=step],[data-repeat=recipeInstructions]') &&
                    parts[0].value.includes('|')
                ) {
                    error.textContent = 'Retire a barra vertical do nome da etapa.';
                    parts[0].focus();
                    return false;
                }
            }
            const invalid = controls.querySelector('[data-graph-visual]:not([hidden]) input:invalid');
            if (invalid) invalid.reportValidity();
            return !invalid;
        };
        const advancedButton = button('Editor avançado', () => {
            if (!validGraph()) return;
            if (projected) {
                const values = draft().values;
                try {
                    window.csgsImportedSchema.parse(values.json, current);
                } catch (problem) {
                    error.textContent = problem instanceof SyntaxError ? 'Confira o JSON-LD.' : problem.message;
                    return;
                }
                drafts.set(current, values);
                advanced = !advanced;
                nav.firstChild.click();
                render();
                return;
            }
            if (current === 'custom_graph' && conversion) return validate('return');
            if (['FAQPage', 'combined'].includes(current)) {
                const values = draft().values;
                try {
                    if (!faqTree && current === 'combined') window.csgsFaqTree.extras(values);
                } catch (problem) {
                    error.textContent =
                        problem instanceof SyntaxError ? 'Revise o JSON das propriedades adicionais.' : problem.message;
                    return;
                }
                drafts.set(current, values);
                advanced = false;
                faqTree = !faqTree;
                nav.firstChild.click();
                render();
                return;
            }
            if (
                window.confirm(
                    'Converter em grafo editável? Você pode voltar ao formulário se os dados forem compatíveis. Salvar como grafo fixa os valores, mas mantém a origem para voltar ao formulário depois.',
                )
            ) {
                validate('convert');
            }
        });
        const extras = button('Propriedades adicionais', () => {
            if (!validGraph()) return;
            drafts.set(current, draft().values);
            advanced = !advanced;
            nav.firstChild.click();
            render();
            if (advanced) controls.lastChild.scrollIntoView({ block: 'nearest' });
        });
        extras.className = 'seo-extra-toggle';
        const saveTemplate = button('Salvar como modelo', () => {
            if (!validGraph()) return;
            const title = make('input');
            title.placeholder = 'Nome do modelo';
            title.setAttribute('aria-label', 'Nome do modelo');
            const confirm = button('Salvar modelo', async () => {
                if (!title.value.trim()) {
                    title.focus();
                    return;
                }
                confirm.disabled = true;
                try {
                    const saved = await libraryRequest('save', {
                        title: title.value,
                        draft: JSON.stringify({ local: { [key]: draft() }, removed: [] }),
                    });
                    if (!confirm.isConnected) return;
                    body.replaceChildren(
                        make('p', 'Modelo salvo: ' + saved.name),
                        button('Ver catálogo', () => library()),
                    );
                } catch (e) {
                    error.textContent = e.message;
                    confirm.disabled = false;
                }
            });
            confirm.className = 'csgs-seo-editor-primary';
            body.replaceChildren(
                make('h3', 'Salvar como modelo'),
                title,
                make('p', 'Cria uma cópia reutilizável sem alterar outras páginas.'),
                confirm,
            );
            title.focus();
        });
        const apply = button('Salvar para este post', () => validate('save'));
        apply.className = 'csgs-seo-editor-primary';
        footer.append(advancedButton, saveTemplate, apply);
        if (imported && id > 0) {
            const update = button('Atualizar modelo original', async () => {
                if (!validGraph() || !window.confirm('Salvar no modelo original agora? A alteração será aplicada a todas as páginas que o utilizam.')) return;
                update.disabled = true;
                try {
                    const saved = await libraryRequest('shared', { draft: JSON.stringify(draft()) });
                    config.inherited[id] = saved;
                    draw();
                    if (update.isConnected) builder.close();
                } catch (e) {
                    error.textContent = e.message;
                } finally {
                    update.disabled = false;
                }
            });
            fields.insertBefore(update, controls);
        }
        footer.before(error);
        async function validate(mode) {
            if (apply.disabled) return;
            if (!validGraph()) {
                queueMicrotask(() => nav.firstChild.click());
                return;
            }
            let data = draft();
            let edited;
            const output = make('pre', 'Validando…');
            output.setAttribute('role', 'status');
            if (mode === 'preview') body.replaceChildren(output);
            error.textContent = '';
            const lock = [
                ...fields.querySelectorAll('input:enabled,textarea:enabled,select:enabled,button:enabled'),
                ...footer.children,
                ...nav.querySelectorAll('button'),
            ];
            lock.forEach((el) => (el.disabled = true));
            try {
                const preview = (model, convert) =>
                    request('csgs_seo_editor_preview', {
                        key,
                        convert: convert ? '1' : '0',
                        draft: JSON.stringify({
                            local: { ...local, [key]: model },
                            removed: id > 0 ? [...removed, id] : [...removed],
                        }),
                    });
                if (mode === 'return') {
                    try {
                        edited = JSON.parse(data.values.json);
                    } catch {
                        throw Error('Confira a sintaxe do JSON-LD antes de voltar ao formulário.');
                    }
                    const { original } = conversion;
                    if (!conversion.nodes) {
                        conversion.nodes = (await preview(original, true)).nodes;
                        if (!builder.open || !footer.isConnected) return;
                    }
                    const fields =
                        original.type === 'Service'
                            ? ['name', 'description', 'service_type', 'area']
                            : Object.keys(config.fields[original.type]);
                    const defaults = Object.fromEntries(fields.map((field) => [field, '']));
                    data = window.csgsPresetReturn.candidate(
                        { type: original.type, values: { ...defaults, ...original.values } },
                        conversion.nodes,
                        edited,
                    );
                }
                const info = await preview(data, mode === 'convert' || mode === 'return');
                if (!builder.open || !footer.isConnected) return;
                if (mode === 'return') {
                    let diff = window.csgsPresetReturn.difference(edited, info.nodes);
                    if (diff) {
                        const extended = window.csgsPresetReturn.withAdditions(
                            data,
                            conversion.nodes,
                            info.nodes,
                            edited,
                        );
                        if (extended) {
                            const checked = await preview(extended, true);
                            if (!builder.open || !footer.isConnected) return;
                            diff = window.csgsPresetReturn.difference(edited, checked.nodes);
                            if (!diff) data = extended;
                        }
                    }
                    if (diff)
                        throw Error('O formulário não preserva ' + diff + '. Revise o campo ou salve como grafo.');
                    drafts.set(data.type, data.values);
                    drafts.delete('custom_graph');
                    type.value = current = data.type;
                    conversion = null;
                    nav.firstChild.click();
                    render();
                } else if (mode === 'convert') {
                    conversion = { original: data, nodes: info.nodes };
                    drafts.set(current, data.values);
                    drafts.set('custom_graph', { json: JSON.stringify(info.nodes, null, 2) });
                    type.value = current = 'custom_graph';
                    advanced = false;
                    render();
                    body.replaceChildren(fields);
                    nav.parentElement.scrollTop = 0;
                } else if (mode === 'save') {
                    if (id > 0) removed.add(id);
                    const wasPrimary = id && Number(primary?.value) === id;
                    local[key] = data;
                    commitModels();
                    if (wasPrimary) change(primary, current === 'FAQPage' ? '0' : String(key));
                    builder.close();
                } else {
                    const json = JSON.stringify(info.graph, null, 2);
                    output.textContent = [
                        ...(info.enabled ? [] : ['Prévia simulada. A publicação do Schema está desativada.']),
                        ...info.warnings,
                        json,
                    ].join('\n');
                    const copy = button('Copiar código', async () => {
                        try {
                            await navigator.clipboard.writeText(json);
                            copy.textContent = 'Copiado';
                        } catch {
                            copy.textContent = 'Selecione o código abaixo para copiar';
                        }
                    });
                    output.before(copy);
                }
            } catch (e) {
                if (mode === 'preview') output.textContent = e.message;
                else {
                    if (mode === 'return') nav.firstChild.click();
                    error.textContent = e.message;
                }
            } finally {
                lock.forEach((el) => (el.disabled = false));
            }
        }
        render();
        nav.children[previewOnly ? 1 : 0].click();
    }
    draw();
});
