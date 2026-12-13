// Compare JSON-LD structurally. Property order is immaterial, list order is significant.
function csgsGraphDifference(a, b, path = '') {
    if (a === b) return '';
    if (!a || !b || typeof a !== 'object' || typeof b !== 'object' || Array.isArray(a) !== Array.isArray(b))
        return path || 'JSON-LD';
    for (const key of new Set([...Object.keys(a), ...Object.keys(b)])) {
        const next = path ? path + '.' + key : key;
        if (!Object.hasOwn(a, key) || !Object.hasOwn(b, key)) return next;
        const diff = csgsGraphDifference(a[key], b[key], next);
        if (diff) return diff;
    }
    return '';
}

function csgsPackSteps(rows) {
    const parts = rows.map((r) => (r.name || '') + ' | ' + (r.text || ''));
    return parts.some((part) => part.includes('\n')) ? '@steps:' + JSON.stringify(parts) : parts.join('\n');
}

function csgsStepMedia(rows) {
    return rows
        .map((r, i) => (r.url || r.image ? [i + 1, r.url || '', r.image || ''].join(' | ') : ''))
        .filter(Boolean)
        .join('\n');
}

// Keep additions to a native group separate so its existing fields remain editable.
function csgsFreeProperties(before, after, target) {
    const object = (value) => value && typeof value === 'object' && !Array.isArray(value);
    if (!object(before) || !object(after)) return;
    for (const [key, value] of Object.entries(after)) {
        if (
            !/^[A-Za-z][A-Za-z0-9_]*$/.test(key) ||
            ['metadata', 'mainEntityOfPage', 'constructor', 'prototype'].includes(key)
        )
            continue;
        if (!Object.hasOwn(before, key)) {
            target[key] = value;
        } else if (object(value) && object(before[key])) {
            const branch = Object.hasOwn(target, key) && object(target[key]) ? target[key] : {};
            csgsFreeProperties(before[key], value, branch);
            if (Object.keys(branch).length) target[key] = branch;
        }
    }
}

// A partial overlay should not mask a sibling field that belongs to the form.
function csgsUpdateOverlay(previous, next) {
    if (
        !previous ||
        !next ||
        typeof previous !== 'object' ||
        typeof next !== 'object' ||
        Array.isArray(previous) ||
        Array.isArray(next)
    )
        return next;
    const entries = Object.keys(previous)
        .filter((key) => Object.hasOwn(next, key))
        .map((key) => [key, csgsUpdateOverlay(previous[key], next[key])])
        .filter(([,value]) => value !== undefined);
    // An empty object decodes as an empty PHP list, which would replace the native group.
    return entries.length ? Object.fromEntries(entries) : undefined;
}

