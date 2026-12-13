(function (wp) {
    'use strict';

    const {registerBlockType} = wp.blocks;
    const {useBlockProps} = wp.blockEditor;
    const {Button, CheckboxControl, RangeControl, SelectControl, TextControl, TextareaControl} = wp.components;
    const {createElement: h, Fragment} = wp.element;
    const supports = {html: false, anchor: true, align: true, color: {link: true, gradients: true},
        spacing: {margin: true, padding: true}, typography: {fontSize: true, lineHeight: true}};

    registerBlockType('csgs-seo/schema', {
        apiVersion: 3,
        title: 'Ficha de Schema',
        category: 'text',
        icon: 'media-document',
        supports,
        attributes: {
            modelId: {type: 'number'}, legacyOwner: {type: 'number'}, legacyAlias: {type: 'string'}, fields: {type: 'string'},
            title: {type: 'string'}, headingTag: {type: 'string'}, titleCssClasses: {type: 'string'}, textAlign: {type: 'string'},
        },
        edit: function ({attributes, setAttributes}) {
            const models = window.csgsSeoBlockModels || [];
            const imported = !attributes.modelId && (attributes.legacyAlias || attributes.legacyOwner);
            const options = [{value: 0, label: 'Selecione um modelo'}, ...models];
            if (attributes.modelId && !models.some(model => model.value === attributes.modelId)) {
                options.push({value: attributes.modelId, label: 'Modelo indisponível (#' + attributes.modelId + ')'});
            }
            return h('div', useBlockProps({style: {textAlign: attributes.textAlign}}),
                h(BlockControls, {}, h(AlignmentToolbar, {value: attributes.textAlign, onChange: textAlign => setAttributes({textAlign})})),
                h(InspectorControls, {}, panel('Título da ficha',
                    text('Título opcional', attributes.title, title => setAttributes({title})),
                    select('Tag do título', tags, attributes.headingTag || 'h2', headingTag => setAttributes({headingTag})),
                    text('Classes do título', attributes.titleCssClasses, titleCssClasses => setAttributes({titleCssClasses})))),
                attributes.title && h(safeTag(attributes.headingTag, 'h2'), {className: attributes.titleCssClasses}, attributes.title),
                imported && h('p', {}, 'Referência migrada do Rank Math: ' + (attributes.legacyAlias || '#' + attributes.legacyOwner)),
                h(SelectControl, {
                    label: 'Modelo de Schema', options, value: attributes.modelId || 0,
                    onChange: value => setAttributes({modelId: Number(value) || undefined}),
                })
            );
        },
        save: () => null,
    });

    const {InspectorControls, BlockControls, AlignmentToolbar, MediaUpload, MediaUploadCheck, RichText} = wp.blockEditor;
    const {PanelBody, ToolbarGroup, ToolbarButton, Notice} = wp.components;
    const {defaults, sizes, headingBlocks} = window.csgsBlockSettings;
    const strings = (...keys) => Object.fromEntries(keys.map(key => [key, {type: 'string'}]));
    const common = {...strings('anchor', 'titleWrapper', 'headingTag', 'listCssClasses', 'titleCssClasses',
        'contentCssClasses', 'textAlign', 'listStyle', 'legacyHtml'), hideTitle: {type: 'boolean'}};
    const tags = Object.fromEntries(['h2', 'h3', 'h4', 'h5', 'h6', 'p', 'div', 'strong'].map(tag => [tag, tag.toUpperCase()]));
    const styles = {ordered: 'Numerada', unordered: 'Marcadores', none: 'Sem marcadores'};
    const levels = Object.fromEntries([1, 2, 3, 4, 5, 6].map(n => [n, 'H' + n]));
    const options = obj => Object.entries(obj).map(([value, label]) => ({value, label}));
    const change = (set, fields) => set({...fields, legacyHtml: undefined});
    const text = (label, value, onChange, props = {}) => h(TextControl, {label, value: value ?? '', onChange, ...props});
    const select = (label, values, value, onChange) => h(SelectControl, {label, options: options(values), value, onChange});
    const check = (label, value, onChange) => h(CheckboxControl, {label, checked: !!value, onChange});
    const action = (label, onClick, props = {}) => h(Button, {variant: 'tertiary', onClick, ...props}, label);
    const panel = (title, ...children) => h(PanelBody, {title, initialOpen: false}, ...children);
    const legacyNotice = a => a.legacyHtml && h(Notice, {status: 'info', isDismissible: false},
        'A primeira edição substitui o HTML importado pelos campos do bloco.');
    const safeTag = (tag, fallback) => Object.hasOwn(tags, tag) ? tag : fallback;
    const listTag = style => style === 'ordered' ? 'ol' : style === 'unordered' ? 'ul' : 'div';
    const heading = (a, d, update, toc = false) => !a.hideTitle && h(RichText, {
        tagName: safeTag(toc ? a.titleWrapper || d.titleWrapper : a.headingTag, 'h2'),
        className: toc ? a.titleCssClasses : '', value: a.title || '', placeholder: d.title, allowedFormats: [],
        'aria-label': 'Título do bloco', onChange: title => update({title}),
    });

    function tools(a, d, update, toc = false) {
        const choice = (label, key, values) => select(label, values, a[key] || d[key] || 'h2', value => update({[key]: value}));
        return h(Fragment, {},
            h(BlockControls, {},
                h(AlignmentToolbar, {value: a.textAlign, onChange: textAlign => update({textAlign})}),
                h(ToolbarGroup, {}, Object.entries(styles).map(([key, label]) =>
                    h(ToolbarButton, {key, label, icon: {ordered: 'editor-ol', unordered: 'editor-ul', none: 'editor-paragraph'}[key],
                        isPressed: (a.listStyle || d.listStyle) === key, onClick: () => update({listStyle: key})})))),
            h(InspectorControls, {},
                h(PanelBody, {title: 'Apresentação', initialOpen: true},
                    check('Ocultar título', a.hideTitle, hideTitle => update({hideTitle})),
                    !a.hideTitle && choice('Tag do título', toc ? 'titleWrapper' : 'headingTag', tags),
                    !toc && choice('Tag dos itens', 'titleWrapper', tags),
                    choice('Estilo de lista', 'listStyle', styles),
                    !toc && d.mainSizeSlug && choice('Tamanho da imagem principal', 'mainSizeSlug', sizes),
                    !toc && choice('Tamanho das imagens dos itens', 'sizeSlug', sizes),
                    action('Usar padrões globais', () => update({title: '', titleWrapper: undefined, headingTag: undefined,
                        listStyle: undefined, hideTitle: false, sizeSlug: undefined, mainSizeSlug: undefined,
                        ...(toc ? {minLevel: undefined, maxLevel: undefined, excludeLevels: undefined, flat: false} : {})}))),
                panel('Classes CSS',
                    text('Lista', a.listCssClasses, listCssClasses => update({listCssClasses})),
                    text(toc ? 'Título' : 'Títulos dos itens', a.titleCssClasses, titleCssClasses => update({titleCssClasses})),
                    text(toc ? 'Links' : 'Conteúdo dos itens', a.contentCssClasses, contentCssClasses => update({contentCssClasses})))));
    }

    function media(item, update, label, size) {
        return h('div', {className: 'csgs-block-media'},
            item.image && h('img', {src: item.image, alt: item.imageAlt || '', style: {maxHeight: 180, maxWidth: '100%', objectFit: 'contain'}}),
            h(MediaUploadCheck, {}, h(MediaUpload, {
                allowedTypes: ['image'], value: item.imageID,
                onSelect: image => update({imageID: image.id, image: image.sizes?.[size]?.url || image.url, imageAlt: image.alt || ''}),
                render: ({open}) => action(item.image ? 'Trocar imagem' : label, open, {icon: 'format-image'}),
            })),
            item.image && action('Remover imagem', () => update({image: '', imageID: undefined, imageAlt: ''}), {isDestructive: true}),
            h('details', {}, h('summary', {}, 'URL e texto alternativo'),
                text('URL da imagem', item.image, image => update({image, imageID: undefined}), {type: 'url'}),
                text('Texto alternativo', item.imageAlt, imageAlt => update({imageAlt}))));
    }

    function durationParts(days, hours, minutes, seconds = 0) {
        const value = (n, unit) => Number(n) > 0 ? Math.min(9999, Math.floor(Number(n))) + unit : '';
        const time = value(hours, 'H') + value(minutes, 'M') + value(seconds, 'S');
        return time || Number(days) ? 'P' + value(days, 'D') + (time ? 'T' + time : '') : '';
    }

    function details(a, update) {
        const parts = (a.duration || '').match(/^P(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?)?$/)?.slice(1) || [];
        const lines = (label, key) => h(TextareaControl, {label, value: a[key] || '', onChange: value => update({[key]: value})});
        return h(InspectorControls, {},
            panel('Tempo e custo',
                ...['Dias', 'Horas', 'Minutos', 'Segundos'].map((label, i) => text(label, parts[i], value => {
                    const values = [...parts];
                    values[i] = value;
                    update({duration: durationParts(...values)});
                }, {type: 'number', min: 0, max: 9999, key: label})),
                text('Rótulo da duração', a.durationLabel, durationLabel => update({durationLabel})),
                text('Custo estimado', a.estimatedCost, estimatedCost => update({estimatedCost}), {type: 'number', min: 0, step: 'any'}),
                text('Moeda', a.costCurrency, costCurrency => update({costCurrency: costCurrency.toUpperCase()}), {maxLength: 3, placeholder: 'USD'})),
            panel('Recursos necessários', lines('Insumos, um por linha', 'supply'), lines('Ferramentas, uma por linha', 'tools'),
                lines('Materiais', 'material')));
    }

    function yoastTransform(faq) {
        const key = faq ? 'questions' : 'steps';
        return {type: 'block', blocks: [faq ? 'yoast/faq-block' : 'yoast/how-to-block'],
            isMatch: a => Array.isArray(a[key]) && a[key].length > 0 &&
                a[key].every(row => typeof row?.[faq ? 'jsonQuestion' : 'jsonName'] === 'string' && typeof row?.[faq ? 'jsonAnswer' : 'jsonText'] === 'string'),
            transform: a => wp.blocks.createBlock(faq ? 'csgs-seo/faq' : 'csgs-seo/howto', {
                className: a.className, anchor: a.anchor, titleWrapper: 'h3', hideTitle: true, dynamic: true,
                items: a[key].map(row => ({label: faq ? row.jsonQuestion : row.jsonName, text: faq ? row.jsonAnswer : row.jsonText,
                    anchor: row.id, image: row.imageUrl || ''})),
                listStyle: faq ? 'none' : a.unorderedList ? 'unordered' : 'ordered',
                ...(!faq && {duration: a.hasDuration ? durationParts(a.days, a.hours, a.minutes) : '',
                    durationLabel: a.durationText, description: a.jsonDescription}),
            })};
    }

    function staticAnswer(block) {
        return ['core/paragraph', 'core/image', 'core/list', 'core/list-item', 'core/quote', 'core/heading',
            'core/group', 'core/html', 'core/code', 'core/preformatted', 'core/table'].includes(block.name)
            && block.innerBlocks.every(staticAnswer);
    }

    const aioFaq = {
        type: 'block', blocks: ['aioseo/faq'],
        isMatch: (a, block) => typeof a.question === 'string' && !!a.question.trim()
            && (block.innerBlocks.length ? block.innerBlocks.every(staticAnswer) : typeof a.answer === 'string' && !!a.answer.trim()),
        transform: (a, inner) => wp.blocks.createBlock('csgs-seo/faq', {
            dynamic: true, hideTitle: true, titleWrapper: safeTag(a.tagName, 'h3'), className: a.className,
            anchor: a.anchor, listStyle: 'none', items: [{label: a.question, hidden: !!a.hidden,
                text: inner.length ? inner.map(block => wp.blocks.getBlockContent(block)).join('\n').replace(/<!--\/?[\s\S]*?-->/g, '') : a.answer}],
        }),
    };

    const indexTransform = {
        type: 'block', blocks: ['yoast-seo/table-of-contents', 'aioseo/table-of-contents'],
        transform: a => {
            const overrides = [];
            function flatten(rows) {
                for (const row of rows || []) {
                    if (row.anchor) overrides.push({anchor: row.anchor, hidden: !!row.hidden, label: row.editedContent || row.content,
                        level: Number(row.editedLevel || row.level)});
                    if (Array.isArray(row.headings)) flatten(row.headings);
                }
            }
            if (Array.isArray(a.headings)) flatten(a.headings);
            return wp.blocks.createBlock('csgs-seo/table-of-contents', {
                anchor: a.anchor, className: a.className, title: a.title || '', hideTitle: !a.title,
                minLevel: 1, maxLevel: Number(a.maxHeadingLevel) || 6, excludeLevels: [], titleWrapper: 'h2',
                listStyle: a.listStyle === 'ol' ? 'ordered' : a.listStyle === 'div' ? 'none' : 'unordered', overrides,
            });
        },
    };

    function editItems(type, a, setAttributes) {
        const props = useBlockProps({style: {textAlign: a.textAlign}});
        const d = defaults[type.name];
        const faq = type.name === 'faq';
        const items = Array.isArray(a.items) ? a.items : [];
        const update = fields => change(setAttributes, {...fields, dynamic: true});
        const replace = (index, fields) => update({items: items.map((item, i) => i === index ? {...item, ...fields} : item)});
        const move = (index, offset) => {
            const result = [...items];
            result.splice(index + offset, 0, ...result.splice(index, 1));
            update({items: result});
        };
        const tag = listTag(a.listStyle || d.listStyle);
        return h('div', props, tools(a, d, update), !faq && details(a, update), legacyNotice(a), heading(a, d, update),
            !faq && media(a, update, 'Imagem do guia', a.mainSizeSlug || d.mainSizeSlug),
            !faq && h(RichText, {tagName: 'p', value: a.description, placeholder: 'Descrição do guia', onChange: description => update({description})}),
            !faq && (a.duration || a.estimatedCost) && h('p', {}, [a.duration, a.estimatedCost && a.estimatedCost + ' ' + (a.costCurrency || 'USD')].filter(Boolean).join(' · ')),
            h(tag, {className: a.listCssClasses}, items.map((item, index) =>
                h(tag === 'div' ? 'div' : 'li', {key: index, style: {borderBottom: '1px solid #ddd', paddingBlock: 12}},
                    h('div', {style: {display: 'flex', alignItems: 'center', flexWrap: 'wrap', gap: 4}},
                        h('small', {}, type.label + ' ' + (index + 1) + (item.hidden ? ' · Oculto' : '')),
                        action('Subir', () => move(index, -1), {disabled: !index}),
                        action('Descer', () => move(index, 1), {disabled: index === items.length - 1}),
                        action(item.hidden ? 'Mostrar' : 'Ocultar', () => replace(index, {hidden: !item.hidden})),
                        action('Duplicar', () => update({items: [...items.slice(0, index + 1), {...item, anchor: ''}, ...items.slice(index + 1)]})),
                        action('Remover', () => update({items: items.filter((_, i) => i !== index)}), {isDestructive: true})),
                    h(RichText, {tagName: safeTag(a.titleWrapper || d.titleWrapper, 'h3'), className: a.titleCssClasses,
                        placeholder: type.label, value: item.label, onChange: label => replace(index, {label})}),
                    h(RichText, {tagName: 'div', className: a.contentCssClasses, placeholder: type.body,
                        value: item.text, onChange: text => replace(index, {text})}),
                    media(item, fields => replace(index, fields), 'Imagem do item', a.sizeSlug || d.sizeSlug),
                    h('details', {}, h('summary', {}, 'Âncora do item'),
                        text('Âncora', item.anchor, anchor => replace(index, {anchor: anchor.replace(/[\s#]/g, '')})))))),
            action('Adicionar ' + type.label.toLowerCase(), () => update({items: [...items, {label: '', text: ''}]}),
                {variant: 'secondary'}));
    }

    [
        {name: 'faq', title: 'FAQ', heading: 'Perguntas frequentes', label: 'Pergunta', body: 'Resposta', icon: 'editor-help'},
        {name: 'howto', title: 'Passo a passo', heading: 'Passo a passo', label: 'Etapa', body: 'Instrução', icon: 'editor-ol'},
    ].forEach(function (type) {
        const faq = type.name === 'faq';
        registerBlockType('csgs-seo/' + type.name, {
            apiVersion: 3,
            title: type.title,
            category: 'text',
            icon: type.icon,
            supports,
            transforms: {from: faq ? [yoastTransform(true), aioFaq] : [yoastTransform(false)]},
            attributes: {
                ...common, ...strings('sizeSlug', 'mainSizeSlug', 'imageAlt', 'tocTitleAnchor'), imageID: {type: 'integer'},
                title: {type: 'string', default: ''}, items: {type: 'array', default: []},
                legacyHtml: {type: 'string'}, dynamic: {type: 'boolean'}, hideTitle: {type: 'boolean'}, legacyFormat: {type: 'boolean'},
                description: {type: 'string'}, image: {type: 'string'}, duration: {type: 'string'},
                durationLabel: {type: 'string'}, listStyle: {type: 'string'},
                estimatedCost: {type: 'string'}, costCurrency: {type: 'string'}, supply: {type: 'string'},
                tools: {type: 'string'}, material: {type: 'string'},
            },
            edit: ({attributes, setAttributes}) => editItems(type, attributes, setAttributes),
            save: function ({attributes}) {
                const props = useBlockProps.save();
                if (attributes.dynamic) {
                    return null;
                }
                const items = attributes.items.filter(item => item.label && item.text);
                if (!items.length) {
                    return null;
                }
                const rows = items.map((item, index) => faq
                    ? h(Fragment, {key: index}, h('dt', {}, item.label), h('dd', {}, item.text))
                    : h('li', {key: index}, h('strong', {}, item.label), h('p', {}, item.text)));
                return h('section', props, h('h2', {}, attributes.title || type.heading),
                    h(faq ? 'dl' : 'ol', {}, rows));
            },
        });
    });
    function collectHeadings(blocks) {
        const rows = [];
        const used = new Set();
        function add(block, content, level, anchor, key = 'anchor', index = -1) {
            const parser = document.createElement('template');
            parser.innerHTML = String(content || '');
            const label = parser.content.textContent.trim();
            if (anchor) used.add(anchor);
            if (label && level >= 1 && level <= 6) {
                rows.push({label, level, id: block.clientId, anchor, key, index, block});
            }
        }
        function walk(list) {
            for (const block of list) {
                const a = block.attributes;
                const generic = headingBlocks?.[block.name];
                if (a.anchor) used.add(a.anchor);
                if (block.name === 'core/heading') {
                    add(block, a.content, a.level || 2, a.anchor);
                } else if (['csgs-seo/faq', 'csgs-seo/howto'].includes(block.name)) {
                    const faq = block.name === 'csgs-seo/faq';
                    const d = defaults[faq ? 'faq' : 'howto'];
                    const items = (a.items || []).map((item, i) => ({item, i})).filter(({item}) =>
                        !item.hidden && (faq ? item.label && item.text : item.label || item.text || item.image));
                    if (!a.hideTitle && items.length) {
                        add(block, a.title || d.title, Number((a.headingTag || 'h2').slice(1)), a.tocTitleAnchor, 'tocTitleAnchor');
                    }
                    const level = Number((a.titleWrapper || d.titleWrapper).slice(1));
                    for (const {item, i} of items) add(block, item.label, level, item.anchor, 'items', i);
                } else if (generic) {
                    const level = Number(String(a[generic.levelAttr] || '').replace(/^h/i, ''));
                    add(block, a[generic.contentAttr], level, a[generic.anchorAttr], generic.anchorAttr || null);
                }
                if (block.innerBlocks?.length) walk(block.innerBlocks);
            }
        }
        walk(blocks);
        for (const row of rows) {
            if (!row.anchor) {
                const base = wp.url.cleanForSlug(row.label) || 'secao';
                row.generated = true;
                row.anchor = base;
                for (let i = 2; used.has(row.anchor); ++i) row.anchor = base + '-' + i;
                used.add(row.anchor);
            }
        }
        return rows;
    }

    registerBlockType('csgs-seo/table-of-contents', {
        apiVersion: 3, title: 'Índice de conteúdo', category: 'text', icon: 'list-view', supports,
        transforms: {from: [indexTransform]},
        attributes: {...common, title: {type: 'string'}, maxLevel: {type: 'number'}, minLevel: {type: 'number'},
            excludeLevels: {type: 'array'}, excludedAnchors: {type: 'array'}, overrides: {type: 'array'}, flat: {type: 'boolean'}},
        edit: function ({attributes: a, setAttributes}) {
            const d = defaults.toc;
            const update = fields => change(setAttributes, fields);
            const blocks = wp.data.useSelect(store => store('core/block-editor').getBlocks(), []);
            const min = a.minLevel ?? d.minLevel;
            const max = a.maxLevel ?? d.maxLevel;
            const excluded = a.excludeLevels || d.excludeLevels;
            const overrides = a.overrides || [];
            const anchors = a.excludedAnchors || [];
            const rows = collectHeadings(blocks).filter(row => row.level >= min && row.level <= max && !excluded.includes(row.level));
            const tag = listTag(a.listStyle || d.listStyle);
            return h('div', useBlockProps({style: {textAlign: a.textAlign}}),
                tools(a, d, update, true), legacyNotice(a),
                h(InspectorControls, {}, h(PanelBody, {title: 'Títulos do índice'},
                    h(RangeControl, {label: 'Nível inicial', min: 1, max, value: min, onChange: minLevel => update({minLevel})}),
                    h(RangeControl, {label: 'Nível final', min, max: 6, value: max, onChange: maxLevel => update({maxLevel})}),
                    check('Lista sem hierarquia', a.flat, flat => update({flat})),
                    ...[1, 2, 3, 4, 5, 6].map(n => h(CheckboxControl, {key: n, label: 'Excluir H' + n, checked: excluded.includes(n),
                        onChange: hide => update({excludeLevels: hide ? [...excluded, n] : excluded.filter(level => level !== n)})})),
                    action('Restaurar todas as entradas', () => update({overrides: [], excludedAnchors: []})))),
                heading(a, d, update, true),
                !rows.length && h('p', {}, 'Adicione títulos aos blocos de conteúdo ou ajuste os níveis no painel lateral.'),
                h(tag, {className: a.listCssClasses}, rows.map(row => {
                    const override = overrides.find(item => item.anchor === row.anchor) || {};
                    const hidden = override.hidden || anchors.includes(row.anchor);
                    const modify = fields => {
                        if (row.generated && row.key) {
                            const fields = row.key === 'items'
                                ? {items: row.block.attributes.items.map((item, i) => row.index === i ? {...item, anchor: row.anchor} : item),
                                    dynamic: true, legacyHtml: undefined}
                                : {[row.key]: row.anchor};
                            wp.data.dispatch('core/block-editor').updateBlockAttributes(row.id, fields);
                        }
                        const remaining = overrides.filter(item => item.anchor !== row.anchor);
                        if (fields) remaining.push({...override, anchor: row.anchor, ...fields});
                        update({overrides: remaining, excludedAnchors: anchors.filter(value => value !== row.anchor)});
                    };
                    const level = override.level || row.level;
                    return h(tag === 'div' ? 'div' : 'li', {key: row.id + '-' + row.index, style: {marginInlineStart: a.flat ? 0 : Math.max(0, level - min) * 14}},
                        h('div', {style: {display: 'flex', alignItems: 'center', gap: 8}},
                            h('span', {className: a.contentCssClasses, style: {flex: 1, textDecoration: hidden ? 'line-through' : 'none'}},
                                override.label || row.label),
                            action(hidden ? 'Mostrar' : 'Ocultar', () => modify({hidden: !hidden}))),
                        h('details', {}, h('summary', {}, 'Editar entrada · H' + level),
                            text('Texto do link', override.label, label => modify({label}), {placeholder: row.label}),
                            text('Destino', override.link, link => modify({link}), {placeholder: '#' + row.anchor}),
                            select('Nível na lista', levels, level, value => modify({level: Number(value)})),
                            action('Restaurar entrada', () => modify(null))));
                })));
        },
        save: () => null,
    });
    for (const related of [true, false]) {
        const name = 'csgs-seo/' + (related ? 'related-posts' : 'local-business');
        const title = related ? 'Conteúdos relacionados' : 'Negócio local';
        const toggles = related ? {showImage:'Imagem',showExcerpt:'Resumo',showDate:'Data',showTerms:'Categorias'}
            : {name:'Nome',website:'URL',routes:'Rotas',address:'Endereço',telephone:'Telefone',email:'E-mail',hours:'Horários',map:'Link do mapa'};
        registerBlockType(name, {
            apiVersion:3, title, supports, category:'widgets', icon:related ? 'admin-links' : 'location',
            attributes:{locationType:{type:'string'},limit:{type:'integer'},radius:{type:'integer'},title:{type:'string'},unit:{type:'string'},layout:{type:'string'},number:{type:'integer'},imageSize:{type:'string'},
                ...Object.fromEntries(Object.keys(toggles).map(key=>[key,{type:'boolean'}]))},
            edit({attributes:a,setAttributes:set}) {
                const SSR = wp.serverSideRender.ServerSideRender || wp.serverSideRender;
                return h('div',useBlockProps(),
                    h(wp.blockEditor.InspectorControls,{},h(wp.components.PanelBody,{title},
                        h(TextControl,{label:'Título',value:a.title ?? (related ? title : ''),onChange:title=>set({title})}),
                        related ? h(Fragment,{},
                            h(RangeControl,{label:'Quantidade',value:a.number ?? 3,min:1,max:12,onChange:number=>set({number})}),
                            h(SelectControl,{label:'Formato',options:[{label:'Lista',value:'list'},{label:'Grade',value:'grid'}],
                                value:a.layout || 'list',onChange:layout=>set({layout})}),
                            h(SelectControl,{label:'Imagem',options:['thumbnail','medium','large','full'].map(value=>({value,label:value})),
                                value:a.imageSize || 'thumbnail',onChange:imageSize=>set({imageSize})}))
                        : h(SelectControl,{label:'Unidade',value:a.unit || '',onChange:unit=>set({unit}),
                            options:[{value:'',label:'Empresa ou unidade desta página'},{value:'all',label:'Todas as unidades'},
                                ...Object.entries(window.csgsPublicUnits || {}).map(([value,label])=>({value,label}))]}),
                        !related && h(SelectControl,{label:'Apresentação',value:a.locationType || 'address',onChange:locationType=>set({locationType}),
                    options:[{value:'address',label:'Cadastro'},{value:'map',label:'Mapa'},{value:'opening-hours',label:'Horários'},{value:'store-locator',label:'Localizador'}]}),
                !related && a.locationType==='store-locator' && h(RangeControl,{label:'Raio inicial em km',min:1,max:500,value:a.radius??10,onChange:radius=>set({radius})}),
                !related && h(RangeControl,{label:'Máximo de unidades',min:1,max:100,value:a.limit||100,onChange:limit=>set({limit})}),
                ...Object.entries(toggles).map(([key,label])=>h(CheckboxControl,{key,label,
                            checked:a[key] ?? !['showDate','showTerms','website'].includes(key),onChange:value=>set({[key]:value})})))),
                    h(SSR,{block:name,attributes:a,httpMethod:'POST',EmptyResponsePlaceholder:()=>h('p',{},title+' · Sem resultados públicos.')}));
            },save:()=>null,
        });
    }
})(window.wp);
