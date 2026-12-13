// Imported models keep the original JSON-LD as their only source of truth, including dynamic variables.
(() => {
    const labels = {
        '@id': 'Identificador', headline: 'Título', name: 'Nome', alternateName: 'Nome alternativo',
        description: 'Descrição', keywords: 'Palavras-chave', url: 'URL', articleSection: 'Seção',
        datePublished: 'Data de publicação', dateModified: 'Data de modificação', provider: 'Prestador',
        serviceType: 'Tipo de serviço', slogan: 'Slogan', areaServed: 'Área atendida',
        availableChannel: 'Canal de atendimento', availableLanguage: 'Idioma', servicePhone: 'Contato',
        telephone: 'Telefone', contactType: 'Tipo de contato', serviceUrl: 'URL de atendimento',
        containedInPlace: 'Localidade', offers: 'Oferta', category: 'Categoria', price: 'Preço',
        priceCurrency: 'Moeda', availability: 'Disponibilidade', hasOfferCatalog: 'Catálogo de ofertas',
        itemListElement: 'Itens', itemOffered: 'Serviço oferecido', position: 'Posição',
        author: 'Autor', image: 'Imagem', publisher: 'Editor', isPartOf: 'Parte de',
        mainEntityOfPage: 'Página principal', mainEntity: 'Entidade principal', about: 'Assunto',
        sku: 'SKU', brand: 'Marca', gtin: 'GTIN', mpn: 'Código do fabricante', priceValidUntil: 'Preço válido até',
        startDate: 'Início', endDate: 'Fim', location: 'Local', organizer: 'Organizador', performer: 'Artista',
        eventStatus: 'Situação do evento', contentUrl: 'Arquivo de mídia', embedUrl: 'URL para incorporar',
        thumbnailUrl: 'Miniatura', uploadDate: 'Data de envio', duration: 'Duração', recipeIngredient: 'Ingredientes',
        recipeInstructions: 'Preparo', prepTime: 'Tempo de preparo', cookTime: 'Tempo de cozimento',
        recipeYield: 'Rendimento', recipeCuisine: 'Culinária', jobLocation: 'Local de trabalho', datePosted: 'Data da vaga',
        title: 'Título', hiringOrganization: 'Empresa', employmentType: 'Tipo de contrato', validThrough: 'Prazo',
        episodeNumber: 'Nº do episódio', partOfSeries: 'Série', associatedMedia: 'Mídia', timeRequired: 'Duração',
        creator: 'Criador', license: 'Licença', distribution: 'Distribuição', identifier: 'Código',
        sameAs: 'Outra referência', acceptedAnswer: 'Resposta', text: 'Texto',
    };

    const extra = {
        Product: 'sku brand gtin mpn offers', ProductGroup: 'brand offers', Offer: 'price priceCurrency availability priceValidUntil url',
        Event: 'startDate endDate location organizer performer eventStatus offers',
        VideoObject: 'thumbnailUrl contentUrl embedUrl uploadDate duration',
        Recipe: 'recipeIngredient recipeInstructions prepTime cookTime recipeYield recipeCuisine',
        JobPosting: 'title hiringOrganization jobLocation datePosted employmentType validThrough',
        PodcastEpisode: 'episodeNumber partOfSeries associatedMedia timeRequired datePublished',
        Dataset: 'creator license distribution identifier keywords',
    };
    const templates = {
        offers: { '@type': 'Offer', price: '', priceCurrency: 'BRL' },
        recipeIngredient: [''], recipeInstructions: [{ '@type': 'HowToStep', text: '' }],
        brand: { '@type': 'Brand', name: '' }, organizer: { '@type': 'Organization', name: '' },
        location: { '@type': 'Place', name: '' }, jobLocation: { '@type': 'Place', name: '' },
        hiringOrganization: { '@type': 'Organization', name: '' },
        partOfSeries: { '@type': 'PodcastSeries', name: '' }, associatedMedia: { '@type': 'AudioObject', contentUrl: '' },
        distribution: { '@type': 'DataDownload', contentUrl: '' }, creator: { '@type': 'Person', name: '' },
    };

    function parse(raw, type) {
        const graph = JSON.parse(raw);
        if (type === 'multi_graph' && Array.isArray(graph) && graph.length > 1 && graph.every(n => typeof n?.['@type'] === 'string')) return graph;
        if (!Array.isArray(graph) || graph.length !== 1 || graph[0]?.['@type'] !== type)
            throw Error('Mantenha um nó do tipo ' + type + ' para voltar ao formulário.');
        return graph;
    }

    function mount(parent, type, raw, make, button) {
        const graph = parse(raw, type);
        const source = make('textarea');
        source.hidden = true;
        source.dataset.property = 'json';
        source.value = raw;
        parent.append(source);
        const sync = () => { source.value = JSON.stringify(graph); };
        const title = (key, owner) => {
            if (owner['@type'] === 'FAQPage' && key === 'mainEntity') return 'Perguntas e respostas';
            if (owner['@type'] === 'Question' && key === 'name') return 'Pergunta';
            if (owner['@type'] === 'Answer' && key === 'text') return 'Resposta';
            if (owner['@type'] === 'Service' && key === 'name') return 'Título';
            return Object.hasOwn(labels, key) ? labels[key] : key;
        };
        function scalar(box, owner, key, caption, path) {
            const old = owner[key];
            const line = make('label', caption);
            const input = make(['description', 'text'].includes(key) || String(old).includes('\n') ? 'textarea' : 'input');
            input.dataset.importField = path;
            if (typeof old === 'boolean') {
                input.type = 'checkbox';
                input.checked = old;
            } else {
                if (typeof old === 'number') {
                    input.type = 'number';
                    input.step = 'any';
                    input.required = true;
                }
                input.value = old ?? '';
            }
            input.oninput = () => {
                if (input.type === 'number' && !input.validity.valid) return;
                owner[key] = input.type === 'checkbox' ? input.checked :
                    input.type === 'number' ? input.valueAsNumber : input.value;
                sync();
            };
            line.append(input);
            box.append(line);
        }
        function draw(box, owner, key, caption, path, open = false) {
            const value = owner[key];
            if (value === null || typeof value !== 'object') {
                scalar(box, owner, key, caption, path);
                return;
            }
            const group = make('details', '', 'seo-imported-group');
            group.open = open || (type === 'FAQPage' && path === 'mainEntity') || key === 'acceptedAnswer';
            group.append(make('summary', caption));
            box.append(group);
            if (!Array.isArray(value)) {
                const contents = make('div');
                group.append(contents);
                fields(contents, value, path);
                return;
            }
            const list = make('div');
            const questions = type === 'FAQPage' && path === 'mainEntity';
            const repaint = (expanded) => {
                list.replaceChildren();
                value.forEach((entry, index) => {
                    const row = make('div');
                    const part = questions ? 'Pergunta ' + (index + 1) : caption + ' ' + (index + 1);
                    draw(row, value, index, part, path + '.' + index, index === expanded);
                    const actions = make('div', '', 'seo-imported-actions');
                    const mutate = (label, fn, disabled) => {
                        const control = button(label, () => {
                            const next = fn();
                            sync();
                            repaint(next);
                        }, label + ' · ' + part);
                        control.disabled = disabled;
                        actions.append(control);
                    };
                    mutate('Subir', () => {
                        value.splice(index - 1, 0, value.splice(index, 1)[0]);
                        return index - 1;
                    }, index === 0);
                    mutate('Descer', () => {
                        value.splice(index + 1, 0, value.splice(index, 1)[0]);
                        return index + 1;
                    }, index === value.length - 1);
                    mutate('Duplicar', () => {
                        value.splice(index + 1, 0, structuredClone(entry));
                        return index + 1;
                    }, value.length >= 100);
                    mutate('Remover', () => {
                        value.splice(index, 1);
                        return Math.min(index, value.length - 1);
                    }, value.length === 1);
                    row.append(actions);
                    list.append(row);
                });
                if (!questions && !value.length) list.append(button('Adicionar item', () => {
                    value.push(Array.isArray(templates[key]) ? structuredClone(templates[key][0]) : '');
                    sync();
                    repaint(0);
                }));
                if (questions && value.length < 100) list.append(button('Adicionar pergunta', () => {
                    value.push({ '@type': 'Question', name: '', acceptedAnswer: { '@type': 'Answer', text: '' } });
                    sync();
                    repaint(value.length - 1);
                    list.children[value.length - 1].querySelector('input')?.focus();
                }));
            };
            group.append(list);
            repaint(0);
        }
        function fields(box, object, prefix) {
            for (const key of Object.keys(object)) {
                if (key === '@type') continue;
                draw(box, object, key, title(key, object), prefix ? prefix + '.' + key : key);
            }
            const kind = object['@type'];
            if (!Object.hasOwn(extra, kind)) return;
            const keys = (extra[kind] + (kind === 'Offer' ? '' : ' name description image url')).split(' ')
                .filter(key => !Object.hasOwn(object, key));
            if (!keys.length) return;
            const select = make('select');
            select.setAttribute('aria-label', 'Incluir campo em ' + kind);
            for (const key of keys) select.add(new Option(title(key, object), key));
            const add = button('Incluir campo', () => {
                const key = select.value;
                if (!keys.includes(key) || Object.hasOwn(object, key)) return;
                object[key] = structuredClone(templates[key] ?? '');
                sync();
                box.replaceChildren();
                fields(box, object, prefix);
            });
            box.append(select, add);
        }
        const body = make('div');
        parent.append(body);
        if (type === 'multi_graph') graph.forEach((node, index) => draw(body, graph, index, (index + 1) + '. ' + node['@type'], String(index), index === 0));
        else fields(body, graph[0], '');
    }
    window.csgsImportedSchema = { mount, parse };
})();