// Only transfer changes. Unedited defaults must remain dynamic in the native preset.
window.csgsPresetReturn = {
    difference: csgsGraphDifference,
    withAdditions(candidate, baseline, generated, edited) {
        if (generated.length !== 1 || edited.length !== 1) return null;
        const extra = candidate.values.extra ? JSON.parse(candidate.values.extra)[0] : {};
        let changed = false;
        for (const [key, value] of Object.entries(edited[0])) {
            if (
                !Object.hasOwn(baseline[0], key) ||
                !Object.hasOwn(generated[0], key) ||
                key.startsWith('@') ||
                ['mainEntityOfPage', 'metadata', 'constructor', 'prototype'].includes(key)
            )
                continue;
            const branch = {};
            csgsFreeProperties(generated[0][key], value, branch);
            if (Object.keys(branch).length) {
                if (Object.hasOwn(extra, key)) {
                    if (!extra[key] || typeof extra[key] !== 'object' || Array.isArray(extra[key])) continue;
                    csgsFreeProperties(generated[0][key], value, extra[key]);
                    changed = true;
                    continue;
                }
                extra[key] = branch;
                changed = true;
            }
        }
        return changed ? { ...candidate, values: { ...candidate.values, extra: JSON.stringify([extra]) } } : null;
    },
    candidate(original, nodes, edited) {
        if (!Array.isArray(edited) || edited.length !== 1 || !edited[0] || edited[0]['@type'] !== nodes[0]['@type'])
            throw Error('Para voltar ao formulário, mantenha um único nó do tipo original.');
        const { type } = original;
        const values = { ...original.values };
        let before = nodes[0],
            after = edited[0];
        const extra = values.extra?.trim() ? JSON.parse(values.extra)[0] || {} : {};
        const aliases = {
            title: 'name',
            headline: 'name',
            thumbnailUrl: 'image',
            serviceType: 'service_type',
            areaServed: 'area',
        };
        const nested = {
            'offers.price': 'price',
            'offers.priceCurrency': 'currency',
            'brand.name': 'brand',
            'provider.name': 'providerName',
            'provider.url': 'providerUrl',
            'provider.@type': 'providerType',
            'hasCourseInstance.courseMode': 'courseMode',
            'hasCourseInstance.courseWorkload': 'courseWorkload',
            'hasCourseInstance.courseSchedule.duration': 'scheduleDuration',
            'hasCourseInstance.courseSchedule.startDate': 'scheduleStart',
            'hasCourseInstance.courseSchedule.endDate': 'scheduleEnd',
            'hasCourseInstance.courseSchedule.repeatCount': 'repeatCount',
            'hasCourseInstance.courseSchedule.repeatFrequency': 'repeatFrequency',
            'performer.name': 'performer',
            'performer.sameAs': 'performerUrl',
            'performer.@type': 'performerType',
            'offers.validFrom': 'validFrom',
            'offers.priceValidUntil': 'priceValidUntil',
            'offers.url': 'offerUrl',
            'offers.category': 'offerCategory',
            'offers.availability': 'availability',
            'offers.inventoryLevel.value': 'inventoryLevel',
            'manufacturer.name': 'manufacturer',
            'review.author.name': 'reviewAuthor',
            'review.reviewBody': 'reviewBody',
            'review.reviewRating.ratingValue': 'reviewScore',
            'review.reviewRating.bestRating': 'bestRating',
            'review.reviewRating.worstRating': 'worstRating',
            'video.name': 'videoName',
            'video.embedUrl': 'videoUrl',
            'video.thumbnailUrl': 'videoThumbnail',
            'video.uploadDate': 'videoUploadDate',
            'video.duration': 'videoDuration',
            'estimatedCost.value': 'cost',
            'estimatedCost.currency': 'costCurrency',
            'nutrition.calories': 'calories',
            'author.name': 'author',
            'hiringOrganization.name': 'hiringOrganization',
            'hiringOrganization.sameAs': 'organizationUrl',
            'hiringOrganization.logo': 'organizationLogo',
            'baseSalary.currency': 'salaryCurrency',
            'baseSalary.value.unitText': 'salaryUnit',
            'baseSalary.value.maxValue': 'salaryMax',
            'baseSalary.value.minValue': 'salaryMin',
            'identifier.value': 'identifier',
            'applicantLocationRequirements.name': 'addressCountry',
            'educationRequirements.credentialCategory': 'credentialCategory',
            'experienceRequirements.monthsOfExperience': 'monthsOfExperience',
            'creator.name': 'creator',
            'creator.@type': 'creatorType',
            'includedInDataCatalog.name': 'catalog',
            'includedInDataCatalog.url': 'catalogUrl',
            'distribution.0.contentUrl': 'downloadUrl',
            'distribution.0.encodingFormat': 'encodingFormat',
            'spatialCoverage.name': 'spatialCoverage',
            'reviewRating.ratingValue': 'ratingValue',
            'reviewRating.alternateName': 'ratingLabel',
            'itemReviewed.url': 'claimSource',
            'itemReviewed.author.name': 'claimAuthor',
            'partOfSeries.name': 'series',
            'partOfSeries.url': 'seriesUrl',
            'partOfSeason.seasonNumber': 'seasonNumber',
            'associatedMedia.contentUrl': 'contentUrl',
            'associatedMedia.encodingFormat': 'encodingFormat',
            'geo.latitude': 'latitude',
            'geo.longitude': 'longitude',
        };
        if (
            after.baseSalary?.value?.value !== undefined ||
            (!after.baseSalary && before.baseSalary?.value?.value !== undefined)
        ) {
            delete nested['baseSalary.value.minValue'];
            nested['baseSalary.value.value'] = 'salaryMin';
        }
        if (type === 'Event') {
            // A single location is an object. Hybrid events use one physical and one virtual location.
            const location = (node, kind) => [node.location].flat().find((entry) => entry?.['@type'] === kind);
            const normalize = (node) => {
                const place = location(node, 'Place');
                const address = place?.address;
                return {
                    ...node,
                    location: {
                        name: place?.name,
                        url: place?.url,
                        online: location(node, 'VirtualLocation')?.url,
                        address: typeof address === 'string' ? { streetAddress: address } : address,
                    },
                };
            };
            nested['location.name'] = 'venue';
            nested['location.url'] = 'venueUrl';
            nested['location.online'] = 'online';
            before = normalize(before);
            after = normalize(after);
        }
        const address =
            type === 'Event' ? 'location.address' : type === 'JobPosting' ? 'jobLocation.address' : 'address';
        for (const key of ['streetAddress', 'addressLocality', 'addressRegion', 'addressCountry', 'postalCode']) {
            nested[address + '.' + key] = type === 'Event' && key === 'streetAddress' ? 'address' : key;
        }
        const lists = {
            tool: 'tool',
            supply: 'supply',
            material: 'material',
            actor: 'actor',
            director: 'director',
            recipeIngredient: 'recipeIngredient',
            openingHours: 'openingHours',
            servesCuisine: 'servesCuisine',
            sameAs: 'sameAs',
            'speakable.cssSelector': 'cssSelector',
            'review.positiveNotes.itemListElement': 'positiveNotes',
            'review.negativeNotes.itemListElement': 'negativeNotes',
        };
        const mapped = new Set(
            Object.entries({ ...nested, ...lists })
                .filter(([, field]) => Object.hasOwn(values, field))
                .map(([path]) => path.split('.')[0]),
        );
        const transfer = (field, next) => {
            if (Object.hasOwn(values, field) && (next === undefined || ['string', 'number'].includes(typeof next))) {
                const value = String(next ?? '');
                if (/[\r\n]/.test(value) && !['description', 'recipeInstructions', 'reviewBody'].includes(field))
                    throw Error('Retire as quebras de linha de ' + field + ' antes de voltar ao formulário.');
                values[field] = value;
            }
        };
        for (const key of new Set([...Object.keys(before), ...Object.keys(after)])) {
            const next = after[key];
            if (!csgsGraphDifference(before[key], next)) continue;
            if (Object.hasOwn(extra, key)) {
                if (!Object.hasOwn(edited[0], key)) delete extra[key];
                else {
                    const updated = csgsUpdateOverlay(extra[key], edited[0][key]);
                    if (updated === undefined) delete extra[key];
                    else extra[key] = updated;
                }
            } else if (type === 'Event' && key === 'eventAttendanceMode' && typeof next === 'string') {
                const mode = /^https:\/\/schema\.org\/(Online|Offline|Mixed)EventAttendanceMode$/.exec(next);
                if (mode) values.attendance = mode[1];
            } else if (
                ((type === 'HowTo' && key === 'step') || (type === 'Recipe' && key === 'recipeInstructions')) &&
                Array.isArray(next)
            ) {
                if (!next.every((row) => row && typeof row.text === 'string' && !/[|\r\n]/.test(row.name || '')))
                    throw Error('Confira os nomes e as instruções das etapas.');
                values[key] = csgsPackSteps(next);
                if (type === 'HowTo') values.stepMedia = csgsStepMedia(next);
                else values.instructionMode = 'steps';
            } else if (type === 'Event' && ['startDate', 'endDate'].includes(key) && typeof next === 'string') {
                values[key] = next.slice(0, 10);
                values[key.replace('Date', 'Time')] = next.slice(11, 16);
            } else if (Object.hasOwn(values, key) || Object.hasOwn(aliases, key)) {
                transfer(
                    Object.hasOwn(values, key) ? key : aliases[key],
                    key === 'eventStatus' && typeof next === 'string' ? next.replace('https://schema.org/', '') : next,
                );
            } else if (!mapped.has(key) && !Object.hasOwn(before, key) && /^[a-zA-Z][\w-]*$/.test(key)) {
                Object.defineProperty(extra, key, { value: next, enumerable: true });
            }
        }
        const read = (obj, path) => path.split('.').reduce((v, k) => v?.[k], obj);
        const overridden = (path) => read(extra, path) !== undefined || Array.isArray(extra[path.split('.')[0]]);
        for (const [path, field] of Object.entries(lists)) {
            if (!Object.hasOwn(values, field) || overridden(path)) continue;
            const next = read(after, path);
            if (!csgsGraphDifference(read(before, path), next)) continue;
            if (next === undefined) values[field] = '';
            else if (Array.isArray(next)) {
                const lines = next.map((item) => (typeof item === 'string' ? item : item?.name));
                if (lines.some((line) => typeof line !== 'string' || /[\r\n]/.test(line)))
                    throw Error('Use uma linha por item em ' + field + '.');
                values[field] = lines.join('\n');
            }
        }
        for (const [path, field] of Object.entries(nested)) {
            if (overridden(path)) continue;
            const next = read(after, path);
            if (read(before, path) !== next)
                transfer(
                    field,
                    field === 'availability' && typeof next === 'string'
                        ? next.replace('https://schema.org/', '')
                        : next,
                );
        }
        values.extra = Object.keys(extra).length ? JSON.stringify([extra], null, 2) : '';
        return { type, values };
    },
};

// Keep FAQ edits in the native model, so visibility checks and the shortcode still apply.
window.csgsFaqTree = {
    serviceKeys: { name: 'name', description: 'description', serviceType: 'service_type', areaServed: 'area' },
    extras(values) {
        if (!values.extra?.trim()) return {};
        const groups = JSON.parse(values.extra);
        if (
            !Array.isArray(groups) ||
            groups.length !== 1 ||
            !groups[0] ||
            typeof groups[0] !== 'object' ||
            Array.isArray(groups[0]) ||
            ['@id', '@type', '@context', '@graph', 'mainEntityOfPage'].some((key) => Object.hasOwn(groups[0], key))
        ) {
            throw Error('Revise o grupo de propriedades adicionais do serviço.');
        }
        return groups[0];
    },
    encode(values, combined = false) {
        const split = (key) => (values[key] || '').split('\n');
        const answers = values.answersJson ? JSON.parse(values.answersJson) : split('answers');
        const mainEntity = split('questions')
            .map((name, i) => ({
                '@type': 'Question',
                name,
                url: split('faqUrls')[i] || '',
                image: split('faqImages')[i] || '',
                acceptedAnswer: { '@type': 'Answer', text: answers[i] || '' },
            }))
            .filter((entry) => entry.name);
        const faq = { '@type': 'FAQPage', mainEntity };
        if (!combined) return JSON.stringify([{ ...faq, name: values.name || '' }], null, 2);
        const service = { '@type': 'Service' };
        for (const [key, field] of Object.entries(this.serviceKeys)) service[key] = values[field] || '';
        return JSON.stringify([{ ...service, ...this.extras(values) }, faq], null, 2);
    },
    decode(raw, combinedValues = null) {
        const nodes = JSON.parse(raw);
        if (combinedValues) {
            if (
                !Array.isArray(nodes) ||
                nodes.length !== 2 ||
                nodes[0]?.['@type'] !== 'Service' ||
                nodes[1]?.['@type'] !== 'FAQPage' ||
                Object.hasOwn(nodes[1], 'name')
            ) {
                throw Error('Mantenha um Service seguido de uma FAQPage com mainEntity. O nome pertence ao serviço.');
            }
            const values = this.decode(JSON.stringify([nodes[1]]));
            const extra = { ...nodes[0] };
            delete extra['@type'];
            const previous = this.extras(combinedValues);
            for (const [key, field] of Object.entries(this.serviceKeys)) {
                if (Object.hasOwn(previous, key) && Object.hasOwn(extra, key)) {
                    values[field] = combinedValues[field] || '';
                } else if (!Object.hasOwn(extra, key) || typeof extra[key] === 'string') {
                    values[field] = extra[key] ?? '';
                    if (
                        (field !== 'description' && /[\r\n]/.test(values[field])) ||
                        new TextEncoder().encode(values[field]).length > (field === 'description' ? 5000 : 500)
                    )
                        throw Error('Confira o tamanho e as quebras de linha em ' + key + '.');
                    delete extra[key];
                } else values[field] = '';
            }
            values.extra = Object.keys(extra).length ? JSON.stringify([extra], null, 2) : '';
            this.extras(values);
            return values;
        }
        const valid = (node, type, keys) =>
            node?.['@type'] === type && Object.keys(node).every((key) => key === '@type' || keys.includes(key));
        const text = (value) => typeof value === 'string' && !/[\r\n]/.test(value);
        const root = nodes?.[0];
        if (
            !Array.isArray(nodes) ||
            nodes.length !== 1 ||
            !valid(root, 'FAQPage', ['name', 'mainEntity']) ||
            !text(root.name ?? '') ||
            !Array.isArray(root.mainEntity) ||
            root.mainEntity.length > 100
        )
            throw Error('Use um único FAQPage, com nome e uma lista mainEntity de até 100 perguntas.');
        for (const q of root.mainEntity) {
            if (
                !valid(q, 'Question', ['name', 'url', 'image', 'acceptedAnswer']) ||
                !text(q.name) ||
                !q.name.trim() ||
                !text(q.url ?? '') ||
                !text(q.image ?? '') ||
                !valid(q.acceptedAnswer, 'Answer', ['text']) ||
                typeof q.acceptedAnswer.text !== 'string' ||
                !q.acceptedAnswer.text.trim()
            )
                throw Error(
                    'Cada pergunta aceita nome, URL, imagem e uma resposta com texto. Confira os campos ou remova propriedades extras.',
                );
        }
        const lines = (key) => {
            const value = root.mainEntity.map((q) => q[key] || '').join('\n');
            if (new TextEncoder().encode(value).length > 20000)
                throw Error('Reduza as perguntas ou os links para evitar o corte dos dados.');
            return value;
        };
        return {
            name: root.name || '',
            questions: lines('name'),
            faqUrls: lines('url'),
            faqImages: lines('image'),
            answers: '',
            answersJson: JSON.stringify(root.mainEntity.map((q) => q.acceptedAnswer.text)),
        };
    },
};

// Keep date and time as separate native values, including events saved without a time.
function csgsOpenCalendar(trigger, date, time) {
    const { createElement, createRoot, useState, useEffect } = window.wp.element;
    const popup = document.createElement('dialog');
    popup.className = 'seo-calendar';
    popup.setAttribute('aria-label', trigger.title);
    const mount = document.createElement('div');
    const previousDate = date.value,
        previousTime = time?.value || '';
    const update = (day, hour) => {
        date.value = day;
        if (time) time.value = hour;
        date.dispatchEvent(new Event('input', { bubbles: true }));
        if (time) time.dispatchEvent(new Event('input', { bubbles: true }));
    };
    popup.addEventListener('cancel', () => update(previousDate, previousTime));
    popup.append(mount);
    document.body.append(popup);
    popup.addEventListener('keydown', (event) => {
        event.stopPropagation();
        if (event.key === 'Enter' && event.target.tagName === 'INPUT') {
            event.preventDefault();
            event.target.blur();
            popup.close();
        }
    });
    const root = createRoot(mount);
    function Picker() {
        useEffect(() => {
            const control = mount.querySelector('input:not([type=hidden]),button:not(:disabled)');
            if (control && popup.open) control.focus({ preventScroll: true });
        }, []);
        const [currentDate, setDate] = useState(
            previousDate ? previousDate + 'T' + (previousTime || '00:00') + ':00' : null,
        );
        return createElement(time ? wp.components.DateTimePicker : wp.components.DatePicker, {
            currentDate,
            ...(time ? { is12Hour: true } : { onMonthPreviewed: () => {} }),
            onChange(value) {
                const match = /^(\d{4}-\d\d-\d\d)(?:T(\d\d:\d\d))?/.exec(value);
                if (!match) return;
                update(match[1], match[2] || previousTime);
                setDate(value);
            },
        });
    }
    trigger.setAttribute('aria-expanded', 'true');
    popup.addEventListener(
        'close',
        () => {
            trigger.setAttribute('aria-expanded', 'false');
            root.unmount();
            popup.remove();
            trigger.focus();
        },
        { once: true },
    );
    popup.addEventListener('click', (event) => {
        if (event.target !== popup) return;
        const box = popup.getBoundingClientRect();
        if (
            event.clientX < box.left ||
            event.clientX > box.right ||
            event.clientY < box.top ||
            event.clientY > box.bottom
        )
            popup.close();
    });
    popup.showModal();
    const place = () => {
        const rect = trigger.getBoundingClientRect();
        const { offsetWidth: w, offsetHeight: h } = popup;
        const below = rect.bottom + 48;
        const above = rect.top - h - 38;
        const anchor = trigger.closest('.seo-calendar-line').getBoundingClientRect();
        popup.style.left = Math.max(8, Math.min(anchor.right - w, innerWidth - w - 8)) + 'px';
        popup.style.top =
            Math.max(
                5,
                Math.min(
                    below + h < innerHeight || innerHeight - below > rect.top ? below : above,
                    innerHeight - h - 8,
                ),
            ) + 'px';
    };
    const resize = new ResizeObserver(place);
    resize.observe(popup);
    window.addEventListener('resize', place);
    popup.addEventListener(
        'close',
        () => {
            resize.disconnect();
            window.removeEventListener('resize', place);
        },
        { once: true },
    );
    place();
    root.render(createElement(Picker));
}

// Bind the visual groups to the same fields used by the WordPress model editor.
window.csgsPresetGroups = function (controls, type, make, button) {
    const field = (key) => controls.querySelector('[data-property="' + key + '"]');
    function repeat(key, title, singular, columns, parse, serialize) {
        const source = field(key);
        const box = make('section', '', 'seo-repeat');
        box.dataset.repeat = key;
        source.closest('label').before(box);
        const rows = parse();
        const limit = key === 'questions' ? 100 : 50;
        const write = () => serialize(rows.filter((row) => Object.values(row).some((v) => v.trim())));
        function render(focus) {
            box.replaceChildren(make('h4', title));
            rows.forEach((row, i) => {
                const item = make('fieldset');
                const actions = make('div', '', 'seo-row-actions');
                const replace = (next) => {
                    write();
                    render(Math.min(next, rows.length - 1));
                };
                const action = (label, fn, disabled) => {
                    const control = button(label, fn, label + ' ' + singular + ' ' + (i + 1));
                    control.disabled = disabled;
                    actions.append(control);
                };
                for (const [delta, label] of [
                    [-1, 'Subir'],
                    [1, 'Descer'],
                ]) {
                    action(
                        label,
                        () => {
                            rows.splice(i, 1);
                            rows.splice(i + delta, 0, row);
                            replace(i + delta);
                        },
                        !rows[i + delta],
                    );
                }
                action(
                    'Duplicar',
                    () => {
                        rows.splice(i + 1, 0, { ...row });
                        replace(i + 1);
                    },
                    rows.length >= limit,
                );
                action(
                    'Excluir',
                    () => {
                        rows.splice(i, 1);
                        replace(i);
                    },
                    false,
                );
                item.append(make('legend', singular + ' ' + (i + 1)), actions);
                for (const [name, label] of Object.entries(columns)) {
                    const wrap = make('label', label);
                    const input = make(['answer', 'text'].includes(name) ? 'textarea' : 'input');
                    input.dataset.part = name;
                    input.value = row[name] || '';
                    input.oninput = () => {
                        row[name] = input.value;
                        write();
                    };
                    if (['answer', 'text'].includes(name)) {
                        const frame = make('span', '', 'seo-answer');
                        frame.append(input);
                        wrap.append(frame);
                    } else wrap.append(input);
                    item.append(wrap);
                }
                box.append(item);
            });
            const add = button('Adicionar ' + singular, () => {
                rows.push({});
                render(rows.length - 1);
            });
            add.disabled = rows.length >= limit;
            box.firstChild.append(add);
            if (focus !== undefined) {
                const active = box.querySelectorAll('fieldset')[focus];
                const control = active?.querySelector('[data-part]') || add;
                control.focus({ preventScroll: true });
                const viewport = box.closest('.seo-builder-scroll');
                const target = active && active.offsetHeight <= viewport?.clientHeight ? active : control;
                target.scrollIntoView({ block: 'nearest' });
            }
        }
        render();
        return box;
    }
    const lines = (key) => field(key).value.split(/\r?\n/);
    const hide = (...names) => names.forEach((name) => (field(name).closest('label').hidden = true));
    function conditional(key, fields, show, omit = true) {
        const control = field(key);
        if (!control) return;
        const refresh = () => {
            for (const name of fields) {
                const input = field(name);
                if (!input) continue;
                const hidden = !show(control.value);
                input.closest('label').hidden = hidden;
                input.dataset.omit = String(hidden && omit);
            }
        };
        control.addEventListener('change', refresh);
        refresh();
    }
    conditional('speakable', ['cssSelector'], (v) => v === 'enable');
    conditional(
        'locationType',
        ['streetAddress', 'addressLocality', 'addressRegion', 'postalCode'],
        (v) => v !== 'remote',
    );
    if (field('reviewLocation')) {
        const location = field('reviewLocation');
        const code = controls.querySelector('input[readonly]')?.closest('label');
        const refresh = () => {
            if (code) code.hidden = !!location.value && location.value !== 'shortcode';
        };
        location.addEventListener('change', refresh);
        refresh();
    }
    if (type === 'FAQPage' || type === 'combined') {
        hide('questions', 'answers', 'answersJson', 'faqUrls', 'faqImages');
        const answers = field('answersJson').value ? JSON.parse(field('answersJson').value) : lines('answers');
        const keys = { question: 'questions', answer: 'answers', url: 'faqUrls', image: 'faqImages' };
        repeat(
            'questions',
            'Perguntas frequentes',
            'pergunta',
            { question: 'Pergunta', url: 'URL da pergunta', image: 'URL da imagem', answer: 'Resposta' },
            () =>
                Array.from({ length: Math.max(...Object.values(keys).map((key) => lines(key).length)) }, (_, i) =>
                    Object.fromEntries(
                        Object.entries(keys).map(([part, key]) => [
                            part,
                            (part === 'answer' ? answers : lines(key))[i] || '',
                        ]),
                    ),
                ).filter((row) => Object.values(row).some(Boolean)),
            (rows) => {
                field('answersJson').value = JSON.stringify(rows.map((row) => row.answer || ''));
                field('answers').value = '';
                for (const [part, key] of Object.entries(keys)) {
                    if (part !== 'answer') field(key).value = rows.map((r) => r[part] || '').join('\n');
                }
            },
        );
    }
    const stepLines = (key) => {
        const raw = field(key).value;
        return raw.startsWith('@steps:') ? JSON.parse(raw.slice(7)) : lines(key);
    };
    const pack = csgsPackSteps;
    const parseStep = (v) => {
        const split = v.indexOf('|');
        return split < 0 ? { text: v } : { name: v.slice(0, split).trim(), text: v.slice(split + 1).trim() };
    };
    if (type === 'Recipe') {
        const mode = field('instructionMode');
        const source = field('recipeInstructions');
        if (!mode.value && !source.value) mode.value = 'single';
        let grouped = mode.value === 'single' ? '' : source.value;
        let plain = mode.value === 'single' ? source.value : null;
        let group;
        let single = mode.value === 'single';
        function switchMode() {
            if (single === (mode.value === 'single')) return;
            single = !single;
            if (mode.value === 'single') {
                grouped = source.value;
                plain ??= stepLines('recipeInstructions')
                    .map((line) => parseStep(line).text)
                    .join('\n');
                source.value = plain;
                source.closest('label').hidden = false;
                group?.remove();
            } else {
                plain = source.value;
                source.value = grouped || pack(plain ? [{ text: plain }] : []);
                buildSteps();
            }
        }
        function buildSteps() {
            hide('recipeInstructions');
            group = repeat(
                'recipeInstructions',
                'Instruções',
                'instrução',
                { name: 'Nome', text: 'Instrução' },
                () =>
                    stepLines('recipeInstructions')
                        .filter((v) => v.trim())
                        .map(parseStep),
                (rows) => {
                    source.value = pack(rows);
                },
            );
        }
        if (mode.value !== 'single') buildSteps();
        mode.addEventListener('change', switchMode);
    }
    if (type === 'HowTo') {
        hide('step', 'stepMedia');
        repeat(
            'step',
            'Etapas',
            'etapa',
            { name: 'Nome', url: 'URL da etapa', image: 'URL da imagem', text: 'Instrução' },
            () => {
                const rows = stepLines('step')
                    .filter((v) => v.trim())
                    .map(parseStep);
                for (const line of lines('stepMedia')) {
                    const [number, url, image] = line.split('|').map((v) => v.trim());
                    if (rows[number - 1]) Object.assign(rows[number - 1], { url, image });
                }
                return rows;
            },
            (rows) => {
                field('step').value = pack(rows);
                field('stepMedia').value = csgsStepMedia(rows);
            },
        );
        for (const [key, title, single] of [
            ['supply', 'Insumos', 'insumo'],
            ['tool', 'Ferramentas', 'ferramenta'],
            ['material', 'Materiais adicionais', 'material'],
        ]) {
            hide(key);
            repeat(
                key,
                title,
                single,
                { name: 'Nome' },
                () =>
                    lines(key)
                        .filter(Boolean)
                        .map((name) => ({ name })),
                (rows) => (field(key).value = rows.map((r) => r.name).join('\n')),
            );
        }
        const first = field('image').closest('label');
        first.before(controls.querySelector('input[readonly]').closest('label'), field('totalTime').closest('label'));
        const video = field('videoName')?.closest('label') || field('extra')?.closest('.seo-graph') || null;
        for (const key of ['material', 'supply', 'tool', 'step'])
            controls.insertBefore(controls.querySelector('[data-repeat=' + key + ']'), video);
    }
    if (window.wp?.components?.DatePicker && window.wp?.components?.DateTimePicker && window.wp.element?.createRoot) {
        for (const input of controls.querySelectorAll('input[type=date][data-property]')) {
            const key = input.dataset.property;
            const label = input.closest('label');
            const time =
                type === 'Event' && ['startDate', 'endDate'].includes(key) ? field(key.replace('Date', 'Time')) : null;
            const frame = make('div', '', 'seo-calendar-field');
            const title = label.firstChild.textContent;
            const caption = make('label', title);
            if (type === 'Event' && key === 'startDate') {
                caption.append(make('span', ' *', 'seo-required'));
                input.setAttribute('aria-required','true');
            }
            input.id = 'seo-calendar-' + key;
            caption.htmlFor = input.id;
            const line = make('div', '', 'seo-calendar-line');
            const open = button('', () => csgsOpenCalendar(open, input, time), 'Calendário de ' + title);
            // Keep the compact trigger in place until the dialog has opened.
            open.addEventListener('mousedown', (event) => event.preventDefault());
            open.dataset.calendar = key;
            open.setAttribute('aria-expanded', 'false');
            open.setAttribute('aria-haspopup', 'dialog');
            open.append(make('span', '', 'dashicons dashicons-calendar-alt'));
            label.before(frame);
            frame.append(caption, line);
            line.append(input);
            if (time) {
                const timeLabel = time.closest('label');
                time.setAttribute('aria-label', timeLabel.firstChild.textContent);
                line.append(time);
                timeLabel.remove();
            }
            const clear = button(
                '×',
                () => {
                    input.value = '';
                    if (time) time.value = '';
                    input.dispatchEvent(new Event('input', { bubbles: true }));
                    if (time) time.dispatchEvent(new Event('input', { bubbles: true }));
                    input.focus();
                },
                'Limpar ' + title,
            );
            clear.dataset.clearCalendar = key;
            const refresh = () => {
                clear.hidden = !input.value && !time?.value;
                line.classList.toggle('seo-empty-date', clear.hidden);
            };
            line.addEventListener('input', refresh);
            line.addEventListener('change', refresh);
            line.append(clear, open);
            refresh();
            const help = label.querySelector('small');
            if (help) frame.append(help);
            label.remove();
        }
    }
    if (!['Course', 'Event'].includes(type)) return;
    const review = field('reviewLocation').closest('label');
    review.querySelector('small').textContent =
        'Se houver avaliação, escolha onde exibi-la. Para posicioná-la manualmente, use o shortcode no conteúdo.';
    field('description').closest('label').before(review, controls.querySelector('input[readonly]').closest('label'));
    const end = field('extra')?.closest('.seo-graph') || null;
    function group(title, keys) {
        const section = make('section', '', 'seo-preset-group');
        section.append(make('h4', title));
        for (const key of keys.split(' ')) {
            const input = field(key);
            if (input) section.append(input.closest('.seo-calendar-field, label'));
        }
        controls.insertBefore(section, end);
        return section;
    }
    if (type === 'Course') {
        group('Instituição', 'providerType providerName providerUrl');
        group('Turma', 'courseMode courseWorkload');
        group('Agenda do curso', 'scheduleDuration repeatCount repeatFrequency scheduleStart scheduleEnd');
        field('repeatCount').closest('label').querySelector('small').textContent =
            'Número de vezes que o curso se repete, na unidade de frequência escolhida. Por exemplo, se a frequência for mensal e houver quatro repetições, o curso terá duração de quatro meses.';
        field('repeatFrequency').closest('label').querySelector('small').textContent =
            'A duração e o número de repetições usam esta frequência.';
        field('repeatFrequency').placeholder = 'Selecione a frequência';
        const choices = make('datalist');
        choices.id = 'seo-course-frequency';
        for (const [value, label] of Object.entries({
            Daily: 'Diária',
            Weekly: 'Semanal',
            Monthly: 'Mensal',
            Yearly: 'Anual',
        }))
            choices.append(new Option(label, value));
        field('repeatFrequency').setAttribute('list', choices.id);
        controls.append(choices);
    } else {
        group('Evento', 'eventType eventStatus attendance');
        const online = group('Participação online', 'online');
        const place = group(
            'Local físico',
            'venue venueUrl address addressLocality addressRegion postalCode addressCountry',
        );
        const performer = group('Atração', 'performerType performer performerUrl');
        performer.classList.add('seo-performer');
        const picker = field('performerType');
        const options = make('fieldset', '', 'seo-performer-types');
        options.append(make('legend', 'Tipo de atração'));
        // The raw property remains the form's source of truth, including an unset default.
        for (const value of ['Organization', 'Person', 'PerformingGroup']) {
            const choice = make('input');
            choice.type = 'radio';
            choice.name = 'csgs-seo-performer';
            choice.value = value;
            choice.checked = (picker.value || 'Person') === value;
            choice.addEventListener('change', () => {
                picker.value = value;
                picker.dispatchEvent(new Event('change', { bubbles: true }));
            });
            const option = make('label', [...picker.options].find((item) => item.value === value).text);
            option.prepend(choice);
            options.append(option);
        }
        picker.closest('label').hidden = true;
        picker.closest('label').after(options);
        const dates = group('Data e hora', 'startDate startTime endDate endTime');
        dates.classList.add('seo-event-dates');
        const mode = field('attendance');
        const update = () => {
            online.hidden = mode.value === 'Offline';
            place.hidden = mode.value === 'Online';
            for (const section of [online, place]) {
                for (const input of section.querySelectorAll('[data-property]'))
                    input.dataset.omit = String(section.hidden);
            }
        };
        mode.onchange = update;
        update();
    }
    group('Oferta', type === 'Event'
        ? 'offerUrl price currency availability validFrom priceValidUntil inventoryLevel offerCategory'
        : 'offerCategory price currency availability offerUrl validFrom priceValidUntil inventoryLevel');
    group('Avaliação', 'reviewAuthor reviewBody reviewScore worstRating bestRating positiveNotes negativeNotes');
};
